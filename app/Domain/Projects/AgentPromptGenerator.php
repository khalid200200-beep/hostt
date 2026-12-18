<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Models\AgentSession;
use App\Models\Project;

class AgentPromptGenerator
{
    /**
     * Generate dynamic non-secret V2 agent deployment prompts sufficient for an autonomous AI coding agent
     * to execute the full lifecycle (discover -> read OpenAPI -> pair -> approve -> package -> provision services ->
     * upload -> analyze -> deploy -> diagnose & fix errors -> verify live HTTP -> future updates)
     * with ZERO server passwords, ZERO permanent keys, and ZERO cross-project privileges.
     *
     * @return array{ar: string, en: string, placeholders: array<string, string>}
     */
    public function generate(Project $project, AgentSession $session, string $pairingCode): array
    {
        $baseUrl = rtrim((string) config('app.url', 'http://localhost:18080'), '/');
        $apiBase = $baseUrl.'/api/v1';
        $docsUrl = $baseUrl.'/contracts/openapi.yaml';
        $schemaUrl = $baseUrl.'/contracts/manifest.schema.json';
        $pairingUrl = "{$baseUrl}/projects/{$project->id}?tab=agent&session={$session->id}&pair={$pairingCode}";

        $placeholders = [
            'project_id' => $project->id,
            'domain' => $project->subdomain,
            'api_base' => $apiBase,
            'docs_url' => $docsUrl,
            'schema_url' => $schemaUrl,
            'pairing_url' => $pairingUrl,
            'session_id' => $session->id,
            'pairing_code' => $pairingCode,
        ];

        $arTemplate = 'أنت وكيل تجهيز ونشر مشروعي إلى DeployPilot V2. Project ID: {{project_id}}. Domain: {{domain}}. API base: {{api_base}}. OpenAPI Specification: {{docs_url}}. Manifest JSON Schema: {{schema_url}}. Session ID: {{session_id}}.
1) اقرأ عقد الـ API الرسمي من {{docs_url}} ومخطط الـ manifest من {{schema_url}}.
2) اعرض رابط الاقتران {{pairing_url}} واطلب مني تأكيد الموافقة على الجلسة ({{session_id}}) في لوحة المنصة (أو اطلب جلسة اقتران جديدة عبر POST {{api_base}}/agent-sessions/request عند الحاجة)، ثم بادل الرمز لمرة واحدة عبر POST {{api_base}}/agent-sessions/exchange للحصول على رمز وصول قصير العمر محدود بمشروعي فقط دون طباعته في السجلات.
3) افحص المشروع محليًا، تحقق من البناء والاختبارات، وحدد التقنية (من بين الـ 14 تقنية المدعومة أو المشاريع متعددة الخدمات)، وأنشئ ملف deploypilot.json مطابقًا للـ schema الرسمي.
4) إذا كان المشروع يحتاج قاعدة بيانات أو خدمة بيانات (postgresql / mysql / mongodb / redis) أو وحدة تخزين دائمة، أنشئها ضمن حصة الباقة عبر POST {{api_base}}/projects/{{project_id}}/databases أو POST {{api_base}}/projects/{{project_id}}/volumes. اطلب مني إدخال أي أسرار خارجية ناقصة عبر تبويب Environment Variables ولا تطبعها.
5) جهز ملف ZIP نظيفًا يضم المصدر وملفات lock ويستثني .env والأسرار و.git وnode_modules، وارفعه عبر POST {{api_base}}/projects/{{project_id}}/uploads (يدعم PUT المباشر أو الرفع القابل للاستئناف عبر PATCH /uploads/{id}/chunks مع التحقق من SHA-256) ثم POST {{api_base}}/uploads/{id}/complete وابدأ التحليل عبر POST {{api_base}}/projects/{{project_id}}/analyses.
6) ابدأ النشر عبر POST {{api_base}}/projects/{{project_id}}/deployments مع ترويسة Idempotency-Key، وتابع الحالة الفعلية عبر GET {{api_base}}/deployments/{id} والسجلات المنقحة عبر GET {{api_base}}/deployments/{id}/logs وتشخيص AI Deployment Doctor عبر POST {{api_base}}/deployments/{id}/diagnose عند حدوث خطأ.
7) إذا فشل البناء أو فحص الصحة، حلل السبب من السجلات، أصلح الكود محليًا، وأعد الرفع والنشر ضمن ثلاث محاولات. لا تستخدم SSH أو root أو Docker socket ولا تحاول تجاوز نطاق المشروع أو تعديل الفوترة.
8) لا تعتبر النشر ناجحًا حتى تصل الحالة إلى LIVE وتتحقق فعليًا عبر طلب HTTP إلى نقطة النهاية الحية للمشروع من استجابة التطبيق ووظيفته الأساسية، ويمكنك استخدام نفس المسار لنشر التحديثات المستقبلية.';

        $enTemplate = 'You are the autonomous deployment agent for my project on DeployPilot V2. Project ID: {{project_id}}. Domain: {{domain}}. API base: {{api_base}}. OpenAPI 3.1 Spec: {{docs_url}}. Manifest Schema: {{schema_url}}. Session ID: {{session_id}}.
1) Fetch and read {{docs_url}} and {{schema_url}} to understand all endpoints and manifest rules.
2) Share pairing link {{pairing_url}} and ask me to approve session {{session_id}} in the dashboard (or request a new pairing session via POST {{api_base}}/agent-sessions/request if needed), then exchange the one-time pairing code via POST {{api_base}}/agent-sessions/exchange for a short-lived project-scoped Bearer token—never print raw tokens in logs.
3) Inspect the local codebase, verify builds/tests, detect single-service or multi-service topology across the 14 supported stacks, and generate deploypilot.json strictly matching {{schema_url}}.
4) If the app requires managed data services (postgresql, mysql, mongodb, redis) or persistent storage within plan quota, provision them via POST {{api_base}}/projects/{{project_id}}/databases or POST {{api_base}}/projects/{{project_id}}/volumes. Ask me to enter any external missing secrets in the dashboard.
5) Create a clean ZIP (excluding .env, secrets, .git, node_modules), authorize upload via POST {{api_base}}/projects/{{project_id}}/uploads, upload via PUT or resumable PATCH chunks with SHA-256 verification, finalize via POST {{api_base}}/uploads/{id}/complete, and run POST {{api_base}}/projects/{{project_id}}/analyses.
6) Trigger deployment via POST {{api_base}}/projects/{{project_id}}/deployments with an Idempotency-Key, poll GET {{api_base}}/deployments/{id} and GET {{api_base}}/deployments/{id}/logs, and call POST {{api_base}}/deployments/{id}/diagnose (AI Deployment Doctor) if any error occurs.
7) If build or health check fails, fix the root cause locally, repackage, and redeploy (up to 3 attempts). Never use SSH, root, or Docker socket, and never exceed project scope.
8) Only report completion after state is LIVE and you verify an actual HTTP 200 response and core functionality against the live container endpoint; repeat the upload/analyze/deploy cycle for future updates.';

        return [
            'ar' => $this->replacePlaceholders($arTemplate, $placeholders),
            'en' => $this->replacePlaceholders($enTemplate, $placeholders),
            'placeholders' => $placeholders,
        ];
    }

    /**
     * @param  array<string, string>  $placeholders
     */
    private function replacePlaceholders(string $template, array $placeholders): string
    {
        $replacements = [];
        foreach ($placeholders as $key => $value) {
            $replacements['{{'.$key.'}}'] = $value;
        }

        return strtr($template, $replacements);
    }
}
