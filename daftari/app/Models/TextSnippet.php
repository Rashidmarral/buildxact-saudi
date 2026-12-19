<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A saved piece of wording (payment terms, bank details…) to drop into a document's notes. */
class TextSnippet extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'title', 'body'];
}
