# DeployPilot — Architecture & Stack Decisions

**Status:** Standalone Local MVP Implementation (v1.0)  
**Scope:** Local Control Plane + Restricted Separate Deployment Worker + Sandbox External Adapters (Zero Production SSH / External Mutation)

---

## 1. Pinned Stack & Dependency Versions

All versions below were selected as stable, actively supported releases and verified locally during execution:

| Layer | Technology | Pinned / Verified Version | Rationale |
|---|---|---|---|
| Runtime (Backend) | PHP CLI / FPM | `8.3.6` (`pdo_pgsql`, `pgsql`, `redis`, `zip`, `intl`, `bcmath`, `sodium`) | Active security/bugfix support, strong typing, native `ZipArchive` Unix external attribute inspection. |
| Web & API Framework | Laravel Framework | `^12.0` (`v12.x`) | Native health routing, typed exception pipelines, robust queue locks, `Crypt` AES-256-GCM/CBC encryption, rate limiting. |
| Queue & Supervisor | Laravel Horizon + Redis | `laravel/horizon ^5.52` + `redis:7-alpine` | Isolated queue supervision (`deployments` queue), deterministic retries (`tries=2`, `timeout=300s`). |
| Database | PostgreSQL | `postgres:16-alpine` (libpq `16.16`) | Native `uuid`, `jsonb`, transactional `SELECT ... FOR UPDATE` row locks for quota, pairing exchange, and webhook idempotency. |
| Object Storage | S3-Compatible / Flysystem | `league/flysystem-aws-s3-v3 ^3.35` + MinIO (`compose.dev.yml`) / Local Signed Disk | Short-lived HMAC/presigned PUT URLs separating mutable `quarantine/` uploads from immutable `artifacts/`. |
| Schema Enforcement | JSON Schema Validator | `justinrainbow/json-schema ^6.16` | Enforces `contracts/manifest.schema.json` Draft-07 allowlists on `deploypilot.json`. |
| Frontend & Bridge | React + TypeScript + Tailwind + Inertia | `react ^19.2.5`, `typescript ^5.9.3`, `tailwindcss ^4.0.0`, `vite ^7.3.8`, `inertiajs/inertia-laravel ^3.8`, `@inertiajs/react ^2.3.19` | Single-deploy monolith ergonomics per Spec §4 with native RTL (`ar`) / LTR (`en`) switching and zero CORS complexity. |
| Frontend Testing | Vitest + Testing Library | `vitest ^4.1.0` (`v5.x` runner), `@testing-library/react ^16.3.2`, `jsdom` | Fast deterministic UI verification alongside PHPUnit 11.5 PostgreSQL integration suites. |

---

## 2. High-Level Component Boundaries

```
┌────────────────────────────────────────────────────────────────────────────┐
│                        Customer Browser / AI Coding Agent                  │
└───────────────────┬───────────────────────────────────────┬────────────────┘
                    │ HTTPS (Inertia UI /dp_usr_* Bearer)   │ HTTPS (/api/v1 + dp_agt_* Scoped Token)
                    ▼                                       ▼
┌────────────────────────────────────────────────────────────────────────────┐
│             Control Plane (Laravel 12 — Non-Root, NO docker.sock)          │
│  • Identity, RBAC & Tenant Scoping (ProjectAccessGuard / ProjectPolicy)    │
│  • Agent Pairing & Opaque SHA-256 Scoped Tokens (AgentPairingService)      │
│  • Signed Upload & Non-Extracting ZIP Quarantine (ZipQuarantineValidator)  │
│  • Zero-Execution Framework Detector & Manifest Schema Validator           │
│  • Unified Deployment State Machine (12 Core States + Failure/Rollback)    │
│  • SecretRedactor, Encrypted Secrets, Signed Idempotent Billing Webhooks   │
└─────────┬─────────────────────────┬───────────────────────────┬────────────┘
          │                         │                           │
          ▼                         ▼                           ▼
┌──────────────────┐     ┌─────────────────────┐     ┌───────────────────────┐
│ PostgreSQL 16    │     │ Redis 7 / Horizon   │     │ Private Object Store  │
│ (25 Domain Tbls) │     │ (deployments queue) │     │ quarantine/ artifacts/│
└──────────────────┘     └──────────┬──────────┘     └───────────────────────┘
                                    │ HMAC-SHA256 Signed Structured JSON IPC
                                    │ (Zero arbitrary shell, strict allowlists)
                                    ▼
┌────────────────────────────────────────────────────────────────────────────┐
│         Restricted Separate Worker (deployment-worker/worker.php)          │
│  • Runs isolated from web container (UID 65532, cap_drop=ALL, read-only)   │
│  • Safely extracts validated immutable Artifact into 0700 ephemeral dir    │
│  • Overwrites any user Dockerfile with templates/{framework}/Dockerfile.tpl│
│  • Pins release images by sha256:... digest (never :latest)                │
│  • Verifies candidate health probe BEFORE atomic Nginx upstream swap       │
└────────────────────────────────────────────────────────────────────────────┘
```

---

## 3. Single Deployment Engine Selection Rationale (MockProvider + IsolatedWorkerDockerProvider)

Per `DeployPilot-Project-Spec.md` §4:
> *"`DeploymentProvider` interface: `MockProvider` للاختبارات، `CoolifyProvider` اختياري (إنشاء تطبيق من صورة جاهزة)، أو `DockerProvider` داخلي محدود على عامل منفصل. لا تنفذ كلا المحركين في MVP. يختار الفريق واحدًا بعد اختبار التوافق. Coolify ليس شرطًا لإطلاق المنتج."*

### Official Coolify API Evaluation
We reviewed the official Coolify API documentation cited in the specification:
1. **Create Application from Docker Image** (`POST /api/v1/applications/dockerimage` — `https://coolify.io/docs/api/endpoints/applications/create-dockerimage-application`): expects an already-built registry image (`docker_registry_image_name`, `docker_registry_image_tag`, `ports_exposes`, `project_uuid`, `server_uuid`, `environment_name`), meaning DeployPilot still has to run its own isolated image builder and artifact quarantine pipeline first.
2. **Custom Proxy (`None`) Mode** (`https://coolify.io/docs/core/networking/proxy/custom/overview`): when an existing host Nginx owns ports `80/443` (as on the target Ubuntu 24.04 server with 30 existing containers), Coolify's Traefik/Caddy proxy must be disabled (`Custom (None)`), making reverse-proxy upstream routing, TLS verification, and zero-downtime cutover 100% DeployPilot's responsibility anyway.
3. **Resource Overhead on Target Dev Server**: The target dev server has `11 GiB` total RAM (`9.1 GiB` available snapshot, no Swap) and requires keeping `>= 3 GiB` free for 30 existing containers. Running Coolify's own Postgres, Redis, Soketi, and PHP worker stack alongside DeployPilot's control plane consumes unnecessary memory budget.

### Decision
We implemented:
1. `MockDeploymentProvider`: fast deterministic provider for unit/feature tests and failure-injection tests.
2. `IsolatedWorkerDockerProvider` + `deployment-worker/worker.php`: **the single selected MVP deployment engine**, communicating over HMAC-SHA256 authenticated structured IPC without mounting `/var/run/docker.sock` in the web container, rendering approved `templates/{framework}/Dockerfile.tpl` templates, pinning `sha256` digests, verifying health checks before promotion, and atomically managing Nginx loopback upstream configs (`templates/nginx-upstream.conf.tpl`) with `.bak` rollback.

---

## 4. Unified Dual-Path Pipeline

Both **Path 1 (Agent Deploy)** and **Path 2 (Customer ZIP Deploy)** converge at the exact same domain boundary:
1. `POST /api/v1/projects/{project}/uploads` → short-lived signed PUT URL.
2. `POST /api/v1/uploads/{upload}/complete` → `ZipQuarantineValidator` inspects central directory without extraction → locks immutable `Artifact` (`sha256_digest`, `size_bytes`, `uncompressed_bytes`, `file_count`).
3. `POST /api/v1/projects/{project}/analyses` → deterministic `FrameworkDetector` + `ManifestValidator` (+ optional redacted `ConfigurableAIProvider`) → `NEEDS_CONFIGURATION` or `READY`.
4. `POST /api/v1/projects/{project}/deployments` → transactional lock per project + `idempotency_key` + active subscription check + server capacity admission check (`MemAvailable >= 3072 MiB`, `DiskFree >= 25 GB`, `Load <= 4.50`) + Laravel DB migration approval/backup check → `ExecuteDeploymentJob` → `LIVE` (or `FAILED` while keeping previous `LIVE` release active).

---

## 5. External Integrations & Explicit Sandbox Adapters

Because external merchant accounts, Cloudflare zone tokens, registrar reseller credentials, and DeepSeek API keys are not provisioned in this local build task:
- **Billing (`BillingService`)**: Runs in declared `sandbox` mode with real timestamped HMAC-SHA256 webhook verification (`POST /api/v1/billing/webhooks/{provider}`) and `payment_events` unique idempotency. Never activates on client redirect.
- **DNS (`ConfigurableDnsTxtResolver`)**: Runs in declared `sandbox` mode (with `native_dns` switch ready via `DEPLOYPILOT_DNS_MODE=native_dns` using `dns_get_record(..., DNS_TXT)`). Domain purchasing via OpenSRS/reseller is deferred past MVP per spec §2/§4.
- **AI Advisor (`ConfigurableAIProvider`)**: Runs in declared `mock` mode by default (with `deepseek` HTTP JSON-schema adapter implemented behind `DEPLOYPILOT_AI_PROVIDER=deepseek` + `DEEPSEEK_API_KEY`). AI output is strictly validated against a 3-field JSON allowlist and can never execute commands or generate Nginx/Docker configs.
