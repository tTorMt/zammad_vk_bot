#!/usr/bin/env bash
# Первичная настройка проекта. Повторный запуск безопасен.
#   1. создаёт .env из .env.example, если его ещё нет (нужен docker compose);
#   2. собирает образ php;
#   3. устанавливает зависимости composer от имени www-data;
#   4. создаёт таблицы из sql/schema.sql, если их ещё нет.
set -euo pipefail

cd "$(dirname "$0")"

if [ ! -f .env ]; then
    cp .env.example .env
    echo "Создан .env из .env.example. Замените пароли и заполните VK_*, ZAMMAD_*."
fi

# Детали сборки: www-data в контейнере получает uid/gid пользователя хоста.
# UID/GID 0 (запуск от root) недопустим: php-fpm не может работать от root.
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
if [ "$HOST_UID" -eq 0 ] || [ "$HOST_GID" -eq 0 ]; then
    HOST_UID=1000
    HOST_GID=1000
fi
export HOST_UID HOST_GID

# Каталоги, в которые пишут контейнеры (www-data), должны принадлежать ему,
# в том числе при деплое от root.
mkdir -p vendor logs
chown -R "${HOST_UID}:${HOST_GID}" vendor logs

docker compose build fpm

# От имени www-data (uid/gid хоста): vendor/ доступен и хосту, и сервисам
docker compose run --rm --no-deps -T --user www-data \
    -e GIT_CONFIG_COUNT=1 \
    -e GIT_CONFIG_KEY_0=safe.directory \
    -e GIT_CONFIG_VALUE_0=/var/www/html \
    --entrypoint composer fpm install --no-interaction

docker compose up -d --wait mysql

# Креденшалы берутся из окружения контейнера mysql (MYSQL_USER, MYSQL_PASSWORD, MYSQL_DATABASE)
docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --default-character-set=utf8mb4 -u"$MYSQL_USER" "$MYSQL_DATABASE"' < sql/schema.sql

echo "Готово: образ собран, зависимости установлены, таблицы созданы."
