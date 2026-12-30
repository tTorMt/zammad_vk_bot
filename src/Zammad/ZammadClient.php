<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use ZammadVkBot\Http\DownloadedFile;
use ZammadVkBot\Vk\models\VkUser;
use ZammadVkBot\Vk\VkApiException;
use ZammadVkBot\Vk\VkClient;

/**
 * Клиент REST API Zammad. Все ошибки выбрасываются как ZammadException,
 * код исключения равен HTTP-статусу ответа (0, если ответа не было).
 */
final class ZammadClient
{
    /** Сколько всего попыток делаем на один запрос к Zammad. */
    public const RETRIES = 3;
    public const TIMEOUT = 180;
    public const CONNECTION_TIMEOUT = 60;

    /** Домен логина клиента: {vk_user_id}@vk.local */
    public const LOGIN_DOMAIN = 'vk.local';

    /** Поле title, которое нужно передавать при смене статуса тикета (без него Zammad возвращает ошибку). */
    private const STATE_CHANGE_TITLE = 'vk_request';

    private const ERROR_BODY_LENGTH = 500;

    private Client $http;

    /**
     * @param string $baseUrl адрес Zammad без /api/v1, например https://zammad.example.com
     * @param string $group группа Zammad, в которой создаются тикеты
     * @param int $retryDelayMs пауза перед первым повтором, дальше удваивается
     * @param string $openedState имя статуса для тикетов с новыми сообщениями из VK (ZAMMAD_OPENED_STATE)
     * @param string $closedState имя статуса для тикетов после отправки ответа в VK (ZAMMAD_CLOSED_STATE)
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiToken,
        private readonly string $group,
        private readonly VkClient $vk,
        ?Client $http = null,
        private readonly int $retryDelayMs = 1000,
        private readonly string $openedState = 'vk_opened',
        private readonly string $closedState = 'vk_closed',
    ) {
        $this->http = $http ?? new Client(['base_uri' => rtrim($baseUrl, '/') . '/api/v1/']);
    }

    /**
     * Создаёт клиента {vk_user_id}@vk.local (если его ещё нет) и тикет от его имени.
     * ФИО берётся из VK; если получить его не удалось, имя в Zammad остаётся пустым.
     *
     * @return int id тикета
     * @throws ZammadException
     */
    public function createTicket(int $vkUserId): int
    {
        $login = self::login($vkUserId);
        $vkUser = $this->fetchVkUser($vkUserId);

        $customerId = $this->findUserId($login) ?? $this->createUser($login, $vkUserId, $vkUser);

        $fullName = $vkUser?->getFullName() ?? '';
        $ticket = $this->send('POST', 'tickets', [
            'json' => [
                'title' => 'Диалог VK: ' . ($fullName !== '' ? $fullName : $vkUserId),
                'group' => $this->group,
                'customer_id' => $customerId,
                // Zammad не создаёт тикет без статьи, поэтому первая статья служебная
                'article' => [
                    'subject' => 'Диалог VK',
                    'body' => 'Тикет создан ботом из диалога VK https://vk.com/id' . $vkUserId,
                    'type' => 'note',
                    'sender' => 'System',
                    'internal' => true,
                ],
            ],
        ]);

        return $this->extractId($ticket, 'tickets');
    }

    /**
     * Статья типа Note от Customer, видимая агентам и клиенту (не internal).
     *
     * @param string|null $formId id кэша загрузок (см. uploadAttachment): файлы из него станут вложениями статьи
     * @return int id статьи
     * @throws ZammadException
     */
    public function createArticle(int $ticketId, string $body, string $contentType = 'text/plain', ?string $formId = null): int
    {
        return $this->postArticle($ticketId, $body, $contentType, 'Customer', false, $formId);
    }

    /**
     * Внутренняя заметка от System: видна агентам, клиенту не уходит.
     *
     * @param string|null $formId id кэша загрузок (см. uploadAttachment)
     * @return int id статьи
     * @throws ZammadException
     */
    public function createInternalNote(int $ticketId, string $body, string $contentType = 'text/plain', ?string $formId = null): int
    {
        return $this->postArticle($ticketId, $body, $contentType, 'System', true, $formId);
    }

    /**
     * Загружает файл с диска в кэш загрузок Zammad (POST upload_caches/{formId}, multipart).
     * Файл читается потоком, в память целиком не попадает. Токен Zammad уходит только в Zammad.
     *
     * @throws ZammadException
     */
    public function uploadAttachment(string $formId, DownloadedFile $file): void
    {
        $this->send('POST', 'upload_caches/' . rawurlencode($formId), ['upload' => $file]);
    }

    /**
     * Удаляет кэш загрузок, если статья так и не была создана.
     */
    public function deleteUploadCache(string $formId): void
    {
        try {
            $this->send('DELETE', 'upload_caches/' . rawurlencode($formId));
        } catch (ZammadException) {
            // кэш очистит сам Zammad
        }
    }

    private function postArticle(int $ticketId, string $body, string $contentType, string $sender, bool $internal, ?string $formId): int
    {
        $json = [
            'ticket_id' => $ticketId,
            'body' => $body,
            'content_type' => $contentType,
            'type' => 'note',
            'sender' => $sender,
            'internal' => $internal,
        ];
        if ($formId !== null) {
            $json['form_id'] = $formId;
        }

        return $this->extractId($this->send('POST', 'ticket_articles', ['json' => $json]), 'ticket_articles');
    }

    /**
     * Переводит тикет в статус ZAMMAD_OPENED_STATE.
     *
     * @throws ZammadException
     */
    public function setTicketStateOpened(int $ticketId): void
    {
        $this->setTicketState($ticketId, $this->openedState);
    }

    /**
     * Переводит тикет в статус ZAMMAD_CLOSED_STATE.
     *
     * @throws ZammadException
     */
    public function setTicketStateClosed(int $ticketId): void
    {
        $this->setTicketState($ticketId, $this->closedState);
    }

    /**
     * Находит id статуса по имени в GET ticket_states, устанавливает его тикету
     * и проверяет применённый статус по id.
     *
     * @throws ZammadException если не удалось получить статусы, изменить тикет
     *                         или итоговый статус не совпал с ожидаемым
     */
    private function setTicketState(int $ticketId, string $stateName): void
    {
        $stateId = $this->findStateId($this->send('GET', 'ticket_states'), $stateName);

        $ticket = $this->send('PUT', 'tickets/' . $ticketId, [
            'json' => ['state_id' => $stateId, 'title' => self::STATE_CHANGE_TITLE],
        ]);
        $actualStateId = (int) ($ticket['state_id'] ?? 0);
        if ($actualStateId !== $stateId) {
            throw new ZammadException(sprintf(
                'PUT tickets/%d: ожидался статус %s (id %d), получен id %d',
                $ticketId,
                $stateName,
                $stateId,
                $actualStateId,
            ));
        }
    }

    /**
     * @param array<mixed> $states ответ GET ticket_states
     * @throws ZammadException если в списке нет статуса с таким именем
     */
    private function findStateId(array $states, string $stateName): int
    {
        foreach ($states as $state) {
            if (!is_array($state) || strcasecmp(trim((string) ($state['name'] ?? '')), $stateName) !== 0) {
                continue;
            }

            $id = (int) ($state['id'] ?? 0);
            if ($id > 0) {
                return $id;
            }
        }

        throw new ZammadException('ticket_states: не найден статус ' . $stateName);
    }

    /**
     * Статья по её id (GET ticket_articles/{id}) вместе с вложениями.
     *
     * @return array<string, mixed>
     * @throws ZammadException
     */
    public function getArticleById(int $articleId): array
    {
        return $this->send('GET', 'ticket_articles/' . $articleId);
    }

    /**
     * Ссылка на скачивание вложения статьи по данным Zammad.
     */
    public function attachmentUrl(int $ticketId, int $articleId, int $attachmentId): string
    {
        return sprintf(
            '%s/api/v1/ticket_attachment/%d/%d/%d',
            rtrim($this->baseUrl, '/'),
            $ticketId,
            $articleId,
            $attachmentId,
        );
    }

    /**
     * Заголовки для скачивания вложений Zammad (токен уходит только в Zammad).
     *
     * @return array<string, string>
     */
    public function attachmentHeaders(): array
    {
        return [
            'Authorization' => 'Token token=' . $this->apiToken,
            'Accept' => '*/*',
        ];
    }

    public static function login(int $vkUserId): string
    {
        return $vkUserId . '@' . self::LOGIN_DOMAIN;
    }

    private function fetchVkUser(int $vkUserId): ?VkUser
    {
        try {
            return $this->vk->getUser($vkUserId);
        } catch (VkApiException) {
            // без имени тикет создать можно: логина достаточно
            return null;
        }
    }

    /**
     * @throws ZammadException
     */
    private function findUserId(string $login): ?int
    {
        $users = $this->send('GET', 'users/search', [
            'query' => ['query' => $login, 'limit' => 10],
        ]);

        foreach ($users as $user) {
            if (is_array($user) && isset($user['id']) && strcasecmp((string) ($user['login'] ?? ''), $login) === 0) {
                return (int) $user['id'];
            }
        }

        return null;
    }

    /**
     * Email равен логину: без него и без имени Zammad не создаст пользователя.
     *
     * @throws ZammadException
     */
    private function createUser(string $login, int $vkUserId, ?VkUser $vkUser): int
    {
        try {
            $user = $this->send('POST', 'users', [
                'json' => [
                    'login' => $login,
                    'email' => $login,
                    'firstname' => $vkUser?->getFirstName() ?? '',
                    'lastname' => $vkUser?->getLastName() ?? '',
                    'note' => 'VK: https://vk.com/id' . $vkUserId,
                    'roles' => ['Customer'],
                ],
            ]);
        } catch (ZammadException $e) {
            // 422: пользователь уже есть (параллельный запрос или поиск не успел его увидеть)
            $existingId = $e->getCode() === 422 ? $this->findUserId($login) : null;
            if ($existingId === null) {
                throw $e;
            }

            return $existingId;
        }

        return $this->extractId($user, 'users');
    }

    /**
     * @param array<mixed> $data
     * @throws ZammadException
     */
    private function extractId(array $data, string $path): int
    {
        $id = $data['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new ZammadException($path . ': в ответе Zammad нет id');
        }

        return $id;
    }

    /**
     * Общая отправка запроса. На запрос делается до RETRIES (3) попыток при сетевых
     * ошибках, 5xx, 408 и 429 с растущей паузой, остальные ошибки (4xx) повтор
     * не лечит и выбрасываются сразу.
     *
     * @param array<string, mixed> $options опции Guzzle (json, query) и upload (DownloadedFile для multipart-загрузки)
     * @return array<mixed> декодированный JSON ответа
     * @throws ZammadException
     */
    private function send(string $method, string $path, array $options = []): array
    {
        $options += [
            'headers' => ['Authorization' => 'Token token=' . $this->apiToken, 'Accept' => 'application/json'],
            'connect_timeout' => self::CONNECTION_TIMEOUT,
            'timeout' => self::TIMEOUT,
            'http_errors' => false,
        ];
        $label = $method . ' ' . $path;
        $lastError = null;

        for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
            if ($attempt > 1) {
                usleep($this->retryDelayMs * 1000 * (2 ** ($attempt - 2)));
            }

            try {
                $response = $this->http->request($method, $path, $this->requestOptions($options));
            } catch (GuzzleException $e) {
                $lastError = new ZammadException($label . ': ' . $e->getMessage(), 0, $e);
                continue;
            }

            $status = $response->getStatusCode();
            $body = (string) $response->getBody();

            if ($status >= 200 && $status < 300) {
                $data = json_decode($body, true);
                if (!is_array($data)) {
                    $lastError = new ZammadException($label . ': некорректный ответ Zammad', $status);
                    continue;
                }

                return $data;
            }

            $error = new ZammadException(
                sprintf('%s: HTTP %d: %s', $label, $status, mb_substr($body, 0, self::ERROR_BODY_LENGTH)),
                $status,
            );
            if ($status < 500 && $status !== 408 && $status !== 429) {
                throw $error;
            }
            $lastError = $error;
        }

        throw new ZammadException(
            sprintf('%s: не удалось выполнить запрос за %d попыток: %s', $label, self::RETRIES, $lastError?->getMessage()),
            $lastError?->getCode() ?? 0,
            $lastError,
        );
    }

    /**
     * Для загрузки файла на каждую попытку открывается новый поток: Guzzle закрывает его после запроса.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     * @throws ZammadException
     */
    private function requestOptions(array $options): array
    {
        $file = $options['upload'] ?? null;
        unset($options['upload']);
        if (!$file instanceof DownloadedFile) {
            return $options;
        }

        $handle = @fopen($file->path, 'rb');
        if ($handle === false) {
            throw new ZammadException('Не удалось открыть файл для загрузки в Zammad: ' . $file->filename);
        }
        $options['multipart'] = [[
            'name' => 'File',
            'contents' => $handle,
            'filename' => $file->filename,
            'headers' => ['Content-Type' => $file->mimeType],
        ]];

        return $options;
    }
}
