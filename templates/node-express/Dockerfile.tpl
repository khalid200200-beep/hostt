# DeployPilot Approved Immutable Template: node-express
FROM node:22-alpine
WORKDIR /app
ENV NODE_ENV=production PORT={{PORT}}
COPY {{ROOT_DIR}}/package*.json ./
RUN npm ci --omit=dev --no-audit --no-fund && chown -R 65532:65532 /app
COPY --chown=65532:65532 {{ROOT_DIR}}/ ./
USER 65532:65532
EXPOSE {{PORT}}
CMD ["npm", "start"]
