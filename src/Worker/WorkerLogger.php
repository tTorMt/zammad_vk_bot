<?php

declare(strict_types=1);

namespace ZammadVkBot\Worker;

use ZammadVkBot\Env;

final class WorkerLogger
{
    public const FILE = 'logs/in_worker.log';
    public const OUT_FILE = 'logs/out_worker.log';

    public function __construct(private readonly ?string $file = null)
    {
    }

    public function path(): string
    {
        return $this->file ?? Env::path() . '/' . self::FILE;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    public function exception(\Throwable $e, string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context + [
            'exception' => get_class($e),
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        $line = sprintf(
            "[%s] %s %s %s\n",
            (new \DateTimeImmutable())->format('Y-m-d H:i:s.v P'),
            $level,
            $message,
            json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );

        $file = $this->path();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}
