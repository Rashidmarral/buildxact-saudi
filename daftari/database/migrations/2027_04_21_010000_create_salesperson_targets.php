<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salesperson_targets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('salesperson_id')->constrained('salespersons')->cascadeOnDelete();
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->decimal('amount', 14, 2)->default(0);
            $t->timestamps();

            // Explicit short name: the generated one would exceed MySQL's 64-character limit.
            $t->unique(['salesperson_id', 'year', 'month'], 'sp_targets_person_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salesperson_targets');
    }
};
