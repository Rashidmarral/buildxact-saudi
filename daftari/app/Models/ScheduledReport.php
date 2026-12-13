<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** A report emailed to a list of people on a weekly or monthly schedule. */
class ScheduledReport extends Model
{
    use BelongsToCompany;

    public const REPORTS = [
        'income_statement' => 'Income statement',
        'balance_sheet' => 'Balance sheet',
        'receivables_aging' => 'Aged receivables',
    ];

    public const MAX_RECIPIENTS = 5;

    protected $fillable = ['company_id', 'created_by', 'report', 'frequency', 'send_day', 'recipients', 'is_active', 'last_sent_at'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'last_sent_at' => 'datetime', 'send_day' => 'integer'];
    }

    /** @return array<int,string> */
    public function recipientList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->recipients))));
    }

    /** Due when today is its send day and it has not already gone out today. */
    public function isDueOn(Carbon $today): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->last_sent_at && $this->last_sent_at->isSameDay($today)) {
            return false;
        }

        return $this->frequency === 'weekly'
            ? $today->dayOfWeekIso === $this->send_day
            : $today->day === $this->send_day;
    }

    /** The period the report covers: the week/month that just ended. */
    public function period(Carbon $today): array
    {
        return $this->frequency === 'weekly'
            ? [$today->copy()->subDays(7)->startOfDay(), $today->copy()->subDay()->endOfDay()]
            : [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()];
    }
}
