# دليل التشغيل والنشر الآمن على السيرفر الحي (Live Server Deployment & Rollback Runbook) — DeployPilot V2

يغطي هذا الدليل خطوات التشغيل المحلي، وخطوات النشر الآمن المجهز لسيرفر المشغل (`Ubuntu 24.04 LTS`، `6 vCPU`، `~12 GB RAM`، `30 حاوية قائمة`، `Nginx 80/443`) عند تزويد بيانات اتصال SSH، مع خطة التراجع الفوري (`Rollback`) والنسخ الاحتياطي والتحديث المستقبلي.

---

## أولًا: التشغيل المحلي السريع (Local Development)

1. تأكد من تشغيل حاويتي PostgreSQL 16 (`127.0.0.1:54329`) وRedis 7 (`127.0.0.1:63799`) أو عبر [`infra/compose.dev.yml`](file:///home/antigravity/DeployPilot/infra/compose.dev.yml).
2. انسخ ملف البيئة وهيئ القاعدة:
   ```bash
   cp .env.example .env
   php artisan key:generate
   php artisan migrate --seed
   npm install && npm run build
   ```
3. شغّل خادم الويب وعامل طابور النشر الحقيقي (`DEPLOYPILOT_PROVIDER=real_docker`):
   ```bash
   PHP_CLI_SERVER_WORKERS=6 php artisan serve --host=127.0.0.1 --port=18080
   php artisan queue:work redis --queue=deployments,default --tries=1 --timeout=480 --sleep=1
   ```
4. لتشغيل حزم الاختبارات:
   ```bash
   npm run typecheck && npm run build && npm run test:ui
   php artisan test --testsuite=Unit,Feature,Security,Integration
   php artisan test --testsuite=RealDocker
   python3 tests/Browser/playwright_v2_e2e.py
   ```

---

## ثانيًا: بروتوكول النشر الآمن على السيرفر الحي (`/opt/deploypilot`)

> **قاعدة ذهبية:** لا يُنفذ أي تعديل قبل حفظ خط الأساس الكامل، والتأكد من وجود نسخة احتياطية خارج السيرفر، وطلب موافقة المشغل على أي خطوة تمس موارد النظام (مثل Swap أو Nginx reload).

### المرحلة 1: الفحص المسبق وحفظ خط الأساس (100% قراءة فقط)
1. شغّل سكربت الفحص غير التدميري [`infra/live-server-preflight.sh`](file:///home/antigravity/DeployPilot/infra/live-server-preflight.sh):
   ```bash
   bash /opt/deploypilot/infra/live-server-preflight.sh /opt/deploypilot-baseline
   ```
   يتحقق السكربت تلقائيًا من:
   - أن `MemAvailable >= 3072 MiB` (3 GiB) وأن المساحة الحرة `>= 25 GB`.
   - حفظ قائمة كاملة بجميع الحاويات الـ 30 الحالية وحالاتها وشبكاتها وأقراصها مع بصمات `SHA256SUMS`.
   - عدم وجود أي تعارض على منفذ الاستماع المحلي `127.0.0.1:18080`.
   - تقييم ملاءمة إضافة ملف Swap بحجم `4 GB` (فقط إذا كان نظام الملفات `ext4` وبموافقة صريحة من المشغل قبل أي تنفيذ).

### المرحلة 2: إعداد خطة التراجع المسبقة (Pre-Change Rollback Plan)
قبل تشغيل أي خدمة جديدة، يكون إجراء التراجع الكامل محددًا ومختبرًا في أقل من 30 ثانية دون لمس أي حاوية من الحاويات الـ 30 السابقة:
```bash
# 1. إزالة ملف إعداد Nginx المستقل فقط (إن أُضيف) وإعادة التحميل بعد nginx -t
rm -f /etc/nginx/sites-enabled/deploypilot.conf
nginx -t && systemctl reload nginx

# 2. إيقاف وحذف خدمات DeployPilot المعزولة فقط عبر ملف Compose الخاص بها
docker compose -f /opt/deploypilot/infra/compose.operator.yml down

# 3. حذف أي حاويات مشاريع تجريبية موسومة حصريًا بوسم deploypilot.managed=true
docker ps -aq --filter "label=deploypilot.managed=true" | xargs -r docker rm -f
```
*(ملاحظة: يُحظر تمامًا استخدام `docker system prune` أو إعادة تشغيل خدمة `docker.service`).*

### المرحلة 3: التشغيل المعزول في `/opt/deploypilot`
1. جهز `/opt/deploypilot/.env` بصلاحيات `chmod 600` خارج Git (مع توليد `APP_KEY` و`DB_PASSWORD` و`DEPLOYPILOT_WORKER_HMAC_SECRET` عشوائية قوية، وضبط `APP_ENV=production` و`APP_DEBUG=false` و`DEPLOYPILOT_MAX_CONCURRENT_BUILDS=1`).
2. شغّل حزمة المنصة المعزولة عبر [`infra/compose.operator.yml`](file:///home/antigravity/DeployPilot/infra/compose.operator.yml):
   ```bash
   docker compose -f /opt/deploypilot/infra/compose.operator.yml up -d --build
   docker exec deploypilot-v2-web php artisan migrate --force
   docker exec deploypilot-v2-web php artisan db:seed --class=PlanSeeder --force
   ```
3. أنشئ حساب المشغل الرئيسي وفعّل قفل التسجيل العام فورًا (`registration_mode = operator_only`) حتى تكون المنصة خاصة بالمشغل ومحمية من التسجيل غير المصرح به.

### المرحلة 4: الربط المستقل مع Nginx الحالي
1. أنشئ ملف `/etc/nginx/sites-available/deploypilot.conf` من القالب [`infra/nginx.example.conf`](file:///home/antigravity/DeployPilot/infra/nginx.example.conf) موجهًا إلى `http://127.0.0.1:18080` فقط دون تعديل أي ملف آخر في `/etc/nginx/`.
2. فعّل الرابط الرمزي واختبر الصياغة إلزاميًا قبل إعادة التحميل:
   ```bash
   ln -s /etc/nginx/sites-available/deploypilot.conf /etc/nginx/sites-enabled/deploypilot.conf
   nginx -t
   # فقط في حال نجاح nginx -t بدون أي تحذير وبموافقة المشغل:
   systemctl reload nginx
   ```
3. قارن حالة الحاويات الثلاثين السابقة مع ملف `/opt/deploypilot-baseline/04-docker-running-table.txt` للتأكد من عدم تأثر أي حاوية أو منفذ.

---

## ثالثًا: النسخ الاحتياطي والاستعادة وتحديث المنصة مستقبلًا

### 1. النسخ الاحتياطي والاستعادة
- **قاعدة بيانات المنصة (`deploypilot-v2-postgres`):**
  ```bash
  docker exec deploypilot-v2-postgres pg_dump --clean --if-exists -U deploypilot deploypilot \
    | gzip -9 | openssl enc -aes-256-cbc -pbkdf2 -out /opt/deploypilot-backups/platform-$(date +%F).sql.gz.enc
  ```
  يُنقل الملف المشفر إلى تخزين خارجي خارج السيرفر (Off-site S3 / R2).
- **قواعد بيانات المشاريع المستضافة:** من تبويب **Backups** في لوحة المشروع (`POST /api/v1/projects/{id}/backups`)، وللاستعادة الحية أو اختبار الاستعادة (`POST /api/v1/backups/{id}/verify-restore`).

### 2. تحديث المنصة مستقبلًا بدون التأثير على المشاريع
```bash
cd /opt/deploypilot
# 1. أخذ نسخة احتياطية مشفرة أولًا والتحقق من عدم وجود بناء جارٍ (active_builds = 0)
git pull --ff-only
docker compose -f infra/compose.operator.yml build dp-web dp-horizon
docker compose -f infra/compose.operator.yml up -d dp-web dp-horizon
docker exec deploypilot-v2-web php artisan migrate --force
docker exec deploypilot-v2-web php artisan config:cache
```
حاويات المشاريع المستضافة تعمل على شبكاتها المستقلة (`dp-net-<proj>`)، لذلك لا تتوقف أثناء تحديث واجهة المنصة أو عامل الطابور.
