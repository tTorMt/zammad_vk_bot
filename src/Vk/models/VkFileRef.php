<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk\models;

/**
 * Файл вложения VK, который нужно скачать и передать в Zammad.
 */
final class VkFileRef
{
    /**
     * @param int|null $size размер в байтах, если VK его сообщил
     */
    public function __construct(
        public readonly string $url,
        public readonly string $filename,
        public readonly ?string $mimeHint = null,
        public ?int $size = null,
    ) {
    }
}
