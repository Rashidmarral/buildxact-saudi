<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_lots', function (Blueprint $table) {
            // The expiry date we last warned about, so a lot is reported once
            // per expiry date and re-arms if that date is edited.
            $table->date('expiry_reminded_for')->nullable()->after('expiry_date');
        });
    }

    public function down(): void
    {
        Schema::table('item_lots', function (Blueprint $table) {
            $table->dropColumn('expiry_reminded_for');
        });
    }
};
