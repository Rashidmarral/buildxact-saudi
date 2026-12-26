<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // off (default) | warn | block — see App\Services\StockAvailability
            $table->string('stock_control', 10)->default('off');
            // one IP or CIDR range per line; empty = no restriction
            $table->text('ip_allowlist')->nullable();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('customer_po', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['stock_control', 'ip_allowlist']));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('customer_po'));
    }
};
