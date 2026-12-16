# DeployPilot Approved Immutable Template: laravel-mysql
FROM composer:2.8 AS vendor
WORKDIR /app
COPY {{ROOT_DIR}}/composer.json {{ROOT_DIR}}/composer.lock* ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader

FROM php:8.3-fpm-alpine
RUN docker-php-ext-install pdo pdo_mysql bcmath opcache
WORKDIR /app
COPY --chown=65532:65532 {{ROOT_DIR}}/ /app/
COPY --from=vendor --chown=65532:65532 /app/vendor /app/vendor
USER 65532:65532
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
