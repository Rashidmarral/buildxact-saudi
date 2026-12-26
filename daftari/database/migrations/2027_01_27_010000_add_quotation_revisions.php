<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            // The first quotation of a chain (null on the original itself).
            $table->unsignedBigInteger('revision_of_id')->nullable()->index();
            $table->unsignedSmallInteger('revision_number')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('quotations', fn (Blueprint $t) => $t->dropColumn(['revision_of_id', 'revision_number']));
    }
};
