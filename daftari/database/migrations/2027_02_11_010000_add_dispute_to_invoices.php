<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $t) {
            $t->timestamp('disputed_at')->nullable();
            $t->string('dispute_reason', 1000)->nullable();
            $t->foreignId('disputed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('disputed_by');
            $t->dropColumn(['disputed_at', 'dispute_reason']);
        });
    }
};
