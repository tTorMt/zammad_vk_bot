<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

use ZammadVkBot\Http\FileDownloader;
use ZammadVkBot\Http\FileTooLargeException;
use ZammadVkBot\Vk\models\VkFileRef;
use ZammadVkBot\Vk\models\VkMessage;
use ZammadVkBot\Vk\models\VkRendering;
use ZammadVkBot\Worker\WorkerLogger;
use ZammadVkBot\Zammad\ZammadClient;
use ZammadVkBot\Zammad\ZammadException;

/**
 * Превращает сообщение VK (текст, вложения, пересланные и ответные сообщения) в статью Zammad.
 *
 * Порядок работы send(): разбор сообщения -> скачивание файлов во временные файлы и загрузка
 * в кэш загрузок Zammad (долгая часть, статьи ещё нет) -> createArticle -> onArticleCreated
 * (запись в БД) -> внутренняя заметка с необработанными файлами и ошибками.
 * Статья создаётся всегда, даже если ни одно вложение не удалось загрузить; ошибки вложений логируются.
 *
 * Лимиты: файл не больше MAX_FILE_SIZE, все файлы сообщения вместе не больше MAX_MESSAGE_SIZE.
 * Если сумма вложений больше MAX_MESSAGE_SIZE, файлы берутся по очереди (каждый не больше MAX_FILE_SIZE),
 * пока лимит не будет достигнут; остальные попадают во внутреннюю заметку с размером.
 */
final class VkMessageHandler
{
    public const MAX_FILE_SIZE = 50 * 1024 * 1024;
    public const MAX_MESSAGE_SIZE = 300 * 1024 * 1024;

    /** Сколько уровней вложенности цитат (reply_message, fwd_messages) разворачивается. */
    public const MAX_QUOTE_DEPTH = 5;

    private const EMPTY_TEXT = '(пустое сообщение)';
    private const STICKER_SIZE = 512;

    public function __construct(
        private readonly VkClient $vk,
        private readonly ZammadClient $zammad,
        private readonly FileDownloader $downloader,
        private readonly WorkerLogger $logger,
    ) {
    }

    /**
     * Создаёт в тикете статью (или внутреннюю заметку, если $internal) из сообщения VK.
     * Вложения сообщения очищаются из памяти сразу после разбора, поэтому сообщение после вызова
     * содержит только текст и служебные поля: всё нужное (например, toJson()) берите до вызова.
     *
     * @param callable(int): void $onArticleCreated вызывается сразу после создания статьи с её id,
     *        до создания заметки об ошибках вложений: здесь нужно записать связь с сообщением в БД
     * @return int id созданной статьи
     * @throws ZammadException если не удалось создать статью
     */
    public function send(int $ticketId, VkMessage $message, callable $onArticleCreated, bool $internal = false): int
    {
        $messageId = $message->getId();
        $notes = [];
        $formId = null;
        $attached = 0;

        try {
            $rendering = $this->render($message);
            $message->clearAttachments();

            $files = $rendering->files;
            $missing = $rendering->missing;
            [$body, $contentType] = $this->format($rendering, $files !== []);
            unset($rendering);

            foreach ($missing as $label) {
                $notes[] = $label . ': VK не вернул ссылку на файл';
                $this->logger->error('Нет ссылки на вложение VK', ['message_id' => $messageId, 'attachment' => $label]);
            }

            $formId = bin2hex(random_bytes(16));
            $attached = $this->transfer($messageId, $files, $formId, $notes);
            unset($files);

            $send = $internal ? $this->zammad->createInternalNote(...) : $this->zammad->createArticle(...);
            $articleId = $send($ticketId, $body, $contentType, $attached > 0 ? $formId : null);
        } catch (\Throwable $e) {
            if ($attached > 0 && $formId !== null) {
                $this->zammad->deleteUploadCache($formId);
            }

            throw $e;
        }

        unset($body);
        $onArticleCreated($articleId);

        if ($notes !== []) {
            $this->createNote($ticketId, $messageId, $notes);
        }

        return $articleId;
    }

    /**
     * Разбирает сообщение. Если у вложений нет ссылок или ссылки недоступны,
     * один раз перечитывает сообщение из VK по его id.
     */
    private function render(VkMessage $message): VkRendering
    {
        $rendering = new VkRendering();
        $this->collect($message->toArray(), 0, $rendering, $rendering->blocks);

        if ($this->needsRefresh($rendering) && $message->getId() > 0) {
            try {
                $fresh = $this->vk->getMessageById($message->getId());
            } catch (VkApiException $e) {
                $this->logger->exception($e, 'Не удалось перечитать сообщение VK', ['message_id' => $message->getId()]);
                $fresh = null;
            }

            if ($fresh !== null) {
                $reloaded = new VkRendering();
                $this->collect($fresh->toArray(), 0, $reloaded, $reloaded->blocks);
                if (
                    count($reloaded->files) >= count($rendering->files)
                    && count($reloaded->missing) <= count($rendering->missing)
                ) {
                    $rendering = $reloaded;
                }
            }
            unset($fresh);
        }

        return $rendering;
    }

    /**
     * Нужно ли перечитать сообщение из VK: нет ссылки на вложение или ссылка недоступна.
     */
    private function needsRefresh(VkRendering $rendering): bool
    {
        if ($rendering->missing !== []) {
            return true;
        }

        foreach ($rendering->files as $file) {
            if (!$this->downloader->isAvailable($file->url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, mixed> $blocks
     */
    private function collect(array $data, int $depth, VkRendering $r, array &$blocks): void
    {
        if (is_array($data['reply_message'] ?? null)) {
            $blocks[] = $this->quote('В ответ на сообщение', $data['reply_message'], $depth, $r);
        }

        $text = trim((string) ($data['text'] ?? ''));
        if ($text !== '') {
            $blocks[] = $text;
        }

        foreach ((array) ($data['attachments'] ?? []) as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            foreach ($this->describeAttachment($attachment, $r) as $line) {
                $blocks[] = $line;
            }
        }

        if (is_array($data['geo'] ?? null)) {
            $blocks[] = $this->describeGeo($data['geo']);
        }

        foreach ((array) ($data['fwd_messages'] ?? []) as $forwarded) {
            if (is_array($forwarded)) {
                $blocks[] = $this->quote('Пересланное сообщение', $forwarded, $depth, $r);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array{quote: string, blocks: array<int, mixed>}
     */
    private function quote(string $title, array $data, int $depth, VkRendering $r): array
    {
        $r->hasQuotes = true;

        $author = $this->author((int) ($data['from_id'] ?? 0));
        $date = (int) ($data['date'] ?? 0);
        $header = $title . ($author !== '' ? ' ' . $author : '') . ($date > 0 ? ' (' . gmdate('Y-m-d H:i', $date) . ' UTC)' : '');

        $blocks = [];
        if ($depth + 1 > self::MAX_QUOTE_DEPTH) {
            $blocks[] = sprintf('[Вложенность сообщений больше %d уровней, содержимое пропущено]', self::MAX_QUOTE_DEPTH);
        } else {
            $this->collect($data, $depth + 1, $r, $blocks);
        }
        if ($blocks === []) {
            $blocks[] = self::EMPTY_TEXT;
        }

        return ['quote' => $header, 'blocks' => $blocks];
    }

    private function author(int $fromId): string
    {
        if ($fromId > 0) {
            return 'https://vk.com/id' . $fromId;
        }

        return $fromId < 0 ? 'https://vk.com/club' . abs($fromId) : '';
    }

    /**
     * Текстовое описание вложения; файлы и вложения без ссылок складываются в $r.
     *
     * @param array<string, mixed> $attachment
     * @return list<string>
     */
    private function describeAttachment(array $attachment, VkRendering $r): array
    {
        $type = (string) ($attachment['type'] ?? '');
        $a = $attachment[$type] ?? null;
        if (!is_array($a)) {
            return $type !== '' ? ['[Вложение: ' . $type . ']'] : [];
        }

        $ref = ($a['owner_id'] ?? '') . '_' . ($a['id'] ?? '');

        switch ($type) {
            case 'photo':
                $url = $this->largestPhotoUrl((array) ($a['sizes'] ?? []));
                if ($url === null) {
                    $r->missing[] = 'Фото ' . $ref;
                } else {
                    $r->files[] = new VkFileRef($url, 'photo' . $ref . '.' . $this->extension($url, 'jpg'), 'image/jpeg');
                }

                return [];

            case 'doc':
                $title = (string) ($a['title'] ?? '') !== '' ? (string) $a['title'] : 'doc' . $ref;
                $url = (string) ($a['url'] ?? '');
                if ($url === '') {
                    $r->missing[] = 'Документ ' . $title;
                } else {
                    $ext = strtolower((string) ($a['ext'] ?? ''));
                    if ($ext !== '' && !str_ends_with(strtolower($title), '.' . $ext)) {
                        $title .= '.' . $ext;
                    }
                    $size = isset($a['size']) ? (int) $a['size'] : null;
                    $r->files[] = new VkFileRef($url, $title, null, $size);
                }

                return [];

            case 'audio_message':
                $lines = ['[Голосовое сообщение]'];
                if (trim((string) ($a['transcript'] ?? '')) !== '') {
                    $lines[] = 'Расшифровка: ' . trim((string) $a['transcript']);
                }
                $ogg = (string) ($a['link_ogg'] ?? '');
                $mp3 = (string) ($a['link_mp3'] ?? '');
                if ($ogg !== '') {
                    $r->files[] = new VkFileRef($ogg, 'voice' . $ref . '.ogg', 'audio/ogg');
                } elseif ($mp3 !== '') {
                    $r->files[] = new VkFileRef($mp3, 'voice' . $ref . '.mp3', 'audio/mpeg');
                } else {
                    $r->missing[] = 'Голосовое сообщение ' . $ref;
                }

                return $lines;

            case 'sticker':
                $url = $this->stickerUrl((array) ($a['images'] ?? []));
                if ($url === null) {
                    $url = $this->stickerUrl((array) ($a['images_with_background'] ?? []));
                }

                $filename = 'sticker' . ($a['sticker_id'] ?? $ref) . '.' . $this->extension($url ?? '', 'png');
                if ($url === null) {
                    $r->missing[] = 'Стикер ' . $filename;
                } else {
                    $r->files[] = new VkFileRef($url, $filename, 'image/png');
                }

                $name = trim((string) ($a['title'] ?? $a['name'] ?? ''));

                return ['(стикер: ' . ($name !== '' ? $name : $filename) . ')'];

            case 'video':
                return ['Видео' . (($a['title'] ?? '') !== '' ? ' «' . $a['title'] . '»' : '') . ': https://vk.com/video' . $ref];

            case 'audio':
                return ['Аудио: ' . $this->join((string) ($a['artist'] ?? ''), (string) ($a['title'] ?? ''))];

            case 'link':
                $lines = ['Ссылка: ' . $this->join((string) ($a['title'] ?? ''), (string) ($a['url'] ?? ''))];
                if (trim((string) ($a['description'] ?? '')) !== '') {
                    $lines[] = trim((string) $a['description']);
                }

                return $lines;

            case 'wall':
                $lines = ['Запись на стене: https://vk.com/wall' . ($a['owner_id'] ?? ($a['from_id'] ?? '')) . '_' . ($a['id'] ?? '')];
                if (trim((string) ($a['text'] ?? '')) !== '') {
                    $lines[] = trim((string) $a['text']);
                }

                return $lines;

            case 'market':
                $price = (string) ($a['price']['text'] ?? '');

                return ['Товар: ' . (string) ($a['title'] ?? '') . ($price !== '' ? ', ' . $price : '') . ' — https://vk.com/product' . $ref];

            case 'poll':
                $lines = ['Опрос: ' . (string) ($a['question'] ?? '') . ' — https://vk.com/poll' . $ref];
                foreach ((array) ($a['answers'] ?? []) as $answer) {
                    if (is_array($answer) && isset($answer['text'])) {
                        $lines[] = '- ' . $answer['text'];
                    }
                }

                return $lines;

            default:
                return ['[Вложение: ' . $type . ']'];
        }
    }

    /**
     * @param array<string, mixed> $geo
     */
    private function describeGeo(array $geo): string
    {
        $coordinates = $geo['coordinates'] ?? null;
        $title = trim((string) ($geo['place']['title'] ?? ''));
        $line = 'Геолокация' . ($title !== '' ? ': ' . $title : '');

        if (is_array($coordinates) && isset($coordinates['latitude'], $coordinates['longitude'])) {
            $line .= ' — https://maps.google.com/?q=' . $coordinates['latitude'] . ',' . $coordinates['longitude'];
        }

        return $line;
    }

    /**
     * @param array<int, mixed> $sizes
     */
    private function largestPhotoUrl(array $sizes): ?string
    {
        $best = null;
        foreach ($sizes as $size) {
            if (!is_array($size) || (string) ($size['url'] ?? '') === '') {
                continue;
            }
            if ($best === null || (int) ($size['width'] ?? 0) >= (int) ($best['width'] ?? 0)) {
                $best = $size;
            }
        }

        return $best === null ? null : (string) $best['url'];
    }

    /**
     * @param array<int, mixed> $images
     */
    private function stickerUrl(array $images): ?string
    {
        $best = null;
        foreach ($images as $image) {
            if (!is_array($image) || (string) ($image['url'] ?? '') === '') {
                continue;
            }
            $distance = abs((int) ($image['width'] ?? 0) - self::STICKER_SIZE);
            if ($best === null || $distance < $best[0]) {
                $best = [$distance, (string) $image['url']];
            }
        }

        return $best[1] ?? null;
    }

    private function join(string $first, string $second): string
    {
        return implode(' — ', array_filter([trim($first), trim($second)], static fn (string $part): bool => $part !== ''));
    }

    private function extension(string $url, string $default): string
    {
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,5}$/', $ext) === 1 ? $ext : $default;
    }

    /**
     * Скачивает файлы по очереди и сразу загружает каждый в кэш загрузок Zammad; временный файл удаляется
     * после загрузки. Всё, что не удалось (или не вошло в лимиты), добавляется в $notes.
     *
     * @param list<VkFileRef> $files
     * @param list<string> $notes
     * @return int сколько файлов загружено в кэш Zammad
     */
    private function transfer(int $messageId, array $files, string $formId, array &$notes): int
    {
        foreach ($files as $file) {
            if ($file->size === null) {
                $file->size = $this->downloader->probeSize($file->url);
            }
        }

        $total = 0;
        foreach ($files as $file) {
            $total += $file->size ?? 0;
        }
        if ($total > self::MAX_MESSAGE_SIZE) {
            $this->logger->error('Сумма вложений сообщения VK больше лимита', [
                'message_id' => $messageId,
                'total' => $total,
                'limit' => self::MAX_MESSAGE_SIZE,
            ]);
        }

        $used = 0;
        $uploaded = 0;
        $limitReached = false;

        foreach ($files as $file) {
            $size = $file->size;

            if ($size !== null && $size > self::MAX_FILE_SIZE) {
                $notes[] = sprintf('%s (%s): файл больше %s', $file->filename, $this->formatSize($size), $this->formatSize(self::MAX_FILE_SIZE));
                continue;
            }
            if ($limitReached || ($size !== null && $used + $size > self::MAX_MESSAGE_SIZE)) {
                $limitReached = true;
                $notes[] = sprintf('%s (%s): превышен лимит сообщения %s', $file->filename, $this->formatSize($size), $this->formatSize(self::MAX_MESSAGE_SIZE));
                continue;
            }

            $downloaded = null;
            $maxBytes = min(self::MAX_FILE_SIZE, self::MAX_MESSAGE_SIZE - $used);
            try {
                $downloaded = $this->downloader->download($file->url, $maxBytes, $file->filename, $file->mimeHint);
                $this->zammad->uploadAttachment($formId, $downloaded);
                $used += $downloaded->size;
                $uploaded++;
            } catch (FileTooLargeException $e) {
                $limitReached = $maxBytes < self::MAX_FILE_SIZE;
                $notes[] = sprintf(
                    '%s (%s): %s',
                    $file->filename,
                    $this->formatSize($e->size ?? $size),
                    $limitReached ? 'превышен лимит сообщения ' . $this->formatSize(self::MAX_MESSAGE_SIZE) : 'файл больше ' . $this->formatSize(self::MAX_FILE_SIZE),
                );
                $this->logFileError($messageId, $file, $e);
            } catch (\Throwable $e) {
                $notes[] = sprintf('%s (%s): не удалось загрузить: %s', $file->filename, $this->formatSize($size), $e->getMessage());
                $this->logFileError($messageId, $file, $e);
            } finally {
                $downloaded?->delete();
            }
        }

        return $uploaded;
    }

    private function logFileError(int $messageId, VkFileRef $file, \Throwable $e): void
    {
        $this->logger->exception($e, 'Не удалось загрузить вложение VK', [
            'message_id' => $messageId,
            'filename' => $file->filename,
            'size' => $file->size,
        ]);
    }

    /**
     * @param list<string> $notes
     */
    private function createNote(int $ticketId, int $messageId, array $notes): void
    {
        $text = sprintf("Не все вложения сообщения VK %d переданы в Zammad:\n- %s", $messageId, implode("\n- ", $notes));

        try {
            $this->zammad->createInternalNote($ticketId, $text);
        } catch (ZammadException $e) {
            $this->logger->exception($e, 'Не удалось создать заметку об ошибках вложений', ['message_id' => $messageId, 'ticket_id' => $ticketId]);
        }
    }

    private function formatSize(?int $bytes): string
    {
        if ($bytes === null) {
            return 'размер неизвестен';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' КБ';
        }

        return round($bytes / 1024 / 1024, 1) . ' МБ';
    }

    /**
     * Тело статьи. Без цитат остаётся обычный текст, с цитатами строится HTML.
     *
     * @return array{0: string, 1: string} тело и content_type
     */
    private function format(VkRendering $r, bool $hasFiles): array
    {
        $blocks = $r->blocks !== [] ? $r->blocks : [$hasFiles ? '[Вложения]' : self::EMPTY_TEXT];

        if (!$r->hasQuotes) {
            return [implode("\n", array_map('strval', $blocks)), 'text/plain'];
        }

        return [$this->toHtml($blocks), 'text/html'];
    }

    /**
     * Конвертация блоков сообщения VK в HTML: текст экранируется, ссылки становятся кликабельными,
     * цитаты (reply_message, fwd_messages) оформляются как blockquote.
     *
     * @param array<int, mixed> $blocks
     */
    private function toHtml(array $blocks): string
    {
        $html = [];
        foreach ($blocks as $block) {
            if (is_array($block)) {
                $html[] = '<blockquote><b>' . $this->escape($block['quote']) . '</b><br>' . $this->toHtml($block['blocks']) . '</blockquote>';
            } else {
                $html[] = '<div>' . $this->escape((string) $block) . '</div>';
            }
        }

        return implode('', $html);
    }

    private function escape(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escaped = (string) preg_replace('~https?://[^\s<]+~u', '<a href="$0">$0</a>', $escaped);

        return nl2br($escaped, false);
    }
}
