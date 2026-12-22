#!/usr/bin/env bash
# ==============================================================================
# DeployPilot V2 — Automated Per-Domain Nginx Sync & Let's Encrypt SSL Issuer
#
# For every project gateway config inside deploypilot-v2-horizon:
# 1. Parses every hostname in `server_name` (platform subdomain + verified custom domains).
# 2. Creates/updates `/etc/nginx/sites-available/dp-auto-<host>.conf` per hostname.
# 3. Uses existing Certbot cert, or wildcard cert (*.apps.app5.autobrowser.si),
#    or configures HTTP and automatically issues a Let's Encrypt cert via Certbot
#    once the hostname resolves to this server's public IP (with 10-min retry cooldown).
# 4. Removes stale `dp-auto-*.conf` files when a domain or project is deleted.
# 5. Always runs `nginx -t` before reloading Nginx. Never touches non-DeployPilot configs.
# ==============================================================================
set -euo pipefail

CONTAINER="deploypilot-v2-horizon"
SRC_DIR="/var/www/deploypilot/storage/app/gateway-configs"
AVAIL_DIR="/etc/nginx/sites-available"
ENABLED_DIR="/etc/nginx/sites-enabled"
STATE_DIR="/run/deploypilot-gateway-sync"
ATTEMPTS_DIR="/var/lib/deploypilot-ssl-attempts"
WILDCARD_DOMAIN="apps.app5.autobrowser.si"
WILDCARD_CERT="/etc/letsencrypt/live/${WILDCARD_DOMAIN}/fullchain.pem"
WILDCARD_KEY="/etc/letsencrypt/live/${WILDCARD_DOMAIN}/privkey.pem"
SERVER_IP="${DEPLOYPILOT_PUBLIC_IP:-94.72.98.0}"
COOLDOWN_SECONDS=600

mkdir -p "${STATE_DIR}" "${ATTEMPTS_DIR}"

FILES=$(docker exec "${CONTAINER}" sh -c "ls -1 ${SRC_DIR}/*.conf 2>/dev/null" || true)
CHANGED=0
CURRENT_LIST=""
PENDING_SSL_HOSTS=""

write_http_vhost() {
  local host="$1"
  local upstream="$2"
  local out="$3"
  cat > "${out}" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${host};
    client_max_body_size 50m;
    location / {
        proxy_pass ${upstream};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 60s;
    }
}
EOF
}

write_https_vhost() {
  local host="$1"
  local upstream="$2"
  local cert="$3"
  local key="$4"
  local out="$5"
  cat > "${out}" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${host};
    return 301 https://\$host\$request_uri;
}
server {
    listen 443 ssl;
    listen [::]:443 ssl;
    server_name ${host};
    ssl_certificate ${cert};
    ssl_certificate_key ${key};
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;
    client_max_body_size 50m;
    location / {
        proxy_pass ${upstream};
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
}

for REMOTE_PATH in ${FILES}; do
  RAW_CONF="${STATE_DIR}/raw-$(basename "${REMOTE_PATH}")"
  docker exec "${CONTAINER}" cat "${REMOTE_PATH}" > "${RAW_CONF}"

  UPSTREAM=$(awk '/proxy_pass/ {gsub(";", "", $2); print $2; exit}' "${RAW_CONF}")
  HOST_LINE=$(awk '/server_name/ {$1=""; gsub(";", ""); print; exit}' "${RAW_CONF}")
  rm -f "${RAW_CONF}"

  [ -n "${UPSTREAM}" ] || continue
  [ -n "${HOST_LINE}" ] || continue

  for HOST in ${HOST_LINE}; do
    # Strict hostname validation before generating Nginx config
    if ! printf '%s' "${HOST}" | grep -Eq '^[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]$'; then
      continue
    fi

    # Skip hostnames already explicitly owned by non-auto vhosts (e.g. deploypilot.conf or dp-app-*.conf)
    if grep -RqsE "server_name[^;]*\\b${HOST}\\b" "${ENABLED_DIR}" --exclude="dp-auto-*.conf" 2>/dev/null; then
      continue
    fi

    TARGET_NAME="dp-auto-${HOST}.conf"
    CURRENT_LIST="${CURRENT_LIST} ${TARGET_NAME}"
    TMP_FILE="${STATE_DIR}/${TARGET_NAME}.tmp"
    DEST_AVAIL="${AVAIL_DIR}/${TARGET_NAME}"
    DEST_ENABLED="${ENABLED_DIR}/${TARGET_NAME}"

    HOST_CERT="/etc/letsencrypt/live/${HOST}/fullchain.pem"
    HOST_KEY="/etc/letsencrypt/live/${HOST}/privkey.pem"

    if [ -f "${HOST_CERT}" ] && [ -f "${HOST_KEY}" ]; then
      write_https_vhost "${HOST}" "${UPSTREAM}" "${HOST_CERT}" "${HOST_KEY}" "${TMP_FILE}"
    elif [[ "${HOST}" == *.${WILDCARD_DOMAIN} ]] && [ -f "${WILDCARD_CERT}" ] && [ -f "${WILDCARD_KEY}" ]; then
      write_https_vhost "${HOST}" "${UPSTREAM}" "${WILDCARD_CERT}" "${WILDCARD_KEY}" "${TMP_FILE}"
    else
      write_http_vhost "${HOST}" "${UPSTREAM}" "${TMP_FILE}"
      PENDING_SSL_HOSTS="${PENDING_SSL_HOSTS} ${HOST}"
    fi

    if [ ! -f "${DEST_AVAIL}" ] || ! cmp -s "${TMP_FILE}" "${DEST_AVAIL}"; then
      mv "${TMP_FILE}" "${DEST_AVAIL}"
      ln -sf "${DEST_AVAIL}" "${DEST_ENABLED}"
      CHANGED=1
    else
      rm -f "${TMP_FILE}"
    fi
  done
done

# Remove stale dp-auto-*.conf files whose domain or project was removed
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

# Auto-issue Let's Encrypt SSL certificates for verified domains pointing to this server
NOW_TS=$(date +%s)
for HOST in ${PENDING_SSL_HOSTS}; do
  STAMP_FILE="${ATTEMPTS_DIR}/${HOST}.ts"
  if [ -f "${STAMP_FILE}" ]; then
    LAST_TS=$(cat "${STAMP_FILE}" 2>/dev/null || echo 0)
    if [ $((NOW_TS - LAST_TS)) -lt "${COOLDOWN_SECONDS}" ]; then
      continue
    fi
  fi

  RESOLVED_IP=$(getent ahostsv4 "${HOST}" 2>/dev/null | awk '{print $1; exit}' || true)
  if [ "${RESOLVED_IP}" != "${SERVER_IP}" ]; then
    continue
  fi

  echo "${NOW_TS}" > "${STAMP_FILE}"
  echo "[deploypilot-ssl] Requesting Let's Encrypt certificate for ${HOST}..."
  if certbot --nginx -d "${HOST}" --non-interactive --agree-tos --register-unsafely-without-email --redirect; then
    echo "[deploypilot-ssl] SUCCESS: HTTPS enabled for ${HOST}"
    rm -f "${STAMP_FILE}"
    nginx -t && systemctl reload nginx
  else
    echo "[deploypilot-ssl] WARN: Certbot failed for ${HOST}; will retry after ${COOLDOWN_SECONDS}s." >&2
  fi
done
