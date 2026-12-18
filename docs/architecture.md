# المعمارية الهندسية وقرارات التصميم — DeployPilot V2

## 1. المكدس المعتمد والإصدارات الفعلية المختبرة
- **النظام الخلفي (Control Plane):** `PHP 8.3.6` + `Laravel 12.x` + `Laravel Horizon 5.52`
- **قاعدة بيانات المنصة والطابور:** `PostgreSQL 16` (`127.0.0.1:54329` محليًا) + `Redis 7` (`127.0.0.1:63799` محليًا)
- **الواجهة الأمامية (RTL/LTR Portal):** `React 19.2` + `TypeScript 5.9` + `Inertia.js 2.0` + `Tailwind CSS 4.0` + `Vite 7.3`
- **محرك النشر والعزل الفعلي:** `Docker Engine 29.10.0` (`overlayfs` + `cgroup v2`) يُدار حصريًا عبر عامل منفصل موقع بـ `HMAC-SHA256` ([`deployment-worker/worker.php`](file:///home/antigravity/DeployPilot/deployment-worker/worker.php)) يستدعيه [`RealDockerDeploymentProvider`](file:///home/antigravity/DeployPilot/app/Infrastructure/Providers/RealDockerDeploymentProvider.php) عبر `proc_open` بمصفوفة معاملات (`Zero Shell Interpolation`).

## 2. فصل الصلاحيات وعزل الحاويات والشبكات
1. **عدم ربط `docker.sock` بعملية الويب:** خادم الويب لا يملك وصولًا إلى `docker.sock` ولا ينفذ أوامر نظام؛ جميع عمليات البناء والتشغيل والنسخ الاحتياطي والحذف تمر عبر رسائل JSON مهيكلة وموقعة بـ HMAC إلى العامل المقيد.
2. **التشغيل الإلزامي بدون `root`:** جميع القوالب المعتمدة في [`templates/`](file:///home/antigravity/DeployPilot/templates) وجميع ملفات `Dockerfile` المخصصة المفحوصة بواسطة [`VulnerabilityAndDockerfileScanner`](file:///home/antigravity/DeployPilot/app/Domain/Security/VulnerabilityAndDockerfileScanner.php) تعمل بهوية رقمية غير جذرية (`USER 65532:65532` أو `USER 101:101`) مع `--cap-drop=ALL` و`--security-opt=no-new-privileges:true` وحدود `--memory` و`--cpus` و`--pids-limit=128`.
3. **شبكات جسر معزولة لكل مشروع:** يُنشأ لكل مشروع شبكة خاصة `dp-net-<shortProj>` موسومة بـ `deploypilot.project_id=<uuid>` تتخاطب داخلها خدمات المشروع (`frontend`, `api`, `websocket`, `worker`, `scheduler`) وقواعد بياناته (`db-<name>`) عبر DNS داخلي خاص دون كشف منافذ قواعد البيانات للخارج، بينما تُربط منافذ HTTP المرشحة على `127.0.0.1:<ephemeral_port>` فقط خلف بوابة Nginx.
4. **وسم الموارد والتنظيف الآمن على السيرفرات المشتركة:** كل حاوية وصورة وVolume وشبكة تحمل الوسمين `deploypilot.managed=true` و`deploypilot.project_id=<uuid>`. عمليات الحذف (`destroy_project`) وتنظيف الكاش (`prune_dangling_build_cache`) تفلتر حصريًا بهذه الوسوم لضمان عدم المساس بأي حاويات أخرى على السيرفر.

## 3. توحيد مسارَي النشر (`Agent Deploy` و`Resumable ZIP Deploy`)
ينتهي المساران إلى نفس الحزمة المختومة (`Artifact`) ونفس آلة الحالة (`DeploymentStateMachine`):
`CREATED -> READY -> QUEUED -> BUILDING -> SCANNING -> STARTING -> HEALTH_CHECK -> LIVE` (أو `FAILED` مع الإبقاء التلقائي على الإصدار الحي السابق وتشغيل `AI Deployment Doctor`، أو `ROLLING_BACK -> STARTING -> HEALTH_CHECK -> LIVE`).

## 4. طبقة الذكاء الاصطناعي الموحدة ومقاومة حقن التعليمات
يدعم [`ConfigurableAIProvider`](file:///home/antigravity/DeployPilot/app/Infrastructure/AI/ConfigurableAIProvider.php) مزودي `DeepSeek` و`OpenAI-compatible` مع تبديل المزود والنموذج وتشفير المفتاح من لوحة المدير. قبل أي إرسال خارجي، يمر السياق عبر [`SecretRedactor`](file:///home/antigravity/DeployPilot/app/Domain/Security/SecretRedactor.php) وفلتر `neutralizePromptInjectionMarkers` مع تقييد المخرجات بمخطط JSON صارم لا يقبل أي أوامر نظام أو حقول إضافية.
