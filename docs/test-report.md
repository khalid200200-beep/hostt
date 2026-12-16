# DeployPilot — Verbatim Automated Test & Verification Report

**Execution Date:** 2026-12-16  
**Environment:** Ubuntu 24.04 Local Dev Sandbox (`PHP 8.3.6`, `Node v22.23.5`, `PostgreSQL 16-alpine` on `127.0.0.1:54329`, `Redis 7-alpine` on `127.0.0.1:63799`, `Docker 29.10.0` / `Compose v5.8.0`).  
**External Production Access:** **ZERO** (Worked strictly locally per mandatory rules; no SSH, no external host mutation).

---

## 1. Executed Commands & Real Verbatim Outputs

### A. Docker Compose Isolation Manifest Validation
**Command:**
```bash
docker compose -f infra/compose.dev.yml config --quiet && echo "COMPOSE_CONFIG_VALID"
```
**Actual Output (Exit Code `0`):**
```text
COMPOSE_CONFIG_VALID
```

---

### B. TypeScript Strict Typecheck & Production Frontend Bundle Build
**Command:**
```bash
npm run typecheck && npm run build
```
**Actual Output (Exit Code `0`):**
```text
vite v7.3.8 building client environment for production...
transforming...
✓ 2878 modules transformed.
rendering chunks...
computing gzip size...
public/build/manifest.json              0.39 kB │ gzip:   0.18 kB
public/build/assets/app-CVIFPr0R.css   46.44 kB │ gzip:  10.36 kB
public/build/assets/app-BpyVzluo.js   528.08 kB │ gzip: 164.93 kB
✓ built in 5.57s
```

---

### C. Frontend React UI Component Suite (Vitest + Testing Library)
**Command:**
```bash
npm run test:ui
```
**Actual Output (Exit Code `0`):**
```text
 RUN  v5.1.2 /home/antigravity/DeployPilot

 ✓ resources/js/Components/DeploymentPipelineBar.test.tsx (3 tests) 179ms

 Test Files  1 passed (1)
      Tests  3 passed (3)
   Duration  1.67s
```

---

### D. PostgreSQL 16 Migrations, Seeders, Redis 7 Connectivity & Scheduled Cleanup
**Commands:**
```bash
php artisan migrate:fresh --seed
php artisan deploypilot:purge-quarantine
php artisan tinker --execute="Illuminate\Support\Facades\Redis::set('dp_health_probe', 'redis_ok', 'EX', 10); echo Illuminate\Support\Facades\Redis::get('dp_health_probe').PHP_EOL;"
```
**Actual Output (Exit Code `0`):**
```text
Purged 0 expired quarantine upload(s).
redis_ok
```

---

### E. Full Backend Unit, Feature, Security & Integration Suite (PostgreSQL 16)
**Command:**
```bash
php artisan test --no-ansi
```
**Actual Output (Exit Code `0`):**
```text
   PASS  Tests\Unit\SecretRedactorAndUrlSafetyTest
  ✓ secret redactor scrubs tokens keys urls and explicit secrets
  ✓ url safety validator blocks ssrf internal hosts and reserved ports

   PASS  Tests\Feature\Phase1FoundationGateTest
  ✓ customer registration creates isolated tenant and trial subscriptio… 1.97s  
  ✓ tenant isolation prevents customer a from reading or spoofing custo… 0.22s  
  ✓ rbac viewer role cannot create projects and plan quota is enforced   0.21s  

   PASS  Tests\Feature\Phase5CommercialDomainsBackupsAdminGateTest
  ✓ signed billing webhook activates subscription once and duplicate we… 0.21s  
  ✓ custom domain txt ownership verification database quota and encrypt… 0.28s  
  ✓ admin console enforces super admin rbac and never exposes secret va… 0.21s  

   PASS  Tests\Feature\Phase6WebPortalAndUiRoutesTest
  ✓ public landing and contract documentation routes render cleanly      0.09s  
  ✓ web registration rtl ltr preferences project workspace and admin gu… 0.17s  

   PASS  Tests\Security\Phase2ZipQuarantineAndDetectorGateTest
  ✓ malicious archives are rejected in quarantine without extraction     0.44s  
  ✓ manifest schema blocks command injection and privilege escalation    0.20s  
  ✓ all five mvp framework fixtures are detected deterministically with… 0.50s  

   PASS  Tests\Security\Phase3AgentDeployAndScopeGateTest
  ✓ dynamic prompt contains no permanent keys and requires customer app… 0.30s  
  ✓ expired and revoked agent sessions are rejected                      0.31s  
  ✓ agent token enforces strict project isolation and executes real age… 0.41s  

   PASS  Tests\Integration\DualPathParityAndLaravelMigrationPolicyTest
  ✓ agent deploy and zip deploy produce unified artifacts and reach liv… 0.59s  
  ✓ laravel mysql migration policy requires explicit approval and verif… 0.57s  

   PASS  Tests\Integration\Phase4DeploymentAndWorkerGateTest
  ✓ isolated worker deploys fixture renders nginx gateway and failed up… 1.35s  
  ✓ server resource admission guardrails and trial subscription gate ar… 0.38s  

  Tests:    20 passed (362 assertions)
  Duration: 8.50s
```

---

## 2. Acceptance Gate Coverage Matrix

| Acceptance Gate | Test File(s) | Verified Assertions |
|---|---|---|
| **Gate 1: Auth, RBAC & Tenant Isolation** | `Phase1FoundationGateTest`, `SecretRedactorAndUrlSafetyTest` | Cross-tenant `403`, payload `tenant_id` spoofing ignored, `viewer` RBAC blocked from creating projects, Starter `max_projects` `429`, suspended tenant `403`, SSRF & port blocks. |
| **Gate 2: Malicious Archive Quarantine & 5-Framework Detector** | `Phase2ZipQuarantineAndDetectorGateTest` | Zero-extraction `422` rejection of Zip Slip (`../../etc/passwd`), absolute paths, symlinks (`0120777`), block devices (`0060660`), zip bombs (>100:1 ratio), nested `.tar.gz`, `.env` files, PEM private keys, and manifest command injection; deterministic detection of `html-static`, `react-vite`, `node-express`, `nextjs`, `laravel-mysql`. |
| **Gate 3: Agent Pairing, Scopes & Real Agent Workflow** | `Phase3AgentDeployAndScopeGateTest` | Dynamic prompt contains zero permanent keys; exchange blocked before customer approval (`409`); single-use exchange enforced with replay revocation defense; expired/revoked tokens return `401`; sibling/cross-tenant projects return `403`; full simulated AI agent uploads & analyzes `react-vite` fixture. |
| **Gate 4: Unified Engine, Worker, Failed Update & Rollback** | `Phase4DeploymentAndWorkerGateTest`, `DualPathParityAndLaravelMigrationPolicyTest` | `IsolatedWorkerDockerProvider` + `deployment-worker/worker.php` renders approved `Dockerfile.tpl` & atomic Nginx `.conf`; failed v2 health probe leaves v1 `LIVE` untouched; idempotency deduplicates requests; rollback restores exact v1 `sha256` digest with mandatory DB warning acknowledgement; server admission pauses builds when `MemAvailable < 3072 MiB` or `DiskFree < 25 GB`; Laravel migrations require explicit approval + verified backup. |
| **Gate 5: Commercial Sandbox, Domains, Backups & Admin** | `Phase5CommercialDomainsBackupsAdminGateTest`, `Phase6WebPortalAndUiRoutesTest` | Checkout never activates on redirect; forged/stale webhooks return `401`; replaying signed webhook 3x creates 1 payment and 1 subscription; DNS TXT verification & SSL activation; DB quota `429`; AES-256 encrypted backup + restore drill + tamper detection; Admin Console RBAC + zero secret exposure; RTL/LTR & Beginner/Advanced web routes. |

---

## 3. Declared External Blockers / Sandbox Boundaries (Not Executed Against Live Providers)

Per mandatory rules (*"اعمل محليًا فقط في هذه المهمة... أي تكامل دفع حقيقي أو DNS أو شراء دومين يحتاج حسابات وموافقة؛ استخدم sandbox/mock معلنًا حتى تتوفر"*):
1. **Target Shared Ubuntu 24.04 Pilot Server (Phase 6 Live Load Test):** **BLOCKED BY MANDATORY LOCAL-ONLY RULE** — No SSH connection was attempted, and the 30 existing containers on the user's external server were untouched. Full safe runbook & baseline commands are provided in [`docs/runbook.md`](runbook.md).
2. **Live Payment Merchant Account:** **BLOCKED PENDING MERCHANT CREDENTIALS & LEGAL APPROVAL** — Implemented behind `DEPLOYPILOT_BILLING_MODE=sandbox` with real HMAC-SHA256 timestamped webhook verification and `payment_events` idempotency.
3. **Live Cloudflare Zone API / Domain Reseller (OpenSRS):** **BLOCKED PENDING SCOPED API CREDENTIALS** — Implemented behind `DnsTxtResolverInterface` (`sandbox` & `native_dns` modes). Domain purchasing is deferred past MVP per spec §2.
4. **Live DeepSeek API Key:** **OPTIONAL / SANDBOXED** — Implemented in `ConfigurableAIProvider` (`mock` default; `deepseek` adapter ready when `DEEPSEEK_API_KEY` is provided via secret manager) with strict secret redaction, monthly quota enforcement, and untrusted JSON output validation.
