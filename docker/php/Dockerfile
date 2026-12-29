FROM php:8.3-fpm

ARG HOST_UID=1000
ARG HOST_GID=1000

# Уже входят в базовый образ: ctype, curl, dom, fileinfo, filter, hash, json, libxml, mbstring, openssl.
# Доустанавливаем только то, чего в нём нет.
RUN set -eu; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip; \
    docker-php-ext-install -j"$(nproc)" mysqli pcntl; \
    uid="${HOST_UID}"; \
    gid="${HOST_GID}"; \
    if [ "$uid" = "0" ]; then uid=1000; fi; \
    if [ "$gid" = "0" ]; then gid=1000; fi; \
    groupmod -o -g "$gid" www-data; \
    usermod -o -u "$uid" -g "$gid" www-data; \
    test "$(id -u www-data)" != "0"; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

RUN for ext in ctype curl dom fileinfo filter hash json libxml mbstring mysqli openssl pcntl; do \
        php -m | grep -qix "$ext" || { echo "Не найдено расширение PHP: $ext" >&2; exit 1; }; \
    done

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ENV COMPOSER_HOME=/tmp/composer

WORKDIR /var/www/html
