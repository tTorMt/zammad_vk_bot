<?php

/**
 * Входящий воркер VK -> Zammad: обрабатывает необработанные события vk_event.
 * Ошибки пишутся в logs/in_worker.log.
 * SIGTERM и SIGINT: текущее событие дообрабатывается до конца, после этого скрипт завершается.
 *
 * Запуск:
 *   docker compose run --rm cli scripts/in_worker.php          # один проход по очереди событий
 *   docker compose run --rm cli scripts/in_worker.php --loop   # постоянная работа, пауза 5 секунд при пустой очереди
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZammadVkBot\Env;
use ZammadVkBot\Http\FileDownloader;
use ZammadVkBot\Vk\VkClient;
use ZammadVkBot\Vk\VkMessageHandler;
use ZammadVkBot\Worker\InWorker;
use ZammadVkBot\Worker\WorkerLogger;
use ZammadVkBot\Zammad\ZammadClient;

const IDLE_SLEEP_SECONDS = 5;

$logger = new WorkerLogger();
$loop = in_array('--loop', $argv, true);

set_exception_handler(static function (\Throwable $e) use ($logger): never {
    $logger->exception($e, 'Воркер остановлен из-за ошибки');
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . "\n");
    exit(1);
});

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$config = Env::db();
$db = new mysqli($config['host'], $config['user'], $config['password'], $config['name'], $config['port']);
$db->set_charset('utf8mb4');

$vk = new VkClient(Env::require('VK_ACCESS_TOKEN'), Env::get('VK_API_VERSION', '5.199') ?? '5.199');
$zammadConfig = Env::requireAll(['ZAMMAD_URL', 'ZAMMAD_API_TOKEN', 'ZAMMAD_GROUP']);
$zammad = new ZammadClient(
    $zammadConfig['ZAMMAD_URL'],
    $zammadConfig['ZAMMAD_API_TOKEN'],
    $zammadConfig['ZAMMAD_GROUP'],
    $vk,
    openedState: Env::get('ZAMMAD_OPENED_STATE', 'vk_opened') ?? 'vk_opened',
    closedState: Env::get('ZAMMAD_CLOSED_STATE', 'vk_closed') ?? 'vk_closed',
);
$messageHandler = new VkMessageHandler($vk, $zammad, new FileDownloader(), $logger);
$worker = new InWorker($db, $vk, $zammad, $messageHandler, $logger);

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, static function () use ($worker): void {
            $worker->stop();
        });
    }
} elseif ($loop) {
    $logger->error('Расширение pcntl недоступно: корректная остановка по сигналам не работает');
}

do {
    $result = $worker->run();
    if ($result['processed'] > 0 || $result['failed'] > 0) {
        echo sprintf("processed: %d, failed: %d\n", $result['processed'], $result['failed']);
    }
    if ($loop && !$worker->isStopping()) {
        sleep(IDLE_SLEEP_SECONDS);
    }
} while ($loop && !$worker->isStopping());
