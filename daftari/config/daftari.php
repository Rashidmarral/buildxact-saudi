<?php

return [
    // Shown read-only on the admin System settings tab. Bump manually on
    // release — there's no build-time version stamping in this repo.
    'version' => '1.0.0',

    'trial_days' => (int) env('TRIAL_DAYS', 14),
    'default_currency' => env('DEFAULT_CURRENCY', 'SAR'),

    // Timezone given to a new company when the platform admin has not chosen
    // one. Tax invoices are dated in the company timezone, so a Saudi product
    // must not fall back to UTC (UTC+3 would date late-evening invoices a day early).
    'default_timezone' => env('DEFAULT_TIMEZONE', 'Asia/Riyadh'),

    // Reject signup passwords found in public breach lists (k-anonymity range
    // lookup, fails open). Switched off in the test suite.
    'check_leaked_passwords' => (bool) env('CHECK_LEAKED_PASSWORDS', true),

    'payment_gateway' => env('PAYMENT_GATEWAY', 'manual'),

    // Daftari's own billing identity, shown on the SaaS subscription
    // receipts issued to companies for their plan payments. VAT/CR number
    // are left null until the operator running this instance sets their
    // real registered numbers — never fabricated, so an unconfigured
    // receipt simply omits those lines rather than showing a fake one.
    'billing' => [
        'company_name' => env('DAFTARI_BILLING_NAME', 'Daftari'),
        'vat_number' => env('DAFTARI_BILLING_VAT_NUMBER'),
        'cr_number' => env('DAFTARI_BILLING_CR_NUMBER'),
        'address' => env('DAFTARI_BILLING_ADDRESS'),
        'email' => env('DAFTARI_BILLING_EMAIL'),
    ],
];
