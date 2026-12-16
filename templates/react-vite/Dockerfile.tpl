# DeployPilot Approved Immutable Template: react-vite
FROM node:22-alpine AS builder
WORKDIR /build
COPY {{ROOT_DIR}}/package*.json ./
RUN npm ci --ignore-scripts=false --no-audit --no-fund
COPY {{ROOT_DIR}}/ ./
RUN npm run build

FROM nginxinc/nginx-unprivileged:1.27-alpine
COPY --from=builder --chown=101:101 /build/dist /usr/share/nginx/html
USER 101:101
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s --retries=3 CMD wget -qO- http://127.0.0.1:8080{{HEALTH_PATH}} >/dev/null || exit 1
