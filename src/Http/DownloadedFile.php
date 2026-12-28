<?php

declare(strict_types=1);

namespace ZammadVkBot\Http;

/**
 * Файл, скачанный во временный файл на диске. Удаляется вызовом delete().
 */
final class DownloadedFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $filename,
        public readonly string $mimeType,
        public readonly int $size,
    ) {
    }

    public function delete(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
