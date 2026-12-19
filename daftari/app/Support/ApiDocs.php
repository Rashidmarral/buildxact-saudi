<?php

namespace App\Support;

/**
 * Source of truth for the in-app API reference. Keyed by route name so a test
 * can fail when an API route is added without being documented here.
 */
class ApiDocs
{
    /** @return array<string, array{method: string, path: string, title: string, desc: string, params?: array<string,string>, fields?: array<int,string>, body?: array<string,string>}> */
    public static function endpoints(): array
    {
        $page = ['page' => __('Page number (default 1).'), 'per_page' => __('Rows per page, 1–100 (default 20).')];
        $period = [
            'period' => __('Preset: this_month, last_month, this_quarter, last_quarter, this_year (default), last_year, custom.'),
            'from' => __('Start date (YYYY-MM-DD) when period=custom.'),
            'to' => __('End date (YYYY-MM-DD) when period=custom.'),
        ];

        return [
            'api.v1.me' => ['group' => 'General', 'method' => 'GET', 'path' => '/me', 'title' => __('Who am I'), 'desc' => __('Returns the user and company the token belongs to. Use it to test a token.'), 'fields' => ['id', 'name', 'email', 'company']],

            'api.v1.clients.index' => ['group' => 'Clients', 'method' => 'GET', 'path' => '/clients', 'title' => __('List clients'), 'desc' => __('Paginated, ordered by name. Requires the Clients permission.'), 'params' => $page, 'fields' => ['id', 'client_code', 'type', 'name', 'name_ar', 'is_vat_registered', 'vat_number', 'cr_number', 'email', 'phone', 'mobile', 'city', 'created_at', 'updated_at']],
            'api.v1.clients.show' => ['group' => 'Clients', 'method' => 'GET', 'path' => '/clients/{id}', 'title' => __('Get a client'), 'desc' => __('One client by id.')],
            'api.v1.clients.store' => ['group' => 'Clients', 'method' => 'POST', 'path' => '/clients', 'title' => __('Create a client'), 'desc' => __('Needs a read & write token. Returns 201 with the new client. Fails with 422 when validation fails or the plan\'s customer limit is reached. Fires the client.created webhook.'), 'body' => [
                'type' => __('Required: individual or company.'), 'name' => __('Required.'), 'name_ar' => __('Arabic name.'), 'contact_name' => '', 'is_vat_registered' => __('true/false.'),
                'vat_number' => __('15-digit Saudi VAT number.'), 'cr_number' => __('Commercial registration number.'), 'email' => '', 'phone' => __('Saudi phone number.'), 'mobile' => __('Saudi phone number.'),
                'street_name' => '', 'building_number' => '', 'district' => '', 'city' => '', 'postal_code' => '', 'notes' => '',
            ]],

            'api.v1.items.index' => ['group' => 'Items', 'method' => 'GET', 'path' => '/items', 'title' => __('List items'), 'desc' => __('Products and services. Requires the Items permission.'), 'params' => $page, 'fields' => ['id', 'name', 'name_ar', 'sku', 'barcode', 'category', 'unit', 'unit_code', 'unit_price', 'vat_rate', 'is_active', 'track_inventory', 'created_at', 'updated_at']],
            'api.v1.items.store' => ['group' => 'Items', 'method' => 'POST', 'path' => '/items', 'title' => __('Create an item'), 'desc' => __('Needs a read & write token and the Items permission. Returns 201 with the new item.'), 'params' => [
                'name' => __('Required.'), 'name_ar' => __('Arabic name.'), 'description' => '', 'sku' => __('Unique within your company.'), 'barcode' => '', 'category' => '',
                'item_type' => __('Required: service or physical.'), 'unit_price' => __('Required.'), 'purchase_price' => '', 'vat_rate' => __('Required, 0–100.'),
                'is_active' => __('true/false, default true.'), 'track_inventory' => __('true/false, physical items only.'),
            ]],
            'api.v1.items.show' => ['group' => 'Items', 'method' => 'GET', 'path' => '/items/{id}', 'title' => __('Get an item'), 'desc' => __('One item by id.')],

            'api.v1.invoices.index' => ['group' => 'Invoices', 'method' => 'GET', 'path' => '/invoices', 'title' => __('List invoices'), 'desc' => __('Newest issue date first. Requires the Invoices permission.'), 'params' => $page, 'fields' => ['id', 'invoice_number', 'status', 'issue_date', 'due_date', 'currency', 'subtotal', 'vat_total', 'total', 'amount_paid', 'balance_due', 'customer_po (null unless the company uses it)', 'client {id, name, client_code}']],
            'api.v1.invoices.store' => ['group' => 'Invoices', 'method' => 'POST', 'path' => '/invoices', 'title' => __('Create a draft invoice'), 'desc' => __('Needs a read & write token and the Invoices permission. Always creates a DRAFT — it is issued, posted to the ledger and sent to ZATCA from inside the app. Returns 201 with the invoice and its lines.'), 'params' => [
                'client_id' => __('Required.'), 'issue_date' => __('Required, YYYY-MM-DD.'), 'due_date' => __('On or after the issue date.'), 'notes' => '',
                'items' => __('Required: 1–200 lines, each with description, quantity, unit_price and optionally item_id and vat_rate (defaults to the item\'s rate, else the company default).'),
            ]],
            'api.v1.invoices.show' => ['group' => 'Invoices', 'method' => 'GET', 'path' => '/invoices/{id}', 'title' => __('Get an invoice'), 'desc' => __('Same fields as the list, plus the invoice lines (description, quantity, unit_price, vat_amount, and on discounted lines list_price and discount_per_unit).')],
            'api.v1.invoices.payments.index' => ['group' => 'Invoices', 'method' => 'GET', 'path' => '/invoices/{id}/payments', 'title' => __('Invoice payments'), 'desc' => __('Payments received against one invoice.'), 'fields' => ['id', 'invoice_id', 'amount', 'exchange_rate', 'paid_at', 'method', 'reference', 'notes']],

            'api.v1.bills.index' => ['group' => 'Bills', 'method' => 'GET', 'path' => '/bills', 'title' => __('List bills'), 'desc' => __('Supplier bills. Requires the Purchases permission.'), 'params' => $page, 'fields' => ['id', 'bill_number', 'supplier_reference', 'status', 'bill_date', 'due_date', 'currency', 'subtotal', 'vat_total', 'total', 'amount_paid', 'balance_due', 'supplier {id, name, …}']],
            'api.v1.bills.show' => ['group' => 'Bills', 'method' => 'GET', 'path' => '/bills/{id}', 'title' => __('Get a bill'), 'desc' => __('Same fields as the list, plus the bill lines.')],
            'api.v1.bills.payments.index' => ['group' => 'Bills', 'method' => 'GET', 'path' => '/bills/{id}/payments', 'title' => __('Bill payments'), 'desc' => __('Payments made against one bill.'), 'fields' => ['id', 'bill_id', 'amount', 'exchange_rate', 'paid_at', 'method', 'reference', 'notes']],

            'api.v1.journal-entries.index' => ['group' => 'Accounting', 'method' => 'GET', 'path' => '/journal-entries', 'title' => __('List journal entries'), 'desc' => __('Requires the Accounting permission.'), 'params' => $page, 'fields' => ['id', 'entry_number', 'entry_date', 'source_type', 'source_id', 'description', 'lines [{account_code, account_name, debit, credit, memo}]']],
            'api.v1.journal-entries.show' => ['group' => 'Accounting', 'method' => 'GET', 'path' => '/journal-entries/{id}', 'title' => __('Get a journal entry'), 'desc' => __('One entry with its lines.')],

            'api.v1.reports.trial-balance' => ['group' => 'Reports', 'method' => 'GET', 'path' => '/reports/trial-balance', 'title' => __('Trial balance'), 'desc' => __('Requires the Reports permission.'), 'params' => $period],
            'api.v1.reports.balance-sheet' => ['group' => 'Reports', 'method' => 'GET', 'path' => '/reports/balance-sheet', 'title' => __('Balance sheet'), 'desc' => __('Assets, liabilities and equity at a date.'), 'params' => ['as_of' => __('Date (YYYY-MM-DD). Defaults to today.')]],
            'api.v1.reports.income-statement' => ['group' => 'Reports', 'method' => 'GET', 'path' => '/reports/income-statement', 'title' => __('Income statement'), 'desc' => __('Revenue, expenses and profit for a period.'), 'params' => $period],
        ];
    }

    /** Events a webhook can subscribe to, with a sample of what the payload looks like. */
    public static function webhookEvents(): array
    {
        return \App\Models\Webhook::EVENTS;
    }
}
