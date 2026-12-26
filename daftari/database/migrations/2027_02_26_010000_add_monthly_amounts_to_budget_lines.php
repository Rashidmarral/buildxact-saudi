<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_lines', function (Blueprint $t) {
            $t->json('monthly_amounts')->nullable(); // 12 numbers (Jan..Dec); null = not phased
        });
    }

    public function down(): void
    {
        Schema::table('budget_lines', fn (Blueprint $t) => $t->dropColumn('monthly_amounts'));
    }
};
