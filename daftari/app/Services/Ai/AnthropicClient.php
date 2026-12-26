<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;

/**
 * Low-level Anthropic Messages API client, shared by
 * AiDocumentDraftingService (document extraction) and AiChatService
 * (the read-only chat assistant). Mirrors ReceiptOcrService's own
 * discipline exactly: isConfigured() guard, never throws, every failure
 * degrades to ['success' => false, 'error' => ...] — a document upload
 * or a chat reply must never 500 because of an AI-provider outage or a
 * missing key.
 */
class AnthropicClient
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    private const API_VERSION = '2023-06-01';

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $messages
     * @param  array<int, array<string, mixed>>  $tools
     * @return array{success: bool, stop_reason?: ?string, content?: array, usage?: array, error?: string}
     */
    public function createMessage(array $messages, array $tools = [], ?string $system = null, int $maxTokens = 4096): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'error' => __('The AI assistant is not set up for this account yet.')];
        }

        $payload = array_filter([
            'model' => config('services.anthropic.model', 'claude-sonnet-5-5'),
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => $messages,
            'tools' => $tools ?: null,
        ], fn ($value) => $value !== null);

        try {
            $response = Http::timeout(60)
                ->withHeaders([
                    'x-api-key' => config('services.anthropic.key'),
                    'anthropic-version' => self::API_VERSION,
                    'content-type' => 'application/json',
                ])
                ->post(self::API_URL, $payload);
        } catch (HttpClientException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        if ($response->failed()) {
            return ['success' => false, 'error' => $response->json('error.message') ?? $response->body()];
        }

        return [
            'success' => true,
            'stop_reason' => $response->json('stop_reason'),
            'content' => $response->json('content') ?? [],
            'usage' => $response->json('usage') ?? [],
        ];
    }
}
