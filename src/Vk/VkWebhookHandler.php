<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

use mysqli;
use ZammadVkBot\Env;

/**
 * Приёмник VK Callback API: проверяет запрос, сохраняет сообщение в MySQL
 * (vk_event и vk_message) и отвечает VK.
 */
final class VkWebhookHandler
{
    private mysqli $db;

    /**
     * @throws \RuntimeException|\mysqli_sql_exception если не заданы параметры БД или не удалось подключиться
     */
    public function __construct(?mysqli $db = null)
    {
        if ($db !== null) {
            $this->db = $db;

            return;
        }

        $config = Env::db();
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->db = new mysqli(
            $config['host'],
            $config['user'],
            $config['password'],
            $config['name'],
            $config['port'],
        );
        $this->db->set_charset('utf8mb4');
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string} HTTP-статус и тело ответа
     */
    public function handle(string $method, string $uri, array $headers, string $rawBody, string $ip): array
    {
        $payload = json_decode($rawBody, true);
        $payload = is_array($payload) ? $payload : null;
        $type = is_array($payload) ? ($payload['type'] ?? null) : null;

        $secret = Env::get('VK_CALLBACK_SECRET', '') ?? '';
        $groupId = Env::get('VK_GROUP_ID', '') ?? '';
        // В запросе confirmation поля secret нет, проверяется только group_id
        $valid = VkClient::isValid($payload, $type === 'confirmation' ? '' : $secret, $groupId);

        $status = 500;
        $body = 'error';

        try {
            [$status, $body] = $this->process($method, $payload, $type, $valid);

            return [$status, $body];
        } catch (\Throwable $e) {
            WebhookLog::write('error', ['message' => $e->getMessage()]);

            throw $e;
        } finally {
            WebhookLog::write('request', [
                'ip' => $ip,
                'method' => $method,
                'uri' => $uri,
                'headers' => $headers,
                'type' => $type,
                'group_id' => is_array($payload) ? ($payload['group_id'] ?? null) : null,
                'event_id' => is_array($payload) ? ($payload['event_id'] ?? null) : null,
                'secret_configured' => $secret !== '',
                'valid' => $valid,
                'body' => $payload ?? $rawBody,
                'response_status' => $status,
                'response_body' => $body,
            ]);
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{0: int, 1: string}
     */
    private function process(string $method, ?array $payload, mixed $type, bool $valid): array
    {
        if ($method !== 'POST' || $payload === null) {
            return [400, 'bad request'];
        }
        if (!$valid) {
            return [403, 'forbidden'];
        }
        if ($type === 'confirmation') {
            return [200, Env::require('VK_CONFIRMATION_CODE')];
        }

        if ($type === 'message_new') {
            $message = $payload['object']['message'] ?? null;
            if (!is_array($message)) {
                throw new \RuntimeException('В событии message_new отсутствует object.message');
            }
            $messageId = (int) ($message['id'] ?? 0);
            $userId = (int) ($message['from_id'] ?? 0);
            if ($messageId <= 0) {
                throw new \RuntimeException('В событии message_new отсутствует id сообщения');
            }

            $this->saveMessage($messageId, $userId);
        }

        return [200, 'ok'];
    }

    /**
     * Если сообщения ещё нет в vk_message, сохраняет событие и сообщение одной транзакцией.
     */
    private function saveMessage(int $messageId, int $userId): void
    {
        $this->db->begin_transaction();

        try {
            $exists = $this->db->prepare('SELECT 1 FROM vk_message WHERE message_id = ? FOR UPDATE');
            $exists->bind_param('i', $messageId);
            $exists->execute();
            $exists->store_result();
            $alreadySaved = $exists->num_rows > 0;
            $exists->close();

            if (!$alreadySaved) {
                $event = $this->db->prepare('INSERT INTO vk_event (message_id, user_id) VALUES (?, ?)');
                $event->bind_param('ii', $messageId, $userId);
                $event->execute();
                $event->close();

                $message = $this->db->prepare('INSERT INTO vk_message (message_id) VALUES (?)');
                $message->bind_param('i', $messageId);
                $message->execute();
                $message->close();
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            try {
                $this->db->rollback();
            } catch (\Throwable) {
                // соединение могло потеряться — исходную ошибку сохраняем
            }

            throw $e;
        }
    }
}
