# DeployPilot Approved Immutable Template: nextjs
FROM node:22-alpine AS builder
WORKDIR /app
COPY {{ROOT_DIR}}/package*.json ./
RUN npm ci --no-audit --no-fund
COPY {{ROOT_DIR}}/ ./
ENV NEXT_TELEMETRY_DISABLED=1
RUN npm run build

FROM node:22-alpine
WORKDIR /app
ENV NODE_ENV=production NEXT_TELEMETRY_DISABLED=1 PORT={{PORT}}
COPY --from=builder --chown=65532:65532 /app ./
USER 65532:65532
EXPOSE {{PORT}}
CMD ["npm", "start"]
