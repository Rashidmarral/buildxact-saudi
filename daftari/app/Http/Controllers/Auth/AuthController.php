<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ImpersonationController;
use App\Mail\WelcomeMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\PaymentMode;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhtRate;
use App\Rules\SaudiPhoneNumber;
use App\Rules\SaudiVatNumber;
use App\Support\CompanyProfileOptions;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login', [
            'demoEnabled' => Setting::getBool('general_allow_demo_accounts'),
        ]);
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            // Security audit finding D-3: attributed to the account being
            // targeted (found by email, looked up without the tenant scope
            // since we're not authenticated as anyone yet) rather than left
            // fully anonymous — repeated failed attempts against one
            // account are exactly what this entry needs to make visible on
            // that company's own Activity page. $attemptedUser is null when
            // the email doesn't exist at all; the entry still gets logged,
            // just without a subject or company to attach it to.
            $attemptedUser = User::withoutGlobalScopes()->where('email', $credentials['email'])->first();
            AuditLog::record('auth.login_failed', $attemptedUser, __('Failed login attempt for :email', ['email' => $credentials['email']]));

            return back()->withErrors(['email' => __('These credentials do not match our records.')])->onlyInput('email');
        }

        $request->session()->regenerate();

        $user = Auth::user();

        if ($user->status !== 'active' || ($user->company && $user->company->isSuspended())) {
            AuditLog::record('auth.login_blocked', $user, __('Login blocked — account or company is not active'));
            Auth::logout();

            return back()->withErrors(['email' => __('This account is not active.')]);
        }

        if ($user->hasTwoFactorEnabled()) {
            // Password is confirmed, but not fully trusted yet — log back
            // out and hand off to the challenge, which is the only place
            // that actually calls Auth::login() for this request cycle.
            // The login itself is audited there once the second factor
            // checks out, not here — nothing has actually logged in yet.
            $remember = $request->boolean('remember');
            Auth::logout();
            $request->session()->put('two_factor_user_id', $user->id);
            $request->session()->put('two_factor_remember', $remember);
            // Security audit finding SEC-09: the pending challenge used to
            // have no expiry at all — see TwoFactorChallengeController.
            $request->session()->put('two_factor_challenge_expires_at', now()->addMinutes(5));

            return redirect()->route('two-factor.challenge');
        }

        AuditLog::record('auth.login', $user, __('Logged in'));
        $user->recordLogin();
        app(\App\Services\NewDeviceLoginAlert::class)->check($user, $request);

        if ($user->isSuperAdmin() || $user->isAdminStaff()) {
            return redirect()->intended(route('admin.dashboard'));
        }

        if ($user->isPartner()) {
            return redirect()->intended(route('partner.dashboard'));
        }

        return redirect()->intended(route('app.dashboard'));
    }

    public function showRegister()
    {
        $phoneRequired = Setting::getBool('signup_require_phone_verification');
        $organizationSizes = CompanyProfileOptions::organizationSizes();
        $industries = CompanyProfileOptions::industries();
        $jobTitles = CompanyProfileOptions::jobTitles();
        $customerTypes = CompanyProfileOptions::customerTypes();

        return view('auth.register', compact(
            'phoneRequired', 'organizationSizes', 'industries', 'jobTitles', 'customerTypes'
        ));
    }

    public function register(Request $request)
    {
        $phoneRequired = Setting::getBool('signup_require_phone_verification');

        // A blank text field submitted as only spaces would otherwise pass
        // "required" (it's a non-empty string) — trim first so whitespace
        // can't stand in for a real name/company name.
        $request->merge([
            'first_name' => trim((string) $request->input('first_name')),
            'last_name' => trim((string) $request->input('last_name')),
            'company_name' => trim((string) $request->input('company_name')),
        ]);

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:150'],
            'last_name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => [$phoneRequired ? 'required' : 'nullable', 'string', 'max:30', new SaudiPhoneNumber],
            'job_title' => ['required', Rule::in(array_keys(CompanyProfileOptions::jobTitles()))],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers(), new \App\Rules\NotKnownLeakedPassword],
            'company_name' => ['required', 'string', 'max:255'],
            'organization_size' => ['required', Rule::in(array_keys(CompanyProfileOptions::organizationSizes()))],
            'industry' => ['required', Rule::in(array_keys(CompanyProfileOptions::industries()))],
            'vat_number' => ['nullable', 'string', 'max:30', new SaudiVatNumber],
            'primary_customer_type' => ['required', Rule::in(array_keys(CompanyProfileOptions::customerTypes()))],
        ]);

        // No plan selector on the signup form — every new company starts on
        // the platform's configured default trial plan (or, failing that,
        // the first active plan), matching the "no credit card required"
        // simplicity of the rest of the wizard.
        $planId = Setting::get('signup_default_plan_id') ?: Plan::where('is_active', true)->where('is_public', true)->orderBy('sort_order')->value('id');
        abort_unless($planId, 500, 'No active plan is configured for new signups.');
        $plan = Plan::findOrFail($planId);

        $user = DB::transaction(function () use ($data, $planId, $plan) {
            $slug = Str::slug($data['company_name']).'-'.Str::lower(Str::random(5));

            $company = Company::create([
                'name' => $data['company_name'],
                'slug' => $slug,
                'organization_size' => $data['organization_size'],
                'industry' => $data['industry'],
                'vat_number' => $data['vat_number'] ?? null,
                'primary_customer_type' => $data['primary_customer_type'],
                'trial_ends_at' => now()->addDays($plan->trialDays()),
                'currency' => Setting::get('general_default_currency', config('daftari.default_currency')),
                'locale' => Setting::get('general_default_language', config('app.locale')),
                'timezone' => Setting::get('general_default_timezone', config('daftari.default_timezone')),
            ]);

            Role::seedSystemRoles($company->id);
            Account::seedSystemAccounts($company->id);
            AccountMapping::seedDefaults($company->id);
            TaxRate::seedDefaults($company->id);
            WhtRate::seedDefaults($company->id);
            Unit::seedDefaults($company->id);
            PaymentMode::seedDefaults($company->id);

            $user = User::create([
                'company_id' => $company->id,
                'name' => trim($data['first_name'].' '.$data['last_name']),
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'job_title' => $data['job_title'] ?? null,
                'password' => Hash::make($data['password']),
                'role' => 'owner',
                'status' => 'active',
                // Skips the verification screen entirely when the admin has
                // turned the requirement off — same as if the address were
                // already confirmed.
                'email_verified_at' => Setting::getBool('signup_require_email_verification', true) ? null : now(),
            ]);

            Subscription::create([
                'company_id' => $company->id,
                'plan_id' => $planId,
                'status' => 'trialing',
                'billing_cycle' => 'monthly',
                'current_period_start' => now(),
                'current_period_end' => $company->trial_ends_at,
            ]);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();

        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        Mail::to($user->email)->send(new WelcomeMail($user->company));

        return redirect()->route('app.dashboard')->with('status', __('Welcome! Your :days-day free trial has started.', ['days' => config('daftari.trial_days')]));
    }

    public function showVerifyEmail(Request $request)
    {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('app.dashboard');
        }

        $devVerifyUrl = null;

        // Same dev-convenience already used for password resets: nothing
        // is actually emailed unless a real mail transport is configured,
        // so surface the same signed link the notification would have sent.
        if (app()->environment(['local', 'testing']) || config('mail.default') === 'log') {
            $devVerifyUrl = URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes(60),
                ['id' => $request->user()->getKey(), 'hash' => sha1($request->user()->getEmailForVerification())]
            );
        }

        return view('auth.verify-email', compact('devVerifyUrl'));
    }

    public function verifyEmail(Request $request)
    {
        $user = User::findOrFail($request->route('id'));

        // Matches Laravel's own EmailVerificationRequest::authorize(): the
        // signed link only proves the {id}/{hash} pair is genuine, not that
        // whoever clicked it is that account's owner — someone else's
        // active session must not be able to verify a different account by
        // opening the same link.
        abort_unless(hash_equals((string) $request->user()->getKey(), (string) $user->getKey()), 403);

        if (! hash_equals(sha1($user->getEmailForVerification()), (string) $request->route('hash'))) {
            abort(403);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return redirect()->route('app.dashboard')->with('status', __('Email verified — welcome aboard!'));
    }

    public function resendVerificationEmail(Request $request)
    {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('app.dashboard');
        }

        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', __('Verification link sent. Check your inbox.'));
    }

    public function logout(Request $request, ImpersonationController $impersonation)
    {
        // Security audit finding M-21: an admin impersonating a company
        // who hits the ordinary "log out" button (not the dedicated
        // "stop impersonating" one) should cleanly return to their own
        // admin session, the same way that button does — not be fully
        // logged out of everything. Returns null (falls through to a
        // real logout below) when there's no impersonation in progress.
        if ($response = $impersonation->stopImpersonating($request)) {
            return $response;
        }

        // Captured before Auth::logout() clears it — AuditLog::record()'s
        // default actor is auth()->user(), which would otherwise resolve
        // to nobody by the time this runs.
        if ($user = Auth::user()) {
            AuditLog::record('auth.logout', $user, __('Logged out'));
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    public function showForgotPassword()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        // Security audit finding SEC-01/SEC-02: this used to pass a
        // callback that only captured the reset URL — Laravel's
        // PasswordBroker returns immediately after calling a supplied
        // callback (see PasswordBroker::sendResetLink()), so the real
        // sendPasswordResetNotification() call NEVER ran. Combined with
        // exposing that captured URL to the browser whenever
        // config('mail.default') === 'log' — Laravel's own out-of-box
        // MAIL_MAILER default, not something unique to local dev — any
        // unauthenticated requester could take over any account with zero
        // access to the victim's mailbox on a misconfigured production
        // deployment. Fixed by never passing a callback outside
        // local/testing, so the real notification always fires on every
        // other environment regardless of mail configuration; the dev
        // convenience link below only exists where there is no real
        // victim to protect.
        $resetUrl = null;

        $status = PasswordBroker::sendResetLink(
            $request->only('email'),
            app()->environment(['local', 'testing'])
                ? function ($user, $token) use (&$resetUrl) {
                    $user->sendPasswordResetNotification($token);
                    $resetUrl = route('password.reset', ['token' => $token, 'email' => $user->email]);
                }
                : null
        );

        if ($status !== PasswordBroker::RESET_LINK_SENT) {
            // Don't reveal whether the email exists — always show the same
            // generic confirmation, matching standard password-reset practice.
            return back()->with('status', __('If an account exists for that email, a password reset link has been sent.'));
        }

        if (app()->environment(['local', 'testing']) && $resetUrl) {
            return back()->with('status', __('If an account exists for that email, a password reset link has been sent.'))
                ->with('dev_reset_url', $resetUrl);
        }

        return back()->with('status', __('If an account exists for that email, a password reset link has been sent.'));
    }

    public function showResetPassword(Request $request, string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', \App\Support\PasswordPolicy::rule(\App\Models\User::where('email', (string) $request->input('email'))->first()?->company)],
        ]);

        $status = PasswordBroker::reset(
            $data,
            function ($user, $password) {
                $user->forceFill(['password' => Hash::make($password)])->setRememberToken(Str::random(60));
                $user->save();

                // Security audit finding D-7: a stolen session cookie
                // used to survive a password reset indefinitely. Unlike
                // SettingsController::updatePassword() (an already
                // logged-in user changing their own password, where the
                // requesting session stays alive), nobody is
                // authenticated during this flow — the reset redirects
                // to /login, it doesn't establish a session — so every
                // existing session for this account is invalidated,
                // with no exception to preserve.
                if (config('session.driver') === 'database') {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }

                // Security audit finding D-3: nobody is authenticated
                // during this flow, so attribute the entry to the account
                // itself (the only "actor" this self-service action has)
                // rather than leaving it anonymous.
                AuditLog::record('auth.password_reset', $user, __('Password reset via emailed link'), actorId: $user->id);
            }
        );

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            return back()->withErrors(['email' => __(match ($status) {
                PasswordBroker::INVALID_TOKEN => 'This password reset link is invalid or has expired.',
                PasswordBroker::INVALID_USER => 'We could not find an account for that email.',
                default => 'Unable to reset the password. Please request a new link.',
            })])->onlyInput('email');
        }

        return redirect()->route('login')->with('status', __('Your password has been reset. You can now log in.'));
    }
}
