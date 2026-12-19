<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\AiDocumentDraft;
use App\Services\Ai\AiDocumentDraftingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs the AI extraction for one uploaded document, dispatched right
 * after AiDocumentDraftController::store() saves the upload — so the
 * HTTP request returns immediately and the review page shows
 * "Processing…" until this finishes. Same shape as SyncInvoiceToZatca:
 * a primitive id in the constructor, re-fetch + guard in handle().
 */
class ExtractAiDocumentDraft implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(public readonly int $draftId) {}

    public function handle(AiDocumentDraftingService $service): void
    {
        $draft = AiDocumentDraft::withoutGlobalScopes()->find($this->draftId);

        if (! $draft || $draft->status !== 'processing') {
            return;
        }

        $result = $service->extract($draft);

        if (! $result['success']) {
            $draft->update(['status' => 'failed', 'ai_error' => $result['error']]);

            return;
        }

        $input = $result['input'];

        $draft->update([
            'classification' => $input['classification'] ?? null,
            'confidence' => $input['confidence'] ?? null,
            'reasoning' => $input['reasoning'] ?? null,
            'vendor_name' => $input['vendor_name'] ?? null,
            'document_date' => $input['document_date'] ?? null,
            'document_number' => $input['document_number'] ?? null,
            'subtotal' => $input['subtotal'] ?? null,
            'vat_amount' => $input['vat_amount'] ?? null,
            'total_amount' => $input['total_amount'] ?? null,
            'lines' => $this->resolveLines($draft->company_id, $input['lines'] ?? []),
            'raw_ai_response' => $result['raw'],
            'status' => 'needs_review',
        ]);
    }

    /**
     * Maps each account_code_guess -> a real account_id for this
     * company; drops (never invents) a line whose guessed code doesn't
     * exist, so the reviewer sees fewer, correct lines rather than a
     * fabricated account reference.
     */
    private function resolveLines(int $companyId, array $rawLines): array
    {
        $accountsByCode = Account::where('company_id', $companyId)->get()->keyBy('code');

        $lines = [];

        foreach ($rawLines as $rawLine) {
            $account = $accountsByCode->get($rawLine['account_code_guess'] ?? null);

            if (! $account) {
                continue;
            }

            $lines[] = [
                'account_id' => $account->id,
                'debit' => $rawLine['debit'] ?? null,
                'credit' => $rawLine['credit'] ?? null,
                'memo' => $rawLine['memo'] ?? null,
            ];
        }

        return $lines;
    }
}
