<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->date('iqama_expiry_date')->nullable();
            $table->string('passport_number', 30)->nullable();
            $table->date('passport_expiry_date')->nullable();
            $table->date('work_permit_expiry_date')->nullable();
            $table->date('health_card_expiry_date')->nullable();
            $table->date('contract_end_date')->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->timestamp('employee_doc_reminder_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('employee_doc_reminder_sent_at');
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['iqama_expiry_date', 'passport_number', 'passport_expiry_date', 'work_permit_expiry_date', 'health_card_expiry_date', 'contract_end_date']);
        });
    }
};
