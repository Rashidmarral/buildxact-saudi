<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('route_name', 120);
            $table->string('name', 80);
            $table->json('query');
            $table->timestamps();

            $table->index(['company_id', 'user_id', 'route_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_views');
    }
};
