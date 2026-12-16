# DeployPilot — Safe Pilot Deployment & Operations Runbook

**Target Pilot Server Profile (Read-Only Reference — Never Accessed During Development):**
- **OS:** Ubuntu 24.04 LTS | **CPU:** 6 vCPU | **RAM:** ~11 GiB total (~9.1 GiB available at single snapshot; **no Swap**)
- **Disk:** ~151 GB free | **Existing Workload:** 30 running containers + host Nginx owning ports `80` and `443`

> **CRITICAL RULE:** Do **NOT** deploy to the shared server without completing Section 1 prerequisites and obtaining explicit operator sign-off. Use the shared server **only** for self-owned pilot test projects—never open untrusted public signups on the shared 30-container server.

---

## 1. Mandatory Pre-Flight Security & Baseline Checklist (Before Any SSH Access)

1. **Rotate Exposed Credentials Immediately:**
   - Rotate any previously exposed `root` password via the cloud provider console.
   - Verify SSH host fingerprints out-of-band, provision a dedicated non-root operator account with Ed25519 SSH keys, and set `PermitRootLogin no` and `PasswordAuthentication no` in `sshd_config` (after testing key login in a parallel session).
2. **External Snapshot & Backup:**
   - Trigger a full block-level VM snapshot in the hosting provider panel.
   - Back up `/etc/nginx/` (`tar -czf ~/nginx-backup-$(date +%F-%H%M).tar.gz /etc/nginx`).
3. **Capture Pre-Pilot Baseline of All 30 Existing Containers:**
   ```bash
   free -m > ~/pilot-baseline-before-mem.txt
   df -h > ~/pilot-baseline-before-disk.txt
   docker ps --format 'table {{.ID}}\t{{.Names}}\t{{.Status}}\t{{.Ports}}' > ~/pilot-baseline-before-ps.txt
   docker stats --no-stream > ~/pilot-baseline-before-stats.txt
   ```
   Verify `MemAvailable >= 6144 MiB` before starting the DeployPilot control plane so the 3 GiB safety reserve remains intact under load.

---

## 2. Resource Budget & Admission Guardrails

| Allocation Pool | Memory Budget | Enforcement Mechanism |
|---|---:|---|
| Existing 30 Host Containers + Safety Floor | **>= 3,072 MiB Free (`MemAvailable`)** | Hard floor: `DEPLOYPILOT_MIN_MEM_AVAILABLE_MB=3072`. Builds halt (`HTTP 429`) below 3 GiB! |
| DeployPilot Control Plane (`web` + `horizon` + `scheduler` + `postgres` + `redis` + `minio`) | **1.0 – 1.5 GiB** | Hard `mem_limit` caps on every service in `infra/compose.dev.yml`. |
| Single Concurrent Ephemeral Build | **Max 2.0 GiB** | Serialized build concurrency + memory cap per build worker. |
| Self-Owned Pilot Test Apps | **1.0 – 1.5 GiB total** | Enforced via `ResourceReservation` sum against plan `max_ram_mb`. |
| Disk Free Floor | **>= 25 GB Free** | Hard floor: `DEPLOYPILOT_MIN_DISK_FREE_GB=25`. **Never** run `docker system prune -a` on the shared host! |

---

## 3. Isolated Pilot Bring-Up Procedure

1. **Isolated Directory & Compose Project:**
   - Place repository in `/opt/deploypilot` owned by non-root user.
   - Never modify existing Compose projects, Docker daemon settings, UFW rules, or existing container networks.
2. **Secrets Provisioning (Outside Git):**
   - Copy `.env.example` to `.env`, set strong unique `DB_PASSWORD`, `REDIS_PASSWORD`, `DEPLOYPILOT_WORKER_HMAC_SECRET`, `DEPLOYPILOT_WEBHOOK_SECRET_SANDBOX`, and run `php artisan key:generate`.
   - Confirm `127.0.0.1:18080` and `127.0.0.1:19000` are unused (`ss -tulpn | grep -E '18080|19000'`).
3. **Start Isolated Stack:**
   ```bash
   docker compose -p deploypilot -f infra/compose.dev.yml up -d --build
   docker compose -p deploypilot -f infra/compose.dev.yml exec web php artisan migrate --force
   docker compose -p deploypilot -f infra/compose.dev.yml exec web php artisan db:seed --class=PlanSeeder --force
   ```
4. **Verify Loopback Health & Zero Impact on Existing 30 Containers:**
   ```bash
   curl -fsS http://127.0.0.1:18080/up
   docker stats --no-stream > ~/pilot-baseline-after-stats.txt
   ```
   Compare `pilot-baseline-before-ps.txt` against `docker ps` to confirm all 30 pre-existing containers remain healthy and untouched.
5. **Safe Host Nginx Reverse-Proxy Cutover (Optional After Loopback Verification):**
   - Copy `infra/nginx.example.conf` to `/etc/nginx/sites-available/deploypilot.conf` with your pilot domain.
   - Validate configuration syntax **before** reload:
     ```bash
     sudo ln -s /etc/nginx/sites-available/deploypilot.conf /etc/nginx/sites-enabled/deploypilot.conf
     sudo nginx -t
     sudo systemctl reload nginx
     ```

---

## 4. Instant Emergency Rollback Plan

If host memory pressure (`MemAvailable < 3 GiB`), elevated load, or Nginx issues occur during the pilot:

1. **Remove Host Nginx Pilot Site & Reload Safely:**
   ```bash
   sudo rm -f /etc/nginx/sites-enabled/deploypilot.conf
   sudo nginx -t && sudo systemctl reload nginx
   ```
2. **Stop Only the Isolated `deploypilot` Compose Project (Never Touch Other Containers):**
   ```bash
   docker compose -p deploypilot -f /opt/deploypilot/infra/compose.dev.yml down
   ```
   *(Do NOT pass `-v` unless intentionally destroying pilot database volumes; NEVER run global `docker prune` commands).*
3. **Re-Verify All 30 Pre-Existing Containers:**
   ```bash
   docker ps
   free -m
   ```

---

## 5. Encrypted Backup & Recovery Drill

1. Trigger an encrypted backup via `POST /api/v1/projects/{project}/backups` (or Project Workspace → **Backups & Billing** tab).
2. Copy encrypted `.enc` archives from `storage/app/private/backups/` to an off-host encrypted S3/object bucket.
3. Run the non-destructive restore drill (`POST /api/v1/backups/{backup}/verify-restore`) weekly and verify `status = restored_test_ok` and SHA-256 checksum match.
