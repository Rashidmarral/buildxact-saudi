<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->decimal('imprest_amount', 15, 2)->nullable();
        });

        Schema::create('petty_cash_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('counted_on');
            $table->decimal('book_balance', 15, 2);
            $table->decimal('counted_amount', 15, 2);
            $table->decimal('difference', 15, 2);
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('petty_cash_counts');
        Schema::table('bank_accounts', fn (Blueprint $t) => $t->dropColumn('imprest_amount'));
    }
};
