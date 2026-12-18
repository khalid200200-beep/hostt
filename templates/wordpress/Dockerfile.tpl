# DeployPilot Approved Immutable Template: wordpress
FROM wordpress:6.7-php8.3-fpm-alpine
WORKDIR /app/wordpress
RUN mkdir -p /app/wordpress && cp -a /usr/src/wordpress/. /app/wordpress/
COPY --chown=65532:65532 {{ROOT_DIR}}/ /app/wordpress/
RUN if [ ! -f /app/wordpress/wp-config.php ] && [ -f /app/wordpress/wp-config-docker.php ]; then \
      cp /app/wordpress/wp-config-docker.php /app/wordpress/wp-config.php; \
    fi && mkdir -p /app/wordpress/wp-content/uploads /app/storage && chown -R 65532:65532 /app/wordpress /app/storage
USER 65532:65532
EXPOSE {{PORT}}
CMD ["php", "-S", "0.0.0.0:{{PORT}}", "-t", "/app/wordpress"]
