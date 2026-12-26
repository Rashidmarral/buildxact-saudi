<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('to_address', 255);
            $table->string('subject', 500)->nullable();
            $table->boolean('has_attachment')->default(false);
            $table->timestamp('sent_at');

            $table->index(['company_id', 'sent_at']);
            $table->index(['company_id', 'to_address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
    }
};
