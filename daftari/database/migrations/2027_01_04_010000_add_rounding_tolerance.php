<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->decimal('rounding_tolerance', 6, 2)->default(0);
        });
        Schema::table('invoice_write_offs', function (Blueprint $table) {
            $table->boolean('is_rounding')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('invoice_write_offs', fn (Blueprint $t) => $t->dropColumn('is_rounding'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('rounding_tolerance'));
    }
};
