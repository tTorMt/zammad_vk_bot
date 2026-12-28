<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad;

use mysqli;
use ZammadVkBot\Env;

/**
 * Обработчик вебхука Zammad: сохраняет id, тикет и текст статьи в MySQL (zammad_message).
 */
final class ZammadWebhookHandler
{
    private ?mysqli $db;

    public function __construct(?mysqli $db = null)
    {
        $this->db = $db;
    }

    /**
     * Проверка HMAC-SHA1 подписи тела запроса (заголовок X-Hub-Signature: sha1=<hex>).
     *
     * @throws \RuntimeException если ZAMMAD_WEBHOOK_SECRET не задан
     */
    public function verifySignature(string $rawBody, ?string $signatureHeader): bool
    {
        $secret = Env::require('ZAMMAD_WEBHOOK_SECRET');

        $expected = 'sha1=' . hash_hmac('sha1', $rawBody, $secret);

        return hash_equals($expected, strtolower(trim((string) $signatureHeader)));
    }

    /**
     * Проверка Bearer-токена из заголовка Authorization (Zammad → Authentication → Bearer Token).
     *
     * @throws \RuntimeException если BOT_ZAMMAD_TOKEN не задан
     */
    public function verifyToken(?string $authorizationHeader): bool
    {
        $expected = Env::require('BOT_ZAMMAD_TOKEN');

        $header = trim((string) $authorizationHeader);
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $matches)) {
            return false;
        }

        return hash_equals($expected, $matches[1]);
    }

    /**
     * Сохраняет статью из вебхука в zammad_message.
     *
     * @param array<string, mixed> $payload
     * @throws \RuntimeException|\mysqli_sql_exception
     */
    public function handle(array $payload): void
    {
        $article = $payload['article'] ?? null;
        if (!is_array($article)) {
            throw new \RuntimeException('В вебхуке Zammad отсутствует article');
        }

        $articleId = (int) ($article['id'] ?? 0);
        if ($articleId <= 0) {
            throw new \RuntimeException('В вебхуке Zammad отсутствует id статьи');
        }

        $ticketId = (int) ($article['ticket_id'] ?? $payload['ticket']['id'] ?? 0);
        if ($ticketId <= 0) {
            throw new \RuntimeException('В вебхуке Zammad отсутствует id тикета');
        }

        $text = (string) ($article['body'] ?? '');

        $stmt = $this->db()->prepare(
            'INSERT INTO zammad_message (zammad_message_id, ticket_id, text) VALUES (?, ?, ?) AS new
             ON DUPLICATE KEY UPDATE ticket_id = new.ticket_id, text = new.text',
        );
        $stmt->bind_param('iis', $articleId, $ticketId, $text);
        $stmt->execute();
        $stmt->close();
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
}
