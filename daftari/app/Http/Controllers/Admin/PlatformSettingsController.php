<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\SmtpTestMail;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Plan;
use App\Models\Setting;
use App\Support\Countries;
use App\Support\FeatureRegistry;
use App\Support\ModulePricing;
use App\Support\PlatformBranding;
use App\Services\Zatca\ZatcaSyncService;
use App\Support\PlatformFeatureToggle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Runtime overrides for platform config that a super admin needs to change
 * without a deploy — organized into the same 7 sections as the tabbed
 * settings view (General, Platform Identity, Branding, Signup, Maintenance,
 * Storage, System). Every key falls back to config/daftari.php (or a sane
 * default) until a Setting row exists, so a fresh install behaves exactly
 * as before this page existed. Secrets (S3 key/secret) are never
 * re-rendered into the page — see Setting::isConfigured().
 */
class PlatformSettingsController extends Controller
{
    public const DATE_FORMATS = ['d/m/Y', 'm/d/Y', 'Y-m-d', 'd-m-Y'];

    public const TIME_FORMATS = ['24h', '12h'];

    public const COUNTRIES = Countries::LIST;

    public const LANGUAGES = ['en' => 'English', 'ar' => 'العربية'];

    /**
     * Active currency codes, sourced from the admin-managed currencies
     * table (Platform Settings → Currencies) instead of a hardcoded list —
     * every currency selectable here is one a super admin actually turned
     * on.
     */
    private function activeCurrencyCodes(): array
    {
        return Currency::query()->active()->orderBy('sort_order')->pluck('code')->all();
    }

    public function edit(ZatcaSyncService $sync)
    {
        $settings = [
            // General
            'general_platform_name' => Setting::get('general_platform_name', config('app.name')),
            'general_platform_url' => Setting::get('general_platform_url', config('app.url')),
            'general_default_country' => Setting::get('general_default_country', 'SA'),
            'general_default_timezone' => Setting::get('general_default_timezone', config('daftari.default_timezone')),
            'general_default_language' => Setting::get('general_default_language', config('app.locale')),
            'general_default_currency' => Setting::get('general_default_currency', config('daftari.default_currency')),
            'general_date_format' => Setting::get('general_date_format', 'd/m/Y'),
            'general_time_format' => Setting::get('general_time_format', '24h'),
            'general_fiscal_year_start' => (int) Setting::get('general_fiscal_year_start', 1),
            'general_allow_registrations' => Setting::getBool('general_allow_registrations', true),
            'general_allow_demo_accounts' => Setting::getBool('general_allow_demo_accounts', false),

            // Platform Identity
            'platform_name' => Setting::get('platform_name', config('daftari.billing.company_name')),
            'platform_name_ar' => Setting::get('platform_name_ar', ''),
            'platform_vat_number' => Setting::get('platform_vat_number', config('daftari.billing.vat_number')),
            'platform_cr_number' => Setting::get('platform_cr_number', config('daftari.billing.cr_number')),
            'platform_address' => Setting::get('platform_address', config('daftari.billing.address')),
            'platform_phone' => Setting::get('platform_phone', ''),
            'platform_email' => Setting::get('platform_email', config('daftari.billing.email')),
            'platform_website' => Setting::get('platform_website', ''),
            'platform_billing_company_id' => Setting::get('platform_billing_company_id', ''),
            'platform_billing_invoice_prefix' => Setting::get('platform_billing_invoice_prefix', 'SUB'),

            // Signup
            'trial_days' => Setting::get('trial_days', (string) config('daftari.trial_days')),
            'signup_require_email_verification' => Setting::getBool('signup_require_email_verification', true),
            'signup_require_phone_verification' => Setting::getBool('signup_require_phone_verification', false),
            'signup_default_plan_id' => Setting::get('signup_default_plan_id', ''),
            'support_email' => Setting::get('support_email', config('mail.from.address')),

            // Subscription lifecycle (automatic rules)
            'subscription_trial_reminder_days_before' => (int) Setting::get('subscription_trial_reminder_days_before', 3),
            'subscription_grace_period_days' => (int) Setting::get('subscription_grace_period_days', 3),
            'subscription_suspend_after_grace_days' => (int) Setting::get('subscription_suspend_after_grace_days', 4),
            'subscription_cancel_after_suspended_days' => (int) Setting::get('subscription_cancel_after_suspended_days', 7),

            // Maintenance
            'maintenance_mode' => Setting::getBool('maintenance_mode'),
            'maintenance_message' => Setting::get('maintenance_message', ''),
            'maintenance_scheduled_start' => Setting::get('maintenance_scheduled_start', ''),
            'maintenance_scheduled_end' => Setting::get('maintenance_scheduled_end', ''),
            'maintenance_allow_super_admin' => Setting::getBool('maintenance_allow_super_admin', true),

            // Email / SMTP
            'mail_smtp_enabled' => Setting::getBool('mail_smtp_enabled', false),
            'mail_smtp_host' => Setting::get('mail_smtp_host', ''),
            'mail_smtp_port' => Setting::get('mail_smtp_port', '587'),
            'mail_smtp_encryption' => Setting::get('mail_smtp_encryption', 'tls'),
            'mail_smtp_username' => Setting::get('mail_smtp_username', ''),
            'mail_smtp_password_configured' => Setting::isConfigured('mail_smtp_password'),
            'mail_from_address' => Setting::get('mail_from_address', config('mail.from.address')),
            'mail_from_name' => Setting::get('mail_from_name', config('mail.from.name')),

            // Storage
            'storage_driver' => Setting::get('storage_driver', 'local'),
            'storage_s3_region' => Setting::get('storage_s3_region', ''),
            'storage_s3_bucket' => Setting::get('storage_s3_bucket', ''),
            'storage_s3_endpoint' => Setting::get('storage_s3_endpoint', ''),
            'storage_s3_url' => Setting::get('storage_s3_url', ''),
            'storage_s3_key_configured' => Setting::isConfigured('storage_s3_key'),
            'storage_s3_secret_configured' => Setting::isConfigured('storage_s3_secret'),
            'storage_max_upload_size_mb' => (int) Setting::get('storage_max_upload_size_mb', 10),

            // Integrations
            'wathq_api_key_configured' => Setting::isConfigured('wathq_api_key'),
        ];

        $featureToggles = collect(FeatureRegistry::gatedKeys())
            ->mapWithKeys(fn ($key) => [$key => [
                'label' => FeatureRegistry::catalog()[$key]['label'],
                'enabled' => PlatformFeatureToggle::isEnabled($key),
                'price' => ModulePricing::get($key),
            ]]);

        $currentBillingCompany = Company::find(Setting::get('platform_billing_company_id'));
        $currentBillingCompanyPendingSyncCount = $currentBillingCompany?->isZatcaOnboarded()
            ? $sync->pendingInvoices($currentBillingCompany)->count()
                + $sync->pendingCreditNotes($currentBillingCompany)->count()
                + $sync->pendingDebitNotes($currentBillingCompany)->count()
            : null;

        return view('admin.settings.edit', [
            'settings' => $settings,
            'featureToggles' => $featureToggles,
            'branding' => PlatformBranding::all(),
            'plans' => Plan::orderBy('sort_order')->get(),
            'dateFormats' => self::DATE_FORMATS,
            'timeFormats' => self::TIME_FORMATS,
            'countries' => self::COUNTRIES,
            'currencies' => Currency::query()->active()->orderBy('sort_order')->get(),
            'billingCompanies' => Company::orderBy('name')->limit(500)->get(['id', 'name']),
            'currentBillingCompany' => $currentBillingCompany,
            'currentBillingCompanyPendingSyncCount' => $currentBillingCompanyPendingSyncCount,
            'languages' => self::LANGUAGES,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'appVersion' => config('daftari.version'),
        ]);
    }

    public function updateGeneral(Request $request)
    {
        $data = $request->validate([
            'general_platform_name' => ['required', 'string', 'max:255'],
            'general_platform_url' => ['required', 'url', 'max:255'],
            'general_default_country' => ['required', 'string', Rule::in(array_keys(self::COUNTRIES))],
            'general_default_timezone' => ['required', 'string', Rule::in(\DateTimeZone::listIdentifiers())],
            'general_default_language' => ['required', 'string', Rule::in(array_keys(self::LANGUAGES))],
            'general_default_currency' => ['required', 'string', Rule::in($this->activeCurrencyCodes())],
            'general_date_format' => ['required', 'string', Rule::in(self::DATE_FORMATS)],
            'general_time_format' => ['required', 'string', Rule::in(self::TIME_FORMATS)],
            'general_fiscal_year_start' => ['required', 'integer', 'min:1', 'max:12'],
            'general_allow_registrations' => ['nullable', 'boolean'],
            'general_allow_demo_accounts' => ['nullable', 'boolean'],
        ]);

        foreach (['general_platform_name', 'general_platform_url', 'general_default_country', 'general_default_timezone', 'general_default_language', 'general_default_currency', 'general_date_format', 'general_time_format', 'general_fiscal_year_start'] as $key) {
            Setting::set($key, (string) $data[$key]);
        }

        Setting::set('general_allow_registrations', $request->boolean('general_allow_registrations') ? '1' : '0');
        Setting::set('general_allow_demo_accounts', $request->boolean('general_allow_demo_accounts') ? '1' : '0');

        AuditLog::record('settings.update_general', null, __('Updated general platform settings'));

        return back()->with('status', __('General settings saved.'));
    }

    /**
     * Platform-wide master switch per gated FeatureRegistry entry — see
     * PlatformFeatureToggle and FeatureAccessService::enabled(). A field
     * missing from the submitted form (an unchecked checkbox) is treated
     * as "off," so every gated key is set explicitly on every save
     * rather than only ever being turned on.
     */
    public function updateFeatures(Request $request)
    {
        $gatedKeys = FeatureRegistry::gatedKeys();

        $request->validate([
            'features' => ['nullable', 'array'],
            'features.*' => [Rule::in($gatedKeys)],
            'prices' => ['nullable', 'array'],
            'prices.*' => ['nullable', 'numeric', 'min:0'],
        ]);

        $enabledKeys = $request->input('features', []);
        $prices = $request->input('prices', []);

        foreach ($gatedKeys as $key) {
            PlatformFeatureToggle::setEnabled($key, in_array($key, $enabledKeys, true));
            ModulePricing::set($key, isset($prices[$key]) && $prices[$key] !== '' ? (float) $prices[$key] : null);
        }

        AuditLog::record('settings.update_features', null, __('Updated platform feature toggles'));

        return back()->with('status', __('Feature settings saved.'));
    }

    public function updateIdentity(Request $request)
    {
        $maxKb = $this->maxUploadKb();

        $data = $request->validate([
            'platform_name' => ['required', 'string', 'max:255'],
            'platform_name_ar' => ['nullable', 'string', 'max:255'],
            'platform_vat_number' => ['nullable', 'string', 'max:20'],
            'platform_cr_number' => ['nullable', 'string', 'max:20'],
            'platform_address' => ['nullable', 'string', 'max:255'],
            'platform_phone' => ['nullable', 'string', 'max:30'],
            'platform_email' => ['nullable', 'email', 'max:255'],
            'platform_website' => ['nullable', 'url', 'max:255'],
            'platform_billing_company_id' => ['nullable', 'exists:companies,id'],
            'platform_billing_invoice_prefix' => ['nullable', 'string', 'max:10'],
            'logo' => ['nullable', 'image', 'max:'.$maxKb],
            'favicon' => ['nullable', 'image', 'mimes:png,ico,jpg,jpeg,webp', 'max:'.$maxKb],
        ]);

        foreach (['platform_name', 'platform_name_ar', 'platform_vat_number', 'platform_cr_number', 'platform_address', 'platform_phone', 'platform_email', 'platform_website', 'platform_billing_company_id', 'platform_billing_invoice_prefix'] as $key) {
            Setting::set($key, $data[$key] ?? '');
        }

        $this->replaceUpload($request, 'logo', 'platform_logo_path', 'platform');
        $this->replaceUpload($request, 'favicon', 'platform_favicon_path', 'platform');

        AuditLog::record('settings.update_identity', null, __('Updated platform identity settings'));

        return back()->with('status', __('Platform identity saved.'));
    }

    public function updateBranding(Request $request)
    {
        $maxKb = $this->maxUploadKb();

        $data = $request->validate([
            'branding_primary_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'branding_secondary_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'branding_sidebar_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'login_logo' => ['nullable', 'image', 'max:'.$maxKb],
            'pdf_logo' => ['nullable', 'image', 'max:'.$maxKb],
            'email_logo' => ['nullable', 'image', 'max:'.$maxKb],
            'favicon' => ['nullable', 'image', 'mimes:png,ico,jpg,jpeg,webp', 'max:'.$maxKb],
            'social_image' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:'.$maxKb],
        ]);

        foreach (['branding_primary_color', 'branding_secondary_color', 'branding_sidebar_color'] as $key) {
            Setting::set($key, $data[$key] ?? '');
        }

        $this->replaceUpload($request, 'login_logo', 'branding_login_logo_path', 'branding');
        $this->replaceUpload($request, 'pdf_logo', 'branding_pdf_logo_path', 'branding');
        $this->replaceUpload($request, 'email_logo', 'branding_email_logo_path', 'branding');
        $this->replaceUpload($request, 'favicon', 'platform_favicon_path', 'platform');
        $this->replaceUpload($request, 'social_image', 'branding_social_image_path', 'branding');

        AuditLog::record('settings.update_branding', null, __('Updated platform branding'));

        return back()->with('status', __('Branding saved.'));
    }

    public function updateSignup(Request $request)
    {
        $data = $request->validate([
            'trial_days' => ['required', 'integer', 'min:1', 'max:365'],
            'general_allow_registrations' => ['nullable', 'boolean'],
            'signup_require_email_verification' => ['nullable', 'boolean'],
            'signup_require_phone_verification' => ['nullable', 'boolean'],
            'signup_default_plan_id' => ['nullable', 'exists:plans,id'],
            'support_email' => ['required', 'email', 'max:255'],
            'subscription_trial_reminder_days_before' => ['required', 'integer', 'min:1', 'max:30'],
            'subscription_grace_period_days' => ['required', 'integer', 'min:0', 'max:90'],
            'subscription_suspend_after_grace_days' => ['required', 'integer', 'min:0', 'max:90'],
            'subscription_cancel_after_suspended_days' => ['required', 'integer', 'min:0', 'max:365'],
        ]);

        Setting::set('trial_days', (string) $data['trial_days']);
        Setting::set('support_email', $data['support_email']);
        Setting::set('signup_default_plan_id', $data['signup_default_plan_id'] ?? '');
        Setting::set('general_allow_registrations', $request->boolean('general_allow_registrations') ? '1' : '0');
        Setting::set('signup_require_email_verification', $request->boolean('signup_require_email_verification') ? '1' : '0');
        Setting::set('signup_require_phone_verification', $request->boolean('signup_require_phone_verification') ? '1' : '0');
        Setting::set('subscription_trial_reminder_days_before', (string) $data['subscription_trial_reminder_days_before']);
        Setting::set('subscription_grace_period_days', (string) $data['subscription_grace_period_days']);
        Setting::set('subscription_suspend_after_grace_days', (string) $data['subscription_suspend_after_grace_days']);
        Setting::set('subscription_cancel_after_suspended_days', (string) $data['subscription_cancel_after_suspended_days']);

        AuditLog::record('settings.update_signup', null, __('Updated signup settings'));

        return back()->with('status', __('Signup settings saved.'));
    }

    public function updateMaintenance(Request $request)
    {
        $data = $request->validate([
            'maintenance_mode' => ['nullable', 'boolean'],
            'maintenance_message' => ['nullable', 'string', 'max:1000'],
            'maintenance_scheduled_start' => ['nullable', 'date'],
            'maintenance_scheduled_end' => ['nullable', 'date', 'after:maintenance_scheduled_start'],
            'maintenance_allow_super_admin' => ['nullable', 'boolean'],
        ]);

        Setting::set('maintenance_mode', $request->boolean('maintenance_mode') ? '1' : '0');
        Setting::set('maintenance_message', $data['maintenance_message'] ?? '');
        Setting::set('maintenance_scheduled_start', $data['maintenance_scheduled_start'] ?? '');
        Setting::set('maintenance_scheduled_end', $data['maintenance_scheduled_end'] ?? '');
        Setting::set('maintenance_allow_super_admin', $request->boolean('maintenance_allow_super_admin') ? '1' : '0');

        AuditLog::record('settings.update_maintenance', null, __('Updated maintenance settings'));

        return back()->with('status', __('Maintenance settings saved.'));
    }

    /**
     * Lets a super admin point outgoing mail at their own SMTP account
     * instead of editing .env and redeploying — see
     * AppServiceProvider::configureMailDriver(), which reads these Setting
     * rows and overrides config('mail.*') on every request when
     * mail_smtp_enabled is on. Leaving it off keeps the app on whatever
     * MAIL_MAILER is set to in .env (defaults to "log", i.e. no email sent
     * at all — the #1 thing an operator forgets before going live).
     */
    public function updateMail(Request $request)
    {
        $data = $request->validate([
            'mail_smtp_enabled' => ['nullable', 'boolean'],
            'mail_smtp_host' => ['nullable', 'string', 'max:255', 'required_if:mail_smtp_enabled,1'],
            'mail_smtp_port' => ['nullable', 'integer', 'min:1', 'max:65535', 'required_if:mail_smtp_enabled,1'],
            'mail_smtp_encryption' => ['required', Rule::in(['tls', 'ssl', 'none'])],
            'mail_smtp_username' => ['nullable', 'string', 'max:255'],
            'mail_smtp_password' => ['nullable', 'string', 'max:255'],
            'mail_from_address' => ['required', 'email', 'max:255'],
            'mail_from_name' => ['required', 'string', 'max:255'],
        ]);

        Setting::set('mail_smtp_enabled', $request->boolean('mail_smtp_enabled') ? '1' : '0');
        Setting::set('mail_smtp_host', $data['mail_smtp_host'] ?? '');
        Setting::set('mail_smtp_port', (string) ($data['mail_smtp_port'] ?? '587'));
        Setting::set('mail_smtp_encryption', $data['mail_smtp_encryption']);
        Setting::set('mail_smtp_username', $data['mail_smtp_username'] ?? '');
        Setting::set('mail_from_address', $data['mail_from_address']);
        Setting::set('mail_from_name', $data['mail_from_name']);

        // Never re-displayed, so a blank field means "keep the existing
        // password", not "clear it" — same convention as the S3 secret
        // fields above.
        if (filled($data['mail_smtp_password'] ?? null)) {
            Setting::set('mail_smtp_password', $data['mail_smtp_password'], encrypted: true);
        }

        AuditLog::record('settings.update_mail', null, __('Updated SMTP mail settings'));

        return back()->with('status', __('Email settings saved.'));
    }

    /**
     * Sends one real message through whatever's currently saved (including
     * an unsaved-but-just-submitted form, so an admin can verify a new
     * password works before committing to it) — the only way to actually
     * confirm SMTP credentials are correct short of waiting for a real
     * customer email to silently fail.
     */
    public function testMail(Request $request)
    {
        $data = $request->validate([
            'test_email' => ['required', 'email', 'max:255'],
        ]);

        $overrides = $request->only(['mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_username', 'mail_from_address', 'mail_from_name']);
        $password = filled($request->input('mail_smtp_password'))
            ? $request->input('mail_smtp_password')
            : Setting::get('mail_smtp_password');

        if (blank($overrides['mail_smtp_host'] ?? null)) {
            return back()->withErrors(['mail_test' => __('Enter and save an SMTP host before sending a test email.')]);
        }

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $overrides['mail_smtp_host'],
            'mail.mailers.smtp.port' => (int) ($overrides['mail_smtp_port'] ?: 587),
            'mail.mailers.smtp.encryption' => ($overrides['mail_smtp_encryption'] ?? 'tls') === 'none' ? null : $overrides['mail_smtp_encryption'],
            'mail.mailers.smtp.username' => $overrides['mail_smtp_username'] ?? null,
            'mail.mailers.smtp.password' => $password,
            'mail.from.address' => $overrides['mail_from_address'] ?: config('mail.from.address'),
            'mail.from.name' => $overrides['mail_from_name'] ?: config('mail.from.name'),
        ]);

        try {
            Mail::to($data['test_email'])
                ->send(new SmtpTestMail(Setting::get('general_platform_name', config('app.name'))));
        } catch (\Throwable $e) {
            AuditLog::record('settings.mail_test_failed', null, __('SMTP test email failed'));

            return back()->withErrors(['mail_test' => __('Failed to send: :message', ['message' => $e->getMessage()])]);
        }

        AuditLog::record('settings.mail_test_sent', null, __('Sent a test email to verify SMTP settings'));

        return back()->with('status', __('Test email sent to :email.', ['email' => $data['test_email']]));
    }

    public function updateStorage(Request $request)
    {
        $data = $request->validate([
            'storage_driver' => ['required', Rule::in(['local', 's3'])],
            'storage_s3_key' => ['nullable', 'string', 'max:255'],
            'storage_s3_secret' => ['nullable', 'string', 'max:255'],
            'storage_s3_region' => ['nullable', 'string', 'max:100', 'required_if:storage_driver,s3'],
            'storage_s3_bucket' => ['nullable', 'string', 'max:255', 'required_if:storage_driver,s3'],
            'storage_s3_endpoint' => ['nullable', 'url', 'max:255'],
            'storage_s3_url' => ['nullable', 'url', 'max:255'],
            'storage_max_upload_size_mb' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        Setting::set('storage_driver', $data['storage_driver']);
        Setting::set('storage_s3_region', $data['storage_s3_region'] ?? '');
        Setting::set('storage_s3_bucket', $data['storage_s3_bucket'] ?? '');
        Setting::set('storage_s3_endpoint', $data['storage_s3_endpoint'] ?? '');
        Setting::set('storage_s3_url', $data['storage_s3_url'] ?? '');
        Setting::set('storage_max_upload_size_mb', (string) $data['storage_max_upload_size_mb']);

        // Only overwrite a stored secret when the admin actually typed a new
        // one — never re-displayed, so a blank field means "keep the
        // existing value", not "clear it".
        if (filled($data['storage_s3_key'] ?? null)) {
            Setting::set('storage_s3_key', $data['storage_s3_key'], encrypted: true);
        }

        if (filled($data['storage_s3_secret'] ?? null)) {
            Setting::set('storage_s3_secret', $data['storage_s3_secret'], encrypted: true);
        }

        AuditLog::record('settings.update_storage', null, __('Updated storage settings'));

        return back()->with('status', __('Storage settings saved.'));
    }

    /**
     * One Wathq (Ministry of Commerce) API subscription, held at the
     * platform level and used on behalf of every tenant — a small
     * construction subcontractor realistically won't have their own
     * direct Wathq subscription, so this works the same way the SaaS
     * vendor already holds its own Unifonic/Meta credentials for
     * company-level SMS/WhatsApp... except here it's the platform, not
     * each company, that holds the one key. See WathqService for the
     * actual CR and National Address lookups this enables, and
     * WathqLookupController for the "Verify via Wathq" buttons on the
     * Client/Supplier forms.
     */
    public function updateIntegrations(Request $request)
    {
        $data = $request->validate([
            'wathq_api_key' => ['nullable', 'string', 'max:255'],
        ]);

        if (filled($data['wathq_api_key'] ?? null)) {
            Setting::set('wathq_api_key', $data['wathq_api_key'], encrypted: true);
        }

        AuditLog::record('settings.update_integrations', null, __('Updated integrations settings'));

        return back()->with('status', __('Integrations settings saved.'));
    }

    public function runSystemAction(Request $request, string $action)
    {
        $commands = [
            'cache-clear' => 'cache:clear',
            'config-cache' => 'config:cache',
            'route-cache' => 'route:cache',
            'view-cache' => 'view:cache',
        ];

        abort_unless(array_key_exists($action, $commands), 404);

        try {
            Artisan::call($commands[$action]);
            $output = trim(Artisan::output());
        } catch (\Throwable $e) {
            AuditLog::record('settings.system_action_failed', null, __('System action failed: :action', ['action' => $action]));

            return back()->withErrors(['system' => __('Action failed: :message', ['message' => $e->getMessage()])]);
        }

        AuditLog::record('settings.system_action', null, __('Ran system action: :action', ['action' => $action]));

        return back()->with('status', $output !== '' ? $output : __('Action completed: :action', ['action' => $action]));
    }

    private function maxUploadKb(): int
    {
        return ((int) Setting::get('storage_max_upload_size_mb', 10)) * 1024;
    }

    private function replaceUpload(Request $request, string $field, string $settingKey, string $folder): void
    {
        if (! $request->hasFile($field)) {
            return;
        }

        $existing = Setting::get($settingKey);
        if ($existing) {
            Storage::disk('public')->delete($existing);
        }

        Setting::set($settingKey, $request->file($field)->store($folder, 'public'));
    }
}
