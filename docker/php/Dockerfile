FROM php:8.3-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        librabbitmq-dev \
        libssl-dev \
        zlib1g-dev \
    && docker-php-ext-install -j"$(nproc)" mysqli \
    && pecl install redis amqp \
    && docker-php-ext-enable redis amqp \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

WORKDIR /var/www/html
