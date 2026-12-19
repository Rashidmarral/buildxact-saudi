<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kafeel payments become a Super Admin–only personal log that belongs to no
 * company, so the owning company (and the attachment's) must be allowed to be
 * empty. Rows already saved under a company are left exactly as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kafeel_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->change();
        });

        Schema::table('attachments', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Left nullable on purpose: re-tightening would fail once platform-owned rows exist.
    }
};
