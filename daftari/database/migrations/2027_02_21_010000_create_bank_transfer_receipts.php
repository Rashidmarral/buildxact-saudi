<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which receipt vouchers a cash-to-bank transfer (a deposit slip) carried to the bank.
        Schema::create('bank_transfer_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('receipt_voucher_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            // A receipt can sit on one live deposit only.
            $table->unique('receipt_voucher_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transfer_receipts');
    }
};
