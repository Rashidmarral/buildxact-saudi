<?php

namespace App\Services\Ai\ChatTools;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Audit\CompanyAuditService;
use App\Services\Reports\FinancialReportService;
use Illuminate\Support\Carbon;

/**
 * A fixed, small, enumerable set of strictly read-only tools for
 * AiChatService — no raw SQL/query-building tool, and no tool's
 * input_schema has a company_id property. $company is always the
 * authenticated user's own company, resolved server-side by the
 * caller and passed explicitly here; nothing in a tool call's input
 * (crafted by the model or prompt-injected from a document) can ever
 * select a different company's data.
 */
class ChatToolRegistry
{
    public function __construct(
        private readonly FinancialReportService $reports,
        private readonly CompanyAuditService $audit,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            [
                'name' => 'get_trial_balance',
                'description' => "Get this company's trial balance (account debit/credit activity) for a date range.",
                'input_schema' => [
                    'type' => 'object',
                    'required' => ['from', 'to'],
                    'properties' => [
                        'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    ],
                ],
            ],
            [
                'name' => 'get_balance_sheet',
                'description' => "Get this company's balance sheet (assets/liabilities/equity) as of a date.",
                'input_schema' => [
                    'type' => 'object',
                    'required' => ['as_of'],
                    'properties' => [
                        'as_of' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    ],
                ],
            ],
            [
                'name' => 'get_audit_findings',
                'description' => "Get this company's automated books-health audit findings (negative balances, expense spikes, trial balance tie-out, VAT reconciliation, bank reconciliation) for a date range.",
                'input_schema' => [
                    'type' => 'object',
                    'required' => ['from', 'to'],
                    'properties' => [
                        'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    ],
                ],
            ],
            [
                'name' => 'lookup_document',
                'description' => 'Look up a single invoice or bill belonging to this company by its document number.',
                'input_schema' => [
                    'type' => 'object',
                    'required' => ['type', 'number'],
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['invoice', 'bill']],
                        'number' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'get_vat_liability',
                'description' => "Get this company's live-recomputed VAT output/input tax position for a date range.",
                'input_schema' => [
                    'type' => 'object',
                    'required' => ['from', 'to'],
                    'properties' => [
                        'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function call(Company $company, string $name, array $input): array
    {
        return match ($name) {
            'get_trial_balance' => $this->getTrialBalance($company, $input),
            'get_balance_sheet' => $this->getBalanceSheet($company, $input),
            'get_audit_findings' => $this->getAuditFindings($company, $input),
            'lookup_document' => $this->lookupDocument($company, $input),
            'get_vat_liability' => $this->getVatLiability($company, $input),
            default => ['error' => "Unknown tool: {$name}"],
        };
    }

    private function getTrialBalance(Company $company, array $input): array
    {
        [$from, $to] = $this->range($input);

        return $this->reports->trialBalance($company, $from, $to)
            ->map(fn (array $row) => [
                'code' => $row['account']->code,
                'name' => $row['account']->name,
                'debit' => $row['debit'],
                'credit' => $row['credit'],
            ])
            ->values()
            ->all();
    }

    private function getBalanceSheet(Company $company, array $input): array
    {
        $asOf = isset($input['as_of']) ? Carbon::parse($input['as_of']) : now();
        $sheet = $this->reports->balanceSheet($company, $asOf);

        $flatten = fn ($rows) => collect($rows)->map(fn (array $row) => [
            'label' => $row['account']?->name ?? $row['label'] ?? null,
            'balance' => $row['balance'],
        ])->values()->all();

        return [
            'assets' => $flatten($sheet['assets']),
            'liabilities' => $flatten($sheet['liabilities']),
            'equity' => $flatten($sheet['equity']),
            'totalAssets' => $sheet['totalAssets'],
            'totalLiabilities' => $sheet['totalLiabilities'],
            'totalEquity' => $sheet['totalEquity'],
            'balanced' => $sheet['balanced'],
        ];
    }

    private function getAuditFindings(Company $company, array $input): array
    {
        [$from, $to] = $this->range($input);
        $result = $this->audit->run($company, $from, $to);

        return [
            'sections' => collect($result['sections'])->map(fn (array $section) => [
                'label' => $section['label'],
                'status' => $section['status'],
                'summary' => $section['summary'],
            ])->values()->all(),
        ];
    }

    private function lookupDocument(Company $company, array $input): array
    {
        $number = (string) ($input['number'] ?? '');

        if ($input['type'] === 'bill') {
            $bill = Bill::where('company_id', $company->id)->where('bill_number', $number)->first();

            return $bill
                ? ['found' => true, 'bill_number' => $bill->bill_number, 'status' => $bill->status, 'total' => $bill->total, 'bill_date' => optional($bill->bill_date)->toDateString()]
                : ['found' => false];
        }

        $invoice = Invoice::where('company_id', $company->id)->where('invoice_number', $number)->first();

        return $invoice
            ? ['found' => true, 'invoice_number' => $invoice->invoice_number, 'status' => $invoice->status, 'total' => $invoice->total, 'issue_date' => optional($invoice->issue_date)->toDateString()]
            : ['found' => false];
    }

    private function getVatLiability(Company $company, array $input): array
    {
        [$from, $to] = $this->range($input);

        return $this->reports->liveVatPosition($company, $from, $to);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(array $input): array
    {
        $from = isset($input['from']) ? Carbon::parse($input['from']) : now()->startOfMonth();
        $to = isset($input['to']) ? Carbon::parse($input['to']) : now();

        return [$from, $to];
    }
}
