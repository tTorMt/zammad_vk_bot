<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use ZammadVkBot\Env;
use ZammadVkBot\Vk\models\VkMessage;
use ZammadVkBot\Vk\models\VkSentMessage;
use ZammadVkBot\Vk\models\VkUser;

final class VkClient
{
    public const MAX_RETRIES = 5;
    public const TIMEOUT = 120;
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
     * Проверка входящего события Callback API: secret и group_id.
     * Пустое значение в настройках означает, что проверка этого поля отключена.
     *
     * @param array<string, mixed>|null $payload
     */
    public static function isValid(?array $payload, string $secret, string $groupId): bool
    {
        if ($secret === '' && $groupId === '') {
            return true;
        }
        if ($payload === null) {
            return false;
        }
        if ($secret !== '' && !hash_equals($secret, (string) ($payload['secret'] ?? ''))) {
            return false;
        }
        if ($groupId !== '' && (string) ($payload['group_id'] ?? '') !== ltrim($groupId, '-')) {
            return false;
        }

        return true;
    }

    /**
     * Строка, которой нужно ответить на событие confirmation. Берётся только из VK_CONFIRMATION_CODE
     * (.env или переменные окружения); без неё приёмник не считается авторизованным.
     *
     * @throws VkApiException
     */
    public function confirm(): string
    {
        $code = trim(Env::load()['VK_CONFIRMATION_CODE'] ?? '');
        if ($code === '') {
            throw new VkApiException('VK_CONFIRMATION_CODE не задан в .env или окружении');
        }

        return $code;
    }

    /**
     * @throws VkApiException
     */
    public function sendMessage(int $peerId, string $text, ?int $randomId = null): VkSentMessage
    {
        $randomId ??= random_int(1, 2147483647);

        $result = $this->request('messages.send', [
            'peer_ids' => $peerId,
            'message' => $text,
            'random_id' => $randomId,
        ]);

        $item = is_array($result) ? ($result[0] ?? null) : null;
        if (!is_array($item)) {
            throw new VkApiException('messages.send: некорректный ответ VK');
        }
        if (isset($item['error'])) {
            throw new VkApiException(
                sprintf('messages.send: %s', $item['error']['description'] ?? 'unknown'),
                (int) ($item['error']['code'] ?? 0),
            );
        }

        return VkSentMessage::fromArray($item)->setRandomId($randomId);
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
     * Низкоуровневый запрос к API. Временные сбои повторяются до MAX_RETRIES раз,
     * ошибки VK, повтор которых не поможет, выбрасываются сразу.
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
