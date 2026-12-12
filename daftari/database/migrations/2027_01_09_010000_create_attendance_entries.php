<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('period_month');
            $table->unsignedSmallInteger('period_year');
            $table->decimal('absence_days', 5, 2)->default(0);
            $table->decimal('overtime_hours', 6, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'period_month', 'period_year']);
        });

        Schema::table('payroll_run_items', function (Blueprint $table) {
            $table->decimal('overtime_hours', 6, 2)->default(0);
            $table->decimal('overtime_pay', 12, 2)->default(0);
            $table->decimal('absence_days', 5, 2)->default(0);
            $table->decimal('absence_deduction', 12, 2)->default(0);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->decimal('overtime_multiplier', 4, 2)->default(1.5);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_entries');
        Schema::table('payroll_run_items', fn (Blueprint $t) => $t->dropColumn(['overtime_hours', 'overtime_pay', 'absence_days', 'absence_deduction']));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('overtime_multiplier'));
    }
};
