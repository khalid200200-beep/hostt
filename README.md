# DeployPilot V2 — منصة الاستضافة الذكية العالمية لمبرمجي الذكاء الاصطناعي

**DeployPilot V2** منصة استضافة ونشر ذكية ثنائية اللغة (**العربية RTL / الإنجليزية LTR**) مصممة خصيصًا للمطورين الذين يبنون مشاريعهم بالذكاء الاصطناعي، عبر مسارين موحدين ينتجان نفس الحزمة المختومة (`Immutable SHA-256 Artifact`) ويعملان على محرك نشر Docker حقيقي معزول:

1. **النشر بالتلقينة (`Agent Deploy`)**: مولد تلقينة ديناميكية خالٍ تمامًا من كلمات مرور السيرفر أو المفاتيح الدائمة، يمكّن أي وكيل برمجي متوافق من قراءة عقد `OpenAPI 3.1`، وطلب اقتران آمن لمرة واحدة بموافقة العميل، وإنشاء قواعد البيانات والخدمات ضمن الحصة، ورفع المشروع ونشره ومتابعة السجلات وتشخيص الأخطاء عبر **AI Deployment Doctor** وإصلاحها وتحديث المشروع مستقبلًا.
2. **النشر عبر حزمة مضغوطة (`Resumable ZIP Deploy`)**: رفع مجزأ قابل للاستئناف (`Chunked Resumable Upload`) بحساب `SHA-256` في المتصفح والخادم، وحجر أمني يفحص البنية دون استخراج أو تشغيل أي كود (منع Zip Bomb / Zip Slip / Symlinks / الأسرار المسربة / `docker-compose.yml` غير المقيد / خطافات التثبيت الخبيثة / ثغرات الاعتماديات)، واكتشاف المشاريع متعددة المجلدات (`Monorepos`) وعرض خطة النشر قبل التنفيذ.

---

## التقنيات الـ 14 والخدمات المتعددة المختبرة فعليًا على Docker (`14/14` + `Full-Stack Multi-Service`)

تم اختبار كل تقنية فعليًا عبر محرك [`RealDockerDeploymentProvider`](file:///home/antigravity/DeployPilot/app/Infrastructure/Providers/RealDockerDeploymentProvider.php) وعامل [`deployment-worker/worker.php`](file:///home/antigravity/DeployPilot/deployment-worker/worker.php) عبر **15 خطوة كاملة** (من الرفع واكتشاف التقنية وبناء الصورة وتشغيل الحاوية بدون `root` والاتصال بقاعدة البيانات والتحديث الأزرق/الأخضر بدون توقف والتراجع `Rollback` والإيقاف والتشغيل وحتى الحذف الآمن للمشروع وتنظيف موارده):

- **واجهات الويب وتطبيقات SPA / SSR**: `HTML/CSS/JS`، `React/Vite`، `Vue.js 3`، `Angular 18`، `Next.js 14 SSR`.
- **تطبيقات الخادم وقواعد البيانات**: `Node.js/Express`، `Laravel 11 + MySQL 8.0`، `WordPress 6.7 + MySQL 8.0`، `Python/FastAPI`، `Python/Django 5.1`، `Go 1.24`، `ASP.NET Core 8.0`، `Java 21 / Spring Boot 3.3`، وتطبيقات `Custom Dockerfile` المحكومة بسياسة أمنية صارمة.
- **المشاريع المتكاملة متعددة الخدمات (`Full-Stack Multi-Service`)**: `Frontend` + `Backend` + `API` + `WebSocket` + `Worker` + `Scheduler` + `PostgreSQL 16` + `MongoDB 7` + `Redis 7` + `Persistent Storage` على شبكة جسر معزولة لكل مشروع (`dp-net-<project>`).

---

## المعمارية والأقسام الرئيسية

- **لوحة إدارة المشروع (13 قسمًا حقيقيًا في [`ProjectShow.tsx`](file:///home/antigravity/DeployPilot/resources/js/Pages/ProjectShow.tsx))**: `Overview`، `Deployments`، `Services`، `Domains`، `Databases`، `Environment Variables`، `Logs`، `Metrics`، `Storage`، `Backups`، `Settings`، `Agent Deploy`، `Security`.
- **الذكاء الاصطناعي الموحد ([`ConfigurableAIProvider.php`](file:///home/antigravity/DeployPilot/app/Infrastructure/AI/ConfigurableAIProvider.php))**: يضم **AI Project Analyzer** و**AI Deployment Doctor** مع دعم `DeepSeek` وواجهات `OpenAI-compatible` واختيار النموذج من لوحة المدير، وتنقيح الأسرار قبل الإرسال، وتحييد `Prompt Injection`، ومنع أي تنفيذ أوامر أو وصول عابر للمستأجرين.
- **إدارة الموارد وحماية السيرفرات المشتركة ([`ServerTelemetryService.php`](file:///home/antigravity/DeployPilot/app/Domain/Deployments/ServerTelemetryService.php))**: قياس حي لـ CPU وRAM والتخزين عبر `docker stats` و`/proc/meminfo`، فرض حدود الباقة (`--memory`, `--cpus`, `--pids-limit`, `--cap-drop=ALL`)، قفل البناء المتزامن (`max_concurrent_builds = 1`)، إيقاف قبول البناء عند انخفاض الموارد (`< 3 GiB RAM` أو `< 25 GB Disk`)، وتنظيف آمن مقيد بالوسوم فقط.

---

## التشغيل السريع والوثائق المرجعية

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm install && npm run build

# تشغيل المنصة محليًا مع محرك Docker الفعلي
PHP_CLI_SERVER_WORKERS=6 php artisan serve --host=127.0.0.1 --port=18080
php artisan queue:work redis --queue=deployments,default --tries=1 --timeout=480 --sleep=1
```

### الوثائق والتقارير الهندسية
- **التقرير الهندسي النهائي ونتائج الـ 14 تقنية المقيسة:** [`docs/v2-final-report.md`](file:///home/antigravity/DeployPilot/docs/v2-final-report.md)
- **سجل الأدلة الرقمي لنتائج Docker الفعلية:** [`docs/v2-real-docker-evidence.json`](file:///home/antigravity/DeployPilot/docs/v2-real-docker-evidence.json)
- **تقرير المراجعة البرمجية والأمنية للإصدار الأول:** [`docs/v2-audit-report.md`](file:///home/antigravity/DeployPilot/docs/v2-audit-report.md)
- **مصفوفة قرارات `GO / NO-GO` للمستويات الأربعة:** [`docs/go-no-go.md`](file:///home/antigravity/DeployPilot/docs/go-no-go.md)
- **دليل التشغيل والنشر الآمن على `/opt/deploypilot` وخطة التراجع:** [`docs/runbook.md`](file:///home/antigravity/DeployPilot/docs/runbook.md)
- **سكربت الفحص المسبق وخط الأساس للسيرفر المشترك (قراءة فقط):** [`infra/live-server-preflight.sh`](file:///home/antigravity/DeployPilot/infra/live-server-preflight.sh)
- **ملف Docker Compose المعزول لنسخة المشغل:** [`infra/compose.operator.yml`](file:///home/antigravity/DeployPilot/infra/compose.operator.yml)
- **عقد الـ API الرسمي (`OpenAPI 3.1`):** [`contracts/openapi.yaml`](file:///home/antigravity/DeployPilot/contracts/openapi.yaml)
- **مخطط `deploypilot.json` الرسمي (`JSON Schema v2`):** [`contracts/manifest.schema.json`](file:///home/antigravity/DeployPilot/contracts/manifest.schema.json)
