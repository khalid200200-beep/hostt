# DeployPilot Approved Immutable Template: react-vite
FROM node:22-alpine AS builder
WORKDIR /build
COPY {{ROOT_DIR}}/package*.json ./
RUN if [ -f package-lock.json ]; then npm ci --no-audit --no-fund || npm install --no-audit --no-fund; else npm install --no-audit --no-fund; fi
COPY {{ROOT_DIR}}/ ./
RUN npm run build

FROM nginxinc/nginx-unprivileged:1.27-alpine
RUN printf 'server {\n  listen 8080;\n  server_name _;\n  root /usr/share/nginx/html;\n  index index.html;\n  location / {\n    try_files $uri $uri/ /index.html;\n  }\n}\n' > /etc/nginx/conf.d/default.conf
COPY --from=builder --chown=101:101 /build/dist /usr/share/nginx/html
USER 101:101
EXPOSE 8080
