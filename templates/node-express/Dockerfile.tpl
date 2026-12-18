# DeployPilot Approved Immutable Template: node-express
FROM node:22-alpine
WORKDIR /app
ENV NODE_ENV=production PORT={{PORT}} HOME=/tmp
COPY {{ROOT_DIR}}/package*.json ./
RUN if [ -f package-lock.json ]; then npm ci --omit=dev --no-audit --no-fund || npm install --omit=dev --no-audit --no-fund; else npm install --omit=dev --no-audit --no-fund; fi
COPY --chown=65532:65532 {{ROOT_DIR}}/ ./
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD {{START_CMD_JSON}}
