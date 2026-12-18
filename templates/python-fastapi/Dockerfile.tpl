# DeployPilot Approved Immutable Template: python-fastapi
FROM python:3.12-alpine
WORKDIR /app
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 HOME=/tmp PORT={{PORT}}
COPY {{ROOT_DIR}}/requirements.txt ./
RUN pip install --no-cache-dir -r requirements.txt
COPY --chown=65532:65532 {{ROOT_DIR}}/ ./
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD {{START_CMD_JSON}}
