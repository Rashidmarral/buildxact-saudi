<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Period locking with role-tiered override" — a second, independent lock
 * date that blocks only a user who lacks the 'settings' permission
 * (ordinary staff), while a user who holds it (owner, or an accountant/
 * admin role granted Settings) can still post up until the existing,
 * always-enforced accounting_lock_date. Mirrors Xero's Standard vs.
 * Adviser lock dates. Null by default — no behavior change for any
 * company that never sets it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->date('staff_lock_date')->nullable()->after('accounting_lock_date');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('staff_lock_date');
        });
    }
};
