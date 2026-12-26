<?php

namespace Tests\Feature;

use App\Models\AiChatConversation;
use App\Models\Company;
use App\Models\CompanyOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * No ANTHROPIC_API_KEY configured: the chat page still renders, and
 * sending a message degrades gracefully with no HTTP call at all —
 * mirrors AiDocumentDraftDegradationTest's exact discipline.
 */
class AiChatDegradationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_chat_page_renders_with_a_disabled_input_when_not_configured(): void
    {
        config(['services.anthropic.key' => null]);
        $company = Company::create(['name' => 'Chat Co.', 'slug' => 'chat-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_chat', 'value' => '1', 'reason' => 'test']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $conversation = AiChatConversation::create(['company_id' => $company->id, 'user_id' => $owner->id]);

        $this->actingAs($owner)->get(route('app.ai-chat.show', $conversation))
            ->assertOk()
            ->assertSee('not set up for this account yet');
    }

    public function test_sending_a_message_without_a_key_makes_no_http_call_and_degrades_gracefully(): void
    {
        config(['services.anthropic.key' => null]);
        Http::fake();
        $company = Company::create(['name' => 'Chat Co.', 'slug' => 'chat-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_chat', 'value' => '1', 'reason' => 'test']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $conversation = AiChatConversation::create(['company_id' => $company->id, 'user_id' => $owner->id]);

        $response = $this->actingAs($owner)->postJson(route('app.ai-chat.messages.store', $conversation), ['message' => 'Hello?']);

        $response->assertOk();
        Http::assertNothingSent();
        $this->assertSame(2, $conversation->messages()->count());
        $this->assertSame('assistant', $conversation->messages()->orderByDesc('id')->first()->role);
    }
}
