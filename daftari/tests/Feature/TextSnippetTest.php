<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\TextSnippet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TextSnippetTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): Company
    {
        $company = Company::create(['name' => 'Snip Co.', 'slug' => 'sn-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->actingAs(User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']));

        return $company;
    }

    public function test_a_snippet_can_be_saved_edited_and_deleted(): void
    {
        $this->owner();

        $this->post(route('app.text-snippets.store'), ['title' => 'Net 14', 'body' => 'Payment within 14 days.'])->assertSessionDoesntHaveErrors();
        $snippet = TextSnippet::firstOrFail();

        $this->put(route('app.text-snippets.update', $snippet), ['title' => 'Net 14', 'body' => 'Payment due within 14 days.'])->assertSessionDoesntHaveErrors();
        $this->assertSame('Payment due within 14 days.', $snippet->fresh()->body);

        $this->get(route('app.text-snippets.index'))->assertOk()->assertSee('Net 14');

        $this->delete(route('app.text-snippets.destroy', $snippet))->assertSessionDoesntHaveErrors();
        $this->assertSame(0, TextSnippet::count());
    }

    public function test_the_picker_shows_on_the_document_forms_only_when_snippets_exist(): void
    {
        $company = $this->owner();

        $this->get(route('app.invoices.create'))->assertDontSee('Insert saved text');

        TextSnippet::create(['company_id' => $company->id, 'title' => 'Bank details', 'body' => 'IBAN SA00 0000']);

        foreach (['app.invoices.create', 'app.quotations.create', 'app.bills.create', 'app.purchase-orders.create'] as $route) {
            $this->get(route($route))->assertOk()->assertSee('Insert saved text')->assertSee('Bank details');
        }
    }

    public function test_snippets_are_private_to_a_company_and_validated(): void
    {
        $company = $this->owner();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = TextSnippet::withoutGlobalScopes()->create(['company_id' => $other->id, 'title' => 'Secret', 'body' => 'x']);

        $this->get(route('app.text-snippets.index'))->assertDontSee('Secret');
        $this->put(route('app.text-snippets.update', $theirs), ['title' => 'Hacked', 'body' => 'y'])->assertNotFound();
        $this->post(route('app.text-snippets.store'), ['title' => '', 'body' => ''])->assertSessionHasErrors(['title', 'body']);
    }
}
