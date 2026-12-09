<?php

namespace App\Services\Ai;

use App\Models\AiDocumentDraft;
use Illuminate\Support\Facades\Storage;

/**
 * Reads an uploaded accounting source document (invoice, receipt, bank
 * statement — image or PDF) via Claude's vision/document input and
 * returns a structured classification + draft balanced journal entry.
 * Never posts anything itself — see AiDocumentDraftController::approve()
 * for the human-approval step that actually touches the ledger.
 */
class AiDocumentDraftingService
{
    public function __construct(private readonly AnthropicClient $client) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * @return array{success: bool, input?: array<string, mixed>, raw?: array, error?: string}
     */
    public function extract(AiDocumentDraft $draft): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'error' => __('AI document drafting is not set up for this account yet.')];
        }

        $fileContents = Storage::disk('public')->get($draft->file_path);

        if ($fileContents === null) {
            return ['success' => false, 'error' => __('The uploaded file could not be read.')];
        }

        $mediaBlock = str_starts_with($draft->file_mime_type, 'image/')
            ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $draft->file_mime_type, 'data' => base64_encode($fileContents)]]
            : ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($fileContents)]];

        $result = $this->client->createMessage(
            messages: [['role' => 'user', 'content' => [$mediaBlock, ['type' => 'text', 'text' => 'Extract and classify this document.']]]],
            tools: [$this->tool()],
            system: $this->systemPrompt($draft),
            maxTokens: 2048,
        );

        if (! $result['success']) {
            return $result;
        }

        $toolUse = collect($result['content'])->firstWhere('type', 'tool_use');

        if (! $toolUse) {
            return ['success' => false, 'error' => __('The AI did not return a structured draft.')];
        }

        return ['success' => true, 'input' => $toolUse['input'] ?? [], 'raw' => $result['content']];
    }

    /**
     * The company's own active chart of accounts, so Claude picks a real
     * account_code_guess rather than inventing one. The controller/job
     * resolves each guessed code against a real Account row for this
     * company before anything is stored — Claude never sees or sends a
     * raw database id, so it can never reference another company's
     * account even if it tried.
     */
    private function systemPrompt(AiDocumentDraft $draft): string
    {
        $accountsList = $draft->company->accounts()->where('is_active', true)->orderBy('code')->get(['code', 'name', 'type'])
            ->map(fn ($account) => "{$account->code} — {$account->name} ({$account->type})")
            ->implode("\n");

        return "You classify an uploaded accounting source document and propose a balanced "
            ."double-entry journal entry for it, choosing accounts ONLY from this company's "
            ."chart of accounts below (return each line's account_code_guess as one of these "
            ."exact codes). You MUST call the draft_accounting_entry tool exactly once with "
            ."your answer — never answer in plain text.\n\nChart of accounts:\n{$accountsList}";
    }

    private function tool(): array
    {
        return [
            'name' => 'draft_accounting_entry',
            'description' => 'Record the extracted fields and proposed balanced journal lines for this document.',
            'input_schema' => [
                'type' => 'object',
                'required' => ['classification', 'confidence', 'reasoning', 'lines'],
                'properties' => [
                    'classification' => ['type' => 'string', 'enum' => AiDocumentDraft::CLASSIFICATIONS],
                    'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                    'reasoning' => ['type' => 'string'],
                    'vendor_name' => ['type' => ['string', 'null']],
                    'document_date' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD'],
                    'document_number' => ['type' => ['string', 'null']],
                    'subtotal' => ['type' => ['number', 'null']],
                    'vat_amount' => ['type' => ['number', 'null']],
                    'total_amount' => ['type' => ['number', 'null']],
                    'lines' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'account_code_guess' => ['type' => 'string'],
                                'debit' => ['type' => ['number', 'null']],
                                'credit' => ['type' => ['number', 'null']],
                                'memo' => ['type' => ['string', 'null']],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
