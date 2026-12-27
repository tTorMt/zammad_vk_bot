<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

use ZammadVkBot\Env;

final class WebhookLog
{
    public const FILE = 'logs/vk_webhook.log';
    public const ERROR_FILE = 'logs/webhook_errors.log';
    private const MASKED_KEYS = ['secret', 'secret_key', 'access_token'];

    public static function path(): string
    {
        return Env::path() . '/' . self::FILE;
    }

    public static function errorPath(): string
    {
        return Env::path() . '/' . self::ERROR_FILE;
    }

    /**
     * Ошибки обработки вебхука: отдельный файл logs/webhook_errors.log.
     *
     * @param array<string, mixed> $context
     */
    public static function writeError(\Throwable $e, array $context = []): void
    {
        $line = sprintf(
            "[%s] %s %s\n",
            (new \DateTimeImmutable())->format('Y-m-d H:i:s.v P'),
            get_class($e),
            json_encode(self::maskSecret($context + [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );

        $file = self::errorPath();
        self::ensureDir($file);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Одна строка на запись: дата со временем и JSON. Секреты в контексте маскируются.
     *
     * @param array<string, mixed> $context
     */
    public static function write(string $event, array $context = []): void
    {
        $line = sprintf(
            "[%s] %s %s\n",
            (new \DateTimeImmutable())->format('Y-m-d H:i:s.v P'),
            $event,
            json_encode(self::maskSecret($context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );

        $file = self::path();
        self::ensureDir($file);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Заменяет значения секретных полей на ***, в том числе во вложенных массивах.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function maskSecret(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array($key, self::MASKED_KEYS, true)) {
                $payload[$key] = '***';
            } elseif (is_array($value)) {
                $payload[$key] = self::maskSecret($value);
            }
        }

        return $payload;
    }

    private static function ensureDir(string $file): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
}
