<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

use mysqli;
use ZammadVkBot\Env;

/**
 * Обработчик событий VK Callback API: confirmation и message_new
 * (сообщение сохраняется в MySQL: vk_event и vk_message).
 */
final class VkWebhookHandler
{
    private ?mysqli $db;

    public function __construct(?mysqli $db = null)
    {
        $this->db = $db;
    }

    /**
     * Проверка secret из запроса VK.
     *
     * @param array<string, mixed> $payload
     * @throws \RuntimeException если VK_CALLBACK_SECRET не задан
     */
    public function verifySecret(array $payload): bool
    {
        return hash_equals(Env::require('VK_CALLBACK_SECRET'), (string) ($payload['secret'] ?? ''));
    }

    /**
     * Событие confirmation: возвращает строку подтверждения для VK.
     *
     * @throws \RuntimeException если VK_CONFIRMATION_CODE не задан
     */
    public function handleConfirmation(): string
    {
        return Env::require('VK_CONFIRMATION_CODE');
    }

    /**
     * Событие message_new: сохраняет событие и сообщение в MySQL.
     *
     * @param array<string, mixed> $payload
     * @throws \RuntimeException|\mysqli_sql_exception
     */
    public function handleMessageNew(array $payload): void
    {
        $message = $payload['object']['message'] ?? null;
        if (!is_array($message)) {
            throw new \RuntimeException('В событии message_new отсутствует object.message');
        }

        $messageId = (int) ($message['id'] ?? 0);
        if ($messageId <= 0) {
            throw new \RuntimeException('В событии message_new отсутствует id сообщения');
        }

        $json = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new \RuntimeException('Не удалось закодировать сообщение в JSON');
        }

        $this->saveMessage($messageId, (int) ($message['from_id'] ?? 0), $json);
    }

    /**
     * @throws \RuntimeException|\mysqli_sql_exception если не заданы параметры БД или не удалось подключиться
     */
    private function db(): mysqli
    {
        if ($this->db === null) {
            $config = Env::db();
            \mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $this->db = new mysqli(
                $config['host'],
                $config['user'],
                $config['password'],
                $config['name'],
                $config['port'],
            );
            $this->db->set_charset('utf8mb4');
        }

        return $this->db;
    }

    /**
     * Если сообщения ещё нет в vk_message, сохраняет событие и сообщение (JSON в vk_message.body) одной транзакцией.
     */
    private function saveMessage(int $messageId, int $userId, string $body): void
    {
        $this->db()->begin_transaction();

        try {
            $exists = $this->db()->prepare('SELECT 1 FROM vk_message WHERE message_id = ? FOR UPDATE');
            $exists->bind_param('i', $messageId);
            $exists->execute();
            $exists->store_result();
            $alreadySaved = $exists->num_rows > 0;
            $exists->close();

            if (!$alreadySaved) {
                $event = $this->db()->prepare('INSERT INTO vk_event (message_id, user_id) VALUES (?, ?)');
                $event->bind_param('ii', $messageId, $userId);
                $event->execute();
                $event->close();

                $message = $this->db()->prepare('INSERT INTO vk_message (message_id, user_id, body) VALUES (?, ?, ?)');
                $message->bind_param('iis', $messageId, $userId, $body);
                $message->execute();
                $message->close();
            }

            $this->db()->commit();
        } catch (\Throwable $e) {
            try {
                $this->db()->rollback();
            } catch (\Throwable) {
                // соединение могло потеряться — исходную ошибку сохраняем
            }

            throw $e;
        }
    }
}
