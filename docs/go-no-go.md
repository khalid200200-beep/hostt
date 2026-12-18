# مصفوفة قرار الجاهزية (4-Tier GO / NO-GO Decision Matrix) — DeployPilot V2

تقييم هندسي وأمني صريح مبني على نتائج الاختبارات الفعلية على محرك Docker الحقيقي ومتصفح Playwright والوكيل البرمجي المستقل، دون مجاملة أو إخفاء للمتطلبات المتبقية.

---

## الملخص التنفيذي للقرارات الأربعة

| المستوى | القرار | الملخص المبرر |
|---|---|---|
| **1. التطوير المحلي (Local Development)** | **GO** | جميع المسارات (14 تقنية × 15 خطوة، Full-Stack Multi-Service، الوكيل الحي، رفع ZIP القابل للاستئناف، الأقسام الـ 13، AI Doctor، والاختبارات الأمنية) تعمل محليًا بنجاح موثق 100%. |
| **2. التجربة الخاصة بالمشغل (Operator Private Trial)** | **GO (بشروط عزل إلزامية)** | جاهز للنشر في `/opt/deploypilot` للاستخدام الخاص بالمشغل فقط مع تفعيل `registration_mode = operator_only`، وحد `max_concurrent_builds = 1`، والاحتفاظ بـ `>= 3 GiB RAM` و`>= 25 GB Disk`، دون المساس بالحاويات الـ 30 القائمة. |
| **3. استقبال العملاء التجريبيين (Beta Customers)** | **NO-GO على السيرفر المشترك / CONDITIONAL GO على عقدة بناء معزولة** | **يُمنع** تشغيل أكواد عملاء خارجيين غير موثوقين على نفس السيرفر المشترك الذي يشغّل 30 حاوية إنتاجية حالية. يُسمح باستقبال عملاء Beta فقط بعد فصل عامل البناء والتشغيل في VM مستقلة (أو تفعيل `gVisor runsc` / `Kata`) وتوفير نسخ احتياطية خارج السيرفر وشهادة Wildcard SSL. |
| **4. الإطلاق التجاري العام (Commercial Public Launch)** | **NO-GO** | يتطلب استكمال بوابة الدفع الحية والفوترة الضريبية، أتمتة ACME/DNS SSL للإنتاج، عزل MicroVM (`Firecracker`/`Kata`) متعدد العقد، نسخ احتياطي خارجي آلي (Off-site S3)، واختبار اختراق خارجي مستقل. |

---

## تفصيل كل مستوى وبوابات القبول

### 1. التطوير المحلي (Local Development) — **GO**
- [x] محرك نشر Docker حقيقي (`RealDockerDeploymentProvider` + `deployment-worker/worker.php`) بدون `docker.sock` في عملية الويب.
- [x] نجاح النشر الفعلي لـ **14 تقنية** (`HTML`, `React/Vite`, `Vue.js`, `Angular`, `Next.js SSR`, `Node/Express + PG`, `Laravel + MySQL`, `WordPress + MySQL`, `FastAPI`, `Django`, `Go`, `ASP.NET Core`, `Java/Spring Boot`, `Custom Dockerfile`) عبر **15 خطوة** كاملة لكل تقنية.
- [x] نجاح نشر مشروع **Full-Stack Multi-Service** (`Frontend` + `API` + `WebSocket` + `Worker` + `Scheduler` + `PostgreSQL` + `MongoDB` + `Redis` + `Persistent Storage`).
- [x] نجاح اختبار الوكيل البرمجي المستقل الحي ومتصفح Playwright عبر الأقسام الـ 13 دون أخطاء.

### 2. التجربة الخاصة بالمشغل (Operator Private Trial) — **GO**
مسموح بالنشر على سيرفر المشغل (`Ubuntu 24.04`, `6 vCPU`, `~12 GB RAM`) شريطة الالتزام الصارم بجميع الضوابط التالية المجهزة في [`infra/live-server-preflight.sh`](file:///home/antigravity/DeployPilot/infra/live-server-preflight.sh) و[`infra/compose.operator.yml`](file:///home/antigravity/DeployPilot/infra/compose.operator.yml):
- [x] تثبيت مستقل تمامًا في `/opt/deploypilot` بشبكة وأقراص وقواعد بيانات خاصة (`deploypilot_v2`).
- [x] تنفيذ `infra/live-server-preflight.sh` أولًا لحفظ خط الأساس للحاويات الـ 30 والمنافذ وNginx والتحقق من توفر `>= 3 GiB RAM` و`>= 25 GB Disk`.
- [x] ضبط `registration_mode = operator_only` في لوحة الإدارة فور التشغيل لمنع أي تسجيل عام.
- [x] الإبقاء على `DEPLOYPILOT_MAX_CONCURRENT_BUILDS=1` لحماية المشاريع القائمة من ضغط المعالج والذاكرة أثناء البناء.
- [x] ربط Nginx عبر ملف مستقل تمامًا في `/etc/nginx/sites-available/deploypilot.conf` واختباره بـ `nginx -t` قبل `reload` دون لمس إعدادات المشاريع الأخرى أو إعادة تشغيل Docker.

### 3. استقبال العملاء التجريبيين (Beta Customers) — **NO-GO (على السيرفر المشترك الحالي)**
الأسباب الملزمة لمنع فتح المنصة لعملاء خارجيين على نفس السيرفر المشترك:
- [ ] السيرفر الحالي يشغّل **30 حاوية موجودة مسبقًا** وبدون Swap؛ ورغم تطبيق `--cap-drop=ALL` و`USER 65532` وحدود `cgroups`، فإن مشاركة نواة Linux واحدة وموارد I/O مع أكواد غرباء غير موثوقين تشكل خطرًا غير مقبول على استقرار وأمان المشاريع الثلاثين القائمة.
- **شرط التحول إلى GO لمرحلة Beta:** تخصيص خادم عامل مستقل (Worker VPS بتكلفة منخفضة مخصص لحاويات العملاء فقط مع `gVisor` أو `Kata Containers`) + تفعيل النسخ الاحتياطي الخارجي على S3 + تفعيل Wildcard TLS (`*.apps.yourdomain.com`).

### 4. الإطلاق التجاري العام (Commercial Public Launch) — **NO-GO**
المتطلبات الإلزامية المتبقية قبل البيع التجاري العام:
- [ ] استبدال محول الفوترة `sandbox` بتكامل حي معتمد (Stripe / Moyasar) مع فواتير ضريبية متوافقة.
- [ ] أتمتة إصدار وتجديد شهادات SSL للدومينات المخصصة للعملاء (ACME DNS-01 / HTTP-01).
- [ ] عزل MicroVM كامل لكل عميل (Firecracker / Kata) عبر عنقود عمال متعدد السيرفرات مع مراقبة وتنبيه 24/7 (Prometheus / Alertmanager).
- [ ] نسخ احتياطي خارجي مشفر قابل للاستعادة الآلية مع اختبار استعادة دوري موثق واتفاقية مستوى خدمة (SLA) ومراجعة اختراق خارجية.
