<?php

namespace App\Support;

/**
 * The catalog of module-level features a Super Admin can see and control
 * per plan (Module 07). Deliberately separate from Plan::FEATURE_KEYS /
 * Company::hasFeature(), which is the pre-existing, unrelated system for
 * fine-grained CAPABILITY flags within a module (recurring invoices,
 * quotations, stamps, VAT return report, cost centers, purchase orders,
 * debit notes, roles & permissions) — that system is untouched by this
 * one and keeps working exactly as it did before.
 *
 * Every entry here has a 'type':
 *   - 'core': a foundational module every company always has. Not a real
 *     plan toggle (gating Sales or Accounting off per plan would break
 *     the product for that tier) — listed for a complete, honest catalog
 *     and so FeatureAccessService::enabled() answers uniformly for any
 *     key a developer might ask about.
 *   - 'gated': a real, currently-enforced plan toggle. 'column' names the
 *     Plan boolean column it reads (nullable — 'multi_branch' is instead
 *     computed from the max_branches limit, see FeatureAccessService).
 *   - 'planned': listed because the request named it, but no such module
 *     exists in the app yet — always returns false. Only register a
 *     'planned' entry for something genuinely reserved for a realistic
 *     future module; don't invent modules that will never exist just to
 *     fill out a list.
 *
 * Every 'gated' entry can also be switched off for the entire platform —
 * regardless of which plan a company is on — from Admin > Platform
 * Settings > Features (see PlatformFeatureToggle and
 * FeatureAccessService::platformEnabled()). That master switch is meant
 * for "this module isn't ready for customers yet" or "roll this back
 * everywhere while we fix an incident," not for per-customer control —
 * per-company overrides (CompanyOverride) already cover that.
 */
class FeatureRegistry
{
    public static function catalog(): array
    {
        return [
            'accounting' => ['label' => __('Accounting'), 'type' => 'core'],
            'sales' => ['label' => __('Sales'), 'type' => 'core'],
            'purchases' => ['label' => __('Purchases'), 'type' => 'core'],
            'inventory' => ['label' => __('Inventory'), 'type' => 'core'],
            'expenses' => ['label' => __('Expenses'), 'type' => 'core'],
            'income' => ['label' => __('Income'), 'type' => 'core'],
            'banking' => ['label' => __('Banking'), 'type' => 'core'],
            'reports' => ['label' => __('Reports'), 'type' => 'core'],
            'zatca' => ['label' => __('ZATCA'), 'type' => 'gated', 'column' => 'has_zatca_phase2'],
            'multi_branch' => ['label' => __('Multi-branch'), 'type' => 'gated', 'column' => null],
            'api' => ['label' => __('API'), 'type' => 'gated', 'column' => 'has_api'],
            'advanced_reports' => ['label' => __('Advanced reports'), 'type' => 'gated', 'column' => 'has_financial_statements'],
            'whatsapp' => ['label' => __('WhatsApp'), 'type' => 'gated', 'column' => 'has_whatsapp'],
            'payroll' => ['label' => __('Payroll'), 'type' => 'gated', 'column' => 'has_payroll'],
            'pos' => ['label' => __('Point of Sale'), 'type' => 'gated', 'column' => 'has_pos'],
            'restaurant' => ['label' => __('Restaurant Management'), 'type' => 'gated', 'column' => 'has_restaurant'],
            'repair_shop' => ['label' => __('Repair Shop'), 'type' => 'gated', 'column' => 'has_repair_shop'],
            'coffee_shop' => ['label' => __('Coffee Shop'), 'type' => 'gated', 'column' => 'has_coffee_shop'],
            'project_cash_flow' => ['label' => __('Project Cash Flow'), 'type' => 'gated', 'column' => 'has_project_cash_flow'],
            'machinery_equipment' => ['label' => __('Machinery & Equipment'), 'type' => 'gated', 'column' => 'has_machinery_equipment'],
            'client_statements' => ['label' => __('Client Account Statements'), 'type' => 'gated', 'column' => 'has_client_statements'],
            // "please make a system so i can off these features from
            // super admin and please verify it will not harm or disturb
            // my ledger or accounts" — these two already ship to every
            // company with no plan gate; turning one off only hides its
            // nav item and blocks its own routes (see EnsureModuleEnabled
            // and the `module:` middleware on their route groups). Every
            // real payment under either module is a Payment Voucher
            // posted to the GL by LedgerPostingService exactly as before
            // (see SubcontractController's docblock) — Subcontract itself
            // never writes a journal entry, so switching the module off
            // cannot touch, re-post, or hide anything already in the
            // ledger; it only blocks the dedicated tracking/report pages.
            'subcontractor_payments' => ['label' => __('Subcontractor Payments'), 'type' => 'gated', 'column' => 'has_subcontractor_payments'],
            'project_manager_budgets' => ['label' => __('Project Manager Budgets'), 'type' => 'gated', 'column' => 'has_project_manager_budgets'],
            // Deliberately 'planned', not 'gated' — this is a private,
            // per-company payment log (a company owner's own Kafeel/
            // sponsor payments), not a sellable module: no plan grants
            // it and it never appears in the self-service Modules
            // marketplace (ModuleRequestController only lists 'gated'
            // entries). The only way it ever turns on is a Super Admin
            // setting a CompanyOverride for one specific company, at
            // that company's own request to keep this hidden from
            // every other company by default.
            'kafeel_payments' => ['label' => __('Kafeel Payments'), 'type' => 'planned'],
            // Same reasoning as kafeel_payments: a platform-wide
            // ANTHROPIC_API_KEY (one bill, set once by the hosting
            // operator), never a per-company credential — and not
            // something every plan should get by default while the
            // feature is new and its per-use AI-token cost is still
            // being measured. Only turns on via a Super Admin
            // CompanyOverride for a specific company.
            'ai_document_drafting' => ['label' => __('AI Document Drafting'), 'type' => 'planned'],
            // Same reasoning again: shares the platform-wide ANTHROPIC_API_KEY
            // with ai_document_drafting, not a per-company credential.
            'ai_chat' => ['label' => __('AI Chat Assistant'), 'type' => 'planned'],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::catalog());
    }

    public static function isValid(string $key): bool
    {
        return array_key_exists($key, self::catalog());
    }

    public static function gatedKeys(): array
    {
        return array_keys(array_filter(self::catalog(), fn ($entry) => $entry['type'] === 'gated'));
    }
}
