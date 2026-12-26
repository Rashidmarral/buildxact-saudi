<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('quotation_expiry_reminder_enabled')->default(false);
            $t->unsignedSmallInteger('quotation_expiry_reminder_days')->default(3);
            $t->boolean('quotation_expiry_reminder_email_client')->default(false);
        });

        Schema::table('quotations', function (Blueprint $t) {
            $t->timestamp('expiry_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quotations', fn (Blueprint $t) => $t->dropColumn('expiry_reminded_at'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['quotation_expiry_reminder_enabled', 'quotation_expiry_reminder_days', 'quotation_expiry_reminder_email_client']));
    }
};
