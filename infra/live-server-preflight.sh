#!/usr/bin/env bash
# ==============================================================================
# DeployPilot V2 — Shared Production Server Read-Only Pre-Flight & Baseline Script
# Target Host Profile: Ubuntu 24.04 LTS, 6 vCPU, ~12 GB RAM, 30 existing containers,
# Nginx managing 80/443, isolated installation path /opt/deploypilot.
#
# SAFETY INVARIANT:
# This script is 100% READ-ONLY. It NEVER restarts Docker, NEVER reloads Nginx,
# NEVER stops/deletes/alters existing containers, and NEVER creates Swap without
# explicit operator approval.
# ==============================================================================
set -euo pipefail

BASELINE_DIR="${1:-/opt/deploypilot-baseline-$(date +%Y%m%d-%H%M%S)}"
mkdir -p "${BASELINE_DIR}"
chmod 700 "${BASELINE_DIR}"

echo "[1/7] Capturing OS, CPU, Memory, Swap, and Disk Telemetry..."
uname -a > "${BASELINE_DIR}/01-os-kernel.txt"
nproc > "${BASELINE_DIR}/01-vcpu-count.txt"
free -m > "${BASELINE_DIR}/02-memory-free-mb.txt"
cat /proc/meminfo > "${BASELINE_DIR}/02-proc-meminfo.txt"
df -BG / /opt /var/lib/docker 2>/dev/null > "${BASELINE_DIR}/03-disk-free-gb.txt" || df -BG / > "${BASELINE_DIR}/03-disk-free-gb.txt"
swapon --show > "${BASELINE_DIR}/03-swap-status.txt" || true

MEM_AVAIL_KB=$(awk '/MemAvailable/ {print $2}' /proc/meminfo)
MEM_AVAIL_MB=$((MEM_AVAIL_KB / 1024))
DISK_FREE_GB=$(df -BG / | awk 'NR==2 {gsub("G","",$4); print $4}')

echo "  -> MemAvailable: ${MEM_AVAIL_MB} MiB (Minimum required: 3072 MiB)"
echo "  -> DiskFree (/): ${DISK_FREE_GB} GB (Minimum required: 25 GB)"

if [ "${MEM_AVAIL_MB}" -lt 3072 ]; then
  echo "  [BLOCKER] Available RAM (${MEM_AVAIL_MB} MiB) is below the mandatory 3072 MiB (3 GiB) safety floor!"
  exit 10
fi

if [ "${DISK_FREE_GB}" -lt 25 ]; then
  echo "  [BLOCKER] Free disk (${DISK_FREE_GB} GB) is below the mandatory 25 GB safety floor!"
  exit 11
fi

echo "[2/7] Saving Immutable Baseline of All Existing Docker Containers, Networks, and Volumes..."
docker ps -a --no-trunc --format '{{json .}}' > "${BASELINE_DIR}/04-docker-containers-baseline.jsonl"
docker ps --format 'table {{.ID}}\t{{.Names}}\t{{.Image}}\t{{.Status}}\t{{.Ports}}' > "${BASELINE_DIR}/04-docker-running-table.txt"
docker network ls > "${BASELINE_DIR}/05-docker-networks.txt"
docker volume ls > "${BASELINE_DIR}/05-docker-volumes.txt"
EXISTING_RUNNING=$(docker ps -q | wc -l | tr -d ' ')
echo "  -> Recorded ${EXISTING_RUNNING} running container(s) in baseline."

echo "[3/7] Inspecting Active TCP Listening Ports (Checking Loopback Conflict on 18080 / 54330 / 63800)..."
ss -tulnp > "${BASELINE_DIR}/06-listening-ports.txt" 2>/dev/null || netstat -tulnp > "${BASELINE_DIR}/06-listening-ports.txt"
for PORT_CHECK in 18080 54330 63800; do
  if ss -tuln | awk '{print $5}' | grep -Eq "(:|\\])${PORT_CHECK}$"; then
    echo "  [BLOCKER] Loopback port ${PORT_CHECK} is already in use! Adjust DEPLOYPILOT_LOOPBACK_PORT before starting."
    exit 12
  fi
done
echo "  -> Loopback ports 18080, 54330, 63800 are conflict-free."

echo "[4/7] Snapshot of Existing Nginx Configuration Metadata (Read-Only)..."
if command -v nginx >/dev/null 2>&1; then
  ls -la /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ > "${BASELINE_DIR}/07-nginx-vhost-inventory.txt" 2>&1 || true
  echo "  -> Nginx vhost inventory saved (existing configs untouched)."
fi

echo "[5/7] Evaluating 4 GB Swap File Suitability (Read-Only Assessment, NO Modification)..."
FSTYPE=$(df -T / | awk 'NR==2 {print $2}')
SWAP_ACTIVE=$(swapon --show --noheadings | wc -l | tr -d ' ')
cat <<EOF > "${BASELINE_DIR}/08-swap-assessment.txt"
Root Filesystem Type: ${FSTYPE}
Active Swap Devices: ${SWAP_ACTIVE}
Free Disk Space: ${DISK_FREE_GB} GB
Assessment: $(if [ "${SWAP_ACTIVE}" -eq 0 ] && [ "${FSTYPE}" = "ext4" ] && [ "${DISK_FREE_GB}" -ge 35 ]; then echo "SUITABLE (Requires explicit operator approval before running fallocate/mkswap)"; else echo "REVIEW_REQUIRED (Check Btrfs/ZFS or existing swap)"; fi)
EOF
cat "${BASELINE_DIR}/08-swap-assessment.txt"

echo "[6/7] Generating Baseline SHA-256 Manifest..."
(cd "${BASELINE_DIR}" && sha256sum *.txt *.jsonl > SHA256SUMS)

echo "[7/7] Pre-Flight Verification PASSED. Baseline stored at: ${BASELINE_DIR}"
