# DeployPilot (MVP — Standalone Local Repository)

> **Important Disclosure:** `DeployPilot` is a provisional project name (trademark/domain availability unverified). This repository implements a standalone local control plane, restricted deployment worker, security quarantine, and declared sandbox external adapters (`billing`, `dns`, `ai`) per `DeployPilot-Project-Spec.md`. Passing local tests or sandbox mocks does **not** constitute commercial launch readiness (`NO-GO` for untrusted multi-tenant customer code on shared hosts; see [`docs/go-no-go.md`](docs/go-no-go.md)).

---

## Core Capabilities

- **Bilingual RTL/LTR Responsive Portal:** Arabic (`ar`, `dir="rtl"`) and English (`en`, `dir="ltr"`), with **Simple Mode** for beginners and **Advanced Mode** exposing SHA-256 image digests, manifest JSON, and log cursors.
- **Two Equal Deployment Paths Sharing One Unified Engine:**
  1. **Agent Deploy (`POST /api/v1/projects/{project}/agent-sessions`):** Dynamic prompt generator with **zero permanent keys**, mandatory customer dashboard approval, one-time pairing exchange (with replay token revocation defense), and short-lived SHA-256 hashed project-scoped tokens (`dp_agt_*`).
  2. **ZIP Deploy (`POST /api/v1/projects/{project}/uploads`):** Short-lived signed upload URLs, non-extracting `ZipQuarantineValidator` (blocking Zip Slip, absolute paths, symlinks, special device nodes, zip bombs, nested archives, `.env`/`.git` leaks, and embedded private keys), and zero-execution `FrameworkDetector`.
- **5 Verified MVP Frameworks:** `HTML/CSS/JS`, `React/Vite`, `Node/Express`, `Next.js`, and `Laravel + MySQL` (with forward migration approval + mandatory recent encrypted backup policy).
- **Restricted Separate Worker (`deployment-worker/worker.php`):** Web containers never run as `root` and never mount `/var/run/docker.sock`. The worker accepts only HMAC-SHA256 signed allowlisted operations, renders immutable `templates/{framework}/Dockerfile.tpl` files, pins `sha256:...` digests (never `:latest`), probes candidate health before atomic Nginx loopback routing switch, and keeps the previous `LIVE` release active if an update fails.
- **Resource Guardrails & Multi-Tenant Security:** Per-resource RBAC + tenant scoping, server capacity admission checks (`MemAvailable >= 3072 MiB`, `DiskFree >= 25 GB`, `Load <= 4.50`), write-only encrypted environment secrets, dynamic `SecretRedactor` on logs/audit/AI prompts, timestamped HMAC-signed idempotent billing webhooks, DNS TXT verification, and AES-256 encrypted backups with restore drills.

---

## Repository Structure

```text
DeployPilot/
├── app/
│   ├── Domain/{Billing,Deployments,Domains,Identity,Projects,Security}/
│   ├── Http/{Controllers,Middleware}/
│   ├── Infrastructure/{AI,Providers,Queue,Storage}/
│   ├── Models/                # 25 domain Eloquent models (PostgreSQL UUID + JSONB)
│   └── Policies/              # ProjectAccessGuard & ProjectPolicy
├── contracts/
│   ├── manifest.schema.json   # Strict JSON Schema allowlist for deploypilot.json
│   └── openapi.yaml           # OpenAPI 3.1.0 REST API v1 specification
├── database/
│   ├── migrations/            # Complete schema migrations for all 25 tables
│   └── seeders/               # PlanSeeder (market-test plans + baseline server guardrails; zero fake customers)
├── deployment-worker/
│   └── worker.php             # Standalone HMAC-authenticated restricted worker process
├── docs/
│   ├── architecture.md        # Stack versions, boundaries & single-engine decision
│   ├── go-no-go.md            # Honest GO / NO-GO readiness assessment & launch blockers
│   ├── runbook.md             # Safe pilot plan, 30-container baseline & rollback runbook
│   ├── test-report.md         # Verbatim executed commands and actual test results
│   └── threat-model.md        # STRIDE & multi-tenant abuse-case security model
├── infra/
│   ├── Dockerfile.app         # Non-root UID 65532 control plane image (no docker.sock)
│   ├── Dockerfile.worker      # Non-root UID 65532 read-only isolated worker image
│   ├── compose.dev.yml        # Isolated Docker Compose stack bound to 127.0.0.1:18080
│   └── nginx.example.conf     # Host Nginx 80/443 -> 127.0.0.1:18080 loopback template
├── resources/js/              # React 19 + TypeScript + Tailwind CSS v4 + Inertia pages
├── templates/                 # Immutable approved Dockerfile & Nginx upstream templates
└── tests/
    ├── Unit/
    ├── Feature/
    ├── Security/
    ├── Integration/
    └── Fixtures/              # 5 synthetic MVP app fixtures + malicious archive builder
```

---

## Local Quickstart

### Option A: Isolated Docker Compose (Recommended)

```bash
cp .env.example .env
docker compose -p deploypilot -f infra/compose.dev.yml up -d --build
docker compose -p deploypilot -f infra/compose.dev.yml exec web php artisan key:generate
docker compose -p deploypilot -f infra/compose.dev.yml exec web php artisan migrate --seed
```
- **Portal & API:** `http://127.0.0.1:18080`
- **API v1 Base:** `http://127.0.0.1:18080/api/v1`
- **OpenAPI & Schema Contract UI:** `http://127.0.0.1:18080/docs/openapi`

### Option B: Direct Local PHP 8.3 + Node 22 + Local Postgres 16 & Redis 7

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm run build

# Run web server + Horizon queue worker:
php artisan serve --host=127.0.0.1 --port=18080
php artisan horizon
```

---

## Running Verification & Automated Tests

```bash
# 1. TypeScript strict type checking
npm run typecheck

# 2. Production frontend bundle build
npm run build

# 3. Frontend React component tests (Vitest + Testing Library)
npm run test:ui

# 4. Full Backend Unit, Feature, Security & Integration gates (PostgreSQL 16)
php artisan test

# 5. Validate Docker Compose isolation manifest
docker compose -f infra/compose.dev.yml config
```

---

## Documentation Index

- **Architecture & Versions:** [`docs/architecture.md`](docs/architecture.md)
- **Threat Model & Security Controls:** [`docs/threat-model.md`](docs/threat-model.md)
- **Safe Pilot Deployment & Rollback Runbook:** [`docs/runbook.md`](docs/runbook.md)
- **Actual Test Execution Report:** [`docs/test-report.md`](docs/test-report.md)
- **GO / NO-GO Checklist:** [`docs/go-no-go.md`](docs/go-no-go.md)
- **OpenAPI 3.1 Specification:** [`contracts/openapi.yaml`](contracts/openapi.yaml)
- **Manifest JSON Schema:** [`contracts/manifest.schema.json`](contracts/manifest.schema.json)
