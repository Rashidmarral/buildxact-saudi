<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class EmailTemplate extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'key', 'subject', 'body'];
}
