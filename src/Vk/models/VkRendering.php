<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk\models;

/**
 * Разобранное сообщение VK: описание содержимого, файлы для скачивания и вложения без ссылок.
 *
 * Блок — строка текста или цитата ['quote' => заголовок, 'blocks' => list<блок>].
 */
final class VkRendering
{
    /** @var array<int, string|array{quote: string, blocks: array<int, mixed>}> */
    public array $blocks = [];

    /** @var list<VkFileRef> */
    public array $files = [];

    /** @var list<string> вложения, для которых VK не вернул ссылку на файл */
    public array $missing = [];

    public bool $hasQuotes = false;
}
