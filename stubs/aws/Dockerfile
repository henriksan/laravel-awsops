# syntax=docker/dockerfile:1
# One image for both ECS roles (web and ops; CONTAINER_ROLE picks the
# programs, see docker/run-for-role.sh). Published by php artisan
# ops:aws:scaffold, which chose PHP_VERSION from composer.json and
# composer.lock. Pin the base images by digest in your copy.

ARG PHP_VERSION=__AWSOPS_PHP_VERSION__
ARG FRANKENPHP_VERSION=1
ARG NODE_VERSION=22

# Frontend assets (Vite). Builds that import from vendor/ (for example
# Filament custom themes) need npm run build after composer install: move it
# into the runtime stage if yours does.
FROM node:${NODE_VERSION}-alpine AS frontend
WORKDIR /app
# composer.json always exists, so this copy works without a package.json.
COPY composer.json package*.json ./
RUN if [ -f package-lock.json ]; then npm ci --ignore-scripts; elif [ -f package.json ]; then npm install --ignore-scripts; fi
COPY . .
RUN mkdir -p public/build && if [ -f package.json ]; then npm run build; fi

FROM dunglas/frankenphp:${FRANKENPHP_VERSION}-php${PHP_VERSION}-bookworm AS runtime

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# phpredis 6.3 does not compile on PHP 8.6: 6.4.0RC2 until 6.4.0 final.
RUN install-php-extensions pcntl bcmath intl zip gd exif opcache pdo_pgsql pgsql redis-6.4.0RC2
RUN apt-get update && apt-get install -y --no-install-recommends supervisor && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/supervisord.conf /etc/supervisor/conf.d/app.conf

WORKDIR /app
# Before composer install, so path repositories inside the app resolve. The
# cost: the vendor layer is rebuilt whenever the source changes.
COPY . .
COPY --from=frontend /app/public/build public/build

# Private packages: the build passes COMPOSER_AUTH as a BuildKit secret, so
# it never lands in a layer.
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts \
    && php artisan package:discover --ansi \
    && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /data/caddy /config/caddy \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy \
    && chmod 0755 docker/entrypoint.sh docker/run-for-role.sh

ENV APP_ENV=production APP_DEBUG=false OCTANE_WORKERS=auto OCTANE_MAX_REQUESTS=1000 QUEUE_WORKERS=2

USER www-data
# The Terraform module's container_port.
EXPOSE 8080
CMD ["/app/docker/entrypoint.sh"]
