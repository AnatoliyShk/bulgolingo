# Production image. FrankenPHP comes from the base image (/usr/local/bin/frankenphp),
# where Octane finds it on PATH, so the project needs no downloaded binary.
#
#   docker build -t bulgolingo .               # app: web, queue worker, scheduler, migrations
#   docker build -t bulgolingo-ssr --target ssr .
#
# One image, one process per container:
#   web        (default CMD) php artisan octane:start
#   queue      php artisan queue:work --queue=default,learning_path,emails
#              (the default connection, QUEUE_CONNECTION, is where jobs are sent:
#              RabbitMQ in production. Horizon reads only Redis queues, so it
#              would run here and process nothing.)
#   scheduler  php artisan schedule:work   (exactly one replica)
#   migrate    php artisan migrate --force (one-off per deploy)
# The web container reaches SSR via INERTIA_SSR_URL=http://<ssr-host>:13714.

FROM dunglas/frankenphp:1-php8.5 AS base
RUN install-php-extensions pcntl pdo_pgsql redis sockets bcmath intl zip gd opcache
WORKDIR /app

FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

FROM node:24-slim AS assets
WORKDIR /app
COPY package.json yarn.lock ./
RUN yarn install --frozen-lockfile
COPY . .
RUN yarn build:ssr

FROM node:24-slim AS ssr
WORKDIR /app
COPY --from=assets /app/node_modules node_modules
COPY --from=assets /app/package.json package.json
COPY --from=assets /app/bootstrap/ssr bootstrap/ssr
USER node
EXPOSE 13714
CMD ["node", "bootstrap/ssr/ssr.js"]

FROM base AS app
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr OCTANE_SERVER=frankenphp
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --from=vendor /usr/bin/composer /usr/bin/composer
COPY --from=vendor /app/vendor vendor
COPY . .
COPY --from=assets /app/public/build public/build
COPY --from=assets /app/bootstrap/ssr bootstrap/ssr
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && php artisan package:discover --ansi \
    && rm /usr/bin/composer \
    && useradd --uid 1000 --no-create-home app \
    && chown -R app:app storage bootstrap/cache /data/caddy /config/caddy
USER app
EXPOSE 8000
CMD ["php", "artisan", "octane:start", "--host=0.0.0.0", "--port=8000"]
