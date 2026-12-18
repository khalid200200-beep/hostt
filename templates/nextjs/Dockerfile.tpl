# DeployPilot Approved Immutable Template: nextjs (SSR)
FROM node:22-alpine AS builder
WORKDIR /app
COPY {{ROOT_DIR}}/package*.json ./
RUN if [ -f package-lock.json ]; then npm ci --no-audit --no-fund || npm install --no-audit --no-fund; else npm install --no-audit --no-fund; fi
COPY {{ROOT_DIR}}/ ./
ENV NEXT_TELEMETRY_DISABLED=1
RUN npm run build

FROM node:22-alpine
WORKDIR /app
ENV NODE_ENV=production NEXT_TELEMETRY_DISABLED=1 PORT={{PORT}} HOSTNAME=0.0.0.0 HOME=/tmp
COPY --from=builder --chown=65532:65532 /app ./
RUN mkdir -p /app/.next/cache && chown -R 65532:65532 /app/.next
USER 65532:65532
EXPOSE {{PORT}}
CMD ["npm", "start"]
