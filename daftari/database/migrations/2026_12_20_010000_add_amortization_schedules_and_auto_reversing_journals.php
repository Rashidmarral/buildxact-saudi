<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->date('auto_reverse_on')->nullable()->after('entry_date');
            $table->timestamp('auto_reversed_at')->nullable()->after('auto_reverse_on');
            $table->index(['auto_reverse_on', 'auto_reversed_at']);
        });

        Schema::table('pending_manual_journal_entries', function (Blueprint $table) {
            $table->date('auto_reverse_on')->nullable()->after('entry_date');
        });

        Schema::create('amortization_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20); // prepaid_expense | deferred_revenue
            $table->string('title');
            $table->decimal('total_amount', 14, 2);
            $table->date('start_date');
            $table->unsignedSmallInteger('periods');
            // Prepaid asset (prepaid) / deferred revenue liability (deferred).
            $table->foreignId('balance_account_id')->constrained('accounts')->restrictOnDelete();
            // Expense (prepaid) / revenue (deferred) account that receives each share.
            $table->foreignId('target_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('active'); // active, completed, cancelled
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });

        Schema::create('amortization_schedule_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('amortization_schedule_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('period_no');
            $table->date('period_date');
            $table->decimal('amount', 14, 2);
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['amortization_schedule_id', 'period_no'], 'amort_entries_schedule_period_unique');
            $table->index(['period_date', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amortization_schedule_entries');
        Schema::dropIfExists('amortization_schedules');
        Schema::table('pending_manual_journal_entries', fn (Blueprint $t) => $t->dropColumn('auto_reverse_on'));
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropIndex(['auto_reverse_on', 'auto_reversed_at']);
            $table->dropColumn(['auto_reverse_on', 'auto_reversed_at']);
        });
    }
};
