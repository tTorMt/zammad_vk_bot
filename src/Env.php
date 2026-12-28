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
            'ZAMMAD_URL', 'ZAMMAD_API_TOKEN', 'ZAMMAD_GROUP', 'ZAMMAD_WEBHOOK_SECRET', 'ZAMMAD_BOT_USER_ID', 'BOT_ZAMMAD_TOKEN',
        ] as $key) {
            if (!isset($values[$key]) && getenv($key) !== false) {
                $values[$key] = (string) getenv($key);
            }
        }

        return $values;
    }

    /**
     * Значение переменной окружения без пробелов по краям; пустое значение считается отсутствующим.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        $values = self::load();
        if (!array_key_exists($key, $values)) {
            return $default;
        }

        $value = trim($values[$key]);

        return $value === '' ? $default : $value;
    }

    /**
     * @throws \RuntimeException если переменная не задана или пуста
     */
    public static function require(string $key): string
    {
        $value = self::get($key);
        if ($value === null) {
            throw new \RuntimeException(sprintf('Не задана переменная окружения %s в .env', $key));
        }

        return $value;
    }

    /**
     * @param list<string> $keys
     * @return array<string, string>
     * @throws \RuntimeException если хотя бы одна из переменных не задана
     */
    public static function requireAll(array $keys): array
    {
        $values = [];
        $missing = [];
        foreach ($keys as $key) {
            $value = self::get($key);
            if ($value === null) {
                $missing[] = $key;
                continue;
            }
            $values[$key] = $value;
        }

        if ($missing !== []) {
            throw new \RuntimeException('Не заполнены переменные в .env: ' . implode(', ', $missing));
        }

        return $values;
    }

    /**
     * Параметры подключения к MySQL.
     *
     * @return array{host: string, port: int, name: string, user: string, password: string}
     * @throws \RuntimeException если обязательные переменные не заданы или DB_PORT некорректен
     */
    public static function db(): array
    {
        $required = self::requireAll(['DB_HOST', 'DB_NAME', 'DB_USER']);
        $portRaw = self::get('DB_PORT', '3306') ?? '3306';
        $port = filter_var($portRaw, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            throw new \RuntimeException('DB_PORT должен быть положительным числом');
        }

        return [
            'host' => $required['DB_HOST'],
            'port' => $port,
            'name' => $required['DB_NAME'],
            'user' => $required['DB_USER'],
            'password' => self::get('DB_PASSWORD', '') ?? '',
        ];
    }
}
