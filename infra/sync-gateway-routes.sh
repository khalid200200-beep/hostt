#!/usr/bin/env bash
# ==============================================================================
# DeployPilot V2 — Safe Automated Nginx Gateway Route Sync
# Copies generated project configs from deploypilot-v2-horizon into
# /etc/nginx/sites-available/dp-auto-*.conf, runs `nginx -t`, and reloads
# ONLY when changes occur and syntax validation passes.
#
# Never modifies non-DeployPilot Nginx configs.
# ==============================================================================
set -euo pipefail

CONTAINER="deploypilot-v2-horizon"
SRC_DIR="/var/www/deploypilot/storage/app/gateway-configs"
AVAIL_DIR="/etc/nginx/sites-available"
ENABLED_DIR="/etc/nginx/sites-enabled"
STATE_DIR="/run/deploypilot-gateway-sync"
WILDCARD_CERT="/etc/letsencrypt/live/apps.app5.autobrowser.si/fullchain.pem"
WILDCARD_KEY="/etc/letsencrypt/live/apps.app5.autobrowser.si/privkey.pem"

mkdir -p "${STATE_DIR}"

FILES=$(docker exec "${CONTAINER}" sh -c "ls -1 ${SRC_DIR}/*.conf 2>/dev/null" || true)
CHANGED=0
CURRENT_LIST=""

for REMOTE_PATH in ${FILES}; do
  BASE=$(basename "${REMOTE_PATH}")
  # Skip configs already manually managed with dedicated Certbot vhost
  ID_SHORT="${BASE%%-*}"
  if [ -f "${ENABLED_DIR}/dp-app-${ID_SHORT}.conf" ]; then
    continue
  fi

  TARGET_NAME="dp-auto-${BASE}"
  CURRENT_LIST="${CURRENT_LIST} ${TARGET_NAME}"
  TMP_FILE="${STATE_DIR}/${TARGET_NAME}.tmp"
  DEST_AVAIL="${AVAIL_DIR}/${TARGET_NAME}"
  DEST_ENABLED="${ENABLED_DIR}/${TARGET_NAME}"

  docker exec "${CONTAINER}" cat "${REMOTE_PATH}" > "${TMP_FILE}"

  # If wildcard TLS cert exists, upgrade vhost automatically to HTTPS redirect + 443 TLS
  if [ -f "${WILDCARD_CERT}" ] && [ -f "${WILDCARD_KEY}" ]; then
    SERVER_NAME=$(awk '/server_name/ {gsub(";", "", $2); print $2; exit}' "${TMP_FILE}")
    UPSTREAM=$(awk '/proxy_pass/ {gsub(";", "", $2); print $2; exit}' "${TMP_FILE}")
    if [ -n "${SERVER_NAME}" ] && [ -n "${UPSTREAM}" ]; then
      cat > "${TMP_FILE}" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${SERVER_NAME};
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name ${SERVER_NAME};
    ssl_certificate ${WILDCARD_CERT};
    ssl_certificate_key ${WILDCARD_KEY};
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;
    client_max_body_size 50m;
    location / {
        proxy_pass ${UPSTREAM};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 60s;
    }
}
EOF
    fi
  fi

  if [ ! -f "${DEST_AVAIL}" ] || ! cmp -s "${TMP_FILE}" "${DEST_AVAIL}"; then
    mv "${TMP_FILE}" "${DEST_AVAIL}"
    ln -sf "${DEST_AVAIL}" "${DEST_ENABLED}"
    CHANGED=1
  else
    rm -f "${TMP_FILE}"
  fi
done

# Remove stale dp-auto-*.conf files whose project config was deleted
for EXISTING in "${AVAIL_DIR}"/dp-auto-*.conf; do
  [ -e "${EXISTING}" ] || continue
  BASE_E=$(basename "${EXISTING}")
  case " ${CURRENT_LIST} " in
    *" ${BASE_E} "*) ;;
    *)
      rm -f "${ENABLED_DIR}/${BASE_E}" "${AVAIL_DIR}/${BASE_E}"
      CHANGED=1
      ;;
  esac
done

if [ "${CHANGED}" -eq 1 ]; then
  if nginx -t; then
    systemctl reload nginx
  else
    echo "ERROR: nginx -t failed; NOT reloading Nginx." >&2
    exit 1
  fi
fi
