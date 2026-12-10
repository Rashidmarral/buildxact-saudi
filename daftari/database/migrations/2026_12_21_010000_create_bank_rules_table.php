<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('direction', 10)->default('any'); // in | out | any
            $table->string('contains');
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('memo')->nullable();
            $table->boolean('auto_apply')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('applied_count')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_rules');
    }
};
