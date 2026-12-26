<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurring_invoices', function (Blueprint $table) {
            // Optional contract-style price increase: raise every line by
            // uplift_percent each uplift_every_months, applied when the
            // invoice due on/after that anniversary is generated.
            $table->decimal('uplift_percent', 5, 2)->nullable();
            $table->unsignedSmallInteger('uplift_every_months')->nullable();
            $table->date('last_uplift_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recurring_invoices', function (Blueprint $table) {
            $table->dropColumn(['uplift_percent', 'uplift_every_months', 'last_uplift_at']);
        });
    }
};
