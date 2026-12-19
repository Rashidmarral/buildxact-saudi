<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_portal_logins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash')->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('supplier_portal_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_portal_logins');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('supplier_portal_enabled'));
    }
};
