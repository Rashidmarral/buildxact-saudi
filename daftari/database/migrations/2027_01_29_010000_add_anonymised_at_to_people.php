<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['clients', 'suppliers', 'employees'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->timestamp('anonymised_at')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['clients', 'suppliers', 'employees'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('anonymised_at'));
        }
    }
};
