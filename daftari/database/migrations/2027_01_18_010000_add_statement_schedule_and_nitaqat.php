<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('auto_statements_enabled')->default(false);
            $table->unsignedTinyInteger('auto_statements_day')->default(1);
            // Band cut-offs (% Saudi) the owner enters from their own
            // Nitaqat sector/size table; the official tables vary and change.
            $table->json('nitaqat_thresholds')->nullable();
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->timestamp('last_auto_statement_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['auto_statements_enabled', 'auto_statements_day', 'nitaqat_thresholds']));
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn('last_auto_statement_at'));
    }
};
