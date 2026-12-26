<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The invoice, quotation, bill and purchase-order forms @include() several JS
 * partials from inside their own <script> block. A partial that opens its own
 * <script> tag ends the outer block early, and the browser then prints the rest
 * of the form's code as text and runs none of it — the line-items grid never
 * appears. Server-side tests can't see that, so check the rendered markup.
 */
class DocumentFormScriptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_script_block_on_the_line_item_forms_contains_another_script_tag(): void
    {
        $company = Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        foreach (['app.invoices.create', 'app.quotations.create', 'app.bills.create', 'app.purchase-orders.create'] as $route) {
            $html = $this->actingAs($owner)->get(route($route))->assertOk()->getContent();

            preg_match_all('#<script\b[^>]*>(.*?)</script>#s', $html, $blocks);
            $this->assertNotEmpty($blocks[1], "$route has no script blocks");

            foreach ($blocks[1] as $body) {
                $this->assertStringNotContainsString('<script', $body, "$route nests a <script> tag inside another script block");
                $this->assertStringNotContainsString('@include', $body, "$route leaves an @include unrendered inside a script");
            }
        }
    }
}
