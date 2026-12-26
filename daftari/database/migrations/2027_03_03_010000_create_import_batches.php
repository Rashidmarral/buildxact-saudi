<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->unsignedInteger('documents_count')->default(0);
            $table->unsignedInteger('undone_count')->default(0);
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'type'], 'import_batches_company_type_idx');
        });

        foreach (['invoices', 'bills', 'invoice_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('import_batch_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['invoices', 'bills', 'invoice_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex($name.'_import_batch_id_index');
                $table->dropColumn('import_batch_id');
            });
        }
        Schema::dropIfExists('import_batches');
    }
};
