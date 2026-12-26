# zammad_vk_bot

PHP 8.3 (php-fpm) + nginx в Docker Compose.

## Структура

| Путь | Назначение |
| --- | --- |
| `docker-compose.yml` | сервисы `php-fpm` и `nginx`, проект `zammad_vk_bot` |
| `docker/php/Dockerfile` | образ PHP 8.3 FPM с расширениями `mysqli`, `redis`, `amqp` (RabbitMQ) |
| `docker/php/php.ini` | настройки PHP |
| `docker/php/www.conf` | пул php-fpm |
| `docker/nginx/default.conf` | конфигурация nginx |
| `src/` | исходный код, монтируется в контейнеры как `/var/www/html` |

## Запуск

```bash
docker compose up -d --build
```

Проверка:

```bash
curl http://127.0.0.1:8181/
docker compose exec php-fpm php -m | grep -Ei 'mysqli|redis|amqp'
```

Код в `src/` монтируется из директории проекта, поэтому изменения видны сразу, без пересборки и перезапуска.

Доступ снаружи — через Caddy из `../beget-local-thingy`:

```caddyfile
vk-bot.home.arpa {
    tls internal
    reverse_proxy host.docker.internal:8181
}
```

`https://vk-bot.home.arpa` проксирует на `nginx`, опубликованный на порту `8181`.

## Остановка

```bash
docker compose down
```
