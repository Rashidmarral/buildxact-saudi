<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillDueReminderTest extends TestCase
{
    use RefreshDatabase;

    private function bill(Company $c, Supplier $s, string $due, float $total, float $paid = 0, string $status = 'posted'): Bill
    {
        return Bill::create(['company_id' => $c->id, 'supplier_id' => $s->id, 'bill_number' => 'B-'.uniqid(), 'status' => $status, 'bill_date' => now()->subDays(40), 'due_date' => $due, 'total' => $total, 'amount_paid' => $paid, 'currency' => 'SAR', 'exchange_rate' => 1]);
    }

    public function test_digest_counts_overdue_and_due_soon_unpaid_posted_bills_only(): void
    {
        $company = Company::create(['name' => 'BR Co.', 'slug' => 'br-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $s = Supplier::create(['company_id' => $company->id, 'name' => 'S', 'type' => 'company']);

        $this->bill($company, $s, now()->subDays(2)->toDateString(), 300);          // overdue
        $this->bill($company, $s, now()->addDays(2)->toDateString(), 200);          // due soon
        $this->bill($company, $s, now()->addDays(20)->toDateString(), 999);         // later — ignored
        $this->bill($company, $s, now()->subDays(5)->toDateString(), 100, 100);     // paid — ignored
        $this->bill($company, $s, now()->subDays(5)->toDateString(), 500, 0, 'draft'); // draft — ignored

        $this->artisan('bills:send-due-reminders')->assertSuccessful();

        $notification = $owner->notifications()->firstOrFail();
        $this->assertStringContainsString('1 overdue (300.00)', $notification->data['body']);
        $this->assertStringContainsString('1 due within 3 days (200.00)', $notification->data['body']);
    }

    public function test_nothing_is_sent_when_nothing_is_due(): void
    {
        $company = Company::create(['name' => 'Quiet', 'slug' => 'q-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $s = Supplier::create(['company_id' => $company->id, 'name' => 'S', 'type' => 'company']);
        $this->bill($company, $s, now()->addDays(30)->toDateString(), 100);

        $this->artisan('bills:send-due-reminders')->assertSuccessful();
        $this->assertSame(0, $owner->notifications()->count());
    }
}
