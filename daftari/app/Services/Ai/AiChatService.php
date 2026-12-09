<?php

namespace App\Services\Ai;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Services\Ai\ChatTools\ChatToolRegistry;

/**
 * A strictly read-only chat assistant scoped to the asking user's own
 * company data. Runs a manual tool-use loop against Claude, capped at a
 * fixed number of turns to guarantee termination, executing each tool
 * call against $conversation->company — never anything a crafted tool
 * input or a prompt-injected document could supply.
 */
class AiChatService
{
    private const MAX_TOOL_TURNS = 6;

    public function __construct(
        private readonly AnthropicClient $client,
        private readonly ChatToolRegistry $tools,
    ) {}

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    public function sendMessage(AiChatConversation $conversation, string $userMessage): array
    {
        // Captured before persisting the new message below, so it never
        // appears twice in the turns sent to Claude.
        $messages = $this->priorMessagesAsTurns($conversation);

        $conversation->messages()->create(['role' => 'user', 'content' => $userMessage]);

        if (! $this->isConfigured()) {
            $error = __('The AI assistant is not set up for this account yet.');
            $conversation->messages()->create(['role' => 'assistant', 'content' => $error]);
            $conversation->update(['last_message_at' => now()]);

            return ['success' => false, 'error' => $error];
        }

        $messages[] = ['role' => 'user', 'content' => $userMessage];

        $toolCallLog = [];

        for ($turn = 0; $turn < self::MAX_TOOL_TURNS; $turn++) {
            $result = $this->client->createMessage(
                messages: $messages,
                tools: $this->tools->definitions(),
                system: $this->systemPrompt(),
            );

            if (! $result['success']) {
                $conversation->messages()->create(['role' => 'assistant', 'content' => $result['error']]);
                $conversation->update(['last_message_at' => now()]);

                return $result;
            }

            $toolUseBlocks = collect($result['content'])->where('type', 'tool_use')->values();

            if ($toolUseBlocks->isEmpty() || $result['stop_reason'] !== 'tool_use') {
                $text = collect($result['content'])->where('type', 'text')->pluck('text')->implode("\n");

                $conversation->messages()->create([
                    'role' => 'assistant',
                    'content' => $text !== '' ? $text : __('(no response)'),
                    'tool_calls' => $toolCallLog ?: null,
                ]);
                $conversation->update(['last_message_at' => now()]);

                return ['success' => true, 'content' => $text];
            }

            $messages[] = ['role' => 'assistant', 'content' => $result['content']];

            $toolResults = $toolUseBlocks->map(function (array $block) use ($conversation, &$toolCallLog) {
                $output = $this->tools->call($conversation->company, $block['name'], $block['input'] ?? []);
                $toolCallLog[] = ['name' => $block['name'], 'input' => $block['input'] ?? [], 'output' => $output];

                return [
                    'type' => 'tool_result',
                    'tool_use_id' => $block['id'],
                    'content' => json_encode($output),
                ];
            })->all();

            $messages[] = ['role' => 'user', 'content' => $toolResults];
        }

        $fallback = __('I was unable to finish answering that within the allotted number of steps. Please try rephrasing your question.');
        $conversation->messages()->create(['role' => 'assistant', 'content' => $fallback, 'tool_calls' => $toolCallLog ?: null]);
        $conversation->update(['last_message_at' => now()]);

        return ['success' => true, 'content' => $fallback];
    }

    /**
     * Prior turns are replayed as plain role+content text only — each
     * sendMessage() call's internal tool loop above is self-contained
     * within that one request/response cycle, so earlier turns' raw
     * tool_use/tool_result blocks don't need to be (and aren't) replayed.
     */
    private function priorMessagesAsTurns(AiChatConversation $conversation): array
    {
        return $conversation->messages()
            ->orderBy('id')
            ->get(['role', 'content'])
            ->map(fn (AiChatMessage $message) => ['role' => $message->role, 'content' => $message->content])
            ->all();
    }

    private function systemPrompt(): string
    {
        return 'You are a read-only accounting assistant for this one company\'s books. '
            .'You can only see data through the tools provided — you have no other access '
            .'to this company\'s records, and you cannot modify anything. Answer using the '
            .'tools, cite specific figures, and say plainly when you cannot find an answer '
            .'rather than guessing.';
    }
}
