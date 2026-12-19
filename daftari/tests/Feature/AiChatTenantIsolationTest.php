<?php

namespace Tests\Feature;

use App\Models\AiChatConversation;
use App\Models\Company;
use App\Models\CompanyOverride;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Conversations are per-user, not shared company-wide — AiChatController
 * checks both company_id (defense-in-depth beyond the global scope) and
 * user_id === Auth::id() on every action.
 */
class AiChatTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Chat Co.', 'slug' => 'chat-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_chat', 'value' => '1', 'reason' => 'test']);

        return $company;
    }

    public function test_another_companys_conversation_is_not_accessible(): void
    {
        $companyA = $this->makeCompany();
        $companyB = $this->makeCompany();
        $userA = User::factory()->create(['role' => 'owner', 'company_id' => $companyA->id, 'status' => 'active']);
        $userB = User::factory()->create(['role' => 'owner', 'company_id' => $companyB->id, 'status' => 'active']);

        $conversationB = AiChatConversation::create(['company_id' => $companyB->id, 'user_id' => $userB->id]);

        $this->actingAs($userA)->get(route('app.ai-chat.show', $conversationB))->assertNotFound();
        $this->actingAs($userA)->post(route('app.ai-chat.messages.store', $conversationB), ['message' => 'hi'])->assertNotFound();
        $this->actingAs($userA)->delete(route('app.ai-chat.destroy', $conversationB))->assertNotFound();
    }

    public function test_another_user_in_the_same_company_cannot_open_someone_elses_conversation(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $accountant = User::factory()->create(['role' => 'accountant', 'company_id' => $company->id, 'status' => 'active']);
        $accountantRole = Role::create(['company_id' => $company->id, 'name' => 'Accountant', 'slug' => 'accountant-'.uniqid(), 'permissions' => Permissions::systemRolePresets()['accountant']]);
        $accountant->roles()->attach($accountantRole->id);

        $ownerConversation = AiChatConversation::create(['company_id' => $company->id, 'user_id' => $owner->id]);

        $this->actingAs($accountant)->get(route('app.ai-chat.show', $ownerConversation))->assertNotFound();
    }

    public function test_a_company_without_the_module_override_is_blocked(): void
    {
        $company = Company::create(['name' => 'No Module Co.', 'slug' => 'no-module-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner)->get(route('app.ai-chat.index'))->assertRedirect(route('app.dashboard'));
    }
}
