<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad\models;

/**
 * Вложение статьи Zammad из JSON вебхука или ответа API.
 */
final class ZammadAttachment
{
    public function __construct(
        public readonly int $id,
        public readonly string $filename,
        public readonly ?int $size,
        public readonly ?string $mimeType,
        public string $url,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $id = (int) ($data['id'] ?? 0);

        $filename = trim((string) ($data['filename'] ?? ''));
        if ($filename === '') {
            $filename = 'file' . ($id > 0 ? $id : '');
        }

        $size = null;
        if (isset($data['size']) && is_numeric($data['size'])) {
            $size = max(0, (int) $data['size']);
        }

        return new self(
            $id,
            $filename,
            $size,
            self::extractMimeType($data),
            trim((string) ($data['url'] ?? '')),
        );
    }

    /**
     * MIME-тип может лежать в самом вложении или в preferences (Zammad Store).
     *
     * @param array<string, mixed> $data
     */
    private static function extractMimeType(array $data): ?string
    {
        $preferences = $data['preferences'] ?? [];
        if (is_string($preferences)) {
            $decoded = json_decode($preferences, true);
            $preferences = is_array($decoded) ? $decoded : [];
        }

        $candidates = [
            $data['mime_type'] ?? null,
            $data['mime'] ?? null,
            $data['content_type'] ?? null,
        ];
        if (is_array($preferences)) {
            array_push(
                $candidates,
                $preferences['Mime-Type'] ?? null,
                $preferences['mime_type'] ?? null,
                $preferences['Content-Type'] ?? null,
                $preferences['content_type'] ?? null,
            );
        }

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) {
                continue;
            }
            $mime = strtolower(trim(explode(';', $candidate)[0]));
            if ($mime !== '') {
                return $mime;
            }
        }

        return null;
    }
}
