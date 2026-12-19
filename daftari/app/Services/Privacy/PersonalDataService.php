<?php

namespace App\Services\Privacy;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Data-subject requests under Saudi PDPL: show everything held about one
 * person (customer, supplier or employee), and erase their personal details.
 *
 * "Erase" here means anonymise the profile, not delete it: invoices, bills
 * and payroll are tax and accounting records the company is legally required
 * to keep (ZATCA expects six years), so the ledger and issued documents stay
 * intact. What goes is the identifying detail on the live profile — name,
 * contact details, ID numbers, address, notes, extra contacts and portal
 * sign-ins. Documents already issued keep the buyer details they were issued
 * with; that is a legal-retention carve-out, and the screen says so.
 */
class PersonalDataService
{
    public const TYPES = ['client' => Client::class, 'supplier' => Supplier::class, 'employee' => Employee::class];

    /** Columns that identify a person, set to null on erasure. */
    private const SCRUB = [
        'client' => ['contact_name', 'vat_number', 'cr_number', 'additional_id_number', 'email', 'phone', 'mobile', 'street_name', 'building_number', 'district', 'city', 'state', 'postal_code', 'additional_number', 'short_address', 'notes'],
        'supplier' => ['contact_name', 'vat_number', 'cr_number', 'email', 'phone', 'mobile', 'address_line_1', 'address_line_2', 'district', 'city', 'state', 'postal_code', 'additional_number', 'short_address', 'notes'],
        'employee' => ['national_id', 'date_of_birth', 'mobile', 'email', 'address', 'license_number', 'iban', 'bank_name', 'gosi_subscription_number', 'notes'],
    ];

    public function find(string $type, string $q): \Illuminate\Support\Collection
    {
        $class = self::TYPES[$type];
        $cols = match ($type) {
            'employee' => ['full_name', 'full_name_ar', 'email', 'mobile', 'national_id', 'employee_number'],
            'supplier' => ['name', 'name_ar', 'contact_name', 'email', 'phone', 'mobile', 'vat_number'],
            default => ['name', 'name_ar', 'contact_name', 'email', 'phone', 'mobile', 'vat_number'],
        };
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($q)).'%';

        return $class::where(function ($w) use ($cols, $like) {
            foreach ($cols as $c) {
                $w->orWhere($c, 'like', $like);
            }
        })->orderBy($type === 'employee' ? 'full_name' : 'name')->limit(20)->get();
    }

    public function label(Model $m): string
    {
        return (string) ($m->full_name ?? $m->name);
    }

    /** Everything we hold about this person, as a nested array (profile, contacts, documents). */
    public function export(string $type, Model $person): array
    {
        $profile = collect($person->attributesToArray())->except(['account_id', 'public_token', 'portal_token'])->all();
        $out = ['type' => $type, 'generated_at' => now()->toIso8601String(), 'profile' => $profile];

        if ($type === 'client') {
            $out['contacts'] = $person->contacts()->get()->toArray();
            $out['invoices'] = Invoice::where('client_id', $person->id)->get(['invoice_number', 'issue_date', 'status', 'total', 'amount_paid', 'currency'])->toArray();
        } elseif ($type === 'supplier') {
            $out['contacts'] = $person->contacts()->get()->toArray();
            $out['bills'] = Bill::where('supplier_id', $person->id)->get(['bill_number', 'bill_date', 'status', 'total', 'amount_paid', 'currency'])->toArray();
        } else {
            $out['payroll'] = DB::table('payroll_run_items')->where('employee_id', $person->id)->get()->map(fn ($r) => (array) $r)->all();
            $out['leave_requests'] = DB::table('leave_requests')->where('employee_id', $person->id)->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    /** @throws RuntimeException when erasing would leave money owed unaccounted for */
    public function erase(string $type, Model $person, string $reason): void
    {
        if ($person->anonymised_at) {
            throw new RuntimeException(__('This person has already been anonymised.'));
        }
        if ($type === 'client' && Invoice::where('client_id', $person->id)->whereNotIn('status', ['draft', 'cancelled'])->get()->contains(fn (Invoice $i) => $i->balanceDue() > 0.005)) {
            throw new RuntimeException(__('This customer still owes you money. Settle or write off their open invoices first, then anonymise.'));
        }
        if ($type === 'supplier' && Bill::where('supplier_id', $person->id)->whereNotIn('status', ['draft', 'cancelled', 'void'])->get()->contains(fn (Bill $b) => $b->balanceDue() > 0.005)) {
            throw new RuntimeException(__('You still owe this supplier money. Pay or cancel their open bills first, then anonymise.'));
        }
        if ($type === 'employee' && $person->status === 'active') {
            throw new RuntimeException(__('Terminate the employee first — an active employee\'s details are still in use for payroll.'));
        }

        $placeholder = __('Erased :type #:id', ['type' => __($type), 'id' => $person->id]);

        DB::transaction(function () use ($type, $person, $placeholder) {
            $attrs = array_fill_keys(array_filter(self::SCRUB[$type], fn ($c) => \Illuminate\Support\Facades\Schema::hasColumn($person->getTable(), $c)), null);
            if ($type === 'employee') {
                $attrs += ['full_name' => $placeholder, 'full_name_ar' => null];
            } else {
                $attrs += ['name' => $placeholder, 'name_ar' => null];
            }
            $attrs['anonymised_at'] = now();
            $person->forceFill($attrs)->save();

            if (in_array($type, ['client', 'supplier'], true)) {
                $person->contacts()->delete();
                if ($person->account_id) {
                    \App\Models\Account::where('id', $person->account_id)->update(['name' => $placeholder, 'name_ar' => null]);
                }
            }
            if ($type === 'client') {
                DB::table('client_portal_logins')->where('client_id', $person->id)->delete();
            }
            if ($type === 'supplier' && \Illuminate\Support\Facades\Schema::hasTable('supplier_portal_logins')) {
                DB::table('supplier_portal_logins')->where('supplier_id', $person->id)->delete();
            }
        });

        AuditLog::record('privacy.anonymise', $person, __('Anonymised :type "#:id" (:reason)', ['type' => $type, 'id' => $person->id, 'reason' => $reason]));
    }
}
