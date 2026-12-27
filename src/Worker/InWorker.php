<?php

declare(strict_types=1);

namespace ZammadVkBot\Worker;

use mysqli;
use ZammadVkBot\Vk\models\VkMessage;
use ZammadVkBot\Vk\VkClient;
use ZammadVkBot\Zammad\ZammadClient;
use ZammadVkBot\Zammad\ZammadException;

/**
 * Входящий воркер: берёт необработанные события vk_event и передаёт сообщения VK в Zammad.
 *
 * Нет тикета: создаётся тикет, в Zammad уходит одна статья с историей последних HISTORY_COUNT сообщений.
 * Есть тикет: докачиваются новые входящие сообщения, каждое уходит в Zammad отдельной статьёй.
 *
 * Ошибки: до MAX_ATTEMPTS попыток на событие (ошибки Zammad не повторяются, ретраи будут в ZammadClient),
 * затем vk_event.processed = EVENT_FAILED и воркер берёт следующее событие.
 */
final class InWorker
{
    /** Сколько последних сообщений диалога попадает в статью с историей (не больше VkClient::MAX_HISTORY_COUNT). */
    public const HISTORY_COUNT = 20;

    /** Значение vk_message.zammad_message_id для сообщений, не отправленных в Zammad отдельной статьёй. */
    public const NOT_SENT = -1;

    public const EVENT_NEW = 0;
    public const EVENT_DONE = 1;
    public const EVENT_FAILED = 2;

    /** Сколько раз пробуем обработать событие, прежде чем пометить его ошибкой. */
    public const MAX_ATTEMPTS = 3;

    private const LAST_ERROR_LENGTH = 2000;

    private const EMPTY_TEXT = '(сообщение без текста, с вложениями. пока не реализовано)';

    private bool $stopRequested = false;

    public function __construct(
        private readonly mysqli $db,
        private readonly VkClient $vk,
        private readonly ZammadClient $zammad,
        private readonly WorkerLogger $logger,
        private readonly int $retryDelaySeconds = 2,
    ) {
        if (self::HISTORY_COUNT < 1 || self::HISTORY_COUNT > VkClient::MAX_HISTORY_COUNT) {
            throw new \LogicException('HISTORY_COUNT должен быть от 1 до ' . VkClient::MAX_HISTORY_COUNT);
        }
    }

    /**
     * Просит воркер завершиться: текущее событие будет обработано до конца, следующее не берётся.
     */
    public function stop(): void
    {
        $this->stopRequested = true;
    }

    public function isStopping(): bool
    {
        return $this->stopRequested;
    }

    /**
     * Обрабатывает события одно за другим, пока необработанные не закончатся или не придёт stop().
     * Пользователь с занятой блокировкой пропускается до следующего вызова run().
     * Событие, которое не удалось обработать, помечается ошибкой, воркер идёт дальше.
     *
     * @return array{processed: int, failed: int}
     */
    public function run(): array
    {
        $processed = 0;
        $failed = 0;
        $busyUsers = [];

        while (!$this->stopRequested && ($event = $this->fetchEvent($busyUsers)) !== null) {
            $userId = $event['user_id'];

            $lock = 'zvb:vk_user:' . $userId;
            if (!$this->acquireLock($lock)) {
                $busyUsers[] = $userId;
                continue;
            }

            try {
                $this->handleEvent($event['message_id'], $userId) ? $processed++ : $failed++;
            } finally {
                $this->releaseLock($lock);
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    /**
     * @return bool true, если событие обработано; false, если оно помечено ошибкой
     */
    private function handleEvent(int $messageId, int $userId): bool
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $this->processEvent($messageId, $userId);

                return true;
            } catch (\Throwable $e) {
                $this->rollbackQuietly();

                $final = $e instanceof ZammadException || $attempt >= self::MAX_ATTEMPTS;
                $this->logger->exception($e, $final ? 'Событие помечено ошибкой' : 'Ошибка обработки события, повтор', [
                    'message_id' => $messageId,
                    'user_id' => $userId,
                    'attempt' => $attempt,
                    'max_attempts' => self::MAX_ATTEMPTS,
                ]);
                $this->recordFailure($messageId, $e, $final);

                if ($final) {
                    return false;
                }
                sleep($this->retryDelaySeconds);
            }
        }

        return false;
    }

    private function recordFailure(int $messageId, \Throwable $e, bool $final): void
    {
        $error = mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, self::LAST_ERROR_LENGTH);

        try {
            $this->db->execute_query(
                'UPDATE vk_event SET retries_count = retries_count + 1, last_error = ?, processed = ? WHERE message_id = ?',
                [$error, $final ? self::EVENT_FAILED : self::EVENT_NEW, $messageId],
            );
        } catch (\Throwable $dbError) {
            $this->logger->exception($dbError, 'Не удалось записать ошибку события', ['message_id' => $messageId]);
        }
    }

    /**
     * @throws \Throwable
     */
    private function processEvent(int $eventMessageId, int $userId): void
    {
        // событие могло быть обработано другим воркером, пока мы ждали блокировку
        $row = $this->db->execute_query('SELECT processed FROM vk_event WHERE message_id = ?', [$eventMessageId])->fetch_assoc();
        if ($row === null || (int) $row['processed'] !== self::EVENT_NEW) {
            return;
        }

        $ticketId = $this->findTicketId($userId);

        if ($ticketId === null) {
            $handledUpTo = $this->processNewTicket($userId);
        } else {
            $handledUpTo = $this->processExistingTicket($userId, $ticketId);
        }

        // помечаем и более старые события пользователя: их сообщения уже переданы
        $this->db->execute_query(
            'UPDATE vk_event SET processed = 1 WHERE user_id = ? AND processed = 0 AND message_id <= ?',
            [$userId, max($eventMessageId, $handledUpTo)],
        );
        $this->db->execute_query('UPDATE vk_event SET processed = 1 WHERE message_id = ?', [$eventMessageId]);
    }

    private function findTicketId(int $userId): ?int
    {
        $row = $this->db->execute_query('SELECT zammad_ticket_id FROM customers WHERE user_id = ?', [$userId])->fetch_assoc();

        return $row === null ? null : (int) $row['zammad_ticket_id'];
    }

    /**
     * Тикета нет: создаём тикет и статью с историей.
     *
     * @return int id самого нового сообщения, вошедшего в историю
     */
    private function processNewTicket(int $userId): int
    {
        $history = $this->vk->getHistory($userId, self::HISTORY_COUNT);

        // тикет записываем сразу: если дальше что-то сорвётся, повтор пойдёт по ветке «тикет есть»
        $ticketId = $this->zammad->createTicket($userId);
        $this->db->execute_query('INSERT INTO customers (user_id, zammad_ticket_id) VALUES (?, ?)', [$userId, $ticketId]);

        if ($history === []) {
            return 0;
        }

        $articleId = $this->zammad->createArticle($ticketId, $this->formatHistory($history));

        $this->db->begin_transaction();
        // всё, что накопилось в vk_message до создания тикета, в Zammad отдельными статьями не пойдёт
        $this->db->execute_query(
            'UPDATE vk_message SET zammad_message_id = ? WHERE user_id = ? AND zammad_message_id IS NULL',
            [self::NOT_SENT, $userId],
        );
        foreach ($history as $message) {
            $this->db->execute_query(
                'INSERT INTO vk_message (message_id, user_id, zammad_message_id, text) VALUES (?, ?, ?, ?) AS new
                 ON DUPLICATE KEY UPDATE user_id = new.user_id, zammad_message_id = new.zammad_message_id, text = new.text',
                [$message->getId(), $userId, $articleId, $message->getText()],
            );
        }
        $this->db->commit();

        return end($history)->getId();
    }

    /**
     * Тикет есть: докачиваем новые входящие сообщения и отправляем в Zammad по одному.
     *
     * @return int id самого нового сообщения, переданного или найденного в VK
     */
    private function processExistingTicket(int $userId, int $ticketId): int
    {
        $cursor = $this->lastSentMessageId($userId);

        $handledUpTo = $cursor;
        foreach ($this->vk->getNewMessages($userId, $cursor) as $message) {
            $handledUpTo = max($handledUpTo, $message->getId());
            if ($message->isOut()) {
                continue;
            }
            $this->db->execute_query(
                'INSERT INTO vk_message (message_id, user_id, text) VALUES (?, ?, ?) AS new
                 ON DUPLICATE KEY UPDATE user_id = new.user_id, text = new.text',
                [$message->getId(), $userId, $message->getText()],
            );
        }

        $pending = $this->db->execute_query(
            'SELECT message_id, text FROM vk_message WHERE user_id = ? AND zammad_message_id IS NULL ORDER BY message_id ASC',
            [$userId],
        )->fetch_all(MYSQLI_ASSOC);

        foreach ($pending as $row) {
            $messageId = (int) $row['message_id'];
            $handledUpTo = max($handledUpTo, $messageId);

            if ($row['text'] === null) {
                // событие есть, а VK это сообщение не вернул (например, удалено)
                $this->db->execute_query(
                    'UPDATE vk_message SET zammad_message_id = ?, last_error = ? WHERE message_id = ?',
                    [self::NOT_SENT, 'Сообщение не найдено в истории VK', $messageId],
                );
                continue;
            }

            $articleId = $this->zammad->createArticle($ticketId, $row['text'] !== '' ? $row['text'] : self::EMPTY_TEXT);
            $this->db->execute_query('UPDATE vk_message SET zammad_message_id = ? WHERE message_id = ?', [$articleId, $messageId]);
        }

        return $handledUpTo;
    }

    /**
     * Последнее сообщение пользователя, уже получившее zammad_message_id (в том числе -1).
     * Если таких нет, берётся позиция перед самым старым необработанным сообщением.
     */
    private function lastSentMessageId(int $userId): int
    {
        $row = $this->db->execute_query(
            'SELECT MAX(message_id) AS id FROM vk_message WHERE user_id = ? AND zammad_message_id IS NOT NULL',
            [$userId],
        )->fetch_assoc();
        if ($row !== null && $row['id'] !== null) {
            return (int) $row['id'];
        }

        $row = $this->db->execute_query(
            'SELECT MIN(message_id) AS id FROM vk_message WHERE user_id = ? AND zammad_message_id IS NULL',
            [$userId],
        )->fetch_assoc();

        return max(0, (int) ($row['id'] ?? 0) - 1);
    }

    /**
     * @param list<VkMessage> $history
     */
    private function formatHistory(array $history): string
    {
        $lines = [];
        foreach ($history as $message) {
            $lines[] = sprintf(
                '[%s] %s: %s',
                date('Y-m-d H:i:s', $message->getDate()),
                $message->isOut() ? 'Сообщество' : 'Клиент',
                $message->getText() !== '' ? $message->getText() : self::EMPTY_TEXT,
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<int> $busyUsers
     * @return array{message_id: int, user_id: int}|null
     */
    private function fetchEvent(array $busyUsers): ?array
    {
        $sql = 'SELECT message_id, user_id FROM vk_event WHERE processed = 0';
        $params = [];
        if ($busyUsers !== []) {
            $sql .= ' AND user_id NOT IN (' . implode(',', array_fill(0, count($busyUsers), '?')) . ')';
            $params = $busyUsers;
        }
        $sql .= ' ORDER BY message_id ASC LIMIT 1';

        $row = $this->db->execute_query($sql, $params)->fetch_assoc();

        return $row === null ? null : ['message_id' => (int) $row['message_id'], 'user_id' => (int) $row['user_id']];
    }

    private function acquireLock(string $name): bool
    {
        $row = $this->db->execute_query('SELECT GET_LOCK(?, 0) AS l', [$name])->fetch_assoc();

        return (int) ($row['l'] ?? 0) === 1;
    }

    private function releaseLock(string $name): void
    {
        try {
            $this->db->execute_query('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (\Throwable $e) {
            $this->logger->exception($e, 'Не удалось снять блокировку', ['lock' => $name]);
        }
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->db->rollback();
        } catch (\Throwable) {
            // соединение могло потеряться, исходная ошибка уже записана в лог
        }
    }
}
