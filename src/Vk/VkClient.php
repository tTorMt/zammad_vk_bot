<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use ZammadVkBot\Http\DownloadedFile;
use ZammadVkBot\Vk\models\VkMessage;
use ZammadVkBot\Vk\models\VkSentMessage;
use ZammadVkBot\Vk\models\VkUser;

final class VkClient
{
    public const MAX_RETRIES = 5;
    public const TIMEOUT = 180;
    public const CONNECTION_TIMEOUT = 60;
    public const MAX_HISTORY_COUNT = 20;
    public const NEW_MESSAGES_PAGE_SIZE = 200;

    /** Временные ошибки VK: неизвестная ошибка, лимит запросов, flood, внутренняя ошибка сервера. */
    private const RETRYABLE_ERRORS = [1, 6, 9, 10];

    private Client $http;

    public function __construct(
        private readonly string $accessToken,
        private readonly string $apiVersion,
        ?Client $http = null,
    ) {
        $this->http = $http ?? new Client(['base_uri' => 'https://api.vk.com/method/']);
    }

    /**
     * @throws VkApiException
     */
    public function sendMessage(int $peerId, string $text, ?int $randomId = null): VkSentMessage
    {
        return $this->sendMessageWithAttachments($peerId, $text, [], $randomId);
    }

    /**
     * Отправляет сообщение с вложениями, уже загруженными в VK (photo123_456, doc123_456).
     *
     * @param list<string> $attachments
     * @throws VkApiException
     */
    public function sendMessageWithAttachments(
        int $peerId,
        string $text,
        array $attachments = [],
        ?int $randomId = null,
    ): VkSentMessage {
        $randomId ??= random_int(1, 2147483647);

        $params = [
            'peer_ids' => $peerId,
            'message' => $text,
            'random_id' => $randomId,
        ];
        if ($attachments !== []) {
            $params['attachment'] = implode(',', $attachments);
        }

        $result = $this->request('messages.send', $params);

        $item = is_array($result) ? ($result[0] ?? null) : null;
        if (!is_array($item)) {
            throw new VkApiException('messages.send: некорректный ответ VK');
        }
        if (isset($item['error'])) {
            // при отправке через peer_ids VK возвращает ошибку получателя в поле error (обычно строкой)
            $error = $item['error'];
            $description = is_array($error)
                ? (string) ($error['description'] ?? $error['message'] ?? 'unknown')
                : (string) $error;
            $code = is_array($error) ? (int) ($error['code'] ?? 0) : 0;

            throw new VkApiException(sprintf('messages.send: %s', $description !== '' ? $description : 'unknown'), $code);
        }

        return VkSentMessage::fromArray($item)->setRandomId($randomId);
    }

    /**
     * Загружает файл в VK: изображения пробуем как фото, при неудаче (формат, размер и т. п.)
     * и остальные типы — как документ. Возвращает строку вложения для messages.send.
     *
     * @throws VkApiException
     */
    public function uploadAttachment(int $peerId, DownloadedFile $file): string
    {
        if (str_starts_with(strtolower($file->mimeType), 'image/')) {
            try {
                return $this->uploadPhoto($peerId, $file);
            } catch (VkApiException $e) {
                if ($e->isUserNotFound()) {
                    throw $e;
                }
                // fallback: фото не приняли (например, неподдерживаемый формат или размер)
            }
        }

        return $this->uploadDocument($peerId, $file);
    }

    /**
     * @throws VkApiException
     */
    public function uploadPhoto(int $peerId, DownloadedFile $file): string
    {
        $upload = $this->uploadWithRetries(
            function () use ($peerId): string {
                $server = $this->request('photos.getMessagesUploadServer', ['peer_id' => $peerId]);
                $uploadUrl = is_array($server) ? trim((string) ($server['upload_url'] ?? '')) : '';
                if ($uploadUrl === '') {
                    throw new VkApiException('photos.getMessagesUploadServer: VK не вернул upload_url');
                }

                return $uploadUrl;
            },
            $file,
            static function (array $upload): bool {
                return is_scalar($upload['photo'] ?? null) && (string) $upload['photo'] !== ''
                    && is_scalar($upload['server'] ?? null)
                    && is_scalar($upload['hash'] ?? null);
            },
            'Загрузка фото в VK: некорректный ответ upload-сервера',
        );

        $saved = $this->request('photos.saveMessagesPhoto', [
            'photo' => (string) $upload['photo'],
            'server' => (string) $upload['server'],
            'hash' => (string) $upload['hash'],
        ]);

        $item = is_array($saved) ? ($saved[0] ?? null) : null;
        if (!is_array($item)) {
            throw new VkApiException('photos.saveMessagesPhoto: некорректный ответ VK');
        }

        $id = (int) ($item['id'] ?? 0);
        $ownerId = (int) ($item['owner_id'] ?? 0);
        if ($id <= 0 || $ownerId === 0) {
            throw new VkApiException('photos.saveMessagesPhoto: в ответе VK нет id или owner_id');
        }

        $accessKey = trim((string) ($item['access_key'] ?? ''));

        return 'photo' . $ownerId . '_' . $id . ($accessKey !== '' ? '_' . $accessKey : '');
    }

    /**
     * @throws VkApiException
     */
    public function uploadDocument(int $peerId, DownloadedFile $file): string
    {
        $upload = $this->uploadWithRetries(
            function () use ($peerId): string {
                $server = $this->request('docs.getMessagesUploadServer', [
                    'peer_id' => $peerId,
                    'type' => 'doc',
                ]);
                $uploadUrl = is_array($server) ? trim((string) ($server['upload_url'] ?? '')) : '';
                if ($uploadUrl === '') {
                    throw new VkApiException('docs.getMessagesUploadServer: VK не вернул upload_url');
                }

                return $uploadUrl;
            },
            $file,
            static fn (array $upload): bool => is_scalar($upload['file'] ?? null)
                && (string) $upload['file'] !== '',
            'Загрузка документа в VK: некорректный ответ upload-сервера',
        );

        $saved = $this->request('docs.save', [
            'file' => (string) $upload['file'],
            'title' => $file->filename,
        ]);

        $item = self::extractSavedDocument($saved);
        if ($item === null) {
            throw new VkApiException('docs.save: некорректный ответ VK');
        }

        $id = (int) ($item['id'] ?? 0);
        $ownerId = (int) ($item['owner_id'] ?? 0);
        if ($id <= 0 || $ownerId === 0) {
            throw new VkApiException('docs.save: в ответе VK нет id или owner_id');
        }

        return 'doc' . $ownerId . '_' . $id;
    }

    /**
     * Загружает файл через upload-сервер VK с повторами: при временных ошибках сервера
     * и пустом/некорректном ответе запрашивает новый upload_url и пробует снова.
     *
     * @param callable(): string $uploadUrlProvider
     * @param callable(array<string, mixed>): bool $isValidResponse
     * @return array<string, mixed>
     * @throws VkApiException
     */
    private function uploadWithRetries(
        callable $uploadUrlProvider,
        DownloadedFile $file,
        callable $isValidResponse,
        string $invalidResponseMessage,
    ): array {
        $lastError = null;

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            if ($attempt > 1) {
                usleep(300_000 * ($attempt - 1));
            }

            try {
                $upload = $this->uploadFile($uploadUrlProvider(), $file);
                if ($isValidResponse($upload)) {
                    return $upload;
                }
                $lastError = new VkApiException($invalidResponseMessage);
            } catch (VkApiException $e) {
                if ($e->isUserNotFound()) {
                    throw $e;
                }
                $lastError = $e;
            }
        }

        throw new VkApiException(
            sprintf(
                'Не удалось загрузить файл «%s» в VK за %d попыток: %s',
                $file->filename,
                self::MAX_RETRIES,
                $lastError?->getMessage() ?? 'unknown',
            ),
            $lastError?->getCode() ?? 0,
            $lastError,
        );
    }

    /**
     * @return array<string, mixed>
     * @throws VkApiException
     */
    private function uploadFile(string $uploadUrl, DownloadedFile $file): array
    {
        $handle = @fopen($file->path, 'rb');
        if ($handle === false) {
            throw new VkApiException('Не удалось открыть файл для загрузки в VK: ' . $file->filename);
        }

        try {
            $response = $this->http->post($uploadUrl, [
                'multipart' => [[
                    'name' => 'file',
                    'contents' => $handle,
                    'filename' => $file->filename,
                    'headers' => ['Content-Type' => $file->mimeType],
                ]],
                'connect_timeout' => self::CONNECTION_TIMEOUT,
                'timeout' => self::TIMEOUT,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new VkApiException('Загрузка файла в VK: ' . $e->getMessage(), 0, $e);
        } finally {
            // Guzzle закрывает поток после отправки запроса, поэтому повторный fclose() бросит TypeError.
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);

        if ($status < 200 || $status >= 300) {
            throw new VkApiException(sprintf('Загрузка файла в VK: HTTP %d', $status), $status);
        }
        if (!is_array($data)) {
            throw new VkApiException('Загрузка файла в VK: некорректный ответ upload-сервера');
        }
        if (isset($data['error'])) {
            $error = $data['error'];
            if (is_array($error)) {
                $description = (string) ($error['description'] ?? $error['message'] ?? 'unknown');
                $code = (int) ($error['code'] ?? $error['error_code'] ?? 0);
            } else {
                $description = (string) $error;
                $code = (int) ($data['error_code'] ?? 0);
            }

            throw new VkApiException(
                sprintf('Загрузка файла в VK: %s', $description !== '' ? $description : 'unknown'),
                $code,
            );
        }

        return $data;
    }

    /**
     * docs.save возвращает документ напрямую, массивом или объектом {type, doc}.
     *
     * @return array<string, mixed>|null
     */
    private static function extractSavedDocument(mixed $result): ?array
    {
        if (!is_array($result)) {
            return null;
        }
        if (isset($result['doc']) && is_array($result['doc'])) {
            return $result['doc'];
        }
        if (isset($result['id'])) {
            return $result;
        }
        $first = $result[0] ?? null;
        if (!is_array($first)) {
            return null;
        }
        if (isset($first['doc']) && is_array($first['doc'])) {
            return $first['doc'];
        }

        return isset($first['id']) ? $first : null;
    }

    /**
     * @throws VkApiException
     */
    public function getUser(int $userId): VkUser
    {
        $result = $this->request('users.get', ['user_ids' => $userId]);
        $item = is_array($result) ? ($result[0] ?? null) : null;
        if (!is_array($item)) {
            throw new VkApiException("users.get: пользователь $userId не найден");
        }

        return VkUser::fromArray($item);
    }

    /**
     * Сообщение по его id (messages.getById); null, если VK его не вернул.
     *
     * @throws VkApiException
     */
    public function getMessageById(int $messageId): ?VkMessage
    {
        $result = $this->request('messages.getById', ['message_ids' => $messageId]);
        $item = is_array($result) ? ($result['items'][0] ?? null) : null;

        return is_array($item) ? VkMessage::fromArray($item) : null;
    }

    /**
     * Последние $count сообщений диалога в хронологическом порядке (от старых к новым).
     *
     * @return list<VkMessage>
     * @throws VkApiException
     */
    public function getHistory(int $peerId, int $count): array
    {
        if ($count < 1 || $count > self::MAX_HISTORY_COUNT) {
            throw new \InvalidArgumentException('count должен быть от 1 до ' . self::MAX_HISTORY_COUNT);
        }

        $result = $this->request('messages.getHistory', ['peer_id' => $peerId, 'count' => $count]);
        $items = is_array($result) ? ($result['items'] ?? []) : [];

        $messages = [];
        foreach (array_reverse($items) as $item) {
            $messages[] = VkMessage::fromArray($item);
        }

        return $messages;
    }

    /**
     * Все сообщения диалога, пришедшие после сообщения $messageId (само оно не включается),
     * в хронологическом порядке (от старых к новым). Возвращаются и входящие, и исходящие,
     * для фильтрации используйте VkMessage::isOut().
     *
     * @return list<VkMessage>
     * @throws VkApiException
     */
    public function getNewMessages(int $peerId, int $messageId): array
    {
        $messages = [];
        $cursor = $messageId;

        while (true) {
            $result = $this->request('messages.getHistory', [
                'peer_id' => $peerId,
                'start_message_id' => $cursor,
                'offset' => -self::NEW_MESSAGES_PAGE_SIZE,
                'count' => self::NEW_MESSAGES_PAGE_SIZE,
            ]);
            $items = is_array($result) ? ($result['items'] ?? []) : [];

            $page = [];
            foreach (array_reverse($items) as $item) {
                $message = VkMessage::fromArray($item);
                // VK может вернуть и стартовое сообщение, если после него меньше сообщений, чем count
                if ($message->getId() > $cursor) {
                    $page[] = $message;
                }
            }

            if ($page === []) {
                break;
            }

            array_push($messages, ...$page);
            $cursor = end($page)->getId();

            if (count($items) < self::NEW_MESSAGES_PAGE_SIZE) {
                break;
            }
        }

        return $messages;
    }

    /**
     * Низкоуровневый запрос к API. На запрос делается до MAX_RETRIES попыток
     * при временных сбоях, ошибки VK, повтор которых не поможет, выбрасываются сразу.
     *
     * @param array<string, scalar> $params
     * @throws VkApiException
     */
    private function request(string $method, array $params = []): mixed
    {
        $lastError = null;

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            try {
                $response = $this->http->post($method, [
                    'form_params' => $params + ['v' => $this->apiVersion],
                    'headers' => ['Authorization' => 'Bearer ' . $this->accessToken],
                    'connect_timeout' => self::CONNECTION_TIMEOUT,
                    'timeout' => self::TIMEOUT,
                ]);
            } catch (GuzzleException $e) {
                $lastError = new VkApiException($method . ': ' . $e->getMessage(), 0, $e);
                continue;
            }

            $data = json_decode((string) $response->getBody(), true);
            if (!is_array($data)) {
                $lastError = new VkApiException($method . ': некорректный ответ VK');
                continue;
            }

            if (isset($data['error'])) {
                $code = (int) ($data['error']['error_code'] ?? 0);
                $error = new VkApiException(
                    sprintf('%s: [%d] %s', $method, $code, $data['error']['error_msg'] ?? 'unknown'),
                    $code,
                );
                if (!in_array($code, self::RETRYABLE_ERRORS, true)) {
                    throw $error;
                }
                $lastError = $error;
                continue;
            }

            return $data['response'] ?? [];
        }

        throw new VkApiException(
            sprintf('%s: не удалось выполнить запрос за %d попыток: %s', $method, self::MAX_RETRIES, $lastError?->getMessage()),
            $lastError?->getCode() ?? 0,
            $lastError,
        );
    }
}
