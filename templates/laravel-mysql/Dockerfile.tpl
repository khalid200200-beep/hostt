# DeployPilot Approved Immutable Template: laravel-mysql
FROM php:8.3-cli-alpine AS vendor
RUN apk add --no-cache git unzip libzip-dev && docker-php-ext-install pdo pdo_mysql zip bcmath
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY {{ROOT_DIR}}/composer.json {{ROOT_DIR}}/composer.lock* ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader

FROM php:8.3-cli-alpine
RUN apk add --no-cache libzip-dev && docker-php-ext-install pdo pdo_mysql zip bcmath
WORKDIR /app
COPY --chown=65532:65532 {{ROOT_DIR}}/ /app/
COPY --from=vendor --chown=65532:65532 /app/vendor /app/vendor
RUN mkdir -p /app/storage/app /app/storage/logs /app/storage/framework/cache /app/storage/framework/sessions /app/storage/framework/views /app/bootstrap/cache \
    && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD {{START_CMD_JSON}}
