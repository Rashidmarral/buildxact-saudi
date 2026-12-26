<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['invoices', 'quotations'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('first_viewed_at')->nullable();
                $t->timestamp('last_viewed_at')->nullable();
                $t->unsignedInteger('view_count')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'quotations'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['first_viewed_at', 'last_viewed_at', 'view_count']));
        }
    }
};
