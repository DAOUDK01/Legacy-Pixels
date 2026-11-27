# Legacy Pixels Workforce API — one image used for the HTTP server, the queue worker and the scheduler.
# Pin the base image digest at release time (specification section 2: no floating "latest" tags).

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize

FROM php:8.4-cli-alpine AS runtime
RUN apk add --no-cache icu-libs libpq libzip gmp tini \
    && apk add --no-cache --virtual .build $PHPIZE_DEPS icu-dev postgresql-dev libzip-dev gmp-dev linux-headers \
    && docker-php-ext-install -j"$(nproc)" intl pdo_pgsql pgsql zip bcmath gmp pcntl opcache \
    && pecl install redis && docker-php-ext-enable redis \
    && apk del .build

RUN { \
      echo 'opcache.enable=1'; echo 'opcache.enable_cli=1'; echo 'opcache.validate_timestamps=0'; \
      echo 'memory_limit=512M'; echo 'upload_max_filesize=16M'; echo 'post_max_size=16M'; \
      echo 'expose_php=Off'; \
    } > /usr/local/etc/php/conf.d/portal.ini

WORKDIR /var/www
COPY --from=vendor /app /var/www

# Never run as root. Storage holds the encrypted upload spool and local logs only.
RUN addgroup -S portal && adduser -S portal -G portal \
    && mkdir -p storage/app/spool storage/app/media storage/app/exports storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache \
    && chown -R portal:portal storage bootstrap/cache
USER portal

ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
EXPOSE 8000
ENTRYPOINT ["/sbin/tini", "--"]

# Default role: HTTP API. The compose file overrides the command for the worker and scheduler.
# For higher throughput put this behind nginx + php-fpm or use Laravel Octane; chunked uploads are
# sent in 8 MiB pieces so no large request bodies are required.
CMD ["sh", "-c", "php artisan config:cache && php artisan route:cache && php artisan serve --host=0.0.0.0 --port=8000"]
