<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Invoice;
use App\Models\PrepaymentInvoice;
use App\Models\ZatcaCreditNoteLog;
use App\Models\ZatcaDebitNoteLog;
use App\Models\ZatcaEnvironmentCredential;
use App\Models\ZatcaInvoiceLog;
use App\Services\Zatca\ZatcaApiClient;
use App\Services\Zatca\ZatcaCertificateService;
use App\Services\Zatca\ZatcaCryptoService;
use App\Services\Zatca\ZatcaSyncService;
use App\Services\Zatca\ZatcaXadesSigner;
use App\Services\Zatca\ZatcaXmlGenerator;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class ZatcaController extends Controller
{
    use ResolvesPerPage;

    public function dashboard(Request $request)
    {
        $company = Auth::user()->company;
        $mode = $company->zatcaIntegrationMode();

        // The onboarding wizard, sync logs, and sync settings are only
        // meaningful once Phase 2 is actually the selected mode — skip
        // building them for Disabled/Phase 1 rather than running five
        // queries the view won't render anything from.
        if ($mode !== Company::ZATCA_MODE_PHASE2) {
            return view('user.zatca.dashboard', [
                'company' => $company,
                'mode' => $mode,
                'canUsePhase2' => $company->hasFeature('zatca_phase2'),
            ]);
        }

        // Prepayment (386) submissions share this same table (see the
        // add_prepayment_support_to_zatca_invoice_logs_table migration)
        // so the ICV counter stays correct across every document type —
        // excluded here and given their own section below instead of
        // being mixed into "Invoices".
        $logs = ZatcaInvoiceLog::with('invoice')
            ->where('company_id', $company->id)
            ->whereNotNull('invoice_id')
            ->latest('id')
            ->paginate($this->resolvePerPage($request, 15, 'invoice_per_page'), ['*'], 'invoice_page')
            ->withQueryString();

        $prepaymentLogs = ZatcaInvoiceLog::with('prepaymentInvoice')
            ->where('company_id', $company->id)
            ->whereNotNull('prepayment_invoice_id')
            ->latest('id')
            ->paginate($this->resolvePerPage($request, 15, 'prepayment_per_page'), ['*'], 'prepayment_page')
            ->withQueryString();

        $creditNoteLogs = ZatcaCreditNoteLog::with('creditNote')
            ->where('company_id', $company->id)
            ->latest('id')
            ->paginate($this->resolvePerPage($request, 15, 'credit_note_per_page'), ['*'], 'credit_note_page')
            ->withQueryString();

        $debitNoteLogs = ZatcaDebitNoteLog::with('debitNote')
            ->where('company_id', $company->id)
            ->latest('id')
            ->paginate($this->resolvePerPage($request, 15, 'debit_note_per_page'), ['*'], 'debit_note_page')
            ->withQueryString();

        $stats = [
            'cleared' => ZatcaInvoiceLog::where('company_id', $company->id)->where('status', 'cleared')->count(),
            'reported' => ZatcaInvoiceLog::where('company_id', $company->id)->where('status', 'reported')->count(),
            'failed' => ZatcaInvoiceLog::where('company_id', $company->id)->where('status', 'failed')->count(),
            'queued' => ZatcaInvoiceLog::where('company_id', $company->id)->where('status', 'queued')->count(),
        ];

        $sync = app(ZatcaSyncService::class);
        $pendingInvoicesList = $sync->pendingInvoices($company)->load('client');
        $pendingPrepaymentInvoicesList = $sync->pendingPrepaymentInvoices($company)->load('client');
        $pendingCreditNotesList = $sync->pendingCreditNotes($company)->load('client');
        $pendingDebitNotesList = $sync->pendingDebitNotes($company)->load('client');

        return view('user.zatca.dashboard', [
            'company' => $company,
            'mode' => $mode,
            'canUsePhase2' => true,
            'logs' => $logs,
            'prepaymentLogs' => $prepaymentLogs,
            'creditNoteLogs' => $creditNoteLogs,
            'debitNoteLogs' => $debitNoteLogs,
            'stats' => $stats,
            'pendingInvoicesList' => $pendingInvoicesList,
            'pendingPrepaymentInvoicesList' => $pendingPrepaymentInvoicesList,
            'pendingCreditNotesList' => $pendingCreditNotesList,
            'pendingDebitNotesList' => $pendingDebitNotesList,
            'pendingCount' => $pendingInvoicesList->count(),
            'pendingPrepaymentCount' => $pendingPrepaymentInvoicesList->count(),
            'pendingCreditNoteCount' => $pendingCreditNotesList->count(),
            'pendingDebitNoteCount' => $pendingDebitNotesList->count(),
            'environments' => ZatcaApiClient::BASE_URLS,
            'readiness' => $company->zatcaReadinessChecklist(),
            'goLive' => app(\App\Services\Zatca\ZatcaReadinessService::class)->check($company),
            'certificateExpiry' => $this->certificateExpiry($company),
        ]);
    }

    /**
     * The production certificate (once issued) is the one actually
     * signing real submissions; the compliance certificate is the only
     * one that exists before that, so it's the relevant one to warn
     * about during onboarding/compliance-check. Returns null rather than
     * throwing if the stored CSID can't be parsed (a legacy or malformed
     * value) — an expiry warning is a nice-to-have, not something that
     * should ever break the dashboard from loading.
     */
    private function certificateExpiry(Company $company): ?array
    {
        $certificateBase64 = $company->zatca_production_csid ?: $company->zatca_compliance_csid;

        if (! $certificateBase64) {
            return null;
        }

        try {
            $validTo = app(ZatcaCertificateService::class)->validTo($certificateBase64);
        } catch (Throwable) {
            return null;
        }

        return [
            'expires_at' => $validTo,
            'source' => $company->zatca_production_csid ? 'production' : 'compliance',
            'days_remaining' => (int) now()->diffInDays($validTo, false),
        ];
    }

    /**
     * The top-level Disabled / Phase 1 / Phase 2 switch — reachable
     * regardless of plan (see routes/web.php) so a company without the
     * zatca_phase2 feature can still see and choose between Disabled and
     * Phase 1. Selecting Phase 2 itself still requires the plan feature;
     * rejected server-side, not just hidden in the view, since the radio
     * value is otherwise just another form field.
     */
    public function updateMode(Request $request): RedirectResponse
    {
        $company = Auth::user()->company;

        $data = $request->validate([
            'zatca_integration_mode' => ['required', Rule::in(Company::ZATCA_MODES)],
        ]);

        if ($data['zatca_integration_mode'] === Company::ZATCA_MODE_PHASE2 && ! $company->hasFeature('zatca_phase2')) {
            return back()->withErrors(['zatca_integration_mode' => __('Phase 2 (FATOORA) requires a plan that includes ZATCA Phase 2 — upgrade your plan to enable it.')]);
        }

        $company->update(['zatca_integration_mode' => $data['zatca_integration_mode']]);

        // Security audit finding M-15: ZATCA credential/configuration
        // changes went completely unlogged on the user-facing side (the
        // admin-side equivalent already logs these).
        AuditLog::record('zatca.mode_update', $company, __('Set ZATCA integration mode to :mode', ['mode' => $data['zatca_integration_mode']]));

        return back()->with('status', __('ZATCA integration mode updated.'));
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $company = Auth::user()->company;

        $data = $request->validate([
            'zatca_environment' => ['required', 'in:developer,simulation,production'],
            'zatca_sync_frequency' => ['required', 'in:instant,hourly,daily,weekly,manual'],
            'zatca_sync_b2b' => ['nullable', 'boolean'],
            'zatca_sync_b2c' => ['nullable', 'boolean'],
        ]);

        $data['zatca_sync_b2b'] = $request->boolean('zatca_sync_b2b');
        $data['zatca_sync_b2c'] = $request->boolean('zatca_sync_b2c');

        if (! $data['zatca_sync_b2b'] && ! $data['zatca_sync_b2c']) {
            return back()->with('error', __('Enable at least one of Standard (B2B) or Simplified (B2C) invoicing.'));
        }

        // ZATCA requires every simplified (B2C) tax invoice to be
        // reported within 24 hours of issuance (unlike a standard
        // invoice, which clears before it reaches the buyer). A weekly
        // batch can sit on an invoice for up to 7 days, so it can never
        // reliably meet that deadline — reject the combination outright
        // rather than let a company pick a setting that's already
        // non-compliant the moment it's saved. Daily/manual are left
        // allowed (a daily job run close to issuance usually makes it,
        // and a company on manual is still in control of timing) — see
        // DashboardController::zatcaSlaWarning() for the general,
        // frequency-agnostic safety net that catches those cases too.
        if ($data['zatca_sync_b2c'] && $data['zatca_sync_frequency'] === 'weekly') {
            return back()->withErrors(['zatca_sync_frequency' => __('Simplified (B2C) invoices must be reported to ZATCA within 24 hours of issuance — a weekly sync frequency cannot meet that deadline. Choose Instant, Hourly, or Daily, or turn off Simplified (B2C) invoicing.')]);
        }

        $environment = $data['zatca_environment'];
        unset($data['zatca_environment']);

        // Security audit finding: no row lock against a double-submitted
        // settings save — a narrow, single-tenant-only race, but a real
        // one, since capabilitiesChanged and the environment-switch
        // decision both depend on the company's *current* state. Locking
        // the row and re-deriving both from that locked read (rather than
        // the copy loaded before this request entered the transaction)
        // closes it the same way Company::nextSequenceNumber() already
        // does for document numbering.
        $capabilitiesChanged = false;

        DB::transaction(function () use (&$company, &$capabilitiesChanged, $data, $environment) {
            $locked = Company::where('id', $company->id)->lockForUpdate()->first();

            // These two flags double as the invoice-type capability
            // declared to ZATCA in the CSR itself (via
            // ZatcaCryptoService::generateCsr()): declaring a capability
            // that's actually off here creates compliance-check
            // requirements (and, per ZATCA's Simulation environment, real
            // validation trouble) for an invoice type the company was
            // never going to submit anyway. Changing either one makes
            // every environment's already-issued CSR stale (it declared
            // the old capability set), so every environment's saved
            // onboarding progress is wiped here — not just the one
            // currently active — since switching to any of them
            // afterward would otherwise resurrect a CSR built for the
            // wrong capabilities.
            $capabilitiesChanged = $data['zatca_sync_b2b'] !== (bool) $locked->zatca_sync_b2b
                || $data['zatca_sync_b2c'] !== (bool) $locked->zatca_sync_b2c;

            if ($capabilitiesChanged) {
                ZatcaEnvironmentCredential::where('company_id', $locked->id)->delete();
                $data['zatca_onboarding_status'] = 'not_started';
                $data['zatca_csr'] = null;
                $data['zatca_private_key'] = null;
                $data['zatca_compliance_request_id'] = null;
                $data['zatca_compliance_csid'] = null;
                $data['zatca_compliance_secret'] = null;
                $data['zatca_production_request_id'] = null;
                $data['zatca_production_csid'] = null;
                $data['zatca_production_secret'] = null;
                $data['zatca_linked_at'] = null;
            }

            $locked->fill($data);

            // Switching environments swaps in that environment's own saved
            // onboarding progress (or a blank slate the first time it's
            // visited) instead of discarding whatever the environment
            // being left had already completed — see
            // Company::switchZatcaEnvironment().
            if ($environment !== $locked->zatca_environment) {
                $locked->switchZatcaEnvironment($environment);
            }

            $locked->save();
            $company = $locked;
        });

        AuditLog::record('zatca.settings_update', $company, __('Updated ZATCA sync settings (environment: :env, frequency: :freq):capabilities', [
            'env' => $environment,
            'freq' => $data['zatca_sync_frequency'],
            'capabilities' => $capabilitiesChanged ? __(' — invoice capabilities changed, onboarding progress reset') : '',
        ]));

        return back()->with('status', __('ZATCA sync settings saved.'));
    }

    public function generateCsr(Request $request, ZatcaCryptoService $crypto): RedirectResponse
    {
        $company = Auth::user()->company;

        if ($company->isDemo()) {
            return back()->with('error', DemoMode::zatcaSubmissions());
        }

        if (! $company->isZatcaReady()) {
            return back()->with('error', __('Your company profile is missing information ZATCA requires (VAT number, CR number, or National Address). Complete the readiness checklist below, then generate the CSR.'));
        }

        // Common Name, Organization Unit Name, EGS Serial Number, and
        // Business Category are ZATCA's own free-text organizational
        // identifiers — they aren't derivable from anything else on the
        // company record (Organization Unit in particular is a branch/
        // group identifier, not the VAT number), so they're entered here
        // per company and persisted before generating, rather than
        // computed or hardcoded.
        $data = $request->validate([
            'zatca_common_name' => ['nullable', 'string', 'max:255'],
            'zatca_organization_unit_name' => ['nullable', 'string', 'max:255'],
            'zatca_egs_serial' => ['nullable', 'string', 'max:255'],
            'zatca_business_category' => ['nullable', 'string', 'max:255'],
        ]);
        $company->update($data);

        try {
            $result = $crypto->generateCsr($company);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', __('Could not generate the CSR: :error. This is almost always a server-side OpenSSL configuration issue, not your data — most commonly PHP cannot locate its openssl.cnf file (very common on Windows/XAMPP), or the OpenSSL build on this server does not support the secp256k1 curve ZATCA requires. Check the openssl section of php.ini (or set the OPENSSL_CONF environment variable to a valid openssl.cnf path) and try again.', ['error' => $e->getMessage()]));
        }

        $company->update([
            'zatca_csr' => $result['csr'],
            'zatca_private_key' => $result['private_key'],
            'zatca_onboarding_status' => 'csr_generated',
        ]);

        AuditLog::record('zatca.csr_generate', $company, __('Generated a new ZATCA CSR and private key for the :env environment', ['env' => $company->zatca_environment]));

        return back()->with('status', __('CSR and private key generated. Copy the CSR into the ZATCA Fatoora portal to request an OTP, then continue below.'));
    }

    public function issueComplianceCsid(Request $request, ZatcaApiClient $api): RedirectResponse
    {
        $company = Auth::user()->company;

        $request->validate(['otp' => ['required', 'string', 'max:20']]);

        if ($company->isDemo()) {
            return back()->with('error', DemoMode::zatcaSubmissions());
        }

        if (! $company->zatca_csr) {
            return back()->with('error', __('Generate a CSR first.'));
        }

        try {
            $response = $api->issueComplianceCsid($company->zatca_environment, $company->zatca_csr, $request->string('otp'));
        } catch (Throwable $e) {
            return back()->with('error', __('Could not reach ZATCA: :error', ['error' => $e->getMessage()]));
        }

        if (! $response->successful()) {
            return back()->with('error', __('ZATCA rejected the OTP/CSR (HTTP :code): :body', [
                'code' => $response->status(),
                'body' => $this->truncatedErrorBody($response),
            ]));
        }

        $body = $response->json();

        $company->update([
            'zatca_compliance_request_id' => $body['requestID'] ?? $body['requestId'] ?? null,
            'zatca_compliance_csid' => $body['binarySecurityToken'] ?? null,
            'zatca_compliance_secret' => $body['secret'] ?? null,
            'zatca_onboarding_status' => 'compliance_pending',
        ]);

        AuditLog::record('zatca.compliance_csid_issue', $company, __('Issued a ZATCA compliance CSID for the :env environment', ['env' => $company->zatca_environment]));

        return back()->with('status', __('Compliance CSID issued. Run the compliance checks next.'));
    }

    public function runComplianceCheck(ZatcaSyncService $sync, ZatcaCryptoService $crypto, ZatcaXmlGenerator $xml, ZatcaApiClient $api, ZatcaXadesSigner $signer): RedirectResponse
    {
        $company = Auth::user()->company;

        if ($company->isDemo()) {
            return back()->with('error', DemoMode::zatcaSubmissions());
        }

        if (! $company->zatca_compliance_csid || ! $company->zatca_compliance_secret) {
            return back()->with('error', __('Issue a compliance CSID first.'));
        }

        // ZATCA won't issue a production CSID until the EGS has proven it
        // can generate every document type/profile combination the CSR
        // itself declared support for (ZatcaCryptoService::generateCsr())
        // — tax invoice, credit note, and debit note, in the standard
        // (B2B) profile if zatca_sync_b2b, the simplified (B2C) profile
        // if zatca_sync_b2c, or both. Confirmed via a live
        // "Missing-ComplianceSteps" rejection naming exactly the
        // combinations for whichever profiles were declared.
        $combinations = [
            ...($company->zatca_sync_b2b ? [
                ['code' => '388', 'name' => '0100000', 'label' => __('Standard tax invoice')],
                ['code' => '381', 'name' => '0100000', 'label' => __('Standard credit note')],
                ['code' => '383', 'name' => '0100000', 'label' => __('Standard debit note')],
            ] : []),
            ...($company->zatca_sync_b2c ? [
                ['code' => '388', 'name' => '0200000', 'label' => __('Simplified tax invoice')],
                ['code' => '381', 'name' => '0200000', 'label' => __('Simplified credit note')],
                ['code' => '383', 'name' => '0200000', 'label' => __('Simplified debit note')],
            ] : []),
        ];

        $previousHash = $crypto->genesisHash();
        $failures = [];

        foreach ($combinations as $icv => $combo) {
            $uuid = $xml->newUuid();
            // One shared instant for both the XML's IssueDate/IssueTime and
            // the QR code's own timestamp (KSA-25) — computing them from
            // separate now() calls risks drift (canonicalization + signing
            // both take real time), which fails ZATCA's consistency check
            // between the two.
            //
            // Explicitly UTC, not bare now(): App\Http\Middleware\SetTimezone
            // switches PHP's default timezone to the logged-in company's own
            // timezone for the rest of the request (so dates *display* in
            // their local zone) — a bare now() here would silently return
            // that local wall-clock time while every downstream consumer
            // (the XML, the QR) treats it as UTC, corrupting BT-2 by the
            // zone's UTC offset and, near midnight UTC, tipping the date
            // into "tomorrow" — exactly what produced ZATCA's BR-KSA-04
            // ("issue date must be <= current date") rejection.
            $issuedAt = now('UTC');
            $unsignedXml = $xml->generateComplianceSample($company, $combo['code'], $combo['name'], $previousHash, $uuid, $icv + 1, $issuedAt);
            $hash = $signer->contentHash($unsignedXml);

            // ZATCA's compliance endpoint validates the same fully signed
            // XML (XAdES + embedded QR) that production submissions use,
            // not a plain document — the compliance CSID doubles as the
            // signing certificate for this step.
            [$xmlString] = $sync->buildSignedPayload(
                $company, $unsignedXml, $hash, $company->zatca_compliance_csid,
                $issuedAt, 4.60, 0.60,
            );

            try {
                $response = $api->checkComplianceInvoice(
                    $company->zatca_environment,
                    $company->zatca_compliance_csid,
                    $company->zatca_compliance_secret,
                    base64_encode($xmlString),
                    $hash,
                    $uuid
                );
            } catch (Throwable $e) {
                return back()->with('error', __('Could not reach ZATCA: :error', ['error' => $e->getMessage()]));
            }

            // A prior successful run already satisfied this exact
            // combination — ZATCA remembers that and refuses to accept it
            // again, but that's not a failure, it's already done.
            $alreadyCompliant = ! $response->successful() && Str::contains($response->body(), 'Submitted before');

            if (! $response->successful() && ! $alreadyCompliant) {
                $failures[] = $combo['label'].': HTTP '.$response->status().' — '.$this->truncatedErrorBody($response);
            }

            $previousHash = $hash;
        }

        if ($failures) {
            return back()->with('error', __('Compliance check failed for :count of 6 required document types: :errors', [
                'count' => count($failures),
                'errors' => implode(' | ', $failures),
            ]));
        }

        // The compliance CSID is only valid for this compliance-check call
        // itself — every environment (developer/simulation/production
        // alike) still needs the production CSID exchange next before
        // actual clearance/reporting submissions will be accepted; ZATCA
        // rejects those with a plain 401 otherwise. Confirmed against the
        // reference module's own onboarding flow, which requests the
        // production CSID unconditionally regardless of environment.
        $company->update(['zatca_onboarding_status' => 'compliance_verified']);

        return back()->with('status', __('Compliance checks passed. You can now request the production CSID.'));
    }

    public function issueProductionCsid(ZatcaApiClient $api): RedirectResponse
    {
        $company = Auth::user()->company;

        if ($company->isDemo()) {
            return back()->with('error', DemoMode::zatcaSubmissions());
        }

        // Normally gated on 'compliance_verified', but also allow retrying
        // from 'onboarded' with no zatca_production_csid yet — a state
        // reachable by any company that ran its compliance check before
        // this step existed, when onboarding used to (incorrectly) jump
        // straight to 'onboarded' from the compliance CSID alone. Without
        // this, those companies would be permanently stuck: the status
        // flag already says 'onboarded' so nothing offers this step again,
        // but no production CSID was actually ever issued.
        $eligible = $company->zatca_onboarding_status === 'compliance_verified'
            || ($company->zatca_onboarding_status === 'onboarded' && ! $company->zatca_production_csid);

        if (! $eligible) {
            return back()->with('error', __('Complete the compliance checks first.'));
        }

        try {
            $response = $api->issueProductionCsid(
                $company->zatca_environment,
                $company->zatca_compliance_csid,
                $company->zatca_compliance_secret,
                (string) $company->zatca_compliance_request_id
            );
        } catch (Throwable $e) {
            return back()->with('error', __('Could not reach ZATCA: :error', ['error' => $e->getMessage()]));
        }

        if (! $response->successful()) {
            $company->update(['zatca_onboarding_status' => 'failed']);

            return back()->with('error', __('Could not issue the production CSID (HTTP :code): :body', [
                'code' => $response->status(),
                'body' => $this->truncatedErrorBody($response),
            ]));
        }

        $body = $response->json();

        $company->update([
            'zatca_production_request_id' => $body['requestID'] ?? $body['requestId'] ?? null,
            'zatca_production_csid' => $body['binarySecurityToken'] ?? null,
            'zatca_production_secret' => $body['secret'] ?? null,
            'zatca_onboarding_status' => 'onboarded',
            'zatca_linked_at' => now(),
        ]);

        AuditLog::record('zatca.production_csid_issue', $company, __('Issued a ZATCA production CSID — onboarded for the :env environment', ['env' => $company->zatca_environment]));

        return back()->with('status', __('This company is now onboarded with ZATCA for the :env environment.', ['env' => $company->zatca_environment]));
    }

    public function resetOnboarding(): RedirectResponse
    {
        $company = Auth::user()->company;
        $environment = $company->zatca_environment;

        $company->update([
            'zatca_onboarding_status' => 'not_started',
            'zatca_csr' => null,
            'zatca_private_key' => null,
            'zatca_compliance_request_id' => null,
            'zatca_compliance_csid' => null,
            'zatca_compliance_secret' => null,
            'zatca_production_request_id' => null,
            'zatca_production_csid' => null,
            'zatca_production_secret' => null,
            'zatca_linked_at' => null,
            // Bug found during a compliance review: this reset left the
            // PIH hash chain pointer (zatca_last_invoice_hash) behind. A
            // fresh CSR/CSID is a brand-new device identity as far as
            // ZATCA is concerned — its first invoice must chain from the
            // ZATCA-defined genesis hash (empty-string SHA-256), not from
            // whatever a previous, now-discarded identity last submitted.
            // Leaving the old hash in place meant the next invoice after
            // a reset carried a PIH ZATCA had no record of, while
            // ZatcaSyncService::nextIcv() (a bare count of this
            // environment's zatca_invoice_logs rows) would also restart
            // at 1 if those rows had ever been removed — an inconsistent
            // ICV/PIH pair ZATCA's clearance/reporting validation is
            // built specifically to reject.
            'zatca_last_invoice_hash' => null,
            'zatca_last_sync_at' => null,
            'zatca_icv_counter' => 0,
        ]);

        AuditLog::record('zatca.onboarding_reset', $company, __('Reset ZATCA onboarding progress for the :env environment — CSR, private key, CSIDs, and the invoice hash chain cleared', ['env' => $environment]));

        return back()->with('status', __('Onboarding reset. You can start again from CSR generation.'));
    }

    public function sync(ZatcaSyncService $sync): RedirectResponse
    {
        $company = Auth::user()->company;

        if (! $company->isZatcaOnboarded()) {
            return back()->with('error', __('Complete ZATCA onboarding before syncing invoices.'));
        }

        $invoices = $sync->pendingInvoices($company);
        $prepaymentInvoices = $sync->pendingPrepaymentInvoices($company);
        $creditNotes = $sync->pendingCreditNotes($company);
        $debitNotes = $sync->pendingDebitNotes($company);

        if ($invoices->isEmpty() && $prepaymentInvoices->isEmpty() && $creditNotes->isEmpty() && $debitNotes->isEmpty()) {
            return back()->with('status', __('No pending invoices, credit notes, or debit notes to sync.'));
        }

        $cleared = 0;
        $failed = 0;

        foreach ($invoices as $invoice) {
            $log = $sync->submit($invoice);
            if (in_array($log->status, ['cleared', 'reported'], true)) {
                $cleared++;
            } else {
                $failed++;
            }
        }

        foreach ($prepaymentInvoices as $prepaymentInvoice) {
            $log = $sync->submitPrepaymentInvoice($prepaymentInvoice);
            if (in_array($log->status, ['cleared', 'reported'], true)) {
                $cleared++;
            } else {
                $failed++;
            }
        }

        foreach ($creditNotes as $creditNote) {
            $log = $sync->submitCreditNote($creditNote);
            if (in_array($log->status, ['cleared', 'reported'], true)) {
                $cleared++;
            } else {
                $failed++;
            }
        }

        foreach ($debitNotes as $debitNote) {
            $log = $sync->submitDebitNote($debitNote);
            if (in_array($log->status, ['cleared', 'reported'], true)) {
                $cleared++;
            } else {
                $failed++;
            }
        }

        return back()->with('status', __(':cleared document(s) synced, :failed failed. See the log below.', ['cleared' => $cleared, 'failed' => $failed]));
    }

    /**
     * Syncing one specific document at a time (rather than only the bulk
     * "sync everything pending" action above) lets the user choose which
     * invoice, credit note, or debit note to submit first — useful when
     * only some documents are urgent, or when troubleshooting a single
     * rejection without resubmitting everything else in the queue.
     * {$invoice}/{$creditNote}/{$debitNote} 404 for another company's
     * document via BelongsToCompany's global scope on route-model binding,
     * same as every other single-document route in this controller group.
     */
    public function syncInvoice(Invoice $invoice, ZatcaSyncService $sync): RedirectResponse
    {
        $company = Auth::user()->company;

        if (! $company->isZatcaOnboarded()) {
            return back()->with('error', __('Complete ZATCA onboarding before syncing invoices.'));
        }

        $log = $sync->submit($invoice);

        return $this->syncResult($log->status, $invoice->invoice_number, $log->error_message);
    }

    public function syncPrepaymentInvoice(PrepaymentInvoice $prepaymentInvoice, ZatcaSyncService $sync): RedirectResponse
    {
        $company = Auth::user()->company;

        if (! $company->isZatcaOnboarded()) {
            return back()->with('error', __('Complete ZATCA onboarding before syncing invoices.'));
        }

        $log = $sync->submitPrepaymentInvoice($prepaymentInvoice);

        return $this->syncResult($log->status, $prepaymentInvoice->prepayment_number, $log->error_message);
    }

    public function syncCreditNote(CreditNote $creditNote, ZatcaSyncService $sync): RedirectResponse
    {
        $company = Auth::user()->company;

        if (! $company->isZatcaOnboarded()) {
            return back()->with('error', __('Complete ZATCA onboarding before syncing credit notes.'));
        }

        $log = $sync->submitCreditNote($creditNote);

        return $this->syncResult($log->status, $creditNote->credit_note_number, $log->error_message);
    }

    public function syncDebitNote(DebitNote $debitNote, ZatcaSyncService $sync): RedirectResponse
    {
        $company = Auth::user()->company;

        if (! $company->isZatcaOnboarded()) {
            return back()->with('error', __('Complete ZATCA onboarding before syncing debit notes.'));
        }

        $log = $sync->submitDebitNote($debitNote);

        return $this->syncResult($log->status, $debitNote->debit_note_number, $log->error_message);
    }

    private function syncResult(string $status, string $number, ?string $errorMessage): RedirectResponse
    {
        if (in_array($status, ['cleared', 'reported'], true)) {
            return back()->with('status', __(':number synced successfully.', ['number' => $number]));
        }

        return back()->with('error', __(':number failed to sync: :error', ['number' => $number, 'error' => $errorMessage ?? __('Unknown error')]));
    }

    /**
     * "how can i check in response if there is any warning or something
     * showing or not" — until now, ZATCA's raw response (and anything
     * inside its validationResults beyond a bare pass/fail, such as
     * warningMessages ZATCA can return even on a CLEARED/REPORTED
     * submission) was only visible to Daftari's own platform admins, via
     * the equivalent admin.zatca.logs.show page — a company had no way to
     * see its own submission detail at all. Mirrors that admin page, but
     * company-scoped: every log model's BelongsToCompany global scope
     * already 404s a findOrFail() for another company's log, the same way
     * {$invoice}/{$creditNote}/{$debitNote} route-model binding already
     * does elsewhere in this controller.
     */
    public function showLog(string $type, int $log)
    {
        abort_unless(in_array($type, ['invoice', 'credit_note', 'debit_note'], true), 404);

        $logModel = match ($type) {
            'invoice' => ZatcaInvoiceLog::with(['invoice', 'prepaymentInvoice'])->findOrFail($log),
            'credit_note' => ZatcaCreditNoteLog::with('creditNote')->findOrFail($log),
            'debit_note' => ZatcaDebitNoteLog::with('debitNote')->findOrFail($log),
        };

        $document = match ($type) {
            'invoice' => $logModel->invoice ?? $logModel->prepaymentInvoice,
            'credit_note' => $logModel->creditNote,
            'debit_note' => $logModel->debitNote,
        };

        return view('user.zatca.log-show', [
            'type' => $type,
            'log' => $logModel,
            'document' => $document,
            'messages' => $this->parseValidationMessages($logModel->response_payload),
        ]);
    }

    /**
     * ZATCA's clearance/reporting response carries a validationResults
     * object with up to three message arrays — errorMessages,
     * warningMessages, infoMessages — any of which can be present even on
     * an otherwise-successful (cleared/reported) submission. Nothing in
     * this app parsed them out before; the log's response_payload column
     * already stores the full raw body regardless, so no data was lost,
     * it just was never surfaced anywhere a company could see it.
     */
    private function parseValidationMessages(?string $responsePayload): array
    {
        $empty = ['errors' => [], 'warnings' => [], 'infos' => []];

        if (! $responsePayload) {
            return $empty;
        }

        $body = json_decode($responsePayload, true);
        $results = $body['validationResults'] ?? null;

        if (! is_array($results)) {
            return $empty;
        }

        return [
            'errors' => $results['errorMessages'] ?? [],
            'warnings' => $results['warningMessages'] ?? [],
            'infos' => $results['infoMessages'] ?? [],
        ];
    }

    /**
     * Security audit finding: raw ZATCA upstream error response bodies
     * were flashed into the session/browser verbatim on OTP/CSID-exchange
     * failures — low risk given ZATCA's documented, short JSON error
     * shape, but fragile against a future response that isn't. Bounding
     * the length keeps the message readable and never lets an unusually
     * large or unexpectedly-shaped upstream response balloon into the
     * flashed session data.
     */
    private function truncatedErrorBody($response): string
    {
        return Str::limit(trim($response->body()), 500);
    }
}
