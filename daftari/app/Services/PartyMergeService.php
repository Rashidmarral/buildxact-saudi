<?php

namespace App\Services;

use App\Exceptions\AccountRetirementException;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Services\Accounting\AccountRetirementService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Merges a duplicate client, supplier or item into the one you keep. Every
 * document that pointed at the duplicate is re-pointed at the survivor, the
 * duplicate's own ledger sub-account is merged into the survivor's through
 * the existing account-merge journal (so balances move, history stays), and
 * the duplicate record is then removed. It cannot be undone.
 *
 * Columns/tables are listed explicitly (not discovered at runtime) so a new
 * table can't be silently half-merged; PartyMergeCoverageTest fails if a
 * table with a client_id/supplier_id/item_id column is missing here.
 */
class PartyMergeService
{
    /** [table, column] pairs that reference a client. */
    public const CLIENT_REFS = [
        ['client_contacts', 'client_id'], ['credit_notes', 'client_id'], ['recurring_invoices', 'client_id'], ['debit_notes', 'client_id'],
        ['repair_jobs', 'client_id'], ['loyalty_cards', 'client_id'], ['machinery_rental_contracts', 'client_id'], ['company_letters', 'client_id'],
        ['pos_sales', 'client_id'], ['collection_notes', 'client_id'], ['prepayment_invoices', 'client_id'], ['delivery_notes', 'client_id'],
        ['advance_credits', 'client_id'], ['payment_vouchers', 'client_id'], ['receipt_vouchers', 'client_id'], ['projects', 'client_id'],
        ['quotations', 'client_id'], ['sales_orders', 'client_id'], ['invoices', 'client_id'], ['contracts', 'client_id'], ['contra_settlements', 'client_id'],
    ];

    /** Rows that belong to the duplicate alone and are dropped with it. */
    public const CLIENT_DROP = [['client_portal_logins', 'client_id']];

    public const SUPPLIER_REFS = [
        ['customs_declarations', 'supplier_id'], ['purchase_returns', 'supplier_id'], ['purchase_orders', 'supplier_id'], ['machinery_hire_in_contracts', 'supplier_id'],
        ['company_letters', 'supplier_id'], ['bills', 'supplier_id'], ['payment_vouchers', 'supplier_id'], ['receipt_vouchers', 'supplier_id'],
        ['subcontractor_deductions', 'supplier_id'], ['subcontracts', 'supplier_id'], ['recurring_bills', 'supplier_id'], ['supplier_ratings', 'supplier_id'],
        ['goods_receipts', 'supplier_id'], ['supplier_contacts', 'supplier_id'], ['recurring_payment_vouchers', 'supplier_id'], ['contracts', 'supplier_id'], ['contra_settlements', 'supplier_id'],
        ['rfq_suppliers', 'supplier_id'], ['rfqs', 'awarded_supplier_id'],
    ];

    public const SUPPLIER_DROP = [['supplier_portal_logins', 'supplier_id']];

    public const ITEM_REFS = [
        ['stock_adjustments', 'item_id'], ['quotation_items', 'item_id'], ['purchase_order_items', 'item_id'], ['recurring_invoice_items', 'item_id'],
        ['stock_transfers', 'item_id'], ['item_lots', 'item_id'], ['pos_sale_items', 'item_id'], ['pos_return_items', 'item_id'], ['restaurant_order_items', 'item_id'],
        ['repair_job_items', 'item_id'], ['delivery_note_items', 'item_id'], ['purchase_requisition_items', 'item_id'], ['project_material_issues', 'item_id'],
        ['bill_items', 'item_id'], ['sales_order_items', 'item_id'], ['invoice_items', 'item_id'],
        ['stock_movements', 'item_id'], ['inventory_cost_layers', 'item_id'], ['inventory_cost_consumptions', 'item_id'], ['rfq_items', 'item_id'],
        ['item_kit_components', 'kit_item_id'], ['item_kit_components', 'component_item_id'], ['items', 'parent_item_id'],
    ];

    public function __construct(private AccountRetirementService $accounts) {}

    /** @return array{label:string, counts: array<string,int>, blockers: array<int,string>} */
    public function preview(string $type, Company $company, int $sourceId, int $targetId): array
    {
        [$source, $target] = $this->load($type, $company, $sourceId, $targetId);
        $blockers = $this->blockers($type, $source, $target);

        $counts = [];
        foreach ($this->refs($type) as [$table, $col]) {
            $n = DB::table($table)->where($col, $source->id)->count();
            if ($n > 0) {
                $counts[$table] = ($counts[$table] ?? 0) + $n;
            }
        }
        if ($type === 'item') {
            foreach (['item_stocks', 'item_units', 'price_list_items', 'price_list_breaks', 'inventory_snapshots'] as $t) {
                if ($n = DB::table($t)->where('item_id', $source->id)->count()) {
                    $counts[$t] = $n;
                }
            }
        }

        return ['label' => $source->name, 'counts' => $counts, 'blockers' => $blockers];
    }

    public function merge(string $type, Company $company, int $sourceId, int $targetId, string $reason): void
    {
        [$source, $target] = $this->load($type, $company, $sourceId, $targetId);

        if ($blockers = $this->blockers($type, $source, $target)) {
            throw new InvalidArgumentException($blockers[0]);
        }

        DB::transaction(function () use ($type, $company, $source, $target, $reason) {
            if ($type !== 'item') {
                $this->mergeLedgerAccounts($company, $source, $target, $reason);
            }

            if ($type === 'item') {
                $this->mergeItemSpecifics($source, $target);
            }

            foreach ($this->refs($type) as [$table, $col]) {
                DB::table($table)->where($col, $source->id)->update([$col => $target->id]);
            }
            foreach ($type === 'client' ? self::CLIENT_DROP : ($type === 'supplier' ? self::SUPPLIER_DROP : []) as [$table, $col]) {
                DB::table($table)->where($col, $source->id)->delete();
            }

            AuditLog::record($type.'.merge', $target, __('Merged :type ":from" into ":to" (:reason)', ['type' => $type, 'from' => $source->name, 'to' => $target->name, 'reason' => $reason]));

            $source->delete();
        });
    }

    /** @return array{0: Model, 1: Model} */
    private function load(string $type, Company $company, int $sourceId, int $targetId): array
    {
        $class = ['client' => Client::class, 'supplier' => Supplier::class, 'item' => Item::class][$type] ?? throw new InvalidArgumentException('Unknown type.');

        if ($sourceId === $targetId) {
            throw new InvalidArgumentException(__('Pick two different records.'));
        }

        // Company-scoped lookups: another company's id simply isn't found.
        $source = $class::where('company_id', $company->id)->findOrFail($sourceId);
        $target = $class::where('company_id', $company->id)->findOrFail($targetId);

        return [$source, $target];
    }

    private function refs(string $type): array
    {
        return ['client' => self::CLIENT_REFS, 'supplier' => self::SUPPLIER_REFS, 'item' => self::ITEM_REFS][$type];
    }

    /** @return array<int,string> */
    private function blockers(string $type, Model $source, Model $target): array
    {
        $blockers = [];

        if ($type === 'item') {
            if ($source->base_unit_id !== $target->base_unit_id) {
                $blockers[] = __('These items use different base units, so their stock quantities can\'t simply be added together. Give them the same base unit first.');
            }
        } elseif (abs((float) $source->initial_balance) > 0.004) {
            $blockers[] = __('":name" has an opening balance. Settle it or set it to zero first, so the opening entry isn\'t lost.', ['name' => $source->name]);
        }

        return $blockers;
    }

    private function mergeLedgerAccounts(Company $company, Model $source, Model $target, string $reason): void
    {
        if (! $source->account_id) {
            return;
        }

        if (! $target->account_id) {
            // The survivor never had its own ledger account: it simply takes over the duplicate's.
            Account::where('id', $source->account_id)->update(['name' => $target->name]);
            $target->forceFill(['account_id' => $source->account_id])->save();
            $source->forceFill(['account_id' => null])->save();

            return;
        }

        if ($source->account_id === $target->account_id) {
            return;
        }

        try {
            $this->accounts->merge($company, [$source->account_id], $target->account_id, __('Party merge: :reason', ['reason' => $reason]));
        } catch (AccountRetirementException $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
        // The account merge re-points clients/suppliers.account_id; the duplicate is deleted below.
    }

    private function mergeItemSpecifics(Model $source, Model $target): void
    {
        // Stock: add quantities where the survivor already has a row for that warehouse.
        foreach (DB::table('item_stocks')->where('item_id', $source->id)->get() as $row) {
            $existing = DB::table('item_stocks')->where('item_id', $target->id)->where('warehouse_id', $row->warehouse_id)->first();
            if ($existing) {
                DB::table('item_stocks')->where('id', $existing->id)->update(['quantity' => round((float) $existing->quantity + (float) $row->quantity, 4)]);
                DB::table('item_stocks')->where('id', $row->id)->delete();
            } else {
                DB::table('item_stocks')->where('id', $row->id)->update(['item_id' => $target->id]);
            }
        }

        // Stock snapshots: history is kept under the survivor, adding quantities where both had a row that day.
        foreach (DB::table('inventory_snapshots')->where('item_id', $source->id)->get() as $row) {
            $existing = DB::table('inventory_snapshots')->where('item_id', $target->id)->where('warehouse_id', $row->warehouse_id)->where('snapshot_date', $row->snapshot_date)->first();
            if ($existing) {
                $quantity = round((float) $existing->quantity + (float) $row->quantity, 4);
                DB::table('inventory_snapshots')->where('id', $existing->id)->update(['quantity' => $quantity, 'value' => round((float) $existing->value + (float) $row->value, 2)]);
                DB::table('inventory_snapshots')->where('id', $row->id)->delete();
            } else {
                DB::table('inventory_snapshots')->where('id', $row->id)->update(['item_id' => $target->id, 'item_name' => $target->name, 'sku' => $target->sku]);
            }
        }

        // Alternate units and price-list prices: keep the survivor's where both exist, move the rest.
        foreach ($this->unitRows($source->id) as $row) {
            DB::table('item_units')->where('item_id', $target->id)->where('unit_id', $row->unit_id)->exists()
                ? DB::table('item_units')->where('id', $row->id)->delete()
                : DB::table('item_units')->where('id', $row->id)->update(['item_id' => $target->id]);
        }
        foreach (DB::table('price_list_items')->where('item_id', $source->id)->get() as $row) {
            DB::table('price_list_items')->where('item_id', $target->id)->where('price_list_id', $row->price_list_id)->exists()
                ? DB::table('price_list_items')->where('id', $row->id)->delete()
                : DB::table('price_list_items')->where('id', $row->id)->update(['item_id' => $target->id]);
        }
        // Quantity breaks follow the same rule: the survivor's tiers win on a list where both have any.
        foreach (DB::table('price_list_breaks')->where('item_id', $source->id)->get() as $row) {
            DB::table('price_list_breaks')->where('item_id', $target->id)->where('price_list_id', $row->price_list_id)->exists()
                ? DB::table('price_list_breaks')->where('id', $row->id)->delete()
                : DB::table('price_list_breaks')->where('id', $row->id)->update(['item_id' => $target->id]);
        }
    }

    private function unitRows(int $itemId)
    {
        return DB::table('item_units')->where('item_id', $itemId)->get();
    }
}
