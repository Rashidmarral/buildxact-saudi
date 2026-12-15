<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->boolean('client_default_discount_enabled')->default(false));
        Schema::table('clients', fn (Blueprint $t) => $t->decimal('default_discount_percent', 5, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn('default_discount_percent'));
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('client_default_discount_enabled'));
    }
};
