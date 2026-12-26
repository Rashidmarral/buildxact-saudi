<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_held_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_register_id')->constrained('pos_registers', 'id', 'pos_held_register_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'pos_held_user_fk')->nullOnDelete();
            $table->string('label', 60)->nullable();
            $table->json('lines');
            $table->decimal('total', 12, 2)->default(0);
            $table->timestamps();

            $table->index(['pos_register_id', 'created_at'], 'pos_held_register_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_held_sales');
    }
};
