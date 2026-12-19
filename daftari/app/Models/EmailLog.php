<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * One row per email the mail transport accepted for a company. "Sent" means
 * the mail server took it; it cannot say whether it was delivered, opened
 * or bounced. Kept for 180 days.
 */
class EmailLog extends Model
{
    use BelongsToCompany, Prunable;

    public $timestamps = false;

    protected $fillable = ['company_id', 'to_address', 'subject', 'has_attachment', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'has_attachment' => 'boolean'];
    }

    public function prunable()
    {
        return static::withoutGlobalScopes()->where('sent_at', '<', now()->subDays(180));
    }
}
