<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('rated_on');
            $table->unsignedTinyInteger('quality');
            $table->unsignedTinyInteger('delivery');
            $table->unsignedTinyInteger('price');
            $table->unsignedTinyInteger('service');
            $table->string('comment', 500)->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'rated_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_ratings');
    }
};
