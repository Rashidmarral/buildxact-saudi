<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            // null = no alert. low_balance_notified_at is set while the account sits
            // below the minimum, so a dip alerts once and re-arms when it recovers.
            $table->decimal('min_balance', 15, 2)->nullable();
            $table->timestamp('low_balance_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropColumn(['min_balance', 'low_balance_notified_at']);
        });
    }
};
