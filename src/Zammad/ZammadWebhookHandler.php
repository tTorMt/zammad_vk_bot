<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad;

use mysqli;
use ZammadVkBot\Env;
use ZammadVkBot\Vk\VkClient;
use ZammadVkBot\Vk\WebhookLog;

/**
 * Обработчик вебхука Zammad: сохраняет публичные ответы агента (sender=Agent, internal=false)
 * в MySQL (zammad_message): тело статьи JSON с вложениями и тип контента html/plain.
 */
final class ZammadWebhookHandler
{
    private const NOTE_SAVE_FAILED = 'Не удалось отправить сообщение из-за внутренней ошибки';

    private ?mysqli $db;
    private ?ZammadClient $zammad;

    public function __construct(?mysqli $db = null, ?ZammadClient $zammad = null)
    {
        $this->db = $db;
        $this->zammad = $zammad;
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
     * Статьи не от Agent и внутренние заметки игнорируются.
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

        if (strcasecmp(trim((string) ($article['sender'] ?? '')), 'Agent') !== 0) {
            return;
        }

        $internal = filter_var($article['internal'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($internal !== false) {
            return;
        }

        try {
            $body = json_encode(
                $article,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            );
            if ($body === false) {
                throw new \RuntimeException('Не удалось закодировать статью Zammad в JSON');
            }

            $contentType = str_contains(strtolower((string) ($article['content_type'] ?? '')), 'html')
                ? 'html'
                : 'plain';

            $stmt = $this->db()->prepare(
                'INSERT INTO zammad_message (zammad_message_id, ticket_id, body, content_type) VALUES (?, ?, ?, ?) AS new
                 ON DUPLICATE KEY UPDATE ticket_id = new.ticket_id, body = new.body, content_type = new.content_type',
            );
            try {
                $stmt->bind_param('iiss', $articleId, $ticketId, $body, $contentType);
                $stmt->execute();
            } finally {
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $this->leaveInternalNote($ticketId, $articleId);

            throw $e;
        }
    }

    /**
     * Оставляет внутреннюю заметку в Zammad при ошибке сохранения сообщения.
     */
    private function leaveInternalNote(int $ticketId, int $articleId): void
    {
        try {
            $this->zammad()->createInternalNote($ticketId, self::NOTE_SAVE_FAILED);
        } catch (\Throwable $e) {
            WebhookLog::writeError($e, [
                'ticket_id' => $ticketId,
                'article_id' => $articleId,
                'message' => 'Не удалось оставить внутреннюю заметку об ошибке сохранения сообщения',
            ], WebhookLog::ZAMMAD_ERROR_FILE);
        }
    }

    private function zammad(): ZammadClient
    {
        if ($this->zammad === null) {
            $config = Env::requireAll(['ZAMMAD_URL', 'ZAMMAD_API_TOKEN']);
            $vk = new VkClient(
                Env::get('VK_ACCESS_TOKEN', '') ?? '',
                Env::get('VK_API_VERSION', '5.199') ?? '5.199',
            );
            $this->zammad = new ZammadClient(
                $config['ZAMMAD_URL'],
                $config['ZAMMAD_API_TOKEN'],
                Env::get('ZAMMAD_GROUP', 'VK') ?? 'VK',
                $vk,
            );
        }

        return $this->zammad;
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
