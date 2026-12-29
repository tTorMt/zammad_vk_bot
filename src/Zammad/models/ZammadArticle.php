<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad\models;

/**
 * Статья Zammad (zammad_message.body): тело сообщения, тип контента и вложения.
 */
final class ZammadArticle
{
    /** @var list<ZammadAttachment>|null */
    private ?array $attachments = null;

    /**
     * @param array<string, mixed> $data статья Zammad как пришла из вебхука или API
     */
    public function __construct(
        private array $data,
        private readonly string $contentType,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data,
            self::normalizeContentType((string) ($data['content_type'] ?? 'plain')),
        );
    }

    /**
     * Восстанавливает статью из JSON в zammad_message.body.
     *
     * @return self|null null, если body пустое или не является JSON-объектом статьи
     */
    public static function fromStoredBody(?string $body): ?self
    {
        if ($body === null || trim($body) === '') {
            return null;
        }

        $data = json_decode($body, true);

        return is_array($data) ? self::fromArray($data) : null;
    }

    public function getBody(): string
    {
        return (string) ($this->data['body'] ?? '');
    }

    public function getContentType(): string
    {
        return $this->contentType;
    }

    /**
     * @return list<ZammadAttachment>
     */
    public function getAttachments(): array
    {
        if ($this->attachments === null) {
            $attachments = [];
            foreach ((array) ($this->data['attachments'] ?? []) as $attachment) {
                if (is_array($attachment)) {
                    $attachments[] = ZammadAttachment::fromArray($attachment);
                }
            }
            $this->attachments = $attachments;
        }

        return $this->attachments;
    }

    /**
     * Освобождает память, занятую вложениями и исходным JSON статьи.
     */
    public function clear(): void
    {
        $this->attachments = [];
        $this->data = [];
    }

    /**
     * Освобождает только вложения.
     */
    public function clearAttachments(): void
    {
        $this->attachments = [];
        unset($this->data['attachments'], $this->data['inline_attachments']);
    }

    public static function normalizeContentType(string $contentType): string
    {
        return str_contains(strtolower($contentType), 'html') ? 'html' : 'plain';
    }
}
