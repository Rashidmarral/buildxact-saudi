<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // "<period start>:<stage>" of the last VAT filing reminder sent, so each stage goes out once.
            $table->string('vat_reminder_sent_for', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('vat_reminder_sent_for');
        });
    }
};
