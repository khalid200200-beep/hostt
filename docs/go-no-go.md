# DeployPilot — Honest GO / NO-GO Readiness Assessment

**Assessment Date:** 2026-12-16  
**Principle:** Passing local tests, mocks, or sandbox flows does **not** make a multi-tenant hosting platform safe for commercial public sale.

---

## Summary Decision Matrix

| Milestone Stage | Verdict | Justification |
|---|---|---|
| **1. Local Development & Automated CI Verification** | **GO** | Standalone repo runs locally on PostgreSQL 16 + Redis 7; all 5 backend acceptance gates + UI + TypeScript + Vite builds pass cleanly. |
| **2. Controlled Self-Owned Pilot (Phase 6 — Own Trusted Code Only)** | **CONDITIONAL GO** *(Requires Operator Pre-Flight)* | Safe **only** for projects owned by the operator after rotating exposed root credentials, taking external backups, capturing 30-container baseline metrics, and keeping `MemAvailable >= 3 GiB`. |
| **3. Commercial Public Launch / Untrusted Customer Code (Phase 7)** | **STRICT NO-GO** | Must **not** sell or run untrusted third-party builds/containers on the shared 30-container server or with sandbox payment/DNS adapters. |

---

## Detailed Gate Checklist

### Verified Locally (`DONE`)
- [x] **Gate 1 (Foundation):** Standalone Git repository, Laravel 12 + React 19 + TypeScript + Tailwind CSS v4 + PostgreSQL 16 + Redis 7/Horizon, 25 domain tables, RBAC roles, strict tenant scoping, quota enforcement.
- [x] **Gate 2 (Upload & Analyze):** Short-lived HMAC-signed uploads, non-extracting ZIP quarantine blocking Zip Slip, absolute paths, symlinks, device files, zip bombs, nested archives, `.env` files, and embedded private keys; deterministic zero-execution detector for all 5 MVP frameworks + `contracts/manifest.schema.json`.
- [x] **Gate 3 (Agent Deploy):** Dynamic non-secret prompt generator, customer dashboard pairing approval, single-use pairing code exchange with replay revocation defense, short-lived opaque SHA-256 project-scoped tokens, `contracts/openapi.yaml`.
- [x] **Gate 4 (Unified Deployment & Worker):** 12-stage unified state machine, per-project locks, idempotency keys, separate restricted `deployment-worker/worker.php` (no `docker.sock` in web, no shell execution), digest-pinned releases (`sha256:...`), zero-downtime health check preserving previous live release on failure, digest rollback with mandatory DB non-rollback acknowledgement, server capacity guardrails (`MemAvailable >= 3072 MiB`, `DiskFree >= 25 GB`).
- [x] **Gate 5 (Commercial Sandbox, Domains, Backups & Admin):** Provisional market-test plans, non-redirect invoices, timestamped HMAC-signed idempotent billing webhooks, DNS TXT ownership verification, quota-governed encrypted databases, AES-256 encrypted backups + restore verification drill, zero-secret Admin Console.

---

### Remaining Blockers Before Public Commercial Launch (`NO-GO` Blockers)

1. **Dedicated Isolated Build & Runtime Compute (Critical Security Blocker):**
   - Running untrusted third-party customer `npm`/`composer` builds or runtime containers on the shared Ubuntu 24.04 server alongside 30 existing containers is unacceptable.
   - **Required:** Provision dedicated worker VM(s) isolated from the control plane using microVM/sandboxed runtimes (Firecracker, Kata Containers, or gVisor), strict egress firewall rules blocking RFC1918/link-local `169.254.169.254` and port 25 SMTP, and per-tenant private networks.
2. **Target Server Credential Rotation & Peak Load Drill (Phase 6 Pilot Prerequisite):**
   - Rotate exposed root password, enforce SSH key-only access, snapshot existing 30 containers under peak traffic, and execute live recovery drill per `docs/runbook.md`.
3. **Live Merchant Payment Gateway & Legal/Tax Compliance:**
   - Replace `sandbox` billing provider with an approved live merchant account (e.g. Moyasar / Tap / Stripe), configure live webhook secrets via external secret manager, and complete local VAT/tax, refund policy, and Terms of Service legal review.
4. **Live DNS / ACME TLS & Domain Reseller Accounts:**
   - Switch `DEPLOYPILOT_DNS_MODE` from `sandbox` to `native_dns` + scoped Cloudflare Zone API / Let's Encrypt ACME issuance on dedicated customer ingress IPs. (Domain purchasing via OpenSRS/reseller requires separate reseller contract & pricing engine).
5. **Off-Host Encrypted Backup Vault & External Security Audit:**
   - Configure automated off-host S3 object lock backups with documented RPO/RTO, plus independent penetration testing of multi-tenant container & network boundaries.
