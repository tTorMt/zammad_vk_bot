<?php

/**
 * Инициализация проекта: создаёт базу данных (если её ещё нет) и применяет схему sql/schema.sql.
 * Повторный запуск безопасен: все таблицы создаются через CREATE TABLE IF NOT EXISTS.
 *
 * Запуск:
 *   docker compose run --rm cli scripts/init.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZammadVkBot\Env;

function fail(string $message): never
{
    fwrite(STDERR, "[FAIL] {$message}\n");
    exit(1);
}

$env = Env::load();

$host = trim($env['DB_HOST'] ?? 'mysql');
$port = (int) ($env['DB_PORT'] ?? 3306);
$name = trim($env['DB_NAME'] ?? '');
$user = trim($env['DB_USER'] ?? '');
$password = $env['DB_PASSWORD'] ?? '';

if ($host === '') {
    fail('DB_HOST не задан в .env');
}
if ($port <= 0) {
    fail('DB_PORT должен быть положительным числом');
}
if ($name === '' || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
    fail('DB_NAME не задан или содержит недопустимые символы (разрешены A-Za-z0-9_)');
}
if ($user === '') {
    fail('DB_USER не задан в .env');
}

$schemaPath = __DIR__ . '/../sql/schema.sql';
$schema = file_get_contents($schemaPath);
if ($schema === false) {
    fail("Не удалось прочитать схему {$schemaPath}");
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = new mysqli($host, $user, $password, '', $port);
    $db->set_charset('utf8mb4');

    $db->query(
        sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            $name,
        ),
    );
    $db->select_db($name);

    $db->multi_query($schema);
    do {
        $result = $db->store_result();
        if ($result instanceof mysqli_result) {
            $result->free();
        }
        if (!$db->more_results()) {
            break;
        }
        $db->next_result();
    } while (true);

    echo "OK: схема БД `{$name}` применена\n";
} catch (mysqli_sql_exception $e) {
    fail('MySQL: ' . $e->getMessage());
}
