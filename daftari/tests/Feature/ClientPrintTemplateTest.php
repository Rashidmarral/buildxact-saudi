<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\InvoiceTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientPrintTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $slug): Company
    {
        return Company::create(['name' => $slug, 'slug' => $slug.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
    }

    private function template(Company $c, string $name, string $type, bool $default = false): InvoiceTemplate
    {
        return InvoiceTemplate::create(['company_id' => $c->id, 'name' => $name, 'document_type' => $type, 'layout' => 'retail_classic', 'is_default' => $default, 'language_mode' => 'bilingual']);
    }

    public function test_client_template_wins_and_falls_back_to_the_default(): void
    {
        $c = $this->company('a');
        $default = $this->template($c, 'Default', 'all', true);
        $gov = $this->template($c, 'Government', 'invoice');
        $quoteTpl = $this->template($c, 'Quote look', 'quotation');
        $client = Client::create(['company_id' => $c->id, 'name' => 'Gov', 'invoice_template_id' => $gov->id, 'quotation_template_id' => $quoteTpl->id]);
        $plain = Client::create(['company_id' => $c->id, 'name' => 'Plain']);

        $this->assertSame($gov->id, $c->templateFor('invoice', $client)->id);
        $this->assertSame($quoteTpl->id, $c->templateFor('quotation', $client)->id);
        $this->assertSame($quoteTpl->id, $c->templateFor('proforma', $client)->id);
        $this->assertSame($default->id, $c->templateFor('invoice', $plain)->id);
        $this->assertSame($default->id, $c->templateFor('invoice', null)->id);

        // A template of the wrong type is ignored.
        $wrong = Client::create(['company_id' => $c->id, 'name' => 'Wrong', 'invoice_template_id' => $quoteTpl->id]);
        $this->assertSame($default->id, $c->templateFor('invoice', $wrong)->id);
    }

    public function test_client_form_saves_the_choice_and_rejects_other_companies_templates(): void
    {
        $c = $this->company('a');
        $other = $this->company('b');
        $mine = $this->template($c, 'Mine', 'invoice');
        $theirs = $this->template($other, 'Theirs', 'invoice');
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $c->id, 'name' => 'Edit me', 'client_code' => 'C-1', 'type' => 'company']);

        $payload = ['client_code' => 'C-1', 'type' => 'company', 'name' => 'Edit me'];

        $this->actingAs($owner)->get(route('app.clients.edit', $client))->assertOk()->assertSee('Invoice print template')->assertSee('Mine');

        $this->actingAs($owner)->put(route('app.clients.update', $client), $payload + ['invoice_template_id' => $theirs->id])->assertSessionHasErrors('invoice_template_id');
        $this->actingAs($owner)->put(route('app.clients.update', $client), $payload + ['invoice_template_id' => $mine->id])->assertSessionHasNoErrors();

        $this->assertSame($mine->id, $client->fresh()->invoice_template_id);
    }
}
