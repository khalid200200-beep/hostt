# DeployPilot — Threat Model & Security Controls

**Methodology:** STRIDE + Multi-Tenant Hosting Abuse Cases  
**Security Posture:** Defense-in-depth for local/pilot control plane; **strict NO-GO** for untrusted third-party code execution on shared hosts until dedicated VM/microVM runtime isolation is deployed.

---

## 1. Trust Boundaries

1. **TB-1: Public Internet / Customer Browser & AI Coding Agent ↔ Control Plane (`/api/v1` & Web)**
   - Untrusted HTTP inputs, untrusted ZIP archives, untrusted `deploypilot.json` manifests, untrusted AI agent requests.
2. **TB-2: Control Plane (Laravel Web/Horizon) ↔ Restricted Deployment Worker (`deployment-worker/worker.php`)**
   - Web process runs as unprivileged UID `65532` and **never** mounts `/var/run/docker.sock`. Crossing TB-2 requires HMAC-SHA256 signature (`DEPLOYPILOT_WORKER_HMAC_SECRET`) over a schema-constrained JSON operation (`deploy_candidate`, `activate_routing`, `control_runtime`).
3. **TB-3: Ephemeral Build / Candidate Container ↔ Host OS & Other Tenants**
   - Highest-risk boundary (`npm install`, `npm run build`, and application runtime execute user code). Notice: Docker containers sharing a Linux kernel with 30 existing production containers are **not** a sufficient security boundary against kernel/container-escape exploits from malicious third-party customers.

---

## 2. Threat Matrix & Implemented Mitigations

| Threat / Abuse Case | Category | Implemented Control | Verification Test |
|---|---|---|---|
| **Zip Slip (`../../etc/passwd`) & Absolute Paths** | Tampering / EoP | `ZipQuarantineValidator` inspects every central directory entry via `ZipArchive::RDONLY` *before* any extraction; `worker.php` re-verifies every path during ephemeral extraction. | `Phase2ZipQuarantineAndDetectorGateTest` |
| **Symbolic Links & Device Nodes in ZIP** | Information Disclosure / EoP | Inspects Unix external attributes (`($attr >> 16) & 0170000`) and rejects symlinks (`0120000`), block/char devices, FIFOs, and sockets. | `Phase2ZipQuarantineAndDetectorGateTest` |
| **Zip Bombs & Resource Exhaustion** | Denial of Service | Enforces max compressed bytes (`50 MiB`), max cumulative uncompressed bytes (`250 MiB`), single-file cap (`25 MiB`), file count cap (`5,000`), compression ratio threshold (`100:1`), and wall-clock timeout (`10s`). | `Phase2ZipQuarantineAndDetectorGateTest` |
| **Nested Archives & Leaked `.env` / Private Keys** | Information Disclosure | Rejects nested archives (`.zip`, `.tar.gz`, `.phar`, etc.), `.git/`, `node_modules/`, `.env` files, and source files containing PEM private keys or live API tokens (`sk_live_`, `ghp_`, `AKIA...`). | `Phase2ZipQuarantineAndDetectorGateTest` |
| **Manifest Command / Privilege Injection** | Elevation of Privilege | `contracts/manifest.schema.json` enforces `additionalProperties: false` and strict enums for `framework`, `runtime`, `build_profile`, `start_profile`. Worker overwrites any archive `Dockerfile` with `templates/{framework}/Dockerfile.tpl`. | `Phase2ZipQuarantineAndDetectorGateTest` |
| **Permanent Keys in Agent Prompts / Token Leakage** | Spoofing / Info Disclosure | `AgentPromptGenerator` never outputs bearer tokens. Pairing codes (`dp_pair_*`) expire in 15m, require human dashboard approval, allow **single-use** exchange, and store only SHA-256 hashes. Replay attempts immediately revoke all session tokens! | `Phase3AgentDeployAndScopeGateTest` |
| **Cross-Tenant & Sibling-Project Access** | Elevation of Privilege | `ProjectAccessGuard` resolves tenant strictly from authenticated membership (ignoring client `tenant_id`), and locks `dp_agt_*` tokens to `(tenant_id, project_id, scopes)`. Agents cannot read/write secrets, create projects, or touch billing. | `Phase1FoundationGateTest`, `Phase3AgentDeployAndScopeGateTest` |
| **SSRF & Internal Port Scanning** | Information Disclosure | `UrlSafetyValidator` blocks IP literals, `localhost`, `.local`/`.internal`, private/link-local ranges (`169.254.169.254`), non-relative `health_path` values, and reserved ports (`22, 80, 443, 3306, 5432, 6379, 18080`). | `SecretRedactorAndUrlSafetyTest` |
| **Secret Leakage in Logs, Audit Trail, or AI Prompts** | Information Disclosure | `EnvironmentVariable` values are encrypted with `Crypt` (`APP_KEY` outside DB), never echoed in `PUT` responses, hidden on Eloquent serialization, and scrubbed dynamically via `SecretRedactor` across deployment logs, admin audit logs, and AI prompts. | `Phase4DeploymentAndWorkerGateTest`, `Phase5CommercialDomainsBackupsAdminGateTest` |
| **AI Prompt Injection from Customer Files** | Tampering / EoP | `ConfigurableAIProvider` sends only sanitized structural counts (never raw source text or filenames), validates AI output against a strict 3-field text JSON allowlist, and never passes AI output to shells or Nginx configs. | `Phase2ZipQuarantineAndDetectorGateTest` |
| **Forged Payment Redirects & Webhook Replay** | Tampering / Repudiation | Checkout never activates subscriptions on redirect. `/api/v1/billing/webhooks/{provider}` verifies `X-Webhook-Timestamp` (±300s) + HMAC-SHA256 signature and deduplicates via unique `(provider, event_id)` + locked invoice state. | `Phase5CommercialDomainsBackupsAdminGateTest` |
| **Destructive DB Rollbacks / Unbacked Migrations** | Data Loss | Rollback restores verified `sha256` application images without running `down` migrations and requires explicit user acknowledgement. Live updates with Laravel migrations require explicit approval + verified backup within 24h. | `DualPathParityAndLaravelMigrationPolicyTest` |

---

## 3. Residual Risks & Mandatory Pre-Launch Controls

1. **Malicious Build Scripts (`npm ci` / `composer` post-install) & Untrusted Runtime Code**:
   - Even with non-root UID `65532`, `--cap-drop=ALL`, `--security-opt=no-new-privileges`, and read-only rootfs, standard Docker shares the host kernel.
   - **Mandatory Control before Public Launch**: Execute customer builds inside ephemeral single-use VMs or microVMs (Firecracker / Kata Containers / gVisor) on a dedicated worker host physically/virtually separate from the control plane and separate from the user's existing 30-container server, with strict egress firewalling (blocking `169.254.169.254`, RFC1918 private subnets, and outbound port 25 SMTP).
2. **Cryptomining / Outbound DDoS / Phishing Hosting**:
   - Requires verified identity/payment method before dynamic runtime activation, strict cgroup CPU quotas, egress bandwidth metering, and automated abuse suspension hooks (`AdminApiController::toggleTenantSuspension`).
