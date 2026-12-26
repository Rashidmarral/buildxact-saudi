<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('currency', 10);
            $t->decimal('rate', 18, 6); // 1 unit of `currency` = `rate` units of the company currency
            $t->date('rate_date');
            $t->string('source', 20)->default('manual'); // manual | auto
            $t->timestamps();
            $t->unique(['company_id', 'currency', 'rate_date']);
        });

        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('auto_exchange_rates')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('auto_exchange_rates'));
        Schema::dropIfExists('exchange_rates');
    }
};
