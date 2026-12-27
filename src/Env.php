<?php

declare(strict_types=1);

namespace ZammadVkBot;

use Dotenv\Dotenv;

final class Env
{
    public static function path(): string
    {
        return dirname(__DIR__);
    }

    /**
     * Читает .env с диска при каждом вызове: правки подхватываются без перезапуска php-fpm.
     * Если файла нет, берутся переменные окружения контейнера.
     *
     * @return array<string, string>
     */
    public static function load(): array
    {
        $values = [];
        if (is_file(self::path() . '/.env')) {
            $values = Dotenv::createArrayBacked(self::path())->safeLoad();
        }

        foreach ([
            'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD',
            'VK_GROUP_ID', 'VK_ACCESS_TOKEN', 'VK_CALLBACK_SECRET', 'VK_CONFIRMATION_CODE', 'VK_API_VERSION', 'VK_CALLBACK_URL', 'VK_CALLBACK_TITLE',
        ] as $key) {
            if (!isset($values[$key]) && getenv($key) !== false) {
                $values[$key] = (string) getenv($key);
            }
        }

        return $values;
    }
}
