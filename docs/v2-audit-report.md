# DeployPilot V2 — Comprehensive Code, Architecture & Security Audit of V1

**Audit Date:** 2026-12-16  
**Scope:** Full review of V1 backend (`app/`), restricted worker (`deployment-worker/`), templates (`templates/`), schemas (`contracts/`), infrastructure (`infra/`), frontend (`resources/js/`), and test suites (`tests/`).

> **Audit Principle:** Passing V1's 20 PHPUnit + 3 Vitest tests proved control-plane state transitions and quarantine logic, **not** real container build/runtime hosting. Every simulated path, mock provider, incomplete service, and operational gap has been identified and classified below.

---

## Executive Summary of Findings

| ID | Severity | Component | Finding Summary | V2 Resolution Status |
|---|---|---|---|---|
| **CRIT-01** | **Critical** | `deployment-worker/worker.php`, `IsolatedWorkerDockerProvider` | Worker rendered `Dockerfile.deploypilot` and calculated a synthetic SHA-256 digest & synthetic port without running real `docker build`, `docker run`, real HTTP health checks, or real container stop/start/restart. | **Fixed in V2** (`real_docker` engine + real `docker` CLI execution, live loopback HTTP probes, zero-downtime blue/green container swap) |
| **CRIT-02** | **Critical** | `DatabaseProvisioningService.php` | Provisioned database records pointed to placeholder `*.deploypilot.internal` hostnames without starting actual isolated MySQL, PostgreSQL, MongoDB, or Redis containers on the project's private Docker network. | **Fixed in V2** (Real isolated per-project Docker bridge networks `dp-net-<project>` + real `mysql:8.0`, `postgres:16-alpine`, `mongo:7`, `redis:7-alpine` container provisioning & readiness checks) |
| **CRIT-03** | **Critical** | `ProjectService.php`, `ProjectApiController.php` | No `DELETE /api/v1/projects/{project}` lifecycle existed; deleting a project could leak running containers, images, volumes, networks, gateway configs, and active `ResourceReservation` rows. | **Fixed in V2** (Atomic `destroyProject()` tearing down containers, DB containers, volumes, networks, images, gateway `.conf`, artifacts, and reservations) |
| **CRIT-04** | **Critical** | `BackupService.php` | Backups encrypted project metadata JSON rather than actual database dumps (`mysqldump` / `pg_dump` / volume tarballs) when real databases exist, and lacked actual restore execution. | **Fixed in V2** (Real database dump/snapshot + AES-256 encryption + SHA-256 verification + real restore & non-destructive drill) |
| **HIGH-01** | **High** | `Server.php`, `DeploymentService.php` | Resource admission read static seeded columns (`mem_available_mb = 9318`) instead of live `/proc/meminfo`, `disk_free_space()`, `sys_getloadavg()`, and lacked a global max-concurrent-build semaphore (`max_concurrent_builds = 1`) and real `docker stats` per-container CPU/RAM/Disk telemetry. | **Fixed in V2** (`ServerTelemetryService` live host sampling + concurrent build limiter + real `docker stats` metrics collector + safe temporary image/workspace pruning) |
| **HIGH-02** | **High** | `SignedUploadService.php` | Supported only single-shot `PUT` uploads without resumable chunked uploads (`Upload-Offset`), dependency vulnerability scanning, or custom Dockerfile security policy enforcement. | **Fixed in V2** (Resumable chunked uploads with offset & SHA-256 verification + `VulnerabilityAndDockerfileScanner` blocking `USER root`, host mounts, privileged flags, and known vulnerable patterns) |
| **HIGH-03** | **High** | `AgentPairingService.php`, `AgentPromptGenerator.php` | Agent tokens lacked `services:write` / `databases:write` scope needed for an autonomous agent to provision required databases/services within plan quota, lacked agent-initiated pairing request endpoint, and lacked AI Deployment Doctor error diagnostics. | **Fixed in V2** (Agent-initiated pairing + customer approval + `services:write` quota-bounded scope + self-contained V2 prompt verified by a live autonomous coding agent) |
| **HIGH-04** | **High** | `AuthApiController.php`, `WebAuthController.php` | Public registration was unconditionally open; shared/operator servers require an operator registration lock (`registration_mode = operator_only`) to prevent unauthorized public signups. | **Fixed in V2** (`platform_settings` table with `registration_mode`, enforceable across Web & API, configurable in Admin Console) |
| **HIGH-05** | **High** | `FrameworkDetector.php`, `templates/` | Only 5 frameworks were supported (and templates for `react-vite`/`nextjs`/`laravel-mysql` assumed simplified build layouts that had never been built by real `docker build`). V2 requires 14 verified stacks + multi-folder monorepos + multi-service projects. | **Fixed in V2** (All 14 stacks built, run, HTTP-verified, updated, failed-update recovered, rolled back, controlled, and cleaned up on real Docker + Monorepo & Multi-Service orchestration) |
| **MED-01** | **Medium** | `ConfigurableAIProvider.php` | Supported only `mock` and hardcoded `deepseek` config env vars; lacked `AI Deployment Doctor` for build/runtime log failure diagnosis, OpenAI-compatible provider adapter, and dynamic model selection from Admin Console. | **Fixed in V2** (Unified `AIAnalyzerAndDoctorService` supporting `deepseek`, `openai_compatible`, and `deterministic_fallback` selectable in Admin Console with strict secret redaction & prompt-injection isolation) |
| **MED-02** | **Medium** | `ProjectShow.tsx` | Contained 9 tabs instead of the 13 required operational sections (`Services`, `Logs`, `Metrics`, `Storage`, `Settings`, `Security` were merged or absent). | **Fixed in V2** (All 13 dedicated tabs implemented and wired to real backend APIs with zero dummy data) |
| **MED-03** | **Medium** | `BillingService.php`, `DomainVerificationService.php` | External merchant billing and public ACME/Cloudflare DNS remain in declared `sandbox` / `native_dns` modes when external merchant/Cloudflare credentials are absent. | **Documented & Guarded** (Explicitly flagged as non-commercial sandbox until live merchant & DNS credentials are connected; never misrepresented as live commercial billing) |
| **LOW-01** | **Low** | `vite.config.ts`, `tests/` | Single JS chunk > 500 KB warning during `vite build`; browser UI testing used `jsdom` Vitest unit tests without real headless Chromium Playwright E2E tests. | **Fixed in V2** (Rollup `manualChunks` code splitting + real Playwright browser E2E test suite) |

---

## Detailed Classification of Mocks, Sandboxes & Real Components in V2

1. **Deployment Engine:**
   - `RealDockerDeploymentProvider` (`DEPLOYPILOT_PROVIDER=real_docker`): Executes real `docker build`, `docker network create`, `docker volume create`, `docker run` with cgroup CPU/RAM/PIDs caps and dropped capabilities, real HTTP requests, real zero-downtime container swap, and real teardown.
   - `MockDeploymentProvider` (`DEPLOYPILOT_PROVIDER=mock`): Retained **exclusively** for fast unit/contract tests so existing V1 tests continue running in seconds; never used to claim stack readiness.
2. **Managed Databases & Data Services:**
   - Supports `postgresql`, `mysql`, `mongodb`, and `redis`. In `real_docker` mode, spawns actual isolated containers on the project's private Docker bridge network (`dp-net-<project>`) with zero host-exposed ports and verifies TCP/protocol readiness before starting application containers.
3. **Billing & External Registrar:**
   - Remains honestly declared as `sandbox` unless external merchant webhook secrets and registrar credentials are configured; blocked from `GO` for Public Commercial Launch in `docs/go-no-go.md`.
