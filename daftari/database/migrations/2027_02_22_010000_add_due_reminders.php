<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('due_reminder_enabled')->default(false);
            $t->unsignedSmallInteger('due_reminder_days')->default(3);
        });
        Schema::table('invoices', function (Blueprint $t) {
            $t->timestamp('due_reminder_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('due_reminder_sent_at'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['due_reminder_enabled', 'due_reminder_days']));
    }
};
