<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_invoices', function (Blueprint $t) {
            $t->boolean('auto_issue')->default(false);
            $t->boolean('auto_email')->default(false);
            $t->string('last_auto_issue_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_invoices', fn (Blueprint $t) => $t->dropColumn(['auto_issue', 'auto_email', 'last_auto_issue_note']));
    }
};
