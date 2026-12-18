<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // null = not required; 'owner' = the owner only; 'all' = everyone.
            $table->string('require_two_factor', 10)->nullable();
            // When the requirement starts to bite (set when it is switched on,
            // so people get a grace period to set up an authenticator app).
            $table->timestamp('two_factor_enforce_from')->nullable();
            // Sign a user out after this many idle minutes; null = never.
            $table->unsignedSmallInteger('idle_timeout_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['require_two_factor', 'two_factor_enforce_from', 'idle_timeout_minutes']);
        });
    }
};
