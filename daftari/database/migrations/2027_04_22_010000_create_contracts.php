<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contracts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('kind', 20);                                   // customer | supplier | other
            $t->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->string('counterparty_name')->nullable();
            $t->string('title');
            $t->string('reference', 100)->nullable();
            $t->date('start_date');
            $t->date('end_date')->nullable();                         // null = open-ended
            $t->decimal('value', 14, 2)->nullable();
            $t->boolean('auto_renews')->default(false);
            $t->unsignedSmallInteger('renewal_notice_days')->default(60);
            $t->string('status', 20)->default('active');              // active | ended
            $t->text('notes')->nullable();
            // The end date a reminder was last sent for, so renewing (moving the end date) re-arms it.
            $t->date('reminded_for_end_date')->nullable();
            $t->timestamps();

            $t->index(['company_id', 'status', 'end_date'], 'contracts_co_status_end_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
