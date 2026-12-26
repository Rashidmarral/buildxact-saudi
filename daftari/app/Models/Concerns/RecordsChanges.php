<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use App\Support\ChangeLog;
use Illuminate\Support\Str;

/**
 * Writes a before/after entry to the Activity log whenever a signed-in user
 * edits one of the fields a model lists in changeLogFields(). It sits on the
 * model rather than in each controller so no edit path — a form, an import,
 * a bulk action — can change a tracked field without leaving a trail.
 */
trait RecordsChanges
{
    /** @return array<string, string> field => human label */
    abstract public function changeLogFields(): array;

    /** Fields whose values are shown only as the last four characters. */
    public function changeLogMasked(): array
    {
        return [];
    }

    /** Fields holding money: shown with two decimals however PHP happens to hold them. */
    public function changeLogMoney(): array
    {
        return [];
    }

    /** A model can opt out of a given change (for example a bill that is still a draft). */
    public function shouldLogChange(): bool
    {
        return true;
    }

    public function changeLogName(): string
    {
        return (string) ($this->name ?? $this->getKey());
    }

    protected static function bootRecordsChanges(): void
    {
        static::updated(function ($model) {
            if (ChangeLog::paused() || ! auth()->check() || ! $model->shouldLogChange()) {
                return;
            }

            $fields = $model->changeLogFields();
            $old = [];
            $new = [];
            foreach (array_intersect_key($model->getChanges(), $fields) as $field => $value) {
                $old[$fields[$field]] = $model->changeLogShow($field, $model->getOriginal($field));
                $new[$fields[$field]] = $model->changeLogShow($field, $value);
            }

            if ($old === []) {
                return;
            }

            AuditLog::record(
                Str::snake(class_basename($model)).'.change',
                $model,
                __('Changed :fields on :name', ['fields' => implode(', ', array_keys($old)), 'name' => $model->changeLogName()]),
                null,
                $old,
                $new,
            );
        });
    }

    private function changeLogShow(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $cast = (string) ($this->getCasts()[$field] ?? '');
        if (is_numeric($value) && (str_starts_with($cast, 'decimal:') || in_array($field, $this->changeLogMoney(), true))) {
            // Before and after must read the same way, whether PHP holds 100, "100" or "100.00".
            $value = number_format((float) $value, str_starts_with($cast, 'decimal:') ? (int) substr($cast, 8) : 2, '.', '');
        } elseif ($cast === 'date' && is_string($value)) {
            $value = substr($value, 0, 10);
        }
        $text = is_bool($value) ? ($value ? __('Yes') : __('No')) : (string) $value;

        if (in_array($field, $this->changeLogMasked(), true) && mb_strlen($text) > 4) {
            return str_repeat('•', mb_strlen($text) - 4).mb_substr($text, -4);
        }

        return $text;
    }
}
