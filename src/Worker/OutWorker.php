<?php

declare(strict_types=1);

namespace ZammadVkBot\Worker;

use mysqli;
use ZammadVkBot\Vk\VkApiException;
use ZammadVkBot\Vk\VkClient;
use ZammadVkBot\Zammad\ZammadClient;

/**
 * Исходящий воркер: отправляет статьи Zammad (zammad_message) в VK.
 *
 * Берёт самое старое сообщение без vk_message_id и без last_error, ставит блокировку
 * на его тикет и по очереди, от старого к новому по zammad_message_id, отправляет
 * все ожидающие сообщения тикета. При успехе записывает vk_message_id, при неудаче —
 * last_error, оставляет внутреннюю заметку в Zammad и переходит к следующему сообщению.
 *
 * Если тикет уже заблокирован другим воркером, берётся сообщение другого тикета.
 * Если для тикета нет клиента в customers, всем его неотправленным сообщениям
 * проставляется last_error, в Zammad остаётся внутренняя заметка, воркер идёт дальше.
 */
final class OutWorker
{
    private const LAST_ERROR_LENGTH = 2000;

    private const NOTE_SEND_FAILED = 'сообщение: %d не удалось отправить';
    private const NOTE_USER_MISSING = 'пользователь ВК с ID не существует';
    private const NOTE_USER_MISSING_WITH_ID = 'пользователь ВК с ID %d не существует';

    private bool $stopRequested = false;

    public function __construct(
        private readonly mysqli $db,
        private readonly VkClient $vk,
        private readonly ZammadClient $zammad,
        private readonly WorkerLogger $logger,
    ) {
    }

    /**
     * Просит воркер завершиться: текущий тикет обрабатывается до конца, следующие не берутся.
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
     * Обрабатывает тикеты один за другим, пока есть ожидающие сообщения или не придёт stop().
     * Тикет с занятой блокировкой пропускается до следующего вызова run().
     *
     * @return array{processed: int, failed: int}
     */
    public function run(): array
    {
        $processed = 0;
        $failed = 0;
        $busyTickets = [];

        while (!$this->stopRequested && ($row = $this->fetchMessage($busyTickets)) !== null) {
            $ticketId = (int) $row['ticket_id'];

            $lock = 'zvb:zammad_ticket:' . $ticketId;
            if (!$this->acquireLock($lock)) {
                $busyTickets[] = $ticketId;
                continue;
            }

            try {
                [$ticketProcessed, $ticketFailed] = $this->processTicket($ticketId);
                $processed += $ticketProcessed;
                $failed += $ticketFailed;
            } finally {
                $this->releaseLock($lock);
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    /**
     * @return array{0: int, 1: int} [отправлено, ошибок]
     */
    private function processTicket(int $ticketId): array
    {
        $userId = $this->findVkUserId($ticketId);
        if ($userId === null) {
            return $this->handleMissingUser($ticketId, null);
        }

        $messages = $this->db->execute_query(
            'SELECT zammad_message_id, random_id, text FROM zammad_message
             WHERE ticket_id = ? AND vk_message_id IS NULL AND (last_error IS NULL OR last_error = \'\')
             ORDER BY zammad_message_id ASC',
            [$ticketId],
        )->fetch_all(MYSQLI_ASSOC);

        $processed = 0;
        $failed = 0;

        foreach ($messages as $row) {
            $messageId = (int) $row['zammad_message_id'];
            $randomId = $row['random_id'] !== null && (int) $row['random_id'] > 0
                ? (int) $row['random_id']
                : $messageId;

            try {
                $sent = $this->vk->sendMessage($userId, (string) $row['text'], $randomId);
            } catch (\Throwable $e) {
                if ($e instanceof VkApiException && $e->isUserNotFound()) {
                    $this->logger->exception($e, 'Пользователь VK не найден при отправке сообщения', [
                        'zammad_message_id' => $messageId,
                        'ticket_id' => $ticketId,
                        'user_id' => $userId,
                    ]);
                    [$_, $missingFailed] = $this->handleMissingUser($ticketId, $userId);

                    return [$processed, $failed + $missingFailed];
                }

                $failed++;
                $this->logger->exception($e, 'Не удалось отправить сообщение в VK', [
                    'zammad_message_id' => $messageId,
                    'ticket_id' => $ticketId,
                    'user_id' => $userId,
                ]);

                $error = $this->formatError($e);
                $noteError = $this->leaveInternalNote($ticketId, sprintf(self::NOTE_SEND_FAILED, $messageId), $messageId);
                if ($noteError !== null) {
                    $error = $this->appendError($error, $noteError);
                }

                $this->db->execute_query(
                    'UPDATE zammad_message
                     SET retries_count = retries_count + 1, last_error = ?
                     WHERE zammad_message_id = ?',
                    [mb_substr($error, 0, self::LAST_ERROR_LENGTH), $messageId],
                );
                continue;
            }

            $this->db->execute_query(
                'UPDATE zammad_message SET vk_message_id = ?, random_id = ? WHERE zammad_message_id = ?',
                [$sent->getMessageId(), $sent->getRandomId(), $messageId],
            );
            $processed++;
        }

        return [$processed, $failed];
    }

    /**
     * Пользователь VK не найден (нет в customers или удалён на стороне VK):
     * помечаем ошибкой все неотправленные сообщения тикета, оставляем
     * внутреннюю заметку и идём к другому тикету.
     *
     * @return array{0: int, 1: int}
     */
    private function handleMissingUser(int $ticketId, ?int $userId): array
    {
        if ($userId === null) {
            $this->logger->error('Пользователь VK для тикета не найден в customers', ['ticket_id' => $ticketId]);
            $error = sprintf('Пользователь VK для тикета %d не найден', $ticketId);
            $note = self::NOTE_USER_MISSING;
        } else {
            $this->logger->error('Пользователь VK не существует', ['ticket_id' => $ticketId, 'user_id' => $userId]);
            $error = sprintf('Пользователь VK с ID %d не существует', $userId);
            $note = sprintf(self::NOTE_USER_MISSING_WITH_ID, $userId);
        }

        $noteError = $this->leaveInternalNote($ticketId, $note, null);
        if ($noteError !== null) {
            $error = $this->appendError($error, $noteError);
        }
        $error = mb_substr($error, 0, self::LAST_ERROR_LENGTH);

        $countRow = $this->db->execute_query(
            'SELECT COUNT(*) AS cnt FROM zammad_message WHERE ticket_id = ? AND vk_message_id IS NULL',
            [$ticketId],
        )->fetch_assoc();
        $count = (int) ($countRow['cnt'] ?? 0);

        $this->db->execute_query(
            'UPDATE zammad_message
             SET retries_count = retries_count + 1, last_error = ?
             WHERE ticket_id = ? AND vk_message_id IS NULL',
            [$error, $ticketId],
        );

        return [0, $count];
    }

    /**
     * Внутренняя заметка в Zammad. При недоступности Zammad пишет ошибку в лог
     * и возвращает текст ошибки, чтобы сохранить его в last_error.
     */
    private function leaveInternalNote(int $ticketId, string $text, ?int $zammadMessageId): ?string
    {
        try {
            $this->zammad->createInternalNote($ticketId, $text);

            return null;
        } catch (\Throwable $e) {
            $context = ['ticket_id' => $ticketId];
            if ($zammadMessageId !== null) {
                $context['zammad_message_id'] = $zammadMessageId;
            }
            $this->logger->exception($e, 'Не удалось оставить внутреннюю заметку в Zammad', $context);

            return 'Не удалось оставить внутреннюю заметку в Zammad: ' . $this->formatError($e);
        }
    }

    private function findVkUserId(int $ticketId): ?int
    {
        $row = $this->db->execute_query(
            'SELECT user_id FROM customers WHERE zammad_ticket_id = ?',
            [$ticketId],
        )->fetch_assoc();

        return $row === null ? null : (int) $row['user_id'];
    }

    private function formatError(\Throwable $e): string
    {
        return mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, self::LAST_ERROR_LENGTH);
    }

    private function appendError(string $error, string $extra): string
    {
        return $error . '; ' . $extra;
    }

    /**
     * @param list<int> $busyTickets
     * @return array{zammad_message_id: int, ticket_id: int}|null
     */
    private function fetchMessage(array $busyTickets): ?array
    {
        $sql = 'SELECT zammad_message_id, ticket_id FROM zammad_message
                WHERE vk_message_id IS NULL AND (last_error IS NULL OR last_error = \'\')';
        $params = [];
        if ($busyTickets !== []) {
            $sql .= ' AND ticket_id NOT IN (' . implode(',', array_fill(0, count($busyTickets), '?')) . ')';
            $params = $busyTickets;
        }
        $sql .= ' ORDER BY zammad_message_id ASC LIMIT 1';

        $row = $this->db->execute_query($sql, $params)->fetch_assoc();

        return $row === null
            ? null
            : ['zammad_message_id' => (int) $row['zammad_message_id'], 'ticket_id' => (int) $row['ticket_id']];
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
}
