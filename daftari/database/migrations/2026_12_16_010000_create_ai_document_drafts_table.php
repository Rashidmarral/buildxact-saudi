<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "give AI the document, he will fix all the issues" — a human uploads
 * an accounting source document (invoice, receipt, bank statement);
 * Claude reads it and drafts a balanced journal entry; a human reviews,
 * edits if needed, and explicitly approves before anything posts to the
 * real ledger (see AiDocumentDraftController::approve(), which mirrors
 * ManualJournalEntryController::approvePending() line for line). The AI
 * never posts directly — only drafts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_document_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();

            $table->string('file_path');
            $table->string('file_original_name');
            $table->string('file_mime_type');
            $table->unsignedBigInteger('file_size');

            // 'expense' | 'bill' | 'manual_journal' — Claude's
            // classification; informational/UI-only, never branches
            // which posting path is used (every approved draft posts as
            // a plain journal entry via LedgerPostingService::postManual()).
            $table->string('classification', 30)->nullable();
            $table->decimal('confidence', 3, 2)->nullable(); // 0.00-1.00
            $table->text('reasoning')->nullable();

            // Claude's suggested header fields — editable form defaults
            // on the review screen, never written anywhere until
            // approval, and even then only via the lines below, not
            // these columns directly.
            $table->string('vendor_name')->nullable();
            $table->date('document_date')->nullable();
            $table->string('document_number')->nullable();
            $table->decimal('subtotal', 14, 2)->nullable();
            $table->decimal('vat_amount', 14, 2)->nullable();
            $table->decimal('total_amount', 14, 2)->nullable();

            // The actual debit/credit lines to post on approval — same
            // JSON shape as PendingManualJournalEntry.lines
            // (account_id/debit/credit/memo), editable by the reviewer
            // before approval.
            $table->json('lines')->nullable();

            // Raw Claude tool-call input, kept for audit/debugging only
            // — never read by any posting logic.
            $table->json('raw_ai_response')->nullable();

            // processing: extraction job running · needs_review: AI
            // finished (or failed — see ai_error), awaiting human
            // edit+approve/reject · approved · rejected · failed:
            // extraction itself errored (no API key, API error,
            // unreadable file) — the upload is kept so a human can still
            // draft the entry by hand from the review screen.
            $table->string('status', 20)->default('processing');
            $table->text('ai_error')->nullable();

            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_drafts');
    }
};
