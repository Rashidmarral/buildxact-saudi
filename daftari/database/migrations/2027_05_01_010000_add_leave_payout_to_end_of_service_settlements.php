<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('end_of_service_settlements', function (Blueprint $t) {
            $t->decimal('leave_days', 8, 2)->default(0);
            $t->decimal('leave_amount', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('end_of_service_settlements', fn (Blueprint $t) => $t->dropColumn(['leave_days', 'leave_amount']));
    }
};
