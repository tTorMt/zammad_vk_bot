<?php

declare(strict_types=1);

namespace ZammadVkBot\Worker;

use mysqli;
use ZammadVkBot\Http\FileDownloader;
use ZammadVkBot\Http\FileTooLargeException;
use ZammadVkBot\Vk\VkApiException;
use ZammadVkBot\Vk\VkClient;
use ZammadVkBot\Zammad\HtmlToVkTextConverter;
use ZammadVkBot\Zammad\models\ZammadArticle;
use ZammadVkBot\Zammad\models\ZammadAttachment;
use ZammadVkBot\Zammad\ZammadClient;

/**
 * Исходящий воркер: отправляет статьи Zammad (zammad_message) в VK.
 *
 * Берёт самое старое сообщение без vk_message_id и без last_error, ставит блокировку
 * на его тикет и по очереди, от старого к новому по zammad_message_id, отправляет
 * все ожидающие сообщения тикета. При успехе записывает vk_message_id и оставляет
 * внутреннюю заметку о доставке, при неудаче — last_error и заметку об ошибке, затем
 * переходит к следующему сообщению.
 *
 * HTML-текст конвертируется в простой текст, вложения скачиваются из Zammad во временные
 * файлы и загружаются в VK (изображения — как фото с fallback на документ, остальные —
 * как документы). Временные файлы удаляются всегда.
 *
 * Если тикет уже заблокирован другим воркером, берётся сообщение другого тикета.
 * Если для тикета нет клиента в customers, всем его неотправленным сообщениям
 * проставляется last_error, в Zammad остаётся внутренняя заметка, воркер идёт дальше.
 */
final class OutWorker
{
    private const LAST_ERROR_LENGTH = 2000;

    private const NOTE_SEND_FAILED = 'сообщение: %d не удалось отправить';
    private const NOTE_DELIVERED = 'Сообщение id %d доставлено';
    private const NOTE_USER_MISSING = 'пользователь ВК с ID не существует';
    private const NOTE_USER_MISSING_WITH_ID = 'пользователь ВК с ID %d не существует';

    public const MAX_TEXT_LENGTH = 8000;
    public const MAX_FILE_SIZE = 30 * 1024 * 1024;
    public const MAX_TOTAL_SIZE = 100 * 1024 * 1024;
    public const MAX_FILES = 8;

    public const ERROR_LIMIT_OVERFLOW = 'limit_overflow';
    public const NOTE_LIMIT_OVERFLOW = 'Невозможно отправить сообщение из-за превышения лимита - не более 8000 символов, 30 МБ на файл, 100 МБ на все файлы, не более 8 файлов';

    private bool $stopRequested = false;
    private readonly FileDownloader $downloader;
    private readonly HtmlToVkTextConverter $converter;

    public function __construct(
        private readonly mysqli $db,
        private readonly VkClient $vk,
        private readonly ZammadClient $zammad,
        private readonly WorkerLogger $logger,
        ?FileDownloader $downloader = null,
        ?HtmlToVkTextConverter $converter = null,
    ) {
        $this->downloader = $downloader ?? new FileDownloader();
        $this->converter = $converter ?? new HtmlToVkTextConverter();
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
            'SELECT zammad_message_id, random_id FROM zammad_message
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
                if ($this->processMessage($ticketId, $userId, $messageId, $randomId)) {
                    $processed++;
                } else {
                    $failed++;
                }
            } catch (\Throwable $e) {
                if (!($e instanceof VkApiException && $e->isUserNotFound())) {
                    $this->handleSendFailure($ticketId, $userId, $messageId, $e);
                    $failed++;
                    continue;
                }

                $this->logger->exception($e, 'Пользователь VK не найден при отправке сообщения', [
                    'zammad_message_id' => $messageId,
                    'ticket_id' => $ticketId,
                    'user_id' => $userId,
                ]);
                [$_, $missingFailed] = $this->handleMissingUser($ticketId, $userId);

                return [$processed, $failed + $missingFailed];
            }
        }
        unset($messages);

        return [$processed, $failed];
    }

    /**
     * Обрабатывает одно сообщение: лимиты, конвертация текста, вложения, отправка.
     *
     * @throws VkApiException если получатель не найден (обрабатывается в processTicket)
     */
    private function processMessage(int $ticketId, int $userId, int $messageId, int $randomId): bool
    {
        $row = $this->db->execute_query(
            'SELECT body FROM zammad_message WHERE zammad_message_id = ?',
            [$messageId],
        )->fetch_assoc();
        if ($row === null) {
            return false;
        }

        $article = ZammadArticle::fromStoredBody(
            isset($row['body']) ? (string) $row['body'] : null,
        );
        unset($row);

        if ($article === null) {
            throw new \RuntimeException('zammad_message.body не содержит JSON статьи Zammad');
        }

        $attachments = [];
        $vkAttachments = [];
        $downloaded = null;

        try {
            $text = $this->converter->convert($article->getBody(), $article->getContentType());
            $attachments = $article->getAttachments();
            $this->fillMissingAttachmentUrls($attachments, $ticketId, $messageId);

            if ($this->exceedsLimits($text, $attachments)) {
                $this->handleLimitOverflow($ticketId, $userId, $messageId);

                return false;
            }

            if ($attachments !== [] && $this->attachmentsNeedRefresh($attachments)) {
                $fresh = $this->refreshArticle($messageId);
                if ($fresh !== null) {
                    $freshAttachments = $fresh->getAttachments();
                    $this->setCanonicalAttachmentUrls($freshAttachments, $ticketId, $messageId);

                    if (count($freshAttachments) >= count($attachments)) {
                        $article->clear();
                        $article = $fresh;
                        $attachments = $freshAttachments;
                        $text = $this->converter->convert($article->getBody(), $article->getContentType());

                        if ($this->exceedsLimits($text, $attachments)) {
                            $this->handleLimitOverflow($ticketId, $userId, $messageId);

                            return false;
                        }
                    } else {
                        $fresh->clear();
                    }
                    unset($fresh, $freshAttachments);
                }
            }

            $usedBytes = 0;
            foreach ($attachments as $attachment) {
                $maxBytes = min(self::MAX_FILE_SIZE, self::MAX_TOTAL_SIZE - $usedBytes);
                if ($maxBytes <= 0) {
                    $this->handleLimitOverflow($ticketId, $userId, $messageId);

                    return false;
                }

                $downloaded = null;
                try {
                    $downloaded = $this->downloader->download(
                        $attachment->url,
                        $maxBytes,
                        $attachment->filename,
                        $attachment->mimeType,
                        $this->zammad->attachmentHeaders(),
                    );
                    $usedBytes += $downloaded->size;
                    if ($usedBytes > self::MAX_TOTAL_SIZE || $downloaded->size > self::MAX_FILE_SIZE) {
                        $this->handleLimitOverflow($ticketId, $userId, $messageId);

                        return false;
                    }

                    $vkAttachments[] = $this->vk->uploadAttachment($userId, $downloaded);
                } catch (FileTooLargeException $e) {
                    $this->logger->exception($e, 'Вложение сообщения Zammad больше лимита VK', [
                        'zammad_message_id' => $messageId,
                        'ticket_id' => $ticketId,
                        'filename' => $attachment->filename,
                    ]);
                    $this->handleLimitOverflow($ticketId, $userId, $messageId);

                    return false;
                } catch (\Throwable $e) {
                    if ($e instanceof VkApiException && $e->isUserNotFound()) {
                        throw $e;
                    }
                    $this->handleAttachmentFailure($ticketId, $userId, $messageId, $attachment, $e);

                    return false;
                } finally {
                    $downloaded?->delete();
                    $downloaded = null;
                }
            }

            try {
                $sent = $vkAttachments !== []
                    ? $this->vk->sendMessageWithAttachments($userId, $text, $vkAttachments, $randomId)
                    : $this->vk->sendMessage($userId, $text, $randomId);
            } catch (\Throwable $e) {
                if ($e instanceof VkApiException && $e->isUserNotFound()) {
                    throw $e;
                }
                $this->handleSendFailure($ticketId, $userId, $messageId, $e);

                return false;
            }

            $this->db->execute_query(
                'UPDATE zammad_message SET vk_message_id = ?, random_id = ? WHERE zammad_message_id = ?',
                [$sent->getMessageId(), $sent->getRandomId(), $messageId],
            );
            $this->leaveInternalNote($ticketId, sprintf(self::NOTE_DELIVERED, $messageId), $messageId);
            $this->setClosedState($ticketId, $messageId);

            return true;
        } finally {
            $downloaded?->delete();
            $article->clearAttachments();
            $article->clear();
            unset($article, $text, $attachments, $vkAttachments, $downloaded);
        }
    }

    /**
     * @param list<ZammadAttachment> $attachments
     */
    private function fillMissingAttachmentUrls(array $attachments, int $ticketId, int $messageId): void
    {
        foreach ($attachments as $attachment) {
            if ($attachment->url === '' && $attachment->id > 0) {
                $attachment->url = $this->zammad->attachmentUrl($ticketId, $messageId, $attachment->id);
            }
        }
    }

    /**
     * @param list<ZammadAttachment> $attachments
     */
    private function setCanonicalAttachmentUrls(array $attachments, int $ticketId, int $messageId): void
    {
        foreach ($attachments as $attachment) {
            if ($attachment->id > 0) {
                $attachment->url = $this->zammad->attachmentUrl($ticketId, $messageId, $attachment->id);
            }
        }
    }

    /**
     * @param list<ZammadAttachment> $attachments
     */
    private function attachmentsNeedRefresh(array $attachments): bool
    {
        $headers = $this->zammad->attachmentHeaders();

        foreach ($attachments as $attachment) {
            if ($attachment->url === '' || !$this->downloader->isAvailable($attachment->url, $headers)) {
                return true;
            }
        }

        return false;
    }

    private function refreshArticle(int $messageId): ?ZammadArticle
    {
        try {
            $data = $this->zammad->getArticleById($messageId);
        } catch (\Throwable $e) {
            $this->logger->exception($e, 'Не удалось перечитать статью Zammad для вложений', [
                'zammad_message_id' => $messageId,
            ]);

            return null;
        }

        return $data === [] ? null : ZammadArticle::fromArray($data);
    }

    /**
     * @param list<ZammadAttachment> $attachments
     */
    private function exceedsLimits(string $text, array $attachments): bool
    {
        if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            return true;
        }
        if (count($attachments) > self::MAX_FILES) {
            return true;
        }

        $total = 0;
        foreach ($attachments as $attachment) {
            if ($attachment->size === null) {
                continue;
            }
            if ($attachment->size > self::MAX_FILE_SIZE) {
                return true;
            }
            $total += $attachment->size;
            if ($total > self::MAX_TOTAL_SIZE) {
                return true;
            }
        }

        return false;
    }

    private function handleLimitOverflow(int $ticketId, int $userId, int $messageId): void
    {
        $this->logger->error('Сообщение не отправлено: превышен лимит VK', [
            'zammad_message_id' => $messageId,
            'ticket_id' => $ticketId,
            'user_id' => $userId,
        ]);

        $error = self::ERROR_LIMIT_OVERFLOW;
        $noteError = $this->leaveInternalNote($ticketId, self::NOTE_LIMIT_OVERFLOW, $messageId);
        if ($noteError !== null) {
            $error = $this->appendError($error, $noteError);
        }

        $this->db->execute_query(
            'UPDATE zammad_message
             SET vk_message_id = -1, retries_count = retries_count + 1, last_error = ?
             WHERE zammad_message_id = ?',
            [mb_substr($error, 0, self::LAST_ERROR_LENGTH), $messageId],
        );
    }

    private function handleAttachmentFailure(
        int $ticketId,
        int $userId,
        int $messageId,
        ZammadAttachment $attachment,
        \Throwable $e,
    ): void {
        $this->logger->exception($e, 'Не удалось обработать вложение сообщения Zammad', [
            'zammad_message_id' => $messageId,
            'ticket_id' => $ticketId,
            'user_id' => $userId,
            'filename' => $attachment->filename,
        ]);

        $error = $this->formatError($e);
        $note = sprintf(self::NOTE_SEND_FAILED, $messageId)
            . ': не удалось обработать вложение «' . $attachment->filename . '»';
        $noteError = $this->leaveInternalNote($ticketId, $note, $messageId);
        if ($noteError !== null) {
            $error = $this->appendError($error, $noteError);
        }

        $this->db->execute_query(
            'UPDATE zammad_message
             SET vk_message_id = -1, retries_count = retries_count + 1, last_error = ?
             WHERE zammad_message_id = ?',
            [mb_substr($error, 0, self::LAST_ERROR_LENGTH), $messageId],
        );
    }

    private function handleSendFailure(int $ticketId, int $userId, int $messageId, \Throwable $e): void
    {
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
             SET vk_message_id = -1, retries_count = retries_count + 1, last_error = ?
             WHERE zammad_message_id = ?',
            [mb_substr($error, 0, self::LAST_ERROR_LENGTH), $messageId],
        );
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
             SET vk_message_id = -1, retries_count = retries_count + 1, last_error = ?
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

    /**
     * Ошибка смены статуса только логируется.
     */
    private function setClosedState(int $ticketId, int $zammadMessageId): void
    {
        try {
            $this->zammad->setTicketStateClosed($ticketId);
        } catch (\Throwable $e) {
            $this->logger->exception($e, 'Не удалось установить статус тикета Zammad ZAMMAD_CLOSED_STATE', [
                'ticket_id' => $ticketId,
                'zammad_message_id' => $zammadMessageId,
            ]);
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
