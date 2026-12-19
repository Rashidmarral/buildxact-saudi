<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\RecurringExpense;
use App\Models\RecurringInvoice;
use App\Models\RecurringJournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * resume() on all three recurring templates blindly bumped next_run_date
 * to today whenever it was in the past, with no check against the
 * recurrence's own end_date — a recurrence paused for months past its
 * configured stop date could be resumed and would then generate a real
 * entry/expense/invoice dated well after the user explicitly told the
 * schedule to stop.
 */
class RecurringResumePastEndDateTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Recurring Resume Co.', 'slug' => 'recurring-resume-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_resuming_a_journal_entry_recurrence_past_its_end_date_is_refused(): void
    {
        [$company, $owner] = $this->makeOwner();
        $recurring = RecurringJournalEntry::create([
            'company_id' => $company->id, 'title' => 'Expired', 'frequency' => 'monthly', 'status' => 'paused',
            'start_date' => now()->subYear()->toDateString(), 'next_run_date' => now()->subMonths(8)->toDateString(),
            'end_date' => now()->subMonths(6)->toDateString(),
        ]);

        $this->actingAs($owner)->post(route('app.recurring-journal-entries.resume', $recurring))->assertSessionHasErrors();

        $this->assertSame('paused', $recurring->fresh()->status);
    }

    public function test_resuming_a_journal_entry_recurrence_with_no_end_date_still_works(): void
    {
        [$company, $owner] = $this->makeOwner();
        $recurring = RecurringJournalEntry::create([
            'company_id' => $company->id, 'title' => 'Open-ended', 'frequency' => 'monthly', 'status' => 'paused',
            'start_date' => now()->subYear()->toDateString(), 'next_run_date' => now()->subMonths(8)->toDateString(),
        ]);

        $this->actingAs($owner)->post(route('app.recurring-journal-entries.resume', $recurring))->assertSessionDoesntHaveErrors();

        $recurring->refresh();
        $this->assertSame('active', $recurring->status);
        $this->assertSame(now()->toDateString(), $recurring->next_run_date->toDateString());
    }

    public function test_resuming_an_expense_recurrence_past_its_end_date_is_refused(): void
    {
        [$company, $owner] = $this->makeOwner();
        $recurring = RecurringExpense::create([
            'company_id' => $company->id, 'title' => 'Expired', 'frequency' => 'monthly', 'status' => 'paused',
            'gross_amount' => 500, 'tax_category' => 'standard_15',
            'start_date' => now()->subYear()->toDateString(), 'next_run_date' => now()->subMonths(8)->toDateString(),
            'end_date' => now()->subMonths(6)->toDateString(),
        ]);

        $this->actingAs($owner)->post(route('app.recurring-expenses.resume', $recurring))->assertSessionHasErrors();

        $this->assertSame('paused', $recurring->fresh()->status);
    }

    public function test_resuming_an_invoice_recurrence_past_its_end_date_is_refused(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $recurring = RecurringInvoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'title' => 'Expired',
            'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30, 'status' => 'paused',
            'start_date' => now()->subYear()->toDateString(), 'next_run_date' => now()->subMonths(8)->toDateString(),
            'end_date' => now()->subMonths(6)->toDateString(),
        ]);

        $this->actingAs($owner)->post(route('app.recurring-invoices.resume', $recurring))->assertSessionHasErrors();

        $this->assertSame('paused', $recurring->fresh()->status);
    }

    public function test_resuming_an_invoice_recurrence_with_a_future_end_date_still_works(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $recurring = RecurringInvoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'title' => 'Still valid',
            'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30, 'status' => 'paused',
            'start_date' => now()->subMonths(3)->toDateString(), 'next_run_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
        ]);

        $this->actingAs($owner)->post(route('app.recurring-invoices.resume', $recurring))->assertSessionDoesntHaveErrors();

        $this->assertSame('active', $recurring->fresh()->status);
    }
}
