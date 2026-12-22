# DeployPilot Control Plane Container (Web / Horizon / Scheduler)
# Security Invariant: Runs strictly as non-root UID 65532 and NEVER mounts /var/run/docker.sock
FROM node:22-alpine AS assets
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY resources ./resources
COPY public ./public
COPY vite.config.ts tsconfig.json ./
RUN npx vite build

FROM php:8.3-cli-alpine
RUN apk add --no-cache libpq-dev libzip-dev icu-dev oniguruma-dev docker-cli $PHPIZE_DEPS \
    && docker-php-ext-install pdo_pgsql pgsql zip intl bcmath pcntl posix opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/deploypilot
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader

COPY . .
COPY --from=assets /build/public/build ./public/build

RUN addgroup -g 65532 -S deploypilot \
    && adduser -u 65532 -S deploypilot -G deploypilot \
    && mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
    && chown -R 65532:65532 /var/www/deploypilot

USER 65532:65532
EXPOSE 8080
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8080"]
