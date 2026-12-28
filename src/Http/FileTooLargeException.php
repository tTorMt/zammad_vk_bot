<?php

declare(strict_types=1);

namespace ZammadVkBot\Http;

/**
 * Файл больше допустимого размера: по Content-Length или по ходу скачивания.
 */
final class FileTooLargeException extends FileDownloadException
{
    /**
     * @param int|null $size размер файла, если он известен
     */
    public function __construct(string $message, public readonly ?int $size = null)
    {
        parent::__construct($message);
    }
}
