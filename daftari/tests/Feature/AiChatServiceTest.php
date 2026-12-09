<?php

namespace Tests\Feature;

use App\Models\AiChatConversation;
use App\Models\Company;
use App\Models\CompanyOverride;
use App\Models\User;
use App\Services\Ai\AiChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AiChatService runs a manual tool-use loop against Claude. Every tool
 * call is executed against $conversation->company, resolved server-side
 * — never anything a crafted tool-call input could contain. These tests
 * exercise the loop end-to-end with a faked Anthropic API.
 */
class AiChatServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Chat Co.'): Company
    {
        $company = Company::create(['name' => $name, 'slug' => 'chat-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        \App\Models\Account::seedSystemAccounts($company->id);
        \App\Models\AccountMapping::seedDefaults($company->id);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_chat', 'value' => '1', 'reason' => 'test']);

        return $company;
    }

    private function makeConversation(Company $company): AiChatConversation
    {
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return AiChatConversation::create(['company_id' => $company->id, 'user_id' => $user->id]);
    }

    public function test_a_tool_use_turn_is_executed_and_the_final_text_is_persisted(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $company = $this->makeCompany();
        $conversation = $this->makeConversation($company);

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['stop_reason' => 'tool_use', 'content' => [[
                'type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_trial_balance',
                'input' => ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()],
            ]]], 200)
            ->push(['stop_reason' => 'end_turn', 'content' => [[
                'type' => 'text', 'text' => 'Your trial balance has no activity yet this month.',
            ]]], 200)]);

        $service = app(AiChatService::class);
        $result = $service->sendMessage($conversation, 'How does my trial balance look?');

        $this->assertTrue($result['success']);
        $this->assertSame('Your trial balance has no activity yet this month.', $result['content']);

        $messages = $conversation->messages()->orderBy('id')->get();
        $this->assertSame('user', $messages[0]->role);
        $this->assertSame('How does my trial balance look?', $messages[0]->content);
        $this->assertSame('assistant', $messages[1]->role);
        $this->assertSame('Your trial balance has no activity yet this month.', $messages[1]->content);
        $this->assertNotNull($conversation->fresh()->last_message_at);
    }

    public function test_a_tool_call_only_ever_reads_the_conversations_own_company_never_a_crafted_input(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $companyA = $this->makeCompany('Company A');
        $companyB = $this->makeCompany('Company B');
        $conversation = $this->makeConversation($companyA);

        // A real invoice exists only for Company B, under a document
        // number the model "guesses" via a crafted tool input. The
        // lookup_document tool schema has no company_id property at
        // all — there is nothing for this input to even attempt to set
        // — so it must resolve against $conversation->company (A), not B.
        $client = \App\Models\Client::create(['company_id' => $companyB->id, 'name' => 'Client B']);
        \App\Models\Invoice::create([
            'company_id' => $companyB->id, 'client_id' => $client->id,
            'invoice_number' => 'INV-SHARED-0001', 'issue_date' => now(), 'status' => 'sent', 'currency' => 'SAR',
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150,
        ]);

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['stop_reason' => 'tool_use', 'content' => [[
                'type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup_document',
                'input' => ['type' => 'invoice', 'number' => 'INV-SHARED-0001', 'company_id' => $companyB->id],
            ]]], 200)
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'done']]], 200)]);

        $service = app(AiChatService::class);
        $service->sendMessage($conversation, 'Look up INV-SHARED-0001');

        Http::assertSentCount(2);
        $sentToolResult = collect(Http::recorded())->last()[0]->data()['messages'][2]['content'][0]['content'];
        $this->assertSame(['found' => false], json_decode($sentToolResult, true));
    }

    public function test_the_loop_stops_after_the_turn_cap_and_returns_a_fallback(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $company = $this->makeCompany();
        $conversation = $this->makeConversation($company);

        $sequence = Http::sequence();
        for ($i = 0; $i < 10; $i++) {
            $sequence->push(['stop_reason' => 'tool_use', 'content' => [[
                'type' => 'tool_use', 'id' => "toolu_{$i}", 'name' => 'get_trial_balance',
                'input' => ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()],
            ]]], 200);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);

        $service = app(AiChatService::class);
        $result = $service->sendMessage($conversation, 'Keep going forever');

        $this->assertTrue($result['success']);
        Http::assertSentCount(6);
        $this->assertSame(
            'I was unable to finish answering that within the allotted number of steps. Please try rephrasing your question.',
            $conversation->messages()->orderBy('id')->get()->last()->content
        );
    }
}
