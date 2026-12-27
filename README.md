# zammad_vk_bot

Мост между сообщениями VK-группы и Zammad: сообщение клиента в VK превращается в тикет Zammad, ответ агента из Zammad уходит клиенту в VK.

Стек: PHP 8.3, MySQL 8 (расширение `mysqli`), Guzzle 7, `vlucas/phpdotenv`. Всё работает в Docker, на хосте нужны только Docker и Docker Compose.

Сейчас готовы инфраструктура и клиент VK.

## Быстрый запуск

```bash
cp .env.example .env                       # заполнить пароли, ключи и VK_*
docker compose run --rm composer install
docker compose up -d --build
docker compose run --rm cli scripts/init.php  # схема БД из sql/schema.sql
```

Проверка: `docker compose ps`. Приложение слушает порт `8181`. VK принимает только HTTPS, поэтому нужен публичный домен или туннель, который проксирует на `nginx:8181`.

## Регистрация VK Callback API

Нужны `VK_GROUP_ID`, `VK_ACCESS_TOKEN`, `VK_CALLBACK_SECRET`, `VK_CONFIRMATION_CODE`, `VK_CALLBACK_URL`.

```bash
docker compose run --rm cli scripts/vk_webhook.php --dry-run   # только проверки
docker compose run --rm cli scripts/vk_webhook.php             # регистрация
```

## Входящий воркер (VK -> Zammad)

Берёт необработанные события из `vk_event` и передаёт сообщения в Zammad (клиент Zammad пока мокап). Ошибки пишутся в `logs/in_worker.log`.

```bash
docker compose run --rm cli scripts/in_worker.php          # один проход
docker compose run --rm cli scripts/in_worker.php --loop   # постоянная работа
```

Ошибочные события получают `vk_event.processed = 2` (подробности в `retries_count` и `last_error`). При SIGTERM воркер дообрабатывает текущее событие и завершается. Описание и известные проблемы: `INSTRUCTIONS.md`, раздел 7.6.

Для существующей БД один раз примените по порядку `sql/migrations/001_vk_message_worker.sql` и `sql/migrations/002_vk_event_errors.sql`.

## Логи

Пишутся в директорию `logs/`:

```bash
tail -f logs/vk_webhook.log
```

Там же лежат снимки данных пользователей `logs/vk_user_<id>.json`.

Остановка: `docker compose down` (данные MySQL сохраняются в volume `mysql_data`).
