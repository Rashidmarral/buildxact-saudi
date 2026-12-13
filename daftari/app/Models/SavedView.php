<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's named set of list filters ("Overdue, client X, this quarter").
 * Stores only the query-string parameters; the link is rebuilt from the
 * route name on the server, so a saved view can never point off-site.
 */
class SavedView extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'user_id', 'route_name', 'name', 'query'];

    protected function casts(): array
    {
        return ['query' => 'array'];
    }

    /** Parameters that describe paging/export, not a filter. */
    public const IGNORED_PARAMS = ['page', 'export', '_token', '_method', 'saved_view'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function url(): string
    {
        return route($this->route_name, $this->query ?? []);
    }
}
