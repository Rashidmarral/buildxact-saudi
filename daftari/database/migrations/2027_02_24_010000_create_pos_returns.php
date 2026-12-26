<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pos_sale_id')->constrained('pos_sales')->cascadeOnDelete();
            $t->foreignId('shift_id')->nullable()->constrained('pos_shifts')->nullOnDelete();
            $t->foreignId('credit_note_id')->nullable()->constrained('credit_notes')->nullOnDelete();
            $t->string('refund_method', 20);
            $t->decimal('total', 14, 2)->default(0);
            $t->string('reason')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('pos_return_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pos_return_id')->constrained('pos_returns')->cascadeOnDelete();
            $t->foreignId('pos_sale_item_id')->constrained('pos_sale_items')->cascadeOnDelete();
            $t->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $t->decimal('quantity', 14, 3);
            $t->decimal('line_net', 14, 2);
            $t->decimal('line_vat', 14, 2);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_return_items');
        Schema::dropIfExists('pos_returns');
    }
};
