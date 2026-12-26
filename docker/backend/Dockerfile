# syntax=docker/dockerfile:1

FROM composer:2.8 AS vendor

WORKDIR /app

COPY backend/composer.json backend/composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --no-scripts \
    --optimize-autoloader

FROM php:8.4-fpm-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfcgi-bin \
        libicu-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        opcache \
        pdo_mysql \
        zip \
    && php -m | grep -qi '^fileinfo$' \
    && php -m | grep -qi '^mbstring$' \
    && php -m | grep -qi '^openssl$' \
    && php -m | grep -qi '^pdo_mysql$' \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY docker/backend/php.ini /usr/local/etc/php/conf.d/99-stockflow.ini
COPY docker/backend/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-stockflow.conf
COPY docker/backend/entrypoint.sh /usr/local/bin/stockflow-entrypoint.sh

RUN sed -i 's/\r$//' /usr/local/bin/stockflow-entrypoint.sh \
    && chmod 755 /usr/local/bin/stockflow-entrypoint.sh

COPY --chown=www-data:www-data backend/ /var/www/html/
COPY --from=vendor --chown=www-data:www-data /app/vendor /var/www/html/vendor

RUN rm -f /var/www/html/.env /var/www/html/.env.* \
    && mkdir -p \
        /var/www/html/storage/app/private/product-images \
        /var/www/html/storage/app/public \
        /var/www/html/storage/framework/cache/data \
        /var/www/html/storage/framework/sessions \
        /var/www/html/storage/framework/views \
        /var/www/html/storage/logs \
        /var/www/html/bootstrap/cache \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data /var/www/html/bootstrap/cache

USER www-data

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/stockflow-entrypoint.sh"]
CMD ["php-fpm"]
