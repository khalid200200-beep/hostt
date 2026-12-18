<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Identity\TenantRegistrationService;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class WebAuthController extends Controller
{
    public function __construct(
        private readonly TenantRegistrationService $registrationService
    ) {}

    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', strtolower(trim($credentials['email'])))->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return back()->withErrors(['email' => 'بيانات الدخول غير صحيحة / Invalid email or password.']);
        }

        if ($user->status !== 'active') {
            return back()->withErrors(['email' => 'هذا الحساب موقوف حاليًا / Account is currently suspended.']);
        }

        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->intended('/dashboard');
    }

    public function showRegister(): Response
    {
        return Inertia::render('Auth/Register', [
            'plans' => Plan::query()->where('is_active', true)->orderBy('price_monthly_sar')->get(),
        ]);
    }

    public function register(Request $request): RedirectResponse
    {
        $policy = \App\Models\PlatformSetting::getValue('security_policy', ['registration_mode' => 'public']);
        if (($policy['registration_mode'] ?? 'public') === 'operator_only') {
            return back()->withErrors(['email' => 'التسجيل العام مغلق حاليًا (نسخة خاصة بالمشغل) / Public registration is locked (operator-only mode).']);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10', 'max:128', 'confirmed'],
            'workspace_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'plan_code' => ['sometimes', 'nullable', 'string', 'exists:plans,code'],
        ]);

        $locale = (string) $request->session()->get('locale', 'ar');

        $user = $this->registrationService->registerCustomer(
            name: $validated['name'],
            email: $validated['email'],
            password: $validated['password'],
            locale: $locale,
            workspaceName: $validated['workspace_name'] ?? null,
            planCode: $validated['plan_code'] ?? 'starter',
        );

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/dashboard')->with('success', 'تم إنشاء حسابك ومساحة العمل بنجاح.');
    }

    public function logout(Request $request): RedirectResponse
    {
        $tok = $request->session()->get('dp_web_api_token');
        if (is_string($tok) && $tok !== '') {
            \Illuminate\Support\Facades\Cache::forget('dp_usr_token:'.hash('sha256', $tok));
        }
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    public function showForgotPassword(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user) {
            $plainToken = Str::random(48);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $email],
                ['token' => Hash::make($plainToken), 'created_at' => now()]
            );
        }

        // Uniform response to prevent account enumeration
        return back()->with('success', 'إذا كان البريد مسجلًا فقد تم إنشاء رابط الاستعادة في سجل البريد المحلي / If registered, reset instructions were logged.');
    }

    public function verifyEmailSandbox(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user && $user->email_verified_at === null) {
            $user->update(['email_verified_at' => now()]);
        }

        return back()->with('success', 'تم تأكيد البريد الإلكتروني / Email verified.');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['sometimes', 'string', 'in:ar,en'],
            'ui_mode' => ['sometimes', 'string', 'in:beginner,advanced'],
        ]);

        if (isset($validated['locale'])) {
            $request->session()->put('locale', $validated['locale']);
        }
        if (isset($validated['ui_mode'])) {
            $request->session()->put('ui_mode', $validated['ui_mode']);
        }

        /** @var User|null $user */
        $user = $request->user();
        if ($user) {
            $user->update(array_intersect_key($validated, array_flip(['locale', 'ui_mode'])));
        }

        return back();
    }
}
