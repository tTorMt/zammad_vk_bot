FROM php:8.3-fpm

ARG HOST_UID=1000
ARG HOST_GID=1000

# Уже входят в базовый образ: ctype, curl, dom, fileinfo, filter, hash, json, libxml, mbstring, openssl.
# Доустанавливаем только то, чего в нём нет.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && docker-php-ext-install -j"$(nproc)" mysqli pcntl \
    && groupmod -o -g "${HOST_GID}" www-data \
    && usermod -o -u "${HOST_UID}" -g "${HOST_GID}" www-data \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

RUN for ext in ctype curl dom fileinfo filter hash json libxml mbstring mysqli openssl pcntl; do \
        php -m | grep -qix "$ext" || { echo "Не найдено расширение PHP: $ext" >&2; exit 1; }; \
    done

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ENV COMPOSER_HOME=/tmp/composer

WORKDIR /var/www/html
