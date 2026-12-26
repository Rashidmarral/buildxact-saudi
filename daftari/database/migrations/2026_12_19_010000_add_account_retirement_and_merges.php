<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // active | retired | merged. A retired/merged account keeps all of
            // its history and still appears in reports and drill-downs, but is
            // never offered in pickers and can't take new postings.
            $table->string('status', 20)->default('active')->after('is_active');
            $table->boolean('is_postable')->default(true)->after('status');
            $table->boolean('is_visible_in_pickers')->default(true)->after('is_postable');
            $table->foreignId('merged_into_account_id')->nullable()->after('is_visible_in_pickers')->constrained('accounts')->nullOnDelete();
            $table->timestamp('retired_at')->nullable()->after('merged_into_account_id');
            $table->foreignId('retired_by')->nullable()->after('retired_at')->constrained('users')->nullOnDelete();
            $table->string('retire_reason', 500)->nullable()->after('retired_by');
            $table->index(['company_id', 'status']);
        });

        Schema::create('account_merges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 10); // merge | retire
            $table->foreignId('target_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->date('merge_date');
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('completed'); // completed | reversed
            // [{table, column, id}] rows re-pointed to the target, so a reversal restores exactly those.
            $table->json('repointed')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });

        Schema::create('account_merge_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_merge_id')->constrained('account_merges')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            // Signed net moved out of the source: debit minus credit.
            $table->decimal('net_balance', 14, 2)->default(0);
            $table->json('prior_state')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_merge_sources');
        Schema::dropIfExists('account_merges');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropForeign(['merged_into_account_id']);
            $table->dropForeign(['retired_by']);
            $table->dropIndex(['company_id', 'status']);
            $table->dropColumn(['status', 'is_postable', 'is_visible_in_pickers', 'merged_into_account_id', 'retired_at', 'retired_by', 'retire_reason']);
        });
    }
};
