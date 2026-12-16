<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Models\AgentSession;
use App\Models\Project;

class AgentPromptGenerator
{
    /**
     * Generate dynamic non-secret agent deployment prompts in Arabic (spec Section 8 verbatim structure) and English.
     * NEVER includes permanent keys or bearer tokens.
     *
     * @return array{ar: string, en: string, placeholders: array<string, string>}
     */
    public function generate(Project $project, AgentSession $session, string $pairingCode): array
    {
        $baseUrl = rtrim((string) config('app.url', 'http://localhost:18080'), '/');
        $apiBase = $baseUrl.'/api/v1';
        $docsUrl = $baseUrl.'/docs/openapi';
        // Pairing URL references session ID; one-time pairing code is handed off only for immediate single-use exchange
        $pairingUrl = "{$baseUrl}/projects/{$project->id}?tab=agent&session={$session->id}&pair={$pairingCode}";

        $placeholders = [
            'project_id' => $project->id,
            'domain' => $project->subdomain,
            'api_base' => $apiBase,
            'docs_url' => $docsUrl,
            'pairing_url' => $pairingUrl,
            'session_id' => $session->id,
        ];

        $arTemplate = 'أنت وكيل تجهيز ونشر مشروعي إلى DeployPilot. Project ID: {{project_id}}. Domain: {{domain}}. API base: {{api_base}}. Documentation: {{docs_url}}. افتح رابط الاقتران {{pairing_url}} واطلب مني تأكيده في لوحة المنصة. افحص المشروع محليًا وتحقق من البناء والاختبارات وحدد نوع التطبيق وإصدار البيئة ومنفذ التشغيل ومتطلبات الخدمات. أنشئ deploypilot.json حسب الـ schema الرسمي. جهز ZIP نظيفًا يحتوي المصدر وملفات lock ولا يتضمن .env أو الأسرار أو .git أو node_modules أو ملفات غير لازمة. ارفع الملف وفق API، وانتظر التحقق والتحليل. اطلب مني إدخال الأسرار الناقصة عبر لوحة المنصة، ولا تطبعها. ابدأ النشر ضمن الباقة المعتمدة وتابع الحالة والسجلات. أصلح أخطاء البناء محليًا وأعد الرفع ضمن ثلاث محاولات. لا تغير الفوترة أو تحذف بيانات أو تستخدم SSH/root أو Docker socket أو تتجاوز الصلاحيات. تحقق من الرابط ومن HTTPS ووظيفة أساسية. لا تعتبر النشر ناجحًا حتى تكون الحالة LIVE ويجتاز الموقع الاختبار. قدم رابط المشروع ورقم الإصدار والنتائج وأي قيود.';

        $enTemplate = 'You are the build and deployment agent for my project on DeployPilot. Project ID: {{project_id}}. Domain: {{domain}}. API base: {{api_base}}. Documentation: {{docs_url}}. Open the pairing link {{pairing_url}} and ask me to approve it in the platform dashboard, then exchange the one-time pairing code via POST {{api_base}}/agent-sessions/exchange without logging the token in chat or shell history. Inspect the project locally, verify build and tests, determine framework, runtime version, port, and required services. Create deploypilot.json matching the official schema. Build a clean ZIP containing source and lockfiles, excluding .env, secrets, .git, node_modules, and unnecessary artifacts. Upload via the signed upload API and wait for quarantine validation and deterministic analysis. Ask me to enter missing secrets in the platform dashboard—never print them. Trigger deployment within the approved plan and monitor status and redacted logs. Fix build errors locally and retry up to three times. Never modify billing, delete data, use SSH/root or Docker socket, or exceed granted scopes. Verify HTTPS URL and core health; only report success when deployment state reaches LIVE and passes health checks.';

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
