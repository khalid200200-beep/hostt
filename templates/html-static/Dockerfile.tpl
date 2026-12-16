# DeployPilot Approved Immutable Template: html-static
FROM nginxinc/nginx-unprivileged:1.27-alpine
WORKDIR /usr/share/nginx/html
COPY --chown=101:101 {{ROOT_DIR}}/ /usr/share/nginx/html/
USER 101:101
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s --retries=3 CMD wget -qO- http://127.0.0.1:8080{{HEALTH_PATH}} >/dev/null || exit 1
