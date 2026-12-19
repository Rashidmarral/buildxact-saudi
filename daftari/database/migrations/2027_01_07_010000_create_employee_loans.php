<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('loan_number');
            $table->date('issued_on');
            $table->decimal('principal', 14, 2);
            $table->decimal('instalment', 14, 2);
            $table->string('status', 12)->default('active'); // active | settled | cancelled
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'loan_number']);
        });

        Schema::create('employee_loan_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_loan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('repaid_on');
            $table->timestamps();
        });

        Schema::table('payroll_run_items', function (Blueprint $table) {
            $table->decimal('loan_deduction', 14, 2)->default(0);
        });
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->decimal('total_loan_deductions', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', fn (Blueprint $t) => $t->dropColumn('total_loan_deductions'));
        Schema::table('payroll_run_items', fn (Blueprint $t) => $t->dropColumn('loan_deduction'));
        Schema::dropIfExists('employee_loan_repayments');
        Schema::dropIfExists('employee_loans');
    }
};
