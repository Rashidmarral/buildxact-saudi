<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankTransferReceipt extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'bank_transfer_id', 'receipt_voucher_id'];

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(BankTransfer::class, 'bank_transfer_id');
    }

    public function receiptVoucher(): BelongsTo
    {
        return $this->belongsTo(ReceiptVoucher::class);
    }
}
