<?php

namespace App\Http\Controllers\User\Concerns;

use App\Models\AuditLog;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Shared "bulk edit" flow for clients and suppliers: pick the rows, choose
 * the payment terms, credit limit and/or a tag to add, see old and new values,
 * then apply.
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
            'add_tag' => ['nullable', 'string', 'max:40'],
        ]);
        $rule['add_tag'] = trim((string) ($rule['add_tag'] ?? ''));

        $rule = array_filter($rule, fn ($v) => $v !== null && $v !== '');

        if ($rule === []) {
            return back()->withErrors(['payment_terms_days' => __('Fill in at least one field to change.')])->withInput();
        }

        $rows = $records->map(function ($record) use ($rule) {
            $changes = [];
            foreach ($rule as $field => $new) {
                if ($field === 'add_tag') {
                    // Adds a tag next to the ones the record already has.
                    $existing = Tag::forRecord($record)->pluck('name');
                    $has = $existing->contains(fn ($n) => mb_strtolower($n) === mb_strtolower($new));
                    $changes[$field] = ['old' => $existing->implode(', ') ?: null, 'new' => '+ '.$new, 'same' => $has];

                    continue;
                }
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
            $fields = Arr::except($rule, ['add_tag']);
            foreach ($rows as $row) {
                if ($row['skip']) {
                    continue;
                }
                if ($fields !== []) {
                    $row['record']->update($fields);
                }
                if (($rule['add_tag'] ?? '') !== '' && ! ($row['changes']['add_tag']['same'] ?? false)) {
                    Tag::sync($row['record'], Tag::forRecord($row['record'])->pluck('name')->push($rule['add_tag'])->all());
                }
                $changed++;
            }
        });

        AuditLog::record($auditAction, null, __('Bulk edit on :n record(s): :fields', ['n' => $changed, 'fields' => collect($rule)->map(fn ($v, $k) => $k.' = '.$v)->implode(', ')]));

        return redirect()->route($indexRoute)->with('status', __(':n record(s) updated.', ['n' => $changed]));
    }
}
