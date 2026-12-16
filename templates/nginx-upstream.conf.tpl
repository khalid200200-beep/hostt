# Managed by DeployPilot Restricted Gateway Worker — DO NOT EDIT WITH AI
# Project: {{PROJECT_ID}} | Release: {{RELEASE_VERSION}} ({{IMAGE_DIGEST}})
server {
    listen 80;
    server_name {{SERVER_NAMES}};

    # Enforce HTTPS redirect on shared host gateway (80/443 owned by host Nginx)
    location / {
        proxy_pass http://127.0.0.1:{{UPSTREAM_PORT}};
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 60s;
        client_max_body_size 50m;
    }
}
