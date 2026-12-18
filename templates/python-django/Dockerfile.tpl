# DeployPilot Approved Immutable Template: python-django
FROM python:3.12-alpine
WORKDIR /app
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 HOME=/tmp PORT={{PORT}}
COPY {{ROOT_DIR}}/requirements.txt ./
RUN pip install --no-cache-dir -r requirements.txt
COPY --chown=65532:65532 {{ROOT_DIR}}/ ./
RUN mkdir -p /app/storage && chown -R 65532:65532 /app
USER 65532:65532
EXPOSE {{PORT}}
CMD ["sh", "-c", "python manage.py migrate --noinput 2>/dev/null || true; WSGI_MOD=$(find . -maxdepth 2 -name wsgi.py | head -n 1 | sed 's|^\\./||; s|/|.|g; s|\\.py$||'); exec gunicorn \"${WSGI_MOD:-wsgi}:application\" --bind 0.0.0.0:{{PORT}} --workers 2"]
