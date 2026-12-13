<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\DocumentComment;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentCommentTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(Company $c): Invoice
    {
        $cl = Client::create(['company_id' => $c->id, 'name' => 'C']);

        return Invoice::create(['company_id' => $c->id, 'client_id' => $cl->id, 'invoice_number' => 'I-'.uniqid(), 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 0, 'vat_total' => 0, 'total' => 0, 'discount_type' => 'fixed', 'discount_value' => 0]);
    }

    public function test_note_is_added_shown_and_never_on_the_printed_document(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $inv = $this->invoice($company);

        $this->actingAs($owner)->post(route('app.document-comments.store'), ['type' => 'invoice', 'id' => $inv->id, 'body' => 'Client promised payment Thursday'])->assertRedirect();
        $this->assertSame(1, DocumentComment::count());

        $this->actingAs($owner)->get(route('app.invoices.show', $inv))->assertOk()->assertSee('Client promised payment Thursday')->assertSee('Internal notes');
        $this->assertStringNotContainsString('Client promised', json_encode($inv->fresh()->pdfData()['doc'], JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function test_cannot_note_another_companys_document_or_without_permission(): void
    {
        $a = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $b = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $ownerA = User::factory()->create(['role' => 'owner', 'company_id' => $a->id, 'status' => 'active']);
        $theirs = $this->invoice($b);

        $this->actingAs($ownerA)->post(route('app.document-comments.store'), ['type' => 'invoice', 'id' => $theirs->id, 'body' => 'x'])->assertNotFound();

        $member = User::factory()->create(['role' => 'member', 'company_id' => $a->id, 'status' => 'active']);
        $role = Role::create(['company_id' => $a->id, 'name' => 'Buyer', 'slug' => 'buyer', 'permissions' => ['purchases']]);
        $member->roles()->attach($role->id);
        $mine = $this->invoice($a);
        $this->actingAs($member->fresh())->post(route('app.document-comments.store'), ['type' => 'invoice', 'id' => $mine->id, 'body' => 'x'])->assertForbidden();
        $this->assertSame(0, DocumentComment::count());
    }

    public function test_only_the_author_or_an_owner_can_delete(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $author = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $other = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Sales', 'slug' => 'sales', 'permissions' => ['invoices']]);
        foreach ([$author, $other] as $u) {
            $u->roles()->attach($role->id);
        }
        $inv = $this->invoice($company);
        $note = DocumentComment::create(['company_id' => $company->id, 'commentable_type' => 'invoice', 'commentable_id' => $inv->id, 'user_id' => $author->id, 'body' => 'hi']);

        $this->actingAs($other->fresh())->delete(route('app.document-comments.destroy', $note))->assertForbidden();
        $this->actingAs($author->fresh())->delete(route('app.document-comments.destroy', $note))->assertRedirect();
        $this->assertSame(0, DocumentComment::count());

        $note2 = DocumentComment::create(['company_id' => $company->id, 'commentable_type' => 'invoice', 'commentable_id' => $inv->id, 'user_id' => $author->id, 'body' => 'again']);
        $this->actingAs($owner)->delete(route('app.document-comments.destroy', $note2))->assertRedirect();
        $this->assertSame(0, DocumentComment::count());
    }

    public function test_at_mentioning_a_teammate_notifies_them_but_not_the_author_or_lookalike_names(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['name' => 'Omar Owner', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sara = User::factory()->create(['name' => 'Sara', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sarah = User::factory()->create(['name' => 'Sarah Ali', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $other = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $outsider = User::factory()->create(['name' => 'Sara Outsider', 'role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);
        $inv = $this->invoice($company);

        $this->actingAs($owner)->post(route('app.document-comments.store'), ['type' => 'invoice', 'id' => $inv->id, 'body' => 'Please check @sara and @Omar Owner, not @Sarah Ali.'])->assertRedirect();

        \Illuminate\Support\Facades\Notification::assertSentTo($sara, \App\Notifications\GenericNotification::class);
        \Illuminate\Support\Facades\Notification::assertSentTo($sarah, \App\Notifications\GenericNotification::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($owner, \App\Notifications\GenericNotification::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($outsider, \App\Notifications\GenericNotification::class);
    }

    public function test_sara_does_not_match_inside_sarah(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['name' => 'Omar Owner', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sara = User::factory()->create(['name' => 'Sara', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sarah = User::factory()->create(['name' => 'Sarah Ali', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $inv = $this->invoice($company);

        $this->actingAs($owner)->post(route('app.document-comments.store'), ['type' => 'invoice', 'id' => $inv->id, 'body' => 'ping @Sarah Ali only'])->assertRedirect();

        \Illuminate\Support\Facades\Notification::assertSentTo($sarah, \App\Notifications\GenericNotification::class);
        \Illuminate\Support\Facades\Notification::assertNotSentTo($sara, \App\Notifications\GenericNotification::class);
    }

    public function test_the_mention_picker_lists_teammates(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['name' => 'Omar Owner', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        User::factory()->create(['name' => 'Sara Teammate', 'role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $inv = $this->invoice($company);

        $this->actingAs($owner)->get(route('app.invoices.show', $inv))->assertSee('Mention a teammate')->assertSee('Sara Teammate');
    }
}
