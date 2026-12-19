<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ApplyLateFees extends Command
{
    protected $signature = 'invoices:apply-late-fees';

    protected $description = 'Raise a draft late-fee invoice for each invoice that is overdue beyond the company grace period';

    public function handle(): int
    {
        $created = 0;

        $overdue = Invoice::withoutGlobalScopes()
            ->whereIn('status', ['sent', 'partially_paid'])
            ->whereNull('disputed_at')
            ->whereNull('late_fee_invoice_id')
            ->whereNull('late_fee_for_invoice_id')
            ->whereNotNull('due_date')
            ->whereHas('company', fn ($q) => $q->where('late_fee_enabled', true)->where('late_fee_value', '>', 0))
            ->with('company', 'client')
            ->get()
            ->filter(fn (Invoice $i) => $i->company->isOperational()
                && $i->due_date->copy()->addDays((int) $i->company->late_fee_grace_days)->lt(now()->startOfDay())
                && $i->balanceDue() > 0.004);

        foreach ($overdue as $invoice) {
            $company = $invoice->company;
            $fee = $company->late_fee_type === 'percent'
                ? round($invoice->balanceDue() * ((float) $company->late_fee_value / 100), 2)
                : round((float) $company->late_fee_value, 2);

            if ($fee <= 0) {
                continue;
            }

            DB::transaction(function () use ($invoice, $company, $fee, &$created) {
                $feeInvoice = Invoice::create([
                    'company_id' => $company->id,
                    'client_id' => $invoice->client_id,
                    'branch_id' => $invoice->branch_id,
                    'created_by' => $invoice->created_by,
                    'invoice_number' => $company->nextInvoiceNumber(),
                    'type' => 'standard',
                    'status' => 'draft',
                    'issue_date' => now()->toDateString(),
                    'due_date' => now()->addDays((int) ($company->default_payment_terms_days ?? 30))->toDateString(),
                    'currency' => $invoice->currency,
                    'exchange_rate' => $invoice->exchange_rate,
                    'notes' => __('Late payment fee for invoice :number', ['number' => $invoice->invoice_number]),
                    'late_fee_for_invoice_id' => $invoice->id,
                ]);

                $line = new InvoiceItem([
                    'invoice_id' => $feeInvoice->id,
                    'description' => __('Late payment fee — invoice :number', ['number' => $invoice->invoice_number]),
                    'quantity' => 1,
                    'unit_price' => $fee,
                    'vat_rate' => (float) $company->late_fee_vat_rate,
                    'sort_order' => 0,
                ]);
                $line->recalculate();
                $line->save();
                $feeInvoice->recalculateTotals();

                $invoice->forceFill(['late_fee_invoice_id' => $feeInvoice->id])->save();

                AuditLog::record('invoice.late_fee', $feeInvoice, __('Raised draft late fee :fee for overdue invoice :number', ['fee' => $fee, 'number' => $invoice->invoice_number]), null, null, null, $company->id);
                $created++;
            });
        }

        $this->info("Created {$created} draft late-fee invoice(s).");

        return self::SUCCESS;
    }
}
