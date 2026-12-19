<?php

namespace App\Http\Controllers\User\Concerns;

use App\Models\AuditLog;
use Illuminate\Http\Request;

/**
 * Shared "bulk edit" flow for clients and suppliers: pick the rows, choose
 * the payment terms and/or credit limit, see old and new values, then apply.
 * A blank field leaves that value alone. Prices and tax numbers are
 * deliberately not editable in bulk.
 */
trait BulkEditsParties
{
    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function bulkEditParties(Request $request, string $model, string $postRoute, string $indexRoute, string $auditAction, string $title, string $nameField): mixed
    {
        $ids = array_slice($request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'], 0, 500);
        $stage = $request->input('stage', 'form');
        $records = $model::whereIn('id', $ids)->orderBy($nameField)->get();

        $shared = ['records' => $records, 'ids' => $ids, 'postRoute' => $postRoute, 'indexRoute' => $indexRoute, 'title' => $title, 'nameField' => $nameField];

        if ($stage === 'form') {
            return view('user.partials.bulk-party-edit', $shared + ['rule' => null, 'rows' => null]);
        }

        $rule = $request->validate([
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $rule = array_filter($rule, fn ($v) => $v !== null && $v !== '');

        if ($rule === []) {
            return back()->withErrors(['payment_terms_days' => __('Fill in at least one field to change.')])->withInput();
        }

        $rows = $records->map(function ($record) use ($rule) {
            $changes = [];
            foreach ($rule as $field => $new) {
                $old = $record->{$field};
                $same = $old !== null && abs((float) $old - (float) $new) < 0.005;
                $changes[$field] = ['old' => $old, 'new' => $new, 'same' => $same];
            }

            return ['record' => $record, 'changes' => $changes, 'skip' => collect($changes)->every(fn ($c) => $c['same'])];
        });

        if ($stage === 'preview') {
            return view('user.partials.bulk-party-edit', $shared + ['rule' => $rule, 'rows' => $rows]);
        }

        $changed = 0;
        \DB::transaction(function () use ($rows, $rule, &$changed) {
            foreach ($rows as $row) {
                if ($row['skip']) {
                    continue;
                }
                $row['record']->update($rule);
                $changed++;
            }
        });

        AuditLog::record($auditAction, null, __('Bulk edit on :n record(s): :fields', ['n' => $changed, 'fields' => collect($rule)->map(fn ($v, $k) => $k.' = '.$v)->implode(', ')]));

        return redirect()->route($indexRoute)->with('status', __(':n record(s) updated.', ['n' => $changed]));
    }
}
