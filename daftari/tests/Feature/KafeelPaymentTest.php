<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\CompanyOverride;
use App\Models\KafeelPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Kafeel payments are the platform owner's own private log: a Super Admin
 * page, stored against no company. No company user can see or reach it and no
 * override can turn it on for a company.
 */
class KafeelPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'company_id' => null, 'status' => 'active']);
    }

    private function companyOwner(): User
    {
        $company = Company::create(['name' => 'Zubaidi', 'slug' => 'zubaidi-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function payment(array $overrides = []): KafeelPayment
    {
        return KafeelPayment::create($overrides + [
            'payment_date' => now()->toDateString(), 'category' => 'other', 'description' => 'Payment', 'amount' => 100,
        ]);
    }

    public function test_the_feature_is_gone_from_every_company_surface(): void
    {
        $owner = $this->companyOwner();

        $this->assertFalse(\Illuminate\Support\Facades\Route::has('app.kafeel-payments.index'));
        $this->assertArrayNotHasKey('kafeel_payments', \App\Support\FeatureRegistry::catalog());
        $this->assertArrayNotHasKey('kafeel_payments', \App\Support\Permissions::catalog());
        $this->actingAs($owner)->get(route('app.dashboard'))->assertDontSee('kafeel-payments', false);
    }

    public function test_a_company_override_cannot_switch_it_on(): void
    {
        $owner = $this->companyOwner();
        CompanyOverride::create(['company_id' => $owner->company_id, 'type' => 'feature', 'key' => 'kafeel_payments', 'value' => '1', 'reason' => 'test']);

        $this->actingAs($owner)->get('/app/kafeel-payments')->assertNotFound();
        $this->actingAs($owner)->get(route('app.dashboard'))->assertDontSee('kafeel-payments', false);
    }

    public function test_a_company_owner_cannot_open_the_admin_page(): void
    {
        $owner = $this->companyOwner();

        $this->actingAs($owner)->get(route('admin.kafeel-payments.index'))->assertForbidden();
        $this->actingAs($owner)->post(route('admin.kafeel-payments.store'), [
            'payment_date' => '2026-08-10', 'category' => 'fuel', 'description' => 'x', 'amount' => 5,
        ])->assertForbidden();
        $this->assertSame(0, KafeelPayment::withoutGlobalScopes()->count());
    }

    public function test_admin_staff_who_are_not_the_super_admin_are_refused(): void
    {
        $staff = User::factory()->create(['role' => 'admin_staff', 'company_id' => null, 'status' => 'active']);

        $this->actingAs($staff)->get(route('admin.kafeel-payments.index'))->assertForbidden();
    }

    public function test_the_super_admin_sees_it_in_the_admin_menu_only(): void
    {
        $admin = $this->admin();

        $this->assertContains('admin.kafeel-payments.index', array_column(\App\Support\AdminNav::visibleItems($admin), 'route'));
        $staff = User::factory()->create(['role' => 'admin_staff', 'company_id' => null, 'status' => 'active']);
        $this->assertNotContains('admin.kafeel-payments.index', array_column(\App\Support\AdminNav::visibleItems($staff), 'route'));
    }

    public function test_a_payment_can_be_recorded_edited_and_deleted_without_any_company(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.kafeel-payments.store'), [
            'payment_date' => '2026-08-10', 'paid_to' => 'Abdul Majeed', 'category' => 'cash_transfer',
            'description' => 'Transfer to Abdul Majeed Account', 'amount' => 500,
        ])->assertRedirect();

        $payment = KafeelPayment::first();
        $this->assertNull($payment->company_id);
        $this->assertSame('500.00', (string) $payment->amount);
        $this->assertSame($admin->id, $payment->created_by);

        $this->actingAs($admin)->put(route('admin.kafeel-payments.update', $payment), [
            'payment_date' => '2026-08-10', 'paid_to' => 'Abdul Majeed', 'category' => 'cash_transfer',
            'description' => 'Transfer to Abdul Majeed Account', 'amount' => 600,
        ])->assertRedirect();
        $this->assertSame('600.00', (string) $payment->fresh()->amount);

        $this->actingAs($admin)->delete(route('admin.kafeel-payments.destroy', $payment))->assertRedirect();
        $this->assertSoftDeleted('kafeel_payments', ['id' => $payment->id]);
    }

    public function test_rows_saved_earlier_under_a_company_are_not_shown_to_anyone(): void
    {
        $owner = $this->companyOwner();
        $legacy = KafeelPayment::withoutGlobalScopes()->forceCreate([
            'company_id' => $owner->company_id, 'payment_date' => now()->toDateString(), 'category' => 'other',
            'description' => 'Old company row', 'amount' => 77, 'created_by' => $owner->id,
        ]);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.kafeel-payments.index'))->assertOk()->assertDontSee('Old company row');
        $this->actingAs($admin)->get(route('admin.kafeel-payments.edit', $legacy))->assertNotFound();
        $this->assertDatabaseHas('kafeel_payments', ['id' => $legacy->id]);
    }

    public function test_a_file_can_be_attached_to_and_removed_from_a_payment(): void
    {
        $admin = $this->admin();
        $payment = $this->payment(['payment_date' => now()->subYears(7)->toDateString(), 'description' => 'Fine', 'amount' => 150]);

        $this->actingAs($admin)->post(route('admin.kafeel-payments.attachments.store', $payment), [
            'file' => UploadedFile::fake()->image('receipt.jpg'),
        ])->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('attachments', [
            'attachable_type' => KafeelPayment::class, 'attachable_id' => $payment->id, 'original_name' => 'receipt.jpg', 'company_id' => null,
        ]);

        $attachment = $payment->attachments()->first();
        $this->actingAs($admin)->delete(route('admin.kafeel-payments.attachments.destroy', [$payment, $attachment]))->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    }

    public function test_an_attachment_cannot_be_removed_within_the_retention_window(): void
    {
        $admin = $this->admin();
        $payment = $this->payment(['payment_date' => now()->subYear()->toDateString()]);
        $this->actingAs($admin)->post(route('admin.kafeel-payments.attachments.store', $payment), ['file' => UploadedFile::fake()->image('r.jpg')]);
        $attachment = $payment->attachments()->first();

        $this->actingAs($admin)->delete(route('admin.kafeel-payments.attachments.destroy', [$payment, $attachment]))->assertSessionHasErrors('attachment');
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
    }

    public function test_csv_import_creates_rows_and_reports_skipped_ones(): void
    {
        $admin = $this->admin();
        $csv = "Date,Description,Amount,Paid To,Category\n"
            .'2025-08-10,License Fee,100,,license_fee'."\n"
            .'2025-08-16,Abdul Majeed,500,Abdul Majeed,cash_transfer'."\n"
            .'not-a-date,Bad row,abc,,other'."\n";

        $response = $this->actingAs($admin)->post(route('admin.kafeel-payments.import'), ['file' => UploadedFile::fake()->createWithContent('kafeel.csv', $csv)]);

        $response->assertRedirect(route('admin.kafeel-payments.index'));
        $this->assertSame(2, KafeelPayment::whereNull('company_id')->count());
        $this->assertCount(1, session('importSkipped'));
    }

    public function test_csv_import_falls_back_to_other_for_an_unrecognized_category(): void
    {
        $admin = $this->admin();
        $csv = "Date,Description,Amount,Category\n".'2025-08-10,Something,50,not_a_real_category'."\n";

        $this->actingAs($admin)->post(route('admin.kafeel-payments.import'), ['file' => UploadedFile::fake()->createWithContent('kafeel.csv', $csv)]);

        $this->assertSame('other', KafeelPayment::first()->category);
    }

    public function test_csv_and_pdf_exports_respond_with_the_right_content_type(): void
    {
        $admin = $this->admin();
        $this->payment(['category' => 'fuel', 'description' => 'Fuel', 'amount' => 50]);

        $csv = $this->actingAs($admin)->get(route('admin.kafeel-payments.index', ['export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));

        $pdf = $this->actingAs($admin)->get(route('admin.kafeel-payments.index', ['export' => 'pdf']));
        $pdf->assertOk();
        $this->assertStringStartsWith('application/pdf', $pdf->headers->get('Content-Type'));
    }

    public function test_the_index_shows_the_period_total(): void
    {
        $admin = $this->admin();
        $this->payment(['category' => 'fuel', 'description' => 'Fuel', 'amount' => 50]);
        $this->payment(['category' => 'subscription', 'description' => 'STC Card', 'amount' => 120]);

        $this->actingAs($admin)->get(route('admin.kafeel-payments.index'))->assertOk()->assertSee(\App\Support\Money::format(170));
    }

    public function test_kafeel_payments_are_never_posted_to_the_general_ledger(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.kafeel-payments.store'), [
            'payment_date' => now()->toDateString(), 'category' => 'cash_transfer', 'description' => 'Transfer', 'amount' => 300,
        ]);

        $this->assertSame(0, \App\Models\JournalEntry::withoutGlobalScopes()->count());
    }
}
