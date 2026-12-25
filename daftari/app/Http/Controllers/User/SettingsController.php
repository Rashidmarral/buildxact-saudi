<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesStorageQuota;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Rules\SaudiCrNumber;
use App\Rules\SaudiPhoneNumber;
use App\Rules\SaudiVatNumber;
use App\Support\UserAgentSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SettingsController extends Controller
{
    use EnforcesStorageQuota;

    /**
     * Company compliance documents commonly required in Saudi Arabia. Not
     * all are mandatory for every business (e.g. Zakat certificate only
     * applies to Saudi/GCC-owned companies), so these are offered as
     * labeled options rather than enforced — the readiness checklist
     * covers what ZATCA itself actually requires.
     */
    public const DOCUMENT_TYPES = [
        'cr' => 'Commercial Registration (CR)',
        'vat_certificate' => 'VAT Certificate',
        'national_address_certificate' => 'National Address Certificate',
        'zakat_certificate' => 'Zakat / Tax Certificate',
        'municipality_license' => 'Municipality License',
        'chamber_of_commerce' => 'Chamber of Commerce Membership',
        'gosi_certificate' => 'GOSI Certificate',
        'other' => 'Other',
    ];

    public function index()
    {
        $company = Auth::user()->company;
        $branches = Branch::orderBy('name')->get();
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('name')->get();
        $documents = $company->documents;
        $sessions = $this->activeSessions();

        return view('user.settings.index', compact('company', 'branches', 'bankAccounts', 'documents', 'sessions'));
    }

    /**
     * Only meaningful on the "database" session driver — other drivers
     * (file, redis, etc.) don't expose a queryable list of active sessions,
     * so the view falls back to a plain explanation instead of a table.
     */
    protected function activeSessions()
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        return DB::table('sessions')
            ->where('user_id', Auth::id())
            ->orderByDesc('last_activity')
            ->get()
            ->map(function ($session) {
                $session->is_current_device = $session->id === session()->getId();
                $session->device = UserAgentSummary::describe($session->user_agent);
                $session->last_active = Carbon::createFromTimestamp($session->last_activity);

                return $session;
            });
    }

    public function update(Request $request)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', new SaudiVatNumber],
            'cr_number' => ['nullable', 'string', new SaudiCrNumber],
            'alternative_seller_id_type' => ['nullable', 'in:commercial_registration,momra_license,mhrsd_license,passport_number,gcc_id,other_id'],
            'alternative_seller_id' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'building_number' => ['nullable', 'string', 'max:20'],
            'street_name' => ['nullable', 'string', 'max:255'],
            'district' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'additional_number' => ['nullable', 'string', 'max:20'],
            'short_address' => ['nullable', 'string', 'max:10'],
            'phone' => ['nullable', 'string', new SaudiPhoneNumber],
            'email' => ['nullable', 'email', 'max:255'],
            'invoice_prefix' => ['required', 'string', 'max:10'],
            'default_payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'price_lists_enabled' => ['nullable', 'boolean'],
            'customer_po_enabled' => ['nullable', 'boolean'],
            'item_expense_accounts_enabled' => ['nullable', 'boolean'],
            'delivery_from_orders_enabled' => ['nullable', 'boolean'],
            'max_discount_enabled' => ['nullable', 'boolean'],
            'max_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'client_default_discount_enabled' => ['nullable', 'boolean'],
            'early_payment_discount_enabled' => ['nullable', 'boolean'],
            'mileage_rate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'per_diem_rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'early_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'early_discount_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'stock_control' => ['nullable', 'in:off,warn,block'],
            'ip_allowlist' => ['nullable', 'string', 'max:2000', function ($attribute, $value, $fail) use ($request) {
                if (! Auth::user()->isOwner()) {
                    return;
                }
                if ($bad = \App\Support\IpAllowlist::invalid($value)) {
                    $fail(__('Not a valid IP address or range: :list', ['list' => implode(', ', $bad)]));
                } elseif (! \App\Support\IpAllowlist::allows($value, (string) $request->ip())) {
                    // Saving a list that excludes the saver would lock the owner out on the next click.
                    $fail(__('Your current address (:ip) is not in this list — add it first, or you would lock yourself out.', ['ip' => $request->ip()]));
                }
            }],
            'show_payment_terms' => ['nullable', 'boolean'],
            'goods_receipts_enabled' => ['nullable', 'boolean'],
            'branch_document_numbering' => ['nullable', 'boolean'],
            'line_discounts_enabled' => ['nullable', 'boolean'],
            'rounding_tolerance' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'overtime_multiplier' => ['nullable', 'numeric', 'min:1', 'max:5'],
            'inventory_costing_method' => ['nullable', Rule::in(Company::COSTING_METHODS)],
            'inventory_ppv_enabled' => ['nullable', 'boolean'],
            'vat_filed_period_policy' => ['nullable', Rule::in(['off', 'warn', 'block'])],
            'late_fee_enabled' => ['nullable', 'boolean'],
            'due_reminder_enabled' => ['nullable', 'boolean'],
            'quotation_expiry_reminder_enabled' => ['nullable', 'boolean'],
            'quotation_expiry_reminder_email_client' => ['nullable', 'boolean'],
            'quotation_expiry_reminder_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'duplicate_bill_guard' => ['nullable', 'boolean'],
            'new_device_alert' => ['nullable', 'boolean'],
            'warn_below_cost' => ['nullable', 'boolean'],
            'restrict_cost_visibility' => ['nullable', 'boolean'],
            'require_void_reason' => ['nullable', 'boolean'],
            'mark_reprints_as_copy' => ['nullable', 'boolean'],
            'password_min_length' => ['nullable', 'integer', 'min:8', 'max:64'],
            'password_require_complexity' => ['nullable', 'boolean'],
            'password_expiry_days' => ['nullable', 'integer', 'min:30', 'max:730'],
            'require_two_factor' => ['nullable', 'in:,owner,all'],
            'two_factor_grace_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'idle_timeout_minutes' => ['nullable', 'integer', 'min:5', 'max:720'],
            'payment_receipt_email' => ['nullable', 'boolean'],
            'due_reminder_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'auto_statements_enabled' => ['nullable', 'boolean'],
            'supplier_portal_enabled' => ['nullable', 'boolean'],
            'auto_statements_day' => ['nullable', 'integer', 'min:1', 'max:28'],
            'late_fee_type' => ['nullable', 'in:fixed,percent'],
            'late_fee_value' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'late_fee_grace_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'late_fee_vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'primary_customer_type' => ['required', 'in:b2b,b2c,mixed'],
            'negative_number_format' => ['required', 'in:minus,parentheses'],
            'rounding_mode' => ['required', Rule::in(Company::ROUNDING_MODES)],
            'timezone' => ['nullable', 'string', Rule::in(\DateTimeZone::listIdentifiers())],
            'date_format' => ['nullable', 'in:d/m/Y,m/d/Y,Y-m-d,d-m-Y'],
            'time_format' => ['nullable', 'in:24h,12h'],
            'fiscal_year_start' => ['nullable', 'integer', 'min:1', 'max:12'],
            'books_start_date' => ['nullable', 'date'],
            'document_numbering_resets_yearly' => ['nullable', 'boolean'],
            'vat_filing_frequency' => ['nullable', 'in:quarterly,monthly'],
            'default_branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'default_bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'logo' => ['nullable', 'image', 'max:2048'],
            'favicon' => ['nullable', 'image', 'mimes:png,ico,jpg,jpeg,webp', 'max:512'],
            'stamp' => ['nullable', 'image', 'max:2048'],
            'stamp_size' => ['nullable', 'integer', 'min:60', 'max:260'],
        ]);

        $company = Auth::user()->company;
        unset($data['logo'], $data['favicon'], $data['stamp']);
        $data['document_numbering_resets_yearly'] = $request->boolean('document_numbering_resets_yearly');

        if ($request->hasFile('logo')) {
            if ($company->logo_path) {
                Storage::disk('public')->delete($company->logo_path);
            }
            $data['logo_path'] = $request->file('logo')->store('logos', 'public');
        }

        if ($request->hasFile('favicon')) {
            if ($company->favicon_path) {
                Storage::disk('public')->delete($company->favicon_path);
            }
            $data['favicon_path'] = $request->file('favicon')->store('favicons', 'public');
        }

        if ($request->hasFile('stamp') && $company->hasFeature('stamps')) {
            if ($company->stamp_path) {
                Storage::disk('public')->delete($company->stamp_path);
            }
            $data['stamp_path'] = $request->file('stamp')->store('stamps', 'public');
        }

        foreach (['vat_filed_period_policy' => 'warn', 'inventory_ppv_enabled' => false, 'item_expense_accounts_enabled' => false, 'warn_below_cost' => false, 'restrict_cost_visibility' => false, 'require_void_reason' => false, 'mark_reprints_as_copy' => false, 'password_require_complexity' => false, 'password_min_length' => 8, 'max_discount_enabled' => false, 'delivery_from_orders_enabled' => false, 'client_default_discount_enabled' => false, 'branch_document_numbering' => false, 'new_device_alert' => false, 'duplicate_bill_guard' => false, 'payment_receipt_email' => false, 'due_reminder_enabled' => false, 'due_reminder_days' => 3, 'quotation_expiry_reminder_enabled' => false, 'quotation_expiry_reminder_email_client' => false, 'quotation_expiry_reminder_days' => 3, 'late_fee_value' => 0, 'late_fee_grace_days' => 0, 'late_fee_vat_rate' => 15, 'late_fee_enabled' => false, 'auto_statements_enabled' => false, 'supplier_portal_enabled' => false, 'auto_statements_day' => 1, 'late_fee_type' => 'fixed', 'price_lists_enabled' => false, 'customer_po_enabled' => false, 'early_payment_discount_enabled' => false, 'show_payment_terms' => false, 'goods_receipts_enabled' => false, 'line_discounts_enabled' => false, 'rounding_tolerance' => 0, 'overtime_multiplier' => 1.5, 'inventory_costing_method' => 'standard', 'stock_control' => 'off'] as $key => $default) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                $data[$key] = $default;
            }
        }

        // Only the owner may change who can sign in — anyone else with the
        // Settings permission could otherwise lock the owner out.
        if (! Auth::user()->isOwner()) {
            unset($data['ip_allowlist']);
        } elseif (array_key_exists('ip_allowlist', $data)) {
            $data['ip_allowlist'] = implode("\n", \App\Support\IpAllowlist::entries($data['ip_allowlist'])) ?: null;
        }

        // Two-factor requirement: only the owner may change it (anyone else with
        // the Settings permission could otherwise lock the owner out). Switching
        // it on starts a grace period; switching it off clears it.
        if (! Auth::user()->isOwner()) {
            unset($data['require_two_factor'], $data['two_factor_grace_days'], $data['idle_timeout_minutes']);
        } elseif (array_key_exists('require_two_factor', $data)) {
            $data['require_two_factor'] = $data['require_two_factor'] ?: null;
            if ($data['require_two_factor'] === null) {
                $data['two_factor_enforce_from'] = null;
            } elseif ($company->require_two_factor !== $data['require_two_factor'] || $company->two_factor_enforce_from === null) {
                $data['two_factor_enforce_from'] = now()->addDays((int) ($data['two_factor_grace_days'] ?? 7));
            }
        }
        unset($data['two_factor_grace_days']);

        $company->update($data);

        return back()->with('status', __('Settings saved.'));
    }

    public function storeDocument(Request $request)
    {
        if ($rejected = $this->rejectIfStorageQuotaReached(Auth::user()->company)) {
            return $rejected;
        }

        $data = $request->validate([
            'document_type' => ['required', Rule::in(array_keys(self::DOCUMENT_TYPES))],
            'expiry_date' => ['nullable', 'date'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $company = Auth::user()->company;
        $file = $data['file'];
        $path = $file->store('company-documents', 'public');

        Attachment::create([
            'company_id' => $company->id,
            'attachable_type' => Company::class,
            'attachable_id' => $company->id,
            'uploaded_by' => Auth::id(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $file->getSize(),
            'mime_type' => $file->getClientMimeType(),
            'document_type' => $data['document_type'],
            'expiry_date' => $data['expiry_date'] ?? null,
        ]);

        return back()->with('status', __('Document uploaded.'));
    }

    public function destroyDocument(Attachment $attachment)
    {
        abort_if($attachment->company_id !== Auth::user()->company_id, 404);

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return back()->with('status', __('Document removed.'));
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', \App\Support\PasswordPolicy::rule(Auth::user()->company)],
        ]);

        $user = Auth::user();

        if (! Hash::check($request->string('current_password'), $user->password)) {
            return back()->withErrors(['current_password' => __('The current password is incorrect.')]);
        }

        $user->update(['password' => Hash::make($request->string('password'))]);

        AuditLog::record('auth.password_changed', $user, __('Changed account password'));

        // Security audit finding D-7: a stolen session cookie used to
        // survive a password change indefinitely — the only way to kill
        // other sessions was the separate, manual "log out other
        // sessions" action below, which the legitimate owner would have
        // no reason to also click. Changing the password is exactly the
        // moment every *other* session should be forced to re-authenticate;
        // the one making this request stays alive (it just proved it
        // still knows the password).
        $this->logoutOtherSessionsExceptCurrent($user->id);

        return back()->with('status', __('Password updated.'));
    }

    /**
     * Revokes every other session belonging to this user, keeping the one
     * making this request alive. Requires the current password first —
     * matching the change-password form above — so that anyone with brief
     * access to an already-open, unlocked browser can't silently kick the
     * real owner's other devices without knowing their password.
     */
    public function logoutOtherSessions(Request $request)
    {
        $request->validate(['current_password' => ['required', 'string']]);

        $user = Auth::user();

        if (! Hash::check($request->string('current_password'), $user->password)) {
            return back()->withErrors(['sessions_current_password' => __('The current password is incorrect.')]);
        }

        $this->logoutOtherSessionsExceptCurrent($user->id);

        return back()->with('status', __('Logged out of all other sessions.'));
    }

    private function logoutOtherSessionsExceptCurrent(int $userId): void
    {
        if (config('session.driver') === 'database') {
            DB::table('sessions')
                ->where('user_id', $userId)
                ->where('id', '!=', session()->getId())
                ->delete();
        }
    }

    public function destroySession(Request $request, string $sessionId)
    {
        abort_unless(config('session.driver') === 'database', 404);
        abort_if($sessionId === session()->getId(), 422);

        DB::table('sessions')
            ->where('user_id', Auth::id())
            ->where('id', $sessionId)
            ->delete();

        return back()->with('status', __('Session logged out.'));
    }
}
