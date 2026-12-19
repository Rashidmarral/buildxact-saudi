<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('warn_below_cost')->default(false);
            $table->unsignedTinyInteger('password_min_length')->default(8);
            $table->boolean('password_require_complexity')->default(false);
            $table->unsignedSmallInteger('password_expiry_days')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_changed_at');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['warn_below_cost', 'password_min_length', 'password_require_complexity', 'password_expiry_days']);
        });
    }
};
