<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\KafeelPaymentController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\CmsController;
use App\Http\Controllers\Admin\CompanyController;
use App\Http\Controllers\Admin\CompanyDataResetController;
use App\Http\Controllers\Admin\ComplianceController;
use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\CurrencyController;
use App\Http\Controllers\Admin\DocumentRenumberingController;
use App\Http\Controllers\Admin\LeadController as AdminLeadController;
use App\Http\Controllers\Admin\LegalDocumentController;
use App\Http\Controllers\Admin\ModuleRequestController as AdminModuleRequestController;
use App\Http\Controllers\Admin\PartnerController as AdminPartnerController;
use App\Http\Controllers\Admin\PartnerTypeController;
use App\Http\Controllers\Admin\PasswordConfirmationController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PaymentGatewaySettingsController as AdminPaymentGatewaySettingsController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\PlatformDocumentController;
use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Admin\SalesCenterController;
use App\Http\Controllers\Admin\SetupPackageController as AdminSetupPackageController;
use App\Http\Controllers\Admin\TicketController as AdminTicketController;
use App\Http\Controllers\Admin\TranslationController;
use App\Http\Controllers\Admin\ZatcaController as AdminZatcaController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\DemoLoginController;
use App\Http\Controllers\Auth\PartnerInviteController;
use App\Http\Controllers\Auth\PhoneVerificationController;
use App\Http\Controllers\Auth\TeamInviteController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\FileServeController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\Partner\DashboardController as PartnerDashboardController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PaymentWidgetController;
use App\Http\Controllers\PublicInvoiceController;
use App\Http\Controllers\PublicQuotationController;
use App\Http\Controllers\Site\CmsPageController;
use App\Http\Controllers\Site\HomeController;
use App\Http\Controllers\Site\LeadController;
use App\Http\Controllers\Site\PartnerController as SitePartnerController;
use App\Http\Controllers\Site\SetupPackageController;
use App\Http\Controllers\Site\ToolsController;
use App\Http\Controllers\User\AccountController;
use App\Http\Controllers\User\JournalImportController;
use App\Http\Controllers\User\AccountMergeController;
use App\Http\Controllers\User\AccountingHealthController;
use App\Http\Controllers\User\ActivityLogController as UserActivityLogController;
use App\Http\Controllers\User\AdvanceCreditController;
use App\Http\Controllers\User\AiChatController;
use App\Http\Controllers\User\AiDocumentDraftController;
use App\Http\Controllers\User\ApiTokenController;
use App\Http\Controllers\User\ApprovalChainController;
use App\Http\Controllers\User\ApprovalSettingsController;
use App\Http\Controllers\User\BankAccountController;
use App\Http\Controllers\User\BankAccountReportController;
use App\Http\Controllers\User\BankAccountTypeController;
use App\Http\Controllers\User\BankReconciliationController;
use App\Http\Controllers\User\BankRuleController;
use App\Http\Controllers\User\BankTransferController;
use App\Http\Controllers\User\BillController;
use App\Http\Controllers\User\BillingController;
use App\Http\Controllers\User\BranchController;
use App\Http\Controllers\User\BudgetController;
use App\Http\Controllers\User\CardSettlementController;
use App\Http\Controllers\User\CashCustodyController;
use App\Http\Controllers\User\CashTrackerController;
use App\Http\Controllers\User\ClientController;
use App\Http\Controllers\User\ClientStatementController;
use App\Http\Controllers\User\CoffeeShop\LoyaltyCardController;
use App\Http\Controllers\User\CollectionNoteController;
use App\Http\Controllers\User\CompanyAuditController;
use App\Http\Controllers\User\CompanyLetterController;
use App\Http\Controllers\User\CostCenterController;
use App\Http\Controllers\User\CreditNoteController;
use App\Http\Controllers\User\CustomFieldDefinitionController;
use App\Http\Controllers\User\CustomsDeclarationController;
use App\Http\Controllers\User\DashboardController;
use App\Http\Controllers\User\DebitNoteController;
use App\Http\Controllers\User\DeliveryNoteController;
use App\Http\Controllers\User\DispatchBoardController;
use App\Http\Controllers\User\DocumentArchiveController;
use App\Http\Controllers\User\EmployeeController;
use App\Http\Controllers\User\ExpenseCategoryController;
use App\Http\Controllers\User\ExpenseController;
use App\Http\Controllers\User\FixedAssetCategoryController;
use App\Http\Controllers\User\FixedAssetController;
use App\Http\Controllers\User\FixedAssetImportController;
use App\Http\Controllers\User\FxRevaluationController;
use App\Http\Controllers\User\GlobalSearchController;
use App\Http\Controllers\User\IncomeCategoryController;
use App\Http\Controllers\User\IncomeController;
use App\Http\Controllers\User\IncomeTaxController;
use App\Http\Controllers\User\InventoryController;
use App\Http\Controllers\User\InvoiceController;
use App\Http\Controllers\User\CashFlowForecastController;
use App\Http\Controllers\User\ConsolidationController;
use App\Http\Controllers\User\PriceListController;
use App\Http\Controllers\User\CustomerDepositApplicationController;
use App\Http\Controllers\User\InvoiceWriteOffController;
use App\Http\Controllers\User\InvoiceTemplateController;
use App\Http\Controllers\User\ItemController;
use App\Http\Controllers\User\ItemLotController;
use App\Http\Controllers\User\ItemSettingsController;
use App\Http\Controllers\User\JournalController;
use App\Http\Controllers\User\LeaveRequestController;
use App\Http\Controllers\User\MachineryAssetController;
use App\Http\Controllers\User\MachineryHireInContractController;
use App\Http\Controllers\User\MachineryMaintenanceLogController;
use App\Http\Controllers\User\MachineryOperatorController;
use App\Http\Controllers\User\MachineryProjectDeploymentController;
use App\Http\Controllers\User\MachineryRentalContractController;
use App\Http\Controllers\User\MachineryTripLogController;
use App\Http\Controllers\User\MailSettingsController;
use App\Http\Controllers\User\ManualJournalEntryController;
use App\Http\Controllers\User\ModuleRequestController;
use App\Http\Controllers\User\NotificationController;
use App\Http\Controllers\User\SavedViewController;
use App\Http\Controllers\User\NotificationPreferenceController;
use App\Http\Controllers\User\OpeningBalanceController;
use App\Http\Controllers\User\OwnerReimbursementController;
use App\Http\Controllers\User\PartyPeriodClosureController;
use App\Http\Controllers\User\PaymentGatewayController;
use App\Http\Controllers\User\PaymentModeController;
use App\Http\Controllers\User\PaymentVoucherController;
use App\Http\Controllers\User\PayrollRunController;
use App\Http\Controllers\User\PhysicalCountController;
use App\Http\Controllers\User\PosController;
use App\Http\Controllers\User\PosRegisterController;
use App\Http\Controllers\User\PrepaymentInvoiceController;
use App\Http\Controllers\User\ProjectBillingController;
use App\Http\Controllers\User\ProjectBoqItemController;
use App\Http\Controllers\User\ProjectBudgetLineController;
use App\Http\Controllers\User\ProjectCashFlowController;
use App\Http\Controllers\User\ProjectChangeOrderController;
use App\Http\Controllers\User\ProjectController;
use App\Http\Controllers\User\ProjectCostController;
use App\Http\Controllers\User\ProjectManagerBudgetController;
use App\Http\Controllers\User\ProjectMaterialIssueController;
use App\Http\Controllers\User\ProjectSiteDiaryEntryController;
use App\Http\Controllers\User\ProjectTaskController;
use App\Http\Controllers\User\ProjectTimesheetController;
use App\Http\Controllers\User\ProjectWorkOrderController;
use App\Http\Controllers\User\EmailTemplateController;
use App\Http\Controllers\User\ExpenseClaimController;
use App\Http\Controllers\User\GoodsReceiptController;
use App\Http\Controllers\User\PurchaseOrderController;
use App\Http\Controllers\User\PurchaseRequisitionController;
use App\Http\Controllers\User\RfqController;
use App\Http\Controllers\User\PurchaseReturnController;
use App\Http\Controllers\User\QuotationController;
use App\Http\Controllers\User\ReceiptTemplateController;
use App\Http\Controllers\User\ReceiptVoucherController;
use App\Http\Controllers\User\RecurringExpenseController;
use App\Http\Controllers\User\RecurringInvoiceController;
use App\Http\Controllers\User\AmortizationScheduleController;
use App\Http\Controllers\User\RecurringBillController;
use App\Http\Controllers\User\RecurringJournalEntryController;
use App\Http\Controllers\User\ReorderSuggestionController;
use App\Http\Controllers\User\RepairShop\RepairJobController;
use App\Http\Controllers\User\ReportController;
use App\Http\Controllers\User\Restaurant\RestaurantKitchenController;
use App\Http\Controllers\User\Restaurant\RestaurantOrderController;
use App\Http\Controllers\User\Restaurant\RestaurantTableController;
use App\Http\Controllers\User\RoleController;
use App\Http\Controllers\User\SalespersonController;
use App\Http\Controllers\User\SettingsController;
use App\Http\Controllers\User\SmsSettingsController;
use App\Http\Controllers\User\StockAdjustmentController;
use App\Http\Controllers\User\StockTransferController;
use App\Http\Controllers\User\SubcontractController;
use App\Http\Controllers\User\SupplierController;
use App\Http\Controllers\User\TaxRateController;
use App\Http\Controllers\User\TeamController;
use App\Http\Controllers\User\TicketController;
use App\Http\Controllers\User\TwoFactorController;
use App\Http\Controllers\User\UnitController;
use App\Http\Controllers\User\VatReturnPeriodController;
use App\Http\Controllers\User\WarehouseController;
use App\Http\Controllers\User\WathqLookupController;
use App\Http\Controllers\User\WebhookController;
use App\Http\Controllers\User\WhatsappSettingsController;
use App\Http\Controllers\User\WhtRateController;
use App\Http\Controllers\User\ZakatController;
use App\Http\Controllers\User\ZatcaController;
use App\Http\Middleware\RedirectIfInstalled;
use Illuminate\Support\Facades\Route;

// First-installation wizard (Module 24) — refused once InstallerLock says
// a successful install has already happened; see RedirectIfInstalled and
// `php artisan installer:enable` for the only supported way back in.
Route::prefix('install')->name('install.')->middleware(RedirectIfInstalled::class)->group(function () {
    Route::get('/', [InstallController::class, 'index'])->name('index');

    Route::get('requirements', [InstallController::class, 'requirements'])->name('requirements');
    Route::post('requirements', [InstallController::class, 'confirmRequirements'])->name('requirements.store');

    Route::get('database', [InstallController::class, 'showDatabase'])->name('database');
    Route::post('database', [InstallController::class, 'saveDatabase'])->name('database.store');

    Route::get('application', [InstallController::class, 'showApplication'])->name('application');
    Route::post('application', [InstallController::class, 'saveApplication'])->name('application.store');

    Route::get('admin', [InstallController::class, 'showAdmin'])->name('admin');
    Route::post('admin', [InstallController::class, 'saveAdmin'])->name('admin.store');

    Route::get('finish', [InstallController::class, 'showFinish'])->name('finish');
    Route::post('finish', [InstallController::class, 'runInstall'])->name('finish.store');
});

// Marketing site
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/features', [HomeController::class, 'features'])->name('features');
Route::get('/pricing', [HomeController::class, 'pricing'])->name('pricing');
Route::get('/about', [HomeController::class, 'about'])->name('about');
Route::get('/compliance', [HomeController::class, 'compliance'])->name('compliance');
Route::get('/certificates', [HomeController::class, 'certificates'])->name('certificates');
Route::get('/contact', [HomeController::class, 'contact'])->name('contact');
Route::post('/contact', [HomeController::class, 'submitContact'])->name('contact.submit')->middleware('throttle:5,1');
Route::get('/get-started', [LeadController::class, 'create'])->name('get-started');
Route::post('/get-started', [LeadController::class, 'store'])->name('get-started.submit')->middleware('throttle:5,1');
Route::get('/partners/apply', [SitePartnerController::class, 'apply'])->name('partners.apply');
Route::post('/partners/apply', [SitePartnerController::class, 'submitApply'])->name('partners.apply.submit')->middleware('throttle:5,1');
Route::get('/r/{code}', [SitePartnerController::class, 'refRedirect'])->name('partner.ref');
Route::get('/setup-packages', [SetupPackageController::class, 'index'])->name('setup-packages.index');
Route::post('/setup-packages', [SetupPackageController::class, 'store'])->name('setup-packages.submit')->middleware('throttle:5,1');
Route::get('/legal/{slug}', [HomeController::class, 'legal'])->name('legal');
Route::get('/pages/{slug}', [CmsPageController::class, 'show'])->name('cms-page.show');
Route::get('/locale/{locale}', [LocaleController::class, 'switch'])->name('locale.switch');
Route::get('/files/{filepath}', [FileServeController::class, 'show'])->where('filepath', '.*')->name('files.show');

Route::get('/pay/invoices/{id}/{token}', [PublicInvoiceController::class, 'show'])->name('public.invoices.show');
Route::get('/pay/invoices/{id}/{token}/pdf', [PublicInvoiceController::class, 'downloadPdf'])->middleware('throttle:public-pdf')->name('public.invoices.pdf');
Route::post('/pay/invoices/{id}/{token}/pay/{provider}', [PublicInvoiceController::class, 'pay'])->name('public.invoices.pay');

Route::get('/view/quotations/{id}/{token}', [PublicQuotationController::class, 'show'])->name('public.quotations.show');
Route::get('/view/quotations/{id}/{token}/pdf', [PublicQuotationController::class, 'downloadPdf'])->middleware('throttle:public-pdf')->name('public.quotations.pdf');
Route::post('/view/quotations/{id}/{token}/accept', [PublicQuotationController::class, 'accept'])->name('public.quotations.accept');
Route::post('/view/quotations/{id}/{token}/reject', [PublicQuotationController::class, 'reject'])->name('public.quotations.reject');

// Client self-service portal — full invoice history and a running account
// statement for a company's own clients, signed in via a one-time magic
// link (Client records have no password). Viewing/paying one specific
// invoice deliberately reuses the public.invoices.* routes above rather
// than re-implementing that page here.
Route::prefix('portal')->name('portal.')->group(function () {
    Route::get('login', [ClientPortalController::class, 'showLogin'])->name('login');
    Route::post('login', [ClientPortalController::class, 'sendLoginLink'])->name('login.send')->middleware('throttle:client-portal-login');
    Route::get('login/{token}', [ClientPortalController::class, 'authenticate'])->name('authenticate');
    Route::post('logout', [ClientPortalController::class, 'logout'])->name('logout');

    Route::middleware('client.portal')->group(function () {
        Route::get('/', [ClientPortalController::class, 'dashboard'])->name('dashboard');
        Route::get('invoices', [ClientPortalController::class, 'invoices'])->name('invoices');
        Route::get('quotations', [ClientPortalController::class, 'quotations'])->name('quotations');
        Route::get('statement', [ClientPortalController::class, 'statement'])->name('statement');
    });
});

// Supplier self-service portal (opt-in per company) — read-only view of the
// supplier's own bills and the payments made to them, via the same one-time
// magic-link sign-in the client portal uses.
Route::prefix('supplier-portal')->name('supplier-portal.')->group(function () {
    Route::get('login', [\App\Http\Controllers\SupplierPortalController::class, 'showLogin'])->name('login');
    Route::post('login', [\App\Http\Controllers\SupplierPortalController::class, 'sendLoginLink'])->name('login.send')->middleware('throttle:client-portal-login');
    Route::get('login/{token}', [\App\Http\Controllers\SupplierPortalController::class, 'authenticate'])->name('authenticate');
    Route::post('logout', [\App\Http\Controllers\SupplierPortalController::class, 'logout'])->name('logout');

    Route::middleware('supplier.portal')->group(function () {
        Route::get('/', [\App\Http\Controllers\SupplierPortalController::class, 'dashboard'])->name('dashboard');
        Route::get('bills', [\App\Http\Controllers\SupplierPortalController::class, 'billList'])->name('bills');
        Route::get('payments', [\App\Http\Controllers\SupplierPortalController::class, 'payments'])->name('payments');
    });
});

// Public payment-gateway plumbing: the hosted-widget page for HyperPay's
// COPYandPAY flow, and the single webhook endpoint every driver posts (or,
// for HyperPay's redirect flow, GETs) results to. Deliberately outside any
// auth middleware — these are called by the payment provider or by a
// payer's browser that may never have a Daftari session.
Route::get('/payments/widget/{provider}/{reference}', [PaymentWidgetController::class, 'show'])->name('payments.widget');
Route::match(['get', 'post'], '/payments/webhook/{provider}', [PaymentWebhookController::class, 'handle'])->name('payments.webhook');

Route::get('/glossary', [ToolsController::class, 'glossary'])->name('glossary');
Route::prefix('tools')->name('tools.')->group(function () {
    Route::get('/', [ToolsController::class, 'index'])->name('index');
    Route::get('/percentage-calculator', [ToolsController::class, 'percentageCalculator'])->name('percentage');
    Route::get('/discount-calculator', [ToolsController::class, 'discountCalculator'])->name('discount');
    Route::get('/vat-calculator', [ToolsController::class, 'vatCalculator'])->name('vat');
    Route::get('/zakat-calculator', [ToolsController::class, 'zakatCalculator'])->name('zakat');
    Route::get('/gosi-calculator', [ToolsController::class, 'gosiCalculator'])->name('gosi');
    Route::get('/end-of-service-calculator', [ToolsController::class, 'endOfServiceCalculator'])->name('end-of-service');
    Route::get('/zatca-penalty-calculator', [ToolsController::class, 'zatcaPenaltyCalculator'])->name('zatca-penalty');
    Route::get('/invoice-generator', [ToolsController::class, 'invoiceGenerator'])->name('invoice-generator');
    Route::get('/quotation-generator', [ToolsController::class, 'quotationGenerator'])->name('quotation-generator');
    Route::get('/receipt-voucher', [ToolsController::class, 'receiptVoucher'])->name('receipt-voucher');
    Route::get('/payment-voucher', [ToolsController::class, 'paymentVoucher'])->name('payment-voucher');
});

// Auth
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register')->middleware('registration.open');
    Route::post('/register', [AuthController::class, 'register'])->middleware(['throttle:5,1', 'registration.open']);

    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->name('password.email')->middleware('throttle:password-email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
});
Route::get('/team/invite/{id}/{hash}', [TeamInviteController::class, 'show'])->middleware('signed')->name('team.invite.accept');
Route::post('/team/invite/{id}/{hash}', [TeamInviteController::class, 'accept'])->middleware('signed')->name('team.invite.store');
Route::get('/partner/invite/{id}/{hash}', [PartnerInviteController::class, 'show'])->middleware('signed')->name('partner.invite.accept');
Route::post('/partner/invite/{id}/{hash}', [PartnerInviteController::class, 'accept'])->middleware('signed')->name('partner.invite.store');

Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'verify'])->middleware('throttle:two-factor')->name('two-factor.verify');

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::post('/demo-login', [DemoLoginController::class, 'login'])->middleware('throttle:10,1')->name('demo.login');
Route::post('/stop-impersonating', [ImpersonationController::class, 'stop'])->middleware('auth')->name('stop-impersonating');

Route::middleware('auth')->group(function () {
    Route::get('/email/verify', [AuthController::class, 'showVerifyEmail'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])->middleware('signed')->name('verification.verify');
    Route::post('/email/verification-notification', [AuthController::class, 'resendVerificationEmail'])->middleware('throttle:6,1')->name('verification.send');

    Route::get('/phone/verify', [PhoneVerificationController::class, 'show'])->name('phone.verify');
    Route::post('/phone/send-code', [PhoneVerificationController::class, 'sendCode'])->middleware('throttle:6,1')->name('phone.send-code');
    Route::post('/phone/verify-code', [PhoneVerificationController::class, 'verifyCode'])->middleware('throttle:10,1')->name('phone.verify-code');
});

// User panel
Route::prefix('app')->name('app.')->middleware(['auth', 'company.member', 'ip.allowed', 'security.policy', 'password.fresh', 'company.active', 'verified', 'phone.verified', 'view.only', 'demo.guard', 'impersonation.timeout'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard')->middleware('permission:dashboard');
    Route::get('import/documents', [\App\Http\Controllers\User\DocumentImportController::class, 'show'])->name('document-import.show');
    Route::get('import/documents/{type}/template', [\App\Http\Controllers\User\DocumentImportController::class, 'template'])->name('document-import.template');
    Route::post('import/documents/preview', [\App\Http\Controllers\User\DocumentImportController::class, 'preview'])->middleware('throttle:20,1')->name('document-import.preview');
    Route::post('import/documents/batches/{batch}/undo', [\App\Http\Controllers\User\DocumentImportController::class, 'undo'])->middleware('throttle:10,1')->name('document-import.undo');
    Route::post('import/documents/commit', [\App\Http\Controllers\User\DocumentImportController::class, 'commit'])->middleware('throttle:10,1')->name('document-import.commit');
    Route::get('tags', [\App\Http\Controllers\User\TagController::class, 'index'])->name('tags.index');
    Route::post('tags/sync/{type}/{id}', [\App\Http\Controllers\User\TagController::class, 'sync'])->name('tags.sync');
    Route::put('tags/{tag}', [\App\Http\Controllers\User\TagController::class, 'update'])->name('tags.update');
    Route::delete('tags/{tag}', [\App\Http\Controllers\User\TagController::class, 'destroy'])->name('tags.destroy');
    Route::post('/dashboard/preferences', [DashboardController::class, 'savePreferences'])->name('dashboard.preferences')->middleware('permission:dashboard');

    Route::get('search', [GlobalSearchController::class, 'search'])->name('search');

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('merge/{type}', [\App\Http\Controllers\User\PartyMergeController::class, 'show'])->where('type', 'client|supplier|item')->name('merge.show');
    Route::post('merge/{type}', [\App\Http\Controllers\User\PartyMergeController::class, 'merge'])->where('type', 'client|supplier|item')->name('merge.store');
    Route::get('recycle-bin', [\App\Http\Controllers\User\RecycleBinController::class, 'index'])->name('recycle-bin.index');
    Route::post('recycle-bin/{type}/{id}/restore', [\App\Http\Controllers\User\RecycleBinController::class, 'restore'])->whereNumber('id')->name('recycle-bin.restore');
    Route::post('saved-views', [SavedViewController::class, 'store'])->name('saved-views.store');
    Route::delete('saved-views/{savedView}', [SavedViewController::class, 'destroy'])->name('saved-views.destroy');
    Route::get('notification-preferences', [NotificationPreferenceController::class, 'edit'])->name('notification-preferences.edit');
    Route::put('notification-preferences', [NotificationPreferenceController::class, 'update'])->name('notification-preferences.update');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');

    // Shared between the Client and Supplier forms' "Verify via Wathq"
    // button — not tucked under either permission group for that reason.
    Route::post('wathq/commercial-registration', [WathqLookupController::class, 'commercialRegistration'])->name('wathq.commercial-registration');
    Route::post('wathq/national-address', [WathqLookupController::class, 'nationalAddress'])->name('wathq.national-address');

    Route::middleware('permission:clients')->group(function () {
        Route::post('clients/quick', [ClientController::class, 'quickStore'])->name('clients.quick');
        Route::resource('clients', ClientController::class)->except(['show']);
        Route::get('clients/pipeline', [ClientController::class, 'pipeline'])->name('clients.pipeline');
        Route::get('clients/{client}', [ClientController::class, 'show'])->whereNumber('client')->name('clients.show');
        Route::post('clients/{client}/advance-stage', [ClientController::class, 'advanceStage'])->name('clients.advance-stage');
        Route::post('clients/bulk-export', [ClientController::class, 'bulkExport'])->name('clients.bulk-export');
        Route::post('clients/bulk-destroy', [ClientController::class, 'bulkDestroy'])->name('clients.bulk-destroy');
        Route::post('clients/bulk-edit', [ClientController::class, 'bulkEdit'])->name('clients.bulk-edit');
        Route::get('clients/{client}/outstanding-invoices', [ClientController::class, 'outstandingInvoices'])->name('clients.outstanding-invoices');
        Route::post('clients/{client}/log-contact', [ClientController::class, 'logContact'])->name('clients.log-contact');
        Route::post('clients/{client}/overdue-summary', [ClientController::class, 'emailOverdueSummary'])->middleware('throttle:6,1')->name('clients.overdue-summary');
        Route::post('clients/{client}/collection-notes', [CollectionNoteController::class, 'store'])->name('clients.collection-notes.store');
        Route::delete('collection-notes/{collectionNote}', [CollectionNoteController::class, 'destroy'])->name('collection-notes.destroy');
        Route::post('clients/{client}/credit-hold', [CollectionNoteController::class, 'toggleHold'])->name('clients.credit-hold');
        Route::post('clients/{client}/close-period', [PartyPeriodClosureController::class, 'closeClient'])->name('clients.close-period');
        Route::post('clients/{client}/reopen-period', [PartyPeriodClosureController::class, 'reopenClient'])->name('clients.reopen-period');
        Route::get('clients-import', [ClientController::class, 'showImport'])->name('clients.import');
        Route::post('clients-import', [ClientController::class, 'import'])->name('clients.import.store');
        Route::get('clients-import/template', [ClientController::class, 'importTemplate'])->name('clients.import.template');
    });
    Route::resource('items', ItemController::class)->except(['show'])->middleware('permission:items');
    Route::get('items/{item}/sales-prices', \App\Http\Controllers\User\ItemSalesPriceController::class)->name('items.sales-prices')->middleware('permission:invoices');
    Route::get('items/{item}/purchase-prices', \App\Http\Controllers\User\ItemPurchasePriceController::class)->name('items.purchase-prices')->middleware('permission:purchases');
    Route::post('items/{item}/variants', [ItemController::class, 'storeVariant'])->name('items.variants.store')->middleware('permission:items');
    Route::post('items/labels', [ItemController::class, 'labels'])->name('items.labels')->middleware('permission:items');
    Route::post('items/bulk-export', [ItemController::class, 'bulkExport'])->name('items.bulk-export')->middleware('permission:items');
    Route::post('items/bulk-price', [ItemController::class, 'bulkPrice'])->name('items.bulk-price')->middleware('permission:items');
    Route::post('items/bulk-edit', [ItemController::class, 'bulkEdit'])->name('items.bulk-edit')->middleware('permission:items');
    Route::post('items/bulk-destroy', [ItemController::class, 'bulkDestroy'])->name('items.bulk-destroy')->middleware('permission:items');
    Route::get('items-generate-barcode', [ItemController::class, 'generateBarcode'])->name('items.generate-barcode')->middleware('permission:items');
    Route::get('items-import', [ItemController::class, 'showImport'])->name('items.import')->middleware('permission:items');
    Route::post('items-import', [ItemController::class, 'import'])->name('items.import.store')->middleware('permission:items');
    Route::get('items-import/template', [ItemController::class, 'importTemplate'])->name('items.import.template')->middleware('permission:items');
    Route::resource('price-lists', PriceListController::class)->only(['index', 'store', 'edit', 'update', 'destroy'])->middleware(['permission:items', 'price_lists_enabled']);
    Route::resource('units', UnitController::class)->only(['index', 'store', 'update', 'destroy'])->middleware('permission:items');
    Route::resource('tax-rates', TaxRateController::class)->only(['index', 'store', 'update', 'destroy'])->middleware('permission:settings');
    Route::post('tax-rates-vat-recovery', [TaxRateController::class, 'updateRecovery'])->name('tax-rates.vat-recovery')->middleware('permission:settings');
    Route::resource('wht-rates', WhtRateController::class)->only(['index', 'store', 'update', 'destroy'])->middleware('permission:settings');

    Route::post('document-comments', [\App\Http\Controllers\User\DocumentCommentController::class, 'store'])->name('document-comments.store');
    Route::delete('document-comments/{comment}', [\App\Http\Controllers\User\DocumentCommentController::class, 'destroy'])->name('document-comments.destroy');

    Route::middleware('permission:invoices')->group(function () {
        Route::resource('sales-orders', \App\Http\Controllers\User\SalesOrderController::class)->parameters(['sales-orders' => 'salesOrder']);
        Route::get('sales-orders/{salesOrder}/duplicate', [\App\Http\Controllers\User\SalesOrderController::class, 'duplicate'])->name('sales-orders.duplicate');
        Route::get('sales-orders/{salesOrder}/pdf', [\App\Http\Controllers\User\SalesOrderController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('sales-orders.pdf');
        Route::post('sales-orders/{salesOrder}/email', [\App\Http\Controllers\User\SalesOrderController::class, 'email'])->middleware('throttle:pdf')->name('sales-orders.email');
        Route::post('sales-orders/{salesOrder}/confirm', [\App\Http\Controllers\User\SalesOrderController::class, 'confirm'])->name('sales-orders.confirm');
        Route::post('sales-orders/{salesOrder}/cancel', [\App\Http\Controllers\User\SalesOrderController::class, 'cancel'])->name('sales-orders.cancel');
        Route::post('sales-orders/{salesOrder}/invoice', [\App\Http\Controllers\User\SalesOrderController::class, 'invoice'])->name('sales-orders.invoice');
        Route::post('quotations/{quotation}/sales-order', [\App\Http\Controllers\User\SalesOrderController::class, 'fromQuotation'])->name('quotations.sales-order');
        Route::resource('invoices', InvoiceController::class);
        Route::post('invoices/bulk-export', [InvoiceController::class, 'bulkExport'])->name('invoices.bulk-export');
        Route::post('invoices/bulk-pdf', [InvoiceController::class, 'bulkPdf'])->middleware('throttle:6,1')->name('invoices.bulk-pdf');
        Route::post('invoices/bulk-destroy', [InvoiceController::class, 'bulkDestroy'])->name('invoices.bulk-destroy');
        Route::post('invoices/bulk-email', [InvoiceController::class, 'bulkEmail'])->middleware('throttle:6,1')->name('invoices.bulk-email');
        Route::post('invoices/bulk-remind', [InvoiceController::class, 'bulkRemind'])->middleware('throttle:6,1')->name('invoices.bulk-remind');
        Route::post('invoices/{invoice}/duplicate', [InvoiceController::class, 'duplicate'])->name('invoices.duplicate');
        Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('invoices.send');
        Route::post('invoices/{invoice}/approve', [InvoiceController::class, 'approve'])->name('invoices.approve');
        Route::post('invoices/{invoice}/reject', [InvoiceController::class, 'reject'])->name('invoices.reject');
        Route::post('invoices/{invoice}/dispute', [InvoiceController::class, 'dispute'])->name('invoices.dispute');
        Route::post('invoices/{invoice}/resolve-dispute', [InvoiceController::class, 'resolveDispute'])->name('invoices.resolve-dispute');
        Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::post('invoices/{invoice}/deposits', [CustomerDepositApplicationController::class, 'store'])->name('invoices.deposits.store');
        Route::post('invoices/{invoice}/apply-customer-balance', [InvoiceController::class, 'applyCustomerBalance'])->name('invoices.apply-customer-balance');
        Route::delete('invoices/{invoice}/deposits/{application}', [CustomerDepositApplicationController::class, 'destroy'])->name('invoices.deposits.destroy');
        Route::post('invoices/{invoice}/write-offs', [InvoiceWriteOffController::class, 'store'])->name('invoices.write-offs.store');
        Route::post('invoices/{invoice}/round-off', [InvoiceWriteOffController::class, 'roundOff'])->name('invoices.round-off');
        Route::post('invoices/{invoice}/write-offs/{writeOff}/reverse', [InvoiceWriteOffController::class, 'reverse'])->name('invoices.write-offs.reverse');
        Route::post('invoices/{invoice}/payments', [InvoiceController::class, 'storePayment'])->name('invoices.payments.store');
        Route::put('invoices/{invoice}/payments/{payment}', [InvoiceController::class, 'updatePayment'])->name('invoices.payments.update');
        Route::delete('invoices/{invoice}/payments/{payment}', [InvoiceController::class, 'destroyPayment'])->name('invoices.payments.destroy');
        Route::post('invoices/{invoice}/installments', [InvoiceController::class, 'storeInstallments'])->name('invoices.installments.store');
        Route::delete('invoices/{invoice}/installments', [InvoiceController::class, 'destroyInstallments'])->name('invoices.installments.destroy');
        Route::post('invoices/{invoice}/attachments', [InvoiceController::class, 'storeAttachment'])->name('invoices.attachments.store');
        Route::delete('invoices/{invoice}/attachments/{attachment}', [InvoiceController::class, 'destroyAttachment'])->name('invoices.attachments.destroy');
        Route::get('invoices/{invoice}/xml', [InvoiceController::class, 'downloadXml'])->name('invoices.xml');
        Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('invoices.pdf');
        Route::post('invoices/{invoice}/email', [InvoiceController::class, 'emailInvoice'])->middleware('throttle:pdf')->name('invoices.email');
        Route::post('invoices/{invoice}/whatsapp', [InvoiceController::class, 'sendWhatsapp'])->name('invoices.whatsapp');
        Route::post('invoices/{invoice}/sms', [InvoiceController::class, 'sendSms'])->name('invoices.sms');

        Route::resource('prepayment-invoices', PrepaymentInvoiceController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
        Route::get('prepayment-invoices/{prepaymentInvoice}/xml', [PrepaymentInvoiceController::class, 'downloadXml'])->name('prepayment-invoices.xml');
        Route::get('prepayment-invoices/{prepaymentInvoice}/pdf', [PrepaymentInvoiceController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('prepayment-invoices.pdf');
        Route::post('invoices/{invoice}/prepayment-invoice-applications', [PrepaymentInvoiceController::class, 'apply'])->name('prepayment-invoices.apply');
        Route::delete('invoices/{invoice}/prepayment-invoice-applications/{application}', [PrepaymentInvoiceController::class, 'unapply'])->name('prepayment-invoices.unapply');

        Route::resource('advance-credits', AdvanceCreditController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
        Route::post('invoices/{invoice}/advance-credit-applications', [AdvanceCreditController::class, 'apply'])->name('advance-credits.apply');
        Route::delete('invoices/{invoice}/advance-credit-applications/{application}', [AdvanceCreditController::class, 'unapply'])->name('advance-credits.unapply');

        Route::get('credit-notes/eligible-invoices', [CreditNoteController::class, 'eligibleInvoices'])->name('credit-notes.eligible-invoices');
        Route::resource('credit-notes', CreditNoteController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('credit-notes/{creditNote}/void', [CreditNoteController::class, 'void'])->name('credit-notes.void');
        Route::get('credit-notes/{creditNote}/xml', [CreditNoteController::class, 'downloadXml'])->name('credit-notes.xml');
        Route::post('credit-notes/{creditNote}/email', [CreditNoteController::class, 'email'])->middleware('throttle:pdf')->name('credit-notes.email');
        Route::get('credit-notes/{creditNote}/pdf', [CreditNoteController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('credit-notes.pdf');

        Route::get('debit-notes/eligible-invoices', [DebitNoteController::class, 'eligibleInvoices'])->name('debit-notes.eligible-invoices');
        Route::resource('debit-notes', DebitNoteController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('debit-notes/{debitNote}/void', [DebitNoteController::class, 'void'])->name('debit-notes.void');
        Route::get('debit-notes/{debitNote}/xml', [DebitNoteController::class, 'downloadXml'])->name('debit-notes.xml');
        Route::post('debit-notes/{debitNote}/email', [DebitNoteController::class, 'email'])->middleware('throttle:pdf')->name('debit-notes.email');
        Route::get('debit-notes/{debitNote}/pdf', [DebitNoteController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('debit-notes.pdf');

        Route::get('delivery-notes/select-invoice', [DeliveryNoteController::class, 'selectInvoice'])->name('delivery-notes.select-invoice');
        Route::get('delivery-notes/eligible-invoices', [DeliveryNoteController::class, 'eligibleInvoices'])->name('delivery-notes.eligible-invoices');
        Route::resource('delivery-notes', DeliveryNoteController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('delivery-notes/{deliveryNote}/cancel', [DeliveryNoteController::class, 'cancel'])->name('delivery-notes.cancel');
        Route::post('delivery-notes/{deliveryNote}/email', [DeliveryNoteController::class, 'email'])->middleware('throttle:pdf')->name('delivery-notes.email');
        Route::get('delivery-notes/{deliveryNote}/pdf', [DeliveryNoteController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('delivery-notes.pdf');

        Route::middleware('feature:recurring_invoices')->group(function () {
            Route::resource('recurring-invoices', RecurringInvoiceController::class)->except(['show']);
            Route::post('recurring-invoices/{recurringInvoice}/pause', [RecurringInvoiceController::class, 'pause'])->name('recurring-invoices.pause');
            Route::post('recurring-invoices/{recurringInvoice}/resume', [RecurringInvoiceController::class, 'resume'])->name('recurring-invoices.resume');
        });
    });

    Route::middleware(['permission:quotations', 'feature:quotations'])->group(function () {
        Route::resource('quotations', QuotationController::class);
        Route::post('quotations/bulk-export', [QuotationController::class, 'bulkExport'])->name('quotations.bulk-export');
        Route::post('quotations/bulk-pdf', [QuotationController::class, 'bulkPdf'])->middleware('throttle:6,1')->name('quotations.bulk-pdf');
        Route::post('quotations/bulk-destroy', [QuotationController::class, 'bulkDestroy'])->name('quotations.bulk-destroy');
        Route::post('purchase-orders/{purchase_order}/email', [PurchaseOrderController::class, 'emailOrder'])->middleware('throttle:pdf')->name('purchase-orders.email');
        Route::post('quotations/{quotation}/send', [QuotationController::class, 'send'])->name('quotations.send');
        Route::post('quotations/{quotation}/duplicate', [QuotationController::class, 'duplicate'])->name('quotations.duplicate');
        Route::post('quotations/{quotation}/revise', [QuotationController::class, 'revise'])->name('quotations.revise');
        Route::post('quotations/{quotation}/approve-issuance', [QuotationController::class, 'approveIssuance'])->name('quotations.approve-issuance');
        Route::post('quotations/{quotation}/reject-issuance', [QuotationController::class, 'rejectIssuance'])->name('quotations.reject-issuance');
        Route::post('quotations/{quotation}/accept', [QuotationController::class, 'accept'])->name('quotations.accept');
        Route::post('quotations/{quotation}/optional-lines/{line}', [QuotationController::class, 'toggleOptionalLine'])->whereNumber('line')->name('quotations.optional-line');
        Route::post('quotations/{quotation}/reject', [QuotationController::class, 'reject'])->name('quotations.reject');
        Route::post('quotations/{quotation}/convert', [QuotationController::class, 'convertToInvoice'])->name('quotations.convert');
        Route::post('quotations/{quotation}/payment-plan', [QuotationController::class, 'storePaymentPlan'])->name('quotations.payment-plan.store');
        Route::post('quotations/{quotation}/payment-plan/{stage}/generate-invoice', [QuotationController::class, 'generateStageInvoice'])->name('quotations.payment-plan.generate-invoice');
        Route::post('quotations/{quotation}/attachments', [QuotationController::class, 'storeAttachment'])->name('quotations.attachments.store');
        Route::delete('quotations/{quotation}/attachments/{attachment}', [QuotationController::class, 'destroyAttachment'])->name('quotations.attachments.destroy');
        Route::get('quotations/{quotation}/pdf', [QuotationController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('quotations.pdf');
        Route::post('quotations/{quotation}/email', [QuotationController::class, 'emailQuotation'])->middleware('throttle:pdf')->name('quotations.email');
    });

    Route::middleware('permission:expenses')->group(function () {
        Route::post('expenses/scan-receipt', [ExpenseController::class, 'scanReceipt'])->name('expenses.scan-receipt');
        Route::post('expenses/bulk-recode', [ExpenseController::class, 'bulkRecode'])->name('expenses.bulk-recode');
        Route::resource('expenses', ExpenseController::class)->except(['show']);
        Route::resource('expense-claims', ExpenseClaimController::class);
        Route::post('expense-claims/{expense_claim}/submit', [ExpenseClaimController::class, 'submit'])->name('expense-claims.submit');
        Route::post('expense-claims/{expense_claim}/approve', [ExpenseClaimController::class, 'approve'])->name('expense-claims.approve');
        Route::post('expense-claims/{expense_claim}/reject', [ExpenseClaimController::class, 'reject'])->name('expense-claims.reject');
        Route::post('expense-claims/{expense_claim}/attachments', [ExpenseClaimController::class, 'storeAttachment'])->name('expense-claims.attachments.store');
        Route::delete('expense-claims/{expense_claim}/attachments/{attachment}', [ExpenseClaimController::class, 'destroyAttachment'])->name('expense-claims.attachments.destroy');
        Route::post('expenses/{expense}/attachments', [ExpenseController::class, 'storeAttachment'])->name('expenses.attachments.store');
        Route::delete('expenses/{expense}/attachments/{attachment}', [ExpenseController::class, 'destroyAttachment'])->name('expenses.attachments.destroy');
        Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve');
        Route::post('expenses/{expense}/reject', [ExpenseController::class, 'reject'])->name('expenses.reject');
        Route::get('expenses/{expense}/pdf', [ExpenseController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('expenses.pdf');
        Route::resource('expense-categories', ExpenseCategoryController::class)->except(['show']);
        Route::get('owner-reimbursements', [OwnerReimbursementController::class, 'index'])->name('owner-reimbursements.index');
        Route::get('owner-reimbursements/pdf', [OwnerReimbursementController::class, 'pdf'])->middleware('throttle:pdf')->name('owner-reimbursements.pdf');
        Route::resource('recurring-expenses', RecurringExpenseController::class)->except(['show']);
        Route::post('recurring-expenses/{recurringExpense}/pause', [RecurringExpenseController::class, 'pause'])->name('recurring-expenses.pause');
        Route::post('recurring-expenses/{recurringExpense}/resume', [RecurringExpenseController::class, 'resume'])->name('recurring-expenses.resume');
    });

    Route::middleware('permission:income')->group(function () {
        Route::resource('incomes', IncomeController::class)->except(['show']);
        Route::post('income-categories', [IncomeCategoryController::class, 'store'])->name('income-categories.store');
        Route::delete('income-categories/{incomeCategory}', [IncomeCategoryController::class, 'destroy'])->name('income-categories.destroy');
    });

    Route::middleware('permission:reports')->prefix('reports')->name('reports.')->group(function () {
        Route::get('cash-forecast', [CashFlowForecastController::class, 'index'])->name('cash-forecast');
        Route::get('vat', [ReportController::class, 'vat'])->name('vat')->middleware('feature:vat_return_report');
        Route::middleware('feature:vat_return_report')->prefix('vat-returns')->name('vat-returns.')->group(function () {
            Route::get('/', [VatReturnPeriodController::class, 'index'])->name('index');
            Route::get('create', [VatReturnPeriodController::class, 'create'])->name('create');
            Route::post('/', [VatReturnPeriodController::class, 'store'])->name('store');
            Route::get('{vatReturn}', [VatReturnPeriodController::class, 'show'])->name('show');
            Route::get('{vatReturn}/pdf', [VatReturnPeriodController::class, 'pdf'])->name('pdf');
            Route::post('{vatReturn}/sadad-payment', [VatReturnPeriodController::class, 'recordSadadPayment'])->name('sadad-payment');
            Route::post('{vatReturn}/link-payment', [VatReturnPeriodController::class, 'linkPayment'])->name('link-payment');
            Route::delete('{vatReturn}/payments/{payment}', [VatReturnPeriodController::class, 'destroyPayment'])->name('payments.destroy');
            Route::delete('{vatReturn}', [VatReturnPeriodController::class, 'destroy'])->name('destroy');
        });
        Route::get('sales', [ReportController::class, 'sales'])->name('sales');
        Route::get('purchase-sale-summary', [ReportController::class, 'purchaseSaleSummary'])->name('purchase-sale-summary');
        Route::get('income-statement', [ReportController::class, 'incomeStatement'])->name('income-statement')->middleware('feature:financial_statements');
        Route::get('income-statement-detailed', [ReportController::class, 'incomeStatementDetailed'])->name('income-statement-detailed')->middleware('feature:financial_statements');
        Route::get('income-statement-comparison', [ReportController::class, 'incomeStatementComparison'])->name('income-statement-comparison')->middleware('feature:financial_statements');
        Route::get('profit-loss', [ReportController::class, 'profitLoss'])->name('profit-loss')->middleware('feature:financial_statements');
        Route::get('income-statement-traditional', [ReportController::class, 'incomeStatementTraditional'])->name('income-statement-traditional')->middleware('feature:financial_statements');
        Route::get('income-statement-by-month', [ReportController::class, 'incomeStatementByMonth'])->name('income-statement-by-month')->middleware('feature:financial_statements');
        Route::get('statement-of-changes-in-equity', [ReportController::class, 'statementOfChangesInEquity'])->name('statement-of-changes-in-equity')->middleware('feature:financial_statements');
        Route::get('expenses', [ReportController::class, 'expenses'])->name('expenses');
        Route::get('cash-flow', [ReportController::class, 'cashFlow'])->name('cash-flow');
        Route::get('retention', \App\Http\Controllers\User\RetentionRegisterController::class)->name('retention');
        Route::get('supplier-delivery-performance', \App\Http\Controllers\User\SupplierDeliveryPerformanceController::class)->name('supplier-delivery-performance');
        Route::get('fixed-asset-register', \App\Http\Controllers\User\FixedAssetRegisterController::class)->name('fixed-asset-register');
        Route::get('customer-payment-behaviour', \App\Http\Controllers\User\CustomerPaymentBehaviourController::class)->name('customer-payment-behaviour');
        Route::get('sales-analysis', \App\Http\Controllers\User\SalesAnalysisController::class)->name('sales-analysis');
        Route::get('quotation-pipeline', \App\Http\Controllers\User\QuotationPipelineController::class)->name('quotation-pipeline');
        Route::get('margin-analysis', \App\Http\Controllers\User\MarginAnalysisController::class)->name('margin-analysis');
        Route::get('purchase-analysis', \App\Http\Controllers\User\PurchaseAnalysisController::class)->name('purchase-analysis');
        Route::get('number-gaps', \App\Http\Controllers\User\NumberGapController::class)->name('number-gaps');
        Route::get('financial-ratios', \App\Http\Controllers\User\FinancialRatiosController::class)->name('financial-ratios')->middleware('feature:financial_statements');
        Route::get('trial-balance', [ReportController::class, 'trialBalance'])->name('trial-balance');
        Route::get('trial-balance-detailed', [ReportController::class, 'trialBalanceDetailed'])->name('trial-balance-detailed');
        Route::get('general-ledger', [ReportController::class, 'generalLedger'])->name('general-ledger');
        Route::get('fixed-asset-schedule', [ReportController::class, 'fixedAssetSchedule'])->name('fixed-asset-schedule');
        Route::get('audit-pack', [ReportController::class, 'auditPack'])->name('audit-pack')->middleware('feature:financial_statements');
        Route::get('audit-pack/pdf', [ReportController::class, 'auditPackPdf'])->name('audit-pack.pdf')->middleware('feature:financial_statements');
        Route::get('bank-reconciliation-summary', [ReportController::class, 'bankReconciliationSummary'])->name('bank-reconciliation-summary');
        Route::get('uncleared-bank-items', [ReportController::class, 'unclearedBankItems'])->name('uncleared-bank-items');
        Route::get('balance-sheet', [ReportController::class, 'balanceSheet'])->name('balance-sheet')->middleware('feature:financial_statements');
        Route::get('balance-sheet-detailed', [ReportController::class, 'balanceSheetDetailed'])->name('balance-sheet-detailed')->middleware('feature:financial_statements');
        Route::get('balance-sheet-summary', [ReportController::class, 'balanceSheetSummary'])->name('balance-sheet-summary')->middleware('feature:financial_statements');
        Route::get('account-statement', [ReportController::class, 'accountStatement'])->name('account-statement');
        Route::post('account-statement/email-supplier', [ReportController::class, 'emailSupplierStatement'])->middleware('throttle:pdf')->name('account-statement.email-supplier');
        Route::get('receivables-payables-by-contact', [ReportController::class, 'receivablesPayablesByContact'])->name('receivables-payables-by-contact');
        Route::get('bank-account-statement', [ReportController::class, 'bankAccountStatement'])->name('bank-account-statement');
        Route::get('journal-export', [ReportController::class, 'journalExport'])->name('journal-export');
        Route::get('ledger-account-statement', [ReportController::class, 'ledgerAccountStatement'])->name('ledger-account-statement');
        Route::get('profit-loss-by-cost-centre', [ReportController::class, 'profitLossByCostCentre'])->name('profit-loss-by-cost-centre');
        Route::get('profit-loss-by-location', [ReportController::class, 'profitLossByLocation'])->name('profit-loss-by-location');
        Route::get('project-profitability', [ReportController::class, 'projectProfitability'])->name('project-profitability');
        Route::get('payment-mode-statement', [ReportController::class, 'paymentModeStatement'])->name('payment-mode-statement');
        Route::get('payment-mode-balances', [ReportController::class, 'paymentModeBalances'])->name('payment-mode-balances');
        Route::get('customers', [ReportController::class, 'customers'])->name('customers');
        Route::get('suppliers', [ReportController::class, 'suppliers'])->name('suppliers');
        Route::get('aging', [ReportController::class, 'aging'])->name('aging');
        Route::get('aging-details', [ReportController::class, 'agingDetails'])->name('aging-details');
        Route::get('employee-advances', [ReportController::class, 'employeeAdvances'])->name('employee-advances');
        Route::get('withholding-tax', [ReportController::class, 'whtReturn'])->name('wht-return');
        Route::get('withholding-tax/certificate/{supplier}', [ReportController::class, 'whtCertificate'])->name('wht-certificate');
    });

    Route::middleware('permission:reports')->prefix('consolidation')->name('consolidation.')->group(function () {
        Route::get('/', [ConsolidationController::class, 'index'])->name('index');
        Route::post('/', [ConsolidationController::class, 'store'])->name('store');
        Route::post('join', [ConsolidationController::class, 'join'])->name('join');
        Route::post('leave', [ConsolidationController::class, 'leave'])->name('leave');
    });

    Route::middleware('permission:reports')->prefix('scheduled-reports')->name('scheduled-reports.')->group(function () {
        $c = \App\Http\Controllers\User\ScheduledReportController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::post('/', [$c, 'store'])->name('store');
        Route::post('{scheduledReport}/toggle', [$c, 'toggle'])->name('toggle');
        Route::post('{scheduledReport}/send', [$c, 'sendNow'])->middleware('throttle:6,1')->name('send-now');
        Route::delete('{scheduledReport}', [$c, 'destroy'])->name('destroy');
    });
    Route::middleware('permission:reports')->get('documents', [DocumentArchiveController::class, 'index'])->name('documents.index');

    Route::middleware('permission:audit')->prefix('audit')->name('audit.')->group(function () {
        Route::get('/', [CompanyAuditController::class, 'index'])->name('index');
        Route::post('repost', [CompanyAuditController::class, 'repost'])->name('repost');
    });

    Route::middleware('permission:accounting')->prefix('accounting')->group(function () {
        Route::get('health', [AccountingHealthController::class, 'index'])->name('accounting-health.index');

        Route::prefix('accounts')->name('accounts.')->group(function () {
            Route::get('/', [AccountController::class, 'index'])->name('index');
            Route::get('export', [AccountController::class, 'exportCsv'])->name('export');
            // Account Merge & Retirement — fixed paths must precede the {account} wildcards below.
            Route::get('import', [AccountController::class, 'showImport'])->name('import');
            Route::post('import', [AccountController::class, 'import'])->name('import.store');
            Route::get('import/template', [AccountController::class, 'importTemplate'])->name('import.template');
            Route::get('merge', [AccountMergeController::class, 'create'])->name('merge.create');
            Route::post('merge', [AccountMergeController::class, 'store'])->name('merge.store');
            Route::get('merges', [AccountMergeController::class, 'index'])->name('merges.index');
            Route::post('merges/{merge}/reverse', [AccountMergeController::class, 'reverse'])->name('merges.reverse');
            Route::post('{account}/retire', [AccountMergeController::class, 'retire'])->name('retire');
            Route::post('{account}/reactivate-retired', [AccountMergeController::class, 'reactivate'])->name('reactivate-retired');
            Route::post('/', [AccountController::class, 'store'])->name('store');
            Route::put('{account}', [AccountController::class, 'update'])->name('update');
            Route::delete('{account}', [AccountController::class, 'destroy'])->name('destroy');
            Route::post('{account}/deactivate', [AccountController::class, 'deactivate'])->name('deactivate');
            Route::post('{account}/activate', [AccountController::class, 'activate'])->name('activate');
        });
        Route::post('mappings', [AccountController::class, 'updateMapping'])->name('accounts.mappings.update');
        Route::get('accounts/branches/{branch}', [AccountController::class, 'branchMappings'])->name('accounts.branch-mappings');
        Route::post('accounts/branches/{branch}', [AccountController::class, 'updateBranchMapping'])->name('accounts.branch-mappings.update');

        Route::get('opening-balances', [OpeningBalanceController::class, 'create'])->name('opening-balances.create');
        Route::post('opening-balances', [OpeningBalanceController::class, 'store'])->name('opening-balances.store');

        Route::prefix('journals')->name('journals.')->group(function () {
            Route::get('/', [JournalController::class, 'index'])->name('index');
            Route::get('import', [JournalImportController::class, 'show'])->name('import');
            Route::post('import', [JournalImportController::class, 'import'])->name('import.store');
            Route::get('import/template', [JournalImportController::class, 'template'])->name('import.template');
            Route::get('manual/create', [ManualJournalEntryController::class, 'create'])->name('manual.create');
            Route::post('manual', [ManualJournalEntryController::class, 'store'])->name('manual.store');
            // Audit finding GL-6 — must come before the {journalEntry}
            // wildcard below, or "pending" would be matched as a
            // journal-entry ID.
            Route::get('pending', [ManualJournalEntryController::class, 'pendingIndex'])->name('pending.index');
            Route::post('pending/{pendingManualJournalEntry}/approve', [ManualJournalEntryController::class, 'approvePending'])->name('pending.approve');
            Route::post('pending/{pendingManualJournalEntry}/reject', [ManualJournalEntryController::class, 'rejectPending'])->name('pending.reject');
            Route::get('{journalEntry}', [JournalController::class, 'show'])->name('show');
            Route::post('{journalEntry}/reverse', [ManualJournalEntryController::class, 'reverse'])->name('reverse');
            Route::post('{journalEntry}/attachments', [JournalController::class, 'storeAttachment'])->name('attachments.store');
            Route::delete('{journalEntry}/attachments/{attachment}', [JournalController::class, 'destroyAttachment'])->name('attachments.destroy');
        });

        Route::resource('recurring-journal-entries', RecurringJournalEntryController::class)->except(['show']);
        Route::resource('contracts', \App\Http\Controllers\User\ContractController::class)->except(['show']);
        Route::get('contra-settlements', [\App\Http\Controllers\User\ContraSettlementController::class, 'index'])->name('contra-settlements.index');
        Route::get('contra-settlements/create', [\App\Http\Controllers\User\ContraSettlementController::class, 'create'])->name('contra-settlements.create');
        Route::post('contra-settlements', [\App\Http\Controllers\User\ContraSettlementController::class, 'store'])->name('contra-settlements.store');
        Route::get('contra-settlements/{contraSettlement}', [\App\Http\Controllers\User\ContraSettlementController::class, 'show'])->name('contra-settlements.show');
        Route::post('contra-settlements/{contraSettlement}/void', [\App\Http\Controllers\User\ContraSettlementController::class, 'void'])->name('contra-settlements.void');
        Route::post('recurring-journal-entries/{recurringJournalEntry}/pause', [RecurringJournalEntryController::class, 'pause'])->name('recurring-journal-entries.pause');
        Route::post('recurring-journal-entries/{recurringJournalEntry}/resume', [RecurringJournalEntryController::class, 'resume'])->name('recurring-journal-entries.resume');
        Route::get('ledger', [JournalController::class, 'ledger'])->name('ledger.index');

        Route::resource('amortization-schedules', AmortizationScheduleController::class)->only(['index', 'create', 'store', 'show']);
        Route::post('amortization-schedules/{amortizationSchedule}/post-due', [AmortizationScheduleController::class, 'postDue'])->name('amortization-schedules.post-due');
        Route::post('amortization-schedules/{amortizationSchedule}/cancel', [AmortizationScheduleController::class, 'cancel'])->name('amortization-schedules.cancel');

        Route::resource('fx-revaluations', FxRevaluationController::class)->only(['index', 'create', 'store', 'show']);

        Route::middleware('feature:cost_centers')->prefix('cost-centers')->name('cost-centers.')->group(function () {
            Route::get('/', [CostCenterController::class, 'index'])->name('index');
            Route::post('/', [CostCenterController::class, 'store'])->name('store');
            Route::put('{costCenter}', [CostCenterController::class, 'update'])->name('update');
            Route::delete('{costCenter}', [CostCenterController::class, 'destroy'])->name('destroy');
            Route::post('links', [CostCenterController::class, 'storeLink'])->name('links.store');
            Route::delete('links/{costCenterLink}', [CostCenterController::class, 'destroyLink'])->name('links.destroy');
            Route::post('settings', [CostCenterController::class, 'updateSettings'])->name('settings.update');
            Route::post('retag', [CostCenterController::class, 'retagPeriod'])->name('retag');
        });

        Route::prefix('zakat')->name('zakat.')->group(function () {
            Route::get('/', [ZakatController::class, 'index'])->name('index');
            Route::get('create', [ZakatController::class, 'create'])->name('create');
            Route::post('/', [ZakatController::class, 'store'])->name('store');
            Route::get('{zakat}', [ZakatController::class, 'show'])->name('show');
            Route::delete('{zakat}', [ZakatController::class, 'destroy'])->name('destroy');
            Route::get('{zakat}/pdf', [ZakatController::class, 'downloadPdf'])->name('pdf');
        });

        Route::prefix('income-tax')->name('income-tax.')->group(function () {
            Route::get('/', [IncomeTaxController::class, 'index'])->name('index');
            Route::get('create', [IncomeTaxController::class, 'create'])->name('create');
            Route::post('/', [IncomeTaxController::class, 'store'])->name('store');
            Route::get('{incomeTax}', [IncomeTaxController::class, 'show'])->name('show');
            Route::delete('{incomeTax}', [IncomeTaxController::class, 'destroy'])->name('destroy');
            Route::get('{incomeTax}/pdf', [IncomeTaxController::class, 'downloadPdf'])->name('pdf');
        });

        Route::resource('fixed-asset-categories', FixedAssetCategoryController::class)->except(['show']);

        Route::prefix('fixed-assets')->name('fixed-assets.')->group(function () {
            Route::get('/', [FixedAssetController::class, 'index'])->name('index');
            Route::get('import', [FixedAssetImportController::class, 'show'])->name('import');
            Route::post('import', [FixedAssetImportController::class, 'import'])->name('import.store');
            Route::get('import/template', [FixedAssetImportController::class, 'template'])->name('import.template');
            Route::get('create', [FixedAssetController::class, 'create'])->name('create');
            Route::post('/', [FixedAssetController::class, 'store'])->name('store');
            Route::get('{fixedAsset}/edit', [FixedAssetController::class, 'edit'])->name('edit');
            Route::put('{fixedAsset}', [FixedAssetController::class, 'update'])->name('update');
            Route::get('{fixedAsset}', [FixedAssetController::class, 'show'])->name('show');
            Route::post('run-depreciation', [FixedAssetController::class, 'runDepreciation'])->name('run-depreciation');
            Route::post('{fixedAsset}/dispose', [FixedAssetController::class, 'dispose'])->name('dispose');
            Route::post('{fixedAsset}/impair', [FixedAssetController::class, 'impair'])->name('impair');
            Route::post('{fixedAsset}/transfer', [FixedAssetController::class, 'transfer'])->name('transfer');
            Route::post('{fixedAsset}/undispose', [FixedAssetController::class, 'undispose'])->name('undispose');
            Route::post('{fixedAsset}/attachments', [FixedAssetController::class, 'storeAttachment'])->name('attachments.store');
            Route::delete('{fixedAsset}/attachments/{attachment}', [FixedAssetController::class, 'destroyAttachment'])->name('attachments.destroy');
        });

        Route::resource('budgets', BudgetController::class)->except(['show']);
        Route::get('budgets/{budget}', [BudgetController::class, 'show'])->name('budgets.show');
        Route::get('budgets/{budget}/phasing', [BudgetController::class, 'phasing'])->name('budgets.phasing');
        Route::post('budgets/{budget}/phasing', [BudgetController::class, 'savePhasing'])->name('budgets.phasing.save');
        Route::post('budgets/{budget}/activate', [BudgetController::class, 'activate'])->name('budgets.activate');
        Route::post('budgets/{budget}/copy', [BudgetController::class, 'copy'])->name('budgets.copy');
    });

    Route::middleware('permission:cash_banks')->group(function () {
        Route::resource('bank-accounts', BankAccountController::class)->except(['show']);
        Route::resource('bank-account-types', BankAccountTypeController::class)->except(['show']);
        Route::post('bank-accounts/{bankAccount}/transfer-gl-opening-balance', [BankAccountController::class, 'transferGlOpeningBalance'])->name('bank-accounts.transfer-gl-opening-balance');
        Route::get('bank-transactions', [BankAccountController::class, 'transactions'])->name('bank-transactions.index');
        Route::resource('recurring-payments', \App\Http\Controllers\User\RecurringPaymentVoucherController::class)->parameters(['recurring-payments' => 'recurringPayment'])->only(['index', 'create', 'store', 'destroy']);
        Route::post('recurring-payments/{recurringPayment}/pause', [\App\Http\Controllers\User\RecurringPaymentVoucherController::class, 'pause'])->name('recurring-payments.pause');
        Route::post('recurring-payments/{recurringPayment}/resume', [\App\Http\Controllers\User\RecurringPaymentVoucherController::class, 'resume'])->name('recurring-payments.resume');
        Route::get('cheques', [\App\Http\Controllers\User\ChequeRegisterController::class, 'index'])->name('cheques.index');
        Route::post('cheques/{direction}/{voucher}/clear', [\App\Http\Controllers\User\ChequeRegisterController::class, 'clear'])->name('cheques.clear');
        Route::post('cheques/{direction}/{voucher}/bounce', [\App\Http\Controllers\User\ChequeRegisterController::class, 'bounce'])->name('cheques.bounce');
        Route::get('cash-custody', [CashCustodyController::class, 'index'])->name('cash-custody.index');
        Route::get('cash-custody/report', [CashCustodyController::class, 'report'])->name('cash-custody.report');
        Route::get('cash-custody/report/pdf', [CashCustodyController::class, 'pdf'])->middleware('throttle:pdf')->name('cash-custody.pdf');
        Route::prefix('cash-trackers')->name('cash-trackers.')->group(function () {
            Route::get('/', [CashTrackerController::class, 'index'])->name('index');
            Route::post('/', [CashTrackerController::class, 'store'])->name('store');
            Route::get('{cashTracker}', [CashTrackerController::class, 'show'])->name('show');
            Route::delete('{cashTracker}', [CashTrackerController::class, 'destroy'])->name('destroy');
            Route::get('{cashTracker}/pdf', [CashTrackerController::class, 'pdf'])->middleware('throttle:pdf')->name('pdf');
            Route::post('{cashTracker}/entries', [CashTrackerController::class, 'storeEntry'])->name('entries.store');
            Route::delete('{cashTracker}/entries/{entry}', [CashTrackerController::class, 'destroyEntry'])->name('entries.destroy');
        });
        Route::get('account-reports', [BankAccountReportController::class, 'index'])->name('account-reports.index');
        Route::get('account-reports/{bankAccount}', [BankAccountReportController::class, 'show'])->name('account-reports.show');
        Route::get('account-reports/{bankAccount}/pdf', [BankAccountReportController::class, 'pdf'])->middleware('throttle:pdf')->name('account-reports.pdf');
        Route::get('receipt-vouchers/summary/pdf', [ReceiptVoucherController::class, 'summaryPdf'])->middleware('throttle:pdf')->name('receipt-vouchers.summary-pdf');
        Route::resource('receipt-vouchers', ReceiptVoucherController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);
        Route::post('receipt-vouchers/{receiptVoucher}/approve', [ReceiptVoucherController::class, 'approvePending'])->name('receipt-vouchers.approve');
        Route::post('receipt-vouchers/{receiptVoucher}/reject', [ReceiptVoucherController::class, 'rejectPending'])->name('receipt-vouchers.reject');
        Route::post('receipt-vouchers/{receiptVoucher}/void', [ReceiptVoucherController::class, 'void'])->name('receipt-vouchers.void');
        Route::post('receipt-vouchers/{receiptVoucher}/mark-cheque-cleared', [ReceiptVoucherController::class, 'markChequeCleared'])->name('receipt-vouchers.mark-cheque-cleared');
        Route::get('receipt-vouchers/{receiptVoucher}/pdf', [ReceiptVoucherController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('receipt-vouchers.pdf');
        Route::post('receipt-vouchers/{receiptVoucher}/attachments', [ReceiptVoucherController::class, 'storeAttachment'])->name('receipt-vouchers.attachments.store');
        Route::delete('receipt-vouchers/{receiptVoucher}/attachments/{attachment}', [ReceiptVoucherController::class, 'destroyAttachment'])->name('receipt-vouchers.attachments.destroy');
        Route::get('petty-cash', [\App\Http\Controllers\User\PettyCashController::class, 'index'])->name('petty-cash.index');
        Route::post('petty-cash/float', [\App\Http\Controllers\User\PettyCashController::class, 'setFloat'])->name('petty-cash.float');
        Route::post('petty-cash/{bankAccount}/replenish', [\App\Http\Controllers\User\PettyCashController::class, 'replenish'])->name('petty-cash.replenish');
        Route::post('petty-cash/{bankAccount}/count', [\App\Http\Controllers\User\PettyCashController::class, 'count'])->name('petty-cash.count');
        Route::get('payment-runs', [\App\Http\Controllers\User\PaymentRunController::class, 'index'])->name('payment-runs.index');
        Route::post('payment-runs', [\App\Http\Controllers\User\PaymentRunController::class, 'store'])->name('payment-runs.store');
        Route::get('payment-vouchers/summary/pdf', [PaymentVoucherController::class, 'summaryPdf'])->middleware('throttle:pdf')->name('payment-vouchers.summary-pdf');
        Route::resource('payment-vouchers', PaymentVoucherController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);
        Route::post('payment-vouchers/{paymentVoucher}/email-advice', [PaymentVoucherController::class, 'emailAdvice'])->middleware('throttle:pdf')->name('payment-vouchers.email-advice');
        Route::post('payment-vouchers/{paymentVoucher}/approve', [PaymentVoucherController::class, 'approvePending'])->name('payment-vouchers.approve');
        Route::post('payment-vouchers/{paymentVoucher}/reject', [PaymentVoucherController::class, 'rejectPending'])->name('payment-vouchers.reject');
        Route::post('payment-vouchers/{paymentVoucher}/void', [PaymentVoucherController::class, 'void'])->name('payment-vouchers.void');
        Route::post('payment-vouchers/{paymentVoucher}/mark-cheque-cleared', [PaymentVoucherController::class, 'markChequeCleared'])->name('payment-vouchers.mark-cheque-cleared');
        Route::get('payment-vouchers/{paymentVoucher}/pdf', [PaymentVoucherController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('payment-vouchers.pdf');
        Route::post('payment-vouchers/{paymentVoucher}/attachments', [PaymentVoucherController::class, 'storeAttachment'])->name('payment-vouchers.attachments.store');
        Route::delete('payment-vouchers/{paymentVoucher}/attachments/{attachment}', [PaymentVoucherController::class, 'destroyAttachment'])->name('payment-vouchers.attachments.destroy');
        Route::resource('bank-transfers', BankTransferController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);
        Route::get('bank-deposits/create', [\App\Http\Controllers\User\BankDepositController::class, 'create'])->name('bank-deposits.create');
        Route::post('bank-deposits', [\App\Http\Controllers\User\BankDepositController::class, 'store'])->name('bank-deposits.store');
        Route::post('bank-transfers/{bankTransfer}/void', [BankTransferController::class, 'void'])->name('bank-transfers.void');
        Route::post('bank-transfers/{bankTransfer}/approve', [BankTransferController::class, 'approve'])->name('bank-transfers.approve');
        Route::post('bank-transfers/{bankTransfer}/reject', [BankTransferController::class, 'reject'])->name('bank-transfers.reject');
        Route::post('bank-transfers/{bankTransfer}/attachments', [BankTransferController::class, 'storeAttachment'])->name('bank-transfers.attachments.store');
        Route::delete('bank-transfers/{bankTransfer}/attachments/{attachment}', [BankTransferController::class, 'destroyAttachment'])->name('bank-transfers.attachments.destroy');
        Route::resource('card-settlements', CardSettlementController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
        Route::post('card-settlements/{cardSettlement}/void', [CardSettlementController::class, 'void'])->name('card-settlements.void');
        Route::get('card-settlements/{cardSettlement}/pdf', [CardSettlementController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('card-settlements.pdf');

        Route::get('bank-accounts/{bankAccount}/reconciliations', [BankReconciliationController::class, 'index'])->name('bank-reconciliations.index');
        Route::get('bank-accounts/{bankAccount}/reconciliations/create', [BankReconciliationController::class, 'create'])->name('bank-reconciliations.create');
        Route::post('bank-accounts/{bankAccount}/reconciliations', [BankReconciliationController::class, 'store'])->name('bank-reconciliations.store');
        Route::get('bank-reconciliations/{bankReconciliation}', [BankReconciliationController::class, 'show'])->name('bank-reconciliations.show');
        Route::get('bank-rules', [BankRuleController::class, 'index'])->name('bank-rules.index');
        Route::post('bank-rules', [BankRuleController::class, 'store'])->name('bank-rules.store');
        Route::post('bank-rules/{bankRule}/toggle', [BankRuleController::class, 'toggle'])->name('bank-rules.toggle');
        Route::delete('bank-rules/{bankRule}', [BankRuleController::class, 'destroy'])->name('bank-rules.destroy');
        Route::post('bank-reconciliations/{bankReconciliation}/apply-rules', [BankRuleController::class, 'apply'])->name('bank-reconciliations.apply-rules');
        Route::post('bank-reconciliations/{bankReconciliation}/import', [BankReconciliationController::class, 'import'])->name('bank-reconciliations.import');
        Route::post('bank-reconciliations/{bankReconciliation}/complete', [BankReconciliationController::class, 'complete'])->name('bank-reconciliations.complete');
        Route::post('bank-reconciliations/{bankReconciliation}/reopen', [BankReconciliationController::class, 'reopen'])->name('bank-reconciliations.reopen');
        Route::delete('bank-reconciliations/{bankReconciliation}', [BankReconciliationController::class, 'destroy'])->name('bank-reconciliations.destroy');
        Route::get('bank-statement-lines/{bankStatementLine}/split', [BankRuleController::class, 'splitForm'])->name('bank-statement-lines.split');
        Route::post('bank-statement-lines/{bankStatementLine}/split', [BankRuleController::class, 'split'])->name('bank-statement-lines.split.store');
        Route::post('bank-statement-lines/{bankStatementLine}/match', [BankReconciliationController::class, 'match'])->name('bank-statement-lines.match');
        Route::post('bank-statement-lines/{bankStatementLine}/unmatch', [BankReconciliationController::class, 'unmatch'])->name('bank-statement-lines.unmatch');
        Route::delete('bank-statement-lines/{bankStatementLine}', [BankReconciliationController::class, 'destroyLine'])->name('bank-statement-lines.destroy');
        Route::delete('bank-reconciliations/{bankReconciliation}/lines', [BankReconciliationController::class, 'destroyLines'])->name('bank-reconciliations.destroy-lines');
    });

    Route::middleware('permission:purchases')->group(function () {
        Route::get('suppliers/reconcile', [\App\Http\Controllers\User\SupplierReconciliationController::class, 'form'])->name('suppliers.reconcile');
        Route::get('suppliers/reconcile/template', [\App\Http\Controllers\User\SupplierReconciliationController::class, 'template'])->name('suppliers.reconcile.template');
        Route::post('suppliers/reconcile', [\App\Http\Controllers\User\SupplierReconciliationController::class, 'run'])->name('suppliers.reconcile.run');
        Route::post('suppliers/bulk-export', [SupplierController::class, 'bulkExport'])->name('suppliers.bulk-export');
        Route::post('suppliers/bulk-edit', [SupplierController::class, 'bulkEdit'])->name('suppliers.bulk-edit');
        Route::resource('suppliers', SupplierController::class)->except(['show']);
        Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->whereNumber('supplier')->name('suppliers.show');
        Route::get('suppliers/{supplier}/outstanding-bills', [SupplierController::class, 'outstandingBills'])->name('suppliers.outstanding-bills');
        Route::post('suppliers/{supplier}/ratings', [\App\Http\Controllers\User\SupplierRatingController::class, 'store'])->name('suppliers.ratings.store');
        Route::delete('suppliers/{supplier}/ratings/{rating}', [\App\Http\Controllers\User\SupplierRatingController::class, 'destroy'])->name('suppliers.ratings.destroy');
        Route::post('suppliers/{supplier}/log-contact', [SupplierController::class, 'logContact'])->name('suppliers.log-contact');
        Route::get('suppliers/{supplier}/bills', [SupplierController::class, 'bills'])->name('suppliers.bills');
        Route::post('suppliers/{supplier}/close-period', [PartyPeriodClosureController::class, 'closeSupplier'])->name('suppliers.close-period');
        Route::post('suppliers/{supplier}/reopen-period', [PartyPeriodClosureController::class, 'reopenSupplier'])->name('suppliers.reopen-period');
        Route::get('suppliers-import', [SupplierController::class, 'showImport'])->name('suppliers.import');
        Route::post('suppliers-import', [SupplierController::class, 'import'])->name('suppliers.import.store');
        Route::get('suppliers-import/template', [SupplierController::class, 'importTemplate'])->name('suppliers.import.template');

        Route::resource('recurring-bills', RecurringBillController::class)->only(['index', 'create', 'store', 'destroy']);
        Route::post('recurring-bills/{recurringBill}/pause', [RecurringBillController::class, 'pause'])->name('recurring-bills.pause');
        Route::post('recurring-bills/{recurringBill}/resume', [RecurringBillController::class, 'resume'])->name('recurring-bills.resume');
        Route::resource('bills', BillController::class)->only(['index', 'create', 'store', 'show']);
        Route::get('bills/{bill}/duplicate', [BillController::class, 'duplicate'])->name('bills.duplicate');
        Route::post('bills/bulk-export', [BillController::class, 'bulkExport'])->name('bills.bulk-export');
        Route::post('bills/bulk-pdf', [BillController::class, 'bulkPdf'])->middleware('throttle:6,1')->name('bills.bulk-pdf');
        Route::post('bills/bulk-void', [BillController::class, 'bulkVoid'])->name('bills.bulk-void');
        Route::post('bills/{bill}/post', [BillController::class, 'post'])->name('bills.post');
        Route::post('bills/{bill}/approve', [BillController::class, 'approvePending'])->name('bills.approve');
        Route::post('bills/{bill}/reject', [BillController::class, 'rejectPending'])->name('bills.reject');
        Route::post('bills/{bill}/void', [BillController::class, 'void'])->name('bills.void');
        Route::post('bills/{bill}/link-payment', [BillController::class, 'linkPayment'])->name('bills.link-payment');
        Route::post('bills/{bill}/apply-supplier-balance', [BillController::class, 'applySupplierBalance'])->name('bills.apply-supplier-balance');
        Route::post('bills/{bill}/payments', [BillController::class, 'storePayment'])->name('bills.payments.store');
        Route::delete('bills/{bill}/payments/{payment}', [BillController::class, 'destroyPayment'])->name('bills.payments.destroy');
        Route::post('bills/{bill}/attachments', [BillController::class, 'storeAttachment'])->name('bills.attachments.store');
        Route::delete('bills/{bill}/attachments/{attachment}', [BillController::class, 'destroyAttachment'])->name('bills.attachments.destroy');
        Route::get('bills/{bill}/pdf', [BillController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('bills.pdf');

        Route::middleware('feature:purchase_orders')->group(function () {
            Route::get('reorder-suggestions', [ReorderSuggestionController::class, 'index'])->name('reorder-suggestions.index');
            Route::post('reorder-suggestions', [ReorderSuggestionController::class, 'store'])->name('reorder-suggestions.store');
            Route::resource('rfqs', RfqController::class)->parameters(['rfqs' => 'rfq']);
            Route::post('rfqs/{rfq}/send', [RfqController::class, 'send'])->name('rfqs.send');
            Route::post('rfqs/{rfq}/suppliers/{invite}/quote', [RfqController::class, 'recordQuote'])->name('rfqs.quote');
            Route::post('rfqs/{rfq}/suppliers/{invite}/decline', [RfqController::class, 'decline'])->name('rfqs.decline');
            Route::post('rfqs/{rfq}/award', [RfqController::class, 'award'])->name('rfqs.award');
            Route::post('rfqs/{rfq}/cancel', [RfqController::class, 'cancel'])->name('rfqs.cancel');
            Route::resource('purchase-requisitions', PurchaseRequisitionController::class)->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);
            Route::post('purchase-requisitions/{purchaseRequisition}/approve', [PurchaseRequisitionController::class, 'approve'])->name('purchase-requisitions.approve');
            Route::post('purchase-requisitions/{purchaseRequisition}/reject', [PurchaseRequisitionController::class, 'reject'])->name('purchase-requisitions.reject');
            Route::get('purchase-requisitions/{purchaseRequisition}/create-purchase-order', [PurchaseRequisitionController::class, 'createPurchaseOrder'])->name('purchase-requisitions.create-po');
            Route::resource('purchase-orders', PurchaseOrderController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
            Route::post('purchase-orders/{purchaseOrder}/approve', [PurchaseOrderController::class, 'approve'])->name('purchase-orders.approve');
            Route::post('purchase-orders/{purchaseOrder}/reject', [PurchaseOrderController::class, 'reject'])->name('purchase-orders.reject');
            Route::post('purchase-orders/{purchaseOrder}/void', [PurchaseOrderController::class, 'void'])->name('purchase-orders.void');
            Route::get('purchase-orders/{purchaseOrder}/bill', [PurchaseOrderController::class, 'billForm'])->name('purchase-orders.bill-form');
            Route::post('purchase-orders/{purchaseOrder}/bill', [PurchaseOrderController::class, 'storeBill'])->name('purchase-orders.bill-store');
            Route::middleware('goods_receipts_enabled')->group(function () {
                Route::get('goods-receipts', [GoodsReceiptController::class, 'index'])->name('goods-receipts.index');
                Route::get('purchase-orders/{purchaseOrder}/receive', [GoodsReceiptController::class, 'create'])->name('goods-receipts.create');
                Route::post('purchase-orders/{purchaseOrder}/receive', [GoodsReceiptController::class, 'store'])->name('goods-receipts.store');
                Route::get('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'show'])->name('goods-receipts.show');
                Route::post('goods-receipts/{goodsReceipt}/void', [GoodsReceiptController::class, 'void'])->name('goods-receipts.void');
            });
            Route::post('purchase-orders/{purchaseOrder}/attachments', [PurchaseOrderController::class, 'storeAttachment'])->name('purchase-orders.attachments.store');
            Route::delete('purchase-orders/{purchaseOrder}/attachments/{attachment}', [PurchaseOrderController::class, 'destroyAttachment'])->name('purchase-orders.attachments.destroy');
            Route::get('purchase-orders/{purchaseOrder}/pdf', [PurchaseOrderController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('purchase-orders.pdf');
        });

        Route::resource('customs-declarations', CustomsDeclarationController::class)->only(['index', 'store', 'destroy']);
        Route::post('customs-declarations/{customsDeclaration}/allocate-landed-cost', [CustomsDeclarationController::class, 'allocateLandedCost'])->name('customs-declarations.allocate-landed-cost');

        Route::middleware('feature:debit_notes')->group(function () {
            Route::get('purchase-returns/eligible-bills', [PurchaseReturnController::class, 'eligibleBills'])->name('purchase-returns.eligible-bills');
            Route::resource('purchase-returns', PurchaseReturnController::class)->only(['index', 'create', 'store', 'show']);
            Route::post('purchase-returns/{purchaseReturn}/void', [PurchaseReturnController::class, 'void'])->name('purchase-returns.void');
            Route::get('purchase-returns/{purchaseReturn}/pdf', [PurchaseReturnController::class, 'downloadPdf'])->middleware('throttle:pdf')->name('purchase-returns.pdf');
        });
    });

    Route::middleware('permission:inventory')->group(function () {
        Route::resource('warehouses', WarehouseController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::post('warehouses/{warehouse}/make-default', [WarehouseController::class, 'makeDefault'])->name('warehouses.make-default');
        Route::get('opening-stock-import', [\App\Http\Controllers\User\OpeningStockImportController::class, 'show'])->name('opening-stock.import');
        Route::post('opening-stock-import', [\App\Http\Controllers\User\OpeningStockImportController::class, 'import'])->name('opening-stock.import.store');
        Route::get('opening-stock-import/template', [\App\Http\Controllers\User\OpeningStockImportController::class, 'template'])->name('opening-stock.import.template');
        Route::resource('stock-adjustments', StockAdjustmentController::class)->only(['index', 'store']);
        Route::post('stock-adjustments/{stockAdjustment}/revoke', [StockAdjustmentController::class, 'revoke'])->name('stock-adjustments.revoke');
        Route::get('physical-counts', [PhysicalCountController::class, 'index'])->name('physical-counts.index');
        Route::post('physical-counts', [PhysicalCountController::class, 'store'])->name('physical-counts.store');
        Route::resource('stock-transfers', StockTransferController::class)->only(['index', 'store']);
        Route::post('stock-transfers/{stockTransfer}/receive', [StockTransferController::class, 'receive'])->name('stock-transfers.receive');
        Route::post('stock-transfers/{stockTransfer}/reverse', [StockTransferController::class, 'reverse'])->name('stock-transfers.reverse');
        Route::resource('item-lots', ItemLotController::class)->only(['index', 'store']);
        Route::post('item-lots/{itemLot}/consume', [ItemLotController::class, 'consume'])->name('item-lots.consume');
        Route::get('inventory/stock', [InventoryController::class, 'stock'])->name('inventory.stock');
        Route::get('inventory/valuation', [InventoryController::class, 'valuation'])->name('inventory.valuation');
        Route::post('inventory/snapshot', [InventoryController::class, 'takeSnapshot'])->name('inventory.snapshot');
        Route::get('inventory/negative-stock', [InventoryController::class, 'negativeStock'])->name('inventory.negative-stock');
        Route::get('inventory/slow-moving', [InventoryController::class, 'slowMoving'])->name('inventory.slow-moving');
        Route::get('inventory/stock-card', [InventoryController::class, 'stockCard'])->name('inventory.stock-card');
        Route::get('inventory/abc', [\App\Http\Controllers\User\InventoryAbcController::class, 'index'])->name('inventory.abc');
        Route::get('inventory/turnover', [\App\Http\Controllers\User\InventoryTurnoverController::class, 'index'])->name('inventory.turnover');
        Route::get('inventory/profitability', [InventoryController::class, 'profitability'])->name('inventory.profitability');
    });

    Route::middleware(['permission:payroll', 'module:payroll'])->group(function () {
        Route::get('employees-import', [\App\Http\Controllers\User\EmployeeImportController::class, 'show'])->name('employees.import');
        Route::post('employees-import', [\App\Http\Controllers\User\EmployeeImportController::class, 'import'])->name('employees.import.store');
        Route::get('employees-import/template', [\App\Http\Controllers\User\EmployeeImportController::class, 'template'])->name('employees.import.template');
        Route::get('employees/end-of-service-estimate', [EmployeeController::class, 'endOfServiceEstimate'])->name('employees.end-of-service-estimate');
        Route::resource('employees', EmployeeController::class)->except(['show']);
        Route::post('employees/{employee}/terminate', [EmployeeController::class, 'terminate'])->name('employees.terminate');

        Route::get('payroll-reports/register', [\App\Http\Controllers\User\PayrollReportController::class, 'register'])->name('payroll-reports.register');
        Route::get('payroll-reports/gosi', [\App\Http\Controllers\User\PayrollReportController::class, 'gosi'])->name('payroll-reports.gosi');
        Route::resource('payroll', PayrollRunController::class)->only(['index', 'create', 'store', 'show'])->parameters(['payroll' => 'payrollRun']);
        Route::post('payroll/{payrollRun}/items/{item}', [PayrollRunController::class, 'updateItem'])->name('payroll.items.update');
        Route::get('employee-documents', [\App\Http\Controllers\User\EmployeeDocumentController::class, 'index'])->name('employee-documents.index');
        Route::get('nitaqat', [\App\Http\Controllers\User\NitaqatController::class, 'index'])->name('nitaqat.index');
        Route::put('nitaqat', [\App\Http\Controllers\User\NitaqatController::class, 'update'])->name('nitaqat.update');
        Route::get('attendance', [\App\Http\Controllers\User\AttendanceController::class, 'index'])->name('attendance.index');
        Route::post('attendance', [\App\Http\Controllers\User\AttendanceController::class, 'store'])->name('attendance.store');
        Route::get('employee-loans', [\App\Http\Controllers\User\EmployeeLoanController::class, 'index'])->name('employee-loans.index');
        Route::post('employee-loans', [\App\Http\Controllers\User\EmployeeLoanController::class, 'store'])->name('employee-loans.store');
        Route::post('employee-loans/{employeeLoan}/cancel', [\App\Http\Controllers\User\EmployeeLoanController::class, 'cancel'])->name('employee-loans.cancel');
        Route::post('payroll/{payrollRun}/approve', [PayrollRunController::class, 'approve'])->name('payroll.approve');
        Route::post('payroll/{payrollRun}/mark-paid', [PayrollRunController::class, 'markPaid'])->name('payroll.mark-paid');
        Route::post('payroll/{payrollRun}/cancel', [PayrollRunController::class, 'cancel'])->name('payroll.cancel');
        Route::get('payroll/{payrollRun}/wps', [PayrollRunController::class, 'downloadWps'])->name('payroll.wps');
        Route::post('payroll/{payrollRun}/items/{item}/email-payslip', [PayrollRunController::class, 'emailPayslip'])->middleware('throttle:20,1')->name('payroll.items.email-payslip');
        Route::post('payroll/{payrollRun}/email-payslips', [PayrollRunController::class, 'emailAllPayslips'])->middleware('throttle:10,1')->name('payroll.email-payslips');
        Route::get('payroll/{payrollRun}/items/{item}/payslip', [PayrollRunController::class, 'payslipPdf'])->middleware('throttle:pdf')->name('payroll.items.payslip');

        Route::get('leave-requests', [LeaveRequestController::class, 'index'])->name('leave-requests.index');
        Route::post('leave-requests', [LeaveRequestController::class, 'store'])->name('leave-requests.store');
        Route::post('leave-requests/{leaveRequest}/approve', [LeaveRequestController::class, 'approve'])->name('leave-requests.approve');
        Route::post('leave-requests/{leaveRequest}/reject', [LeaveRequestController::class, 'reject'])->name('leave-requests.reject');
        Route::post('leave-requests/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel'])->name('leave-requests.cancel');
    });

    Route::middleware(['permission:pos', 'module:pos'])->group(function () {
        Route::resource('pos-registers', PosRegisterController::class)->only(['index', 'store', 'update', 'destroy']);

        Route::get('pos', [PosController::class, 'terminal'])->name('pos.terminal');
        Route::get('pos/item-lookup', [PosController::class, 'lookupItem'])->name('pos.item-lookup');
        Route::get('gift-cards', [\App\Http\Controllers\User\GiftCardController::class, 'index'])->name('gift-cards.index');
        Route::get('gift-cards/create', [\App\Http\Controllers\User\GiftCardController::class, 'create'])->name('gift-cards.create');
        Route::post('gift-cards', [\App\Http\Controllers\User\GiftCardController::class, 'store'])->name('gift-cards.store');
        Route::get('gift-cards/{giftCard}', [\App\Http\Controllers\User\GiftCardController::class, 'show'])->name('gift-cards.show');
        Route::post('gift-cards/{giftCard}/void', [\App\Http\Controllers\User\GiftCardController::class, 'void'])->name('gift-cards.void');
        Route::post('pos/shift/open', [PosController::class, 'openShift'])->name('pos.shift.open');
        Route::post('pos/shift/{shift}/close', [PosController::class, 'closeShift'])->name('pos.shift.close');
        Route::get('pos/shift/{shift}', [PosController::class, 'showShift'])->name('pos.shifts.show');
        Route::post('pos/checkout', [PosController::class, 'checkout'])->name('pos.checkout');
        Route::post('pos/hold', [PosController::class, 'holdSale'])->name('pos.hold');
        Route::post('pos/held/{held}/resume', [PosController::class, 'resumeHeld'])->name('pos.held.resume');
        Route::delete('pos/held/{held}', [PosController::class, 'discardHeld'])->name('pos.held.discard');
        Route::get('pos-sales', [PosController::class, 'index'])->name('pos.sales.index');
        Route::post('pos-sales/{sale}/void', [PosController::class, 'voidSale'])->name('pos.sales.void');
        Route::get('pos-sales/{sale}/return', [\App\Http\Controllers\User\PosReturnController::class, 'create'])->name('pos.returns.create');
        Route::post('pos-sales/{sale}/return', [\App\Http\Controllers\User\PosReturnController::class, 'store'])->name('pos.returns.store');
    });

    // A sale/receipt reachable from any of the modules that check out
    // through PosSaleService — Restaurant, Repair Shop, and Coffee Shop
    // all redirect their own checkout here just as much as a plain POS one
    // does, so this can't require the 'pos' module/permission alone.
    Route::middleware(['permission:pos,restaurant,repair_shop,coffee_shop', 'module:pos,restaurant,repair_shop,coffee_shop'])->group(function () {
        Route::get('pos-sales/{sale}', [PosController::class, 'showSale'])->name('pos.sales.show');
        Route::get('pos-sales/{sale}/pdf', [PosController::class, 'downloadReceiptPdf'])->middleware('throttle:pdf')->name('pos.sales.pdf');
        Route::get('receipt-templates', [ReceiptTemplateController::class, 'index'])->name('receipt-templates.index');
        Route::post('receipt-templates/{key}/activate', [ReceiptTemplateController::class, 'activate'])->name('receipt-templates.activate');
        Route::post('receipt-templates-printer-settings', [ReceiptTemplateController::class, 'updateSettings'])->name('receipt-templates.settings.update');
    });

    // Coffee Shop is a thin preset on top of Restaurant (same order/table/
    // kitchen/checkout machinery — a coffee counter is a quick-service
    // restaurant) plus loyalty cards as its own differentiator, so a
    // company can have either module and reach this same group; the OR
    // gate is the same pattern the shared pos-sales/receipt-templates
    // group above already uses across Pos/Restaurant/Repair Shop.
    Route::middleware(['permission:restaurant,coffee_shop', 'module:restaurant,coffee_shop'])->prefix('restaurant')->name('restaurant.')->group(function () {
        Route::resource('tables', RestaurantTableController::class)->only(['index', 'store', 'update', 'destroy']);

        Route::get('kitchen', [RestaurantKitchenController::class, 'index'])->name('kitchen.index');
        Route::get('kitchen/feed', [RestaurantKitchenController::class, 'feed'])->name('kitchen.feed');

        Route::get('orders', [RestaurantOrderController::class, 'index'])->name('orders.index');
        Route::post('orders', [RestaurantOrderController::class, 'store'])->name('orders.store');
        Route::get('orders/item-lookup', [RestaurantOrderController::class, 'lookupItem'])->name('orders.item-lookup');
        Route::get('orders/{order}', [RestaurantOrderController::class, 'show'])->name('orders.show');
        Route::post('orders/{order}/items', [RestaurantOrderController::class, 'storeItems'])->name('orders.items.store');
        Route::post('orders/{order}/checkout', [RestaurantOrderController::class, 'checkout'])->name('orders.checkout');
        Route::post('orders/{order}/cancel', [RestaurantOrderController::class, 'cancel'])->name('orders.cancel');
        Route::post('orders/{order}/notify-sms', [RestaurantOrderController::class, 'notifySms'])->name('orders.notify-sms');
        Route::post('orders/{order}/notify-whatsapp', [RestaurantOrderController::class, 'notifyWhatsapp'])->name('orders.notify-whatsapp');
        Route::post('order-items/{item}/status', [RestaurantOrderController::class, 'updateItemStatus'])->name('order-items.status');
    });

    Route::middleware(['permission:coffee_shop', 'module:coffee_shop'])->prefix('coffee-shop')->name('coffee-shop.')->group(function () {
        Route::get('loyalty-cards', [LoyaltyCardController::class, 'index'])->name('loyalty-cards.index');
        Route::post('loyalty-cards', [LoyaltyCardController::class, 'store'])->name('loyalty-cards.store');
        Route::get('loyalty-cards/lookup', [LoyaltyCardController::class, 'lookup'])->name('loyalty-cards.lookup');
        Route::post('loyalty-cards/{card}/top-up', [LoyaltyCardController::class, 'topUp'])->name('loyalty-cards.top-up');
    });

    Route::middleware(['permission:project_cash_flow', 'module:project_cash_flow'])->prefix('project-cash-flow')->name('project-cash-flow.')->group(function () {
        Route::get('/', [ProjectCashFlowController::class, 'index'])->name('index');
        Route::get('projects/{project}', [ProjectCashFlowController::class, 'show'])->name('show');
        Route::get('projects/{project}/pdf', [ProjectCashFlowController::class, 'pdf'])->middleware('throttle:pdf')->name('pdf');
        Route::get('bank-accounts/{bankAccount}', [ProjectCashFlowController::class, 'bankAccountShow'])->name('bank-account.show');
        Route::get('bank-accounts/{bankAccount}/pdf', [ProjectCashFlowController::class, 'bankAccountPdf'])->middleware('throttle:pdf')->name('bank-account.pdf');
    });

    Route::middleware(['permission:client_statements', 'module:client_statements'])->prefix('client-statements')->name('client-statements.')->group(function () {
        Route::get('/', [ClientStatementController::class, 'index'])->name('index');
        Route::get('{client}', [ClientStatementController::class, 'show'])->name('show');
        Route::get('{client}/pdf', [ClientStatementController::class, 'pdf'])->middleware('throttle:pdf')->name('pdf');
        Route::post('{client}/email', [ClientStatementController::class, 'email'])->middleware('throttle:pdf')->name('email');
    });


    Route::middleware(['permission:ai_document_drafting', 'module:ai_document_drafting'])->prefix('ai-documents')->name('ai-documents.')->group(function () {
        Route::get('/', [AiDocumentDraftController::class, 'index'])->name('index');
        Route::get('create', [AiDocumentDraftController::class, 'create'])->name('create');
        Route::post('/', [AiDocumentDraftController::class, 'store'])->name('store');
        Route::get('{aiDocumentDraft}', [AiDocumentDraftController::class, 'show'])->name('show');
        Route::get('{aiDocumentDraft}/file', [AiDocumentDraftController::class, 'file'])->name('file');
        Route::put('{aiDocumentDraft}', [AiDocumentDraftController::class, 'update'])->name('update');
        Route::post('{aiDocumentDraft}/approve', [AiDocumentDraftController::class, 'approve'])->name('approve');
        Route::post('{aiDocumentDraft}/reject', [AiDocumentDraftController::class, 'reject'])->name('reject');
        Route::delete('{aiDocumentDraft}', [AiDocumentDraftController::class, 'destroy'])->name('destroy');
    });

    Route::middleware(['permission:ai_chat', 'module:ai_chat'])->prefix('ai-chat')->name('ai-chat.')->group(function () {
        Route::get('/', [AiChatController::class, 'index'])->name('index');
        Route::post('/', [AiChatController::class, 'create'])->name('create');
        Route::get('{aiChatConversation}', [AiChatController::class, 'show'])->name('show');
        Route::post('{aiChatConversation}/messages', [AiChatController::class, 'sendMessage'])->name('messages.store');
        Route::delete('{aiChatConversation}', [AiChatController::class, 'destroy'])->name('destroy');
    });

    Route::middleware(['permission:subcontractor_payments', 'module:subcontractor_payments'])->prefix('subcontracts')->name('subcontracts.')->group(function () {
        Route::get('/', [SubcontractController::class, 'index'])->name('index');
        Route::get('create', [SubcontractController::class, 'create'])->name('create');
        Route::post('/', [SubcontractController::class, 'store'])->name('store');
        Route::get('{subcontract}', [SubcontractController::class, 'show'])->name('show');
        Route::get('{subcontract}/edit', [SubcontractController::class, 'edit'])->name('edit');
        Route::put('{subcontract}', [SubcontractController::class, 'update'])->name('update');
        Route::delete('{subcontract}', [SubcontractController::class, 'destroy'])->name('destroy');
        Route::get('{subcontract}/report/pdf', [SubcontractController::class, 'reportPdf'])->middleware('throttle:pdf')->name('report.pdf');
        Route::get('{subcontract}/category-report/pdf', [SubcontractController::class, 'categoryReportPdf'])->middleware('throttle:pdf')->name('category-report.pdf');
        Route::post('{subcontract}/payments', [SubcontractController::class, 'storePayment'])->name('payments.store');
        Route::put('{subcontract}/payments/{payment}', [SubcontractController::class, 'updatePayment'])->name('payments.update');
        Route::delete('{subcontract}/payments', [SubcontractController::class, 'destroyPayments'])->name('payments.destroy-many');
        Route::delete('{subcontract}/payments/{payment}', [SubcontractController::class, 'destroyPayment'])->name('payments.destroy');
        Route::post('{subcontract}/link-voucher', [SubcontractController::class, 'linkVoucher'])->name('link-voucher');
        Route::delete('{subcontract}/payments/{payment}/unlink', [SubcontractController::class, 'unlinkVoucher'])->name('payments.unlink');
        Route::post('{subcontract}/report-categories', [SubcontractController::class, 'storeReportCategory'])->name('report-categories.store');
        Route::put('{subcontract}/report-categories/{reportCategory}', [SubcontractController::class, 'updateReportCategory'])->name('report-categories.update');
        Route::delete('{subcontract}/report-categories/{reportCategory}', [SubcontractController::class, 'destroyReportCategory'])->name('report-categories.destroy');
    });

    // Same budget/BOQ/category-breakdown/voucher-linking module as
    // Subcontracts above (ProjectManagerBudgetController extends
    // SubcontractController) — kept under its own URL prefix/route
    // names/views so it's genuinely separate end to end, not just a
    // toggle on the same page: cash advanced to an employee/project
    // manager (e.g. Shahid) can only ever be created here, never under
    // /subcontracts, and vice versa.
    Route::middleware(['permission:subcontractor_payments', 'module:project_manager_budgets'])->prefix('project-manager-budgets')->name('project-manager-budgets.')->group(function () {
        Route::get('/', [ProjectManagerBudgetController::class, 'index'])->name('index');
        Route::get('create', [ProjectManagerBudgetController::class, 'create'])->name('create');
        Route::post('/', [ProjectManagerBudgetController::class, 'store'])->name('store');
        Route::get('{subcontract}', [ProjectManagerBudgetController::class, 'show'])->name('show');
        Route::get('{subcontract}/edit', [ProjectManagerBudgetController::class, 'edit'])->name('edit');
        Route::put('{subcontract}', [ProjectManagerBudgetController::class, 'update'])->name('update');
        Route::delete('{subcontract}', [ProjectManagerBudgetController::class, 'destroy'])->name('destroy');
        Route::get('{subcontract}/report/pdf', [ProjectManagerBudgetController::class, 'reportPdf'])->middleware('throttle:pdf')->name('report.pdf');
        Route::get('{subcontract}/category-report/pdf', [ProjectManagerBudgetController::class, 'categoryReportPdf'])->middleware('throttle:pdf')->name('category-report.pdf');
        Route::post('{subcontract}/payments', [ProjectManagerBudgetController::class, 'storePayment'])->name('payments.store');
        Route::put('{subcontract}/payments/{payment}', [ProjectManagerBudgetController::class, 'updatePayment'])->name('payments.update');
        Route::delete('{subcontract}/payments', [ProjectManagerBudgetController::class, 'destroyPayments'])->name('payments.destroy-many');
        Route::delete('{subcontract}/payments/{payment}', [ProjectManagerBudgetController::class, 'destroyPayment'])->name('payments.destroy');
        Route::post('{subcontract}/link-voucher', [ProjectManagerBudgetController::class, 'linkVoucher'])->name('link-voucher');
        Route::delete('{subcontract}/payments/{payment}/unlink', [ProjectManagerBudgetController::class, 'unlinkVoucher'])->name('payments.unlink');
        Route::post('{subcontract}/report-categories', [ProjectManagerBudgetController::class, 'storeReportCategory'])->name('report-categories.store');
        Route::put('{subcontract}/report-categories/{reportCategory}', [ProjectManagerBudgetController::class, 'updateReportCategory'])->name('report-categories.update');
        Route::delete('{subcontract}/report-categories/{reportCategory}', [ProjectManagerBudgetController::class, 'destroyReportCategory'])->name('report-categories.destroy');
        Route::post('{subcontract}/works', [ProjectManagerBudgetController::class, 'storeWork'])->name('works.store');
        Route::put('{subcontract}/works/{work}', [ProjectManagerBudgetController::class, 'updateWork'])->name('works.update');
        Route::delete('{subcontract}/works/{work}', [ProjectManagerBudgetController::class, 'destroyWork'])->name('works.destroy');
    });

    Route::middleware(['permission:machinery_equipment', 'module:machinery_equipment'])->prefix('machinery')->name('machinery.')->group(function () {
        Route::resource('assets', MachineryAssetController::class)->parameters(['assets' => 'machineryAsset']);
        Route::post('assets/{machineryAsset}/sell', [MachineryAssetController::class, 'sell'])->name('assets.sell');
        Route::post('assets/{machineryAsset}/attachments', [MachineryAssetController::class, 'storeAttachment'])->name('assets.attachments.store');
        Route::delete('assets/{machineryAsset}/attachments/{attachment}', [MachineryAssetController::class, 'destroyAttachment'])->name('assets.attachments.destroy');
        Route::get('assets/{machineryAsset}/statement/pdf', [MachineryAssetController::class, 'statementPdf'])->middleware('throttle:pdf')->name('assets.statement.pdf');

        Route::resource('rental-contracts', MachineryRentalContractController::class)->parameters(['rental-contracts' => 'rentalContract'])->only(['index', 'create', 'store', 'show']);
        Route::post('rental-contracts/{rentalContract}/generate-invoice', [MachineryRentalContractController::class, 'generateInvoice'])->name('rental-contracts.generate-invoice');
        Route::post('rental-contracts/{rentalContract}/end', [MachineryRentalContractController::class, 'end'])->name('rental-contracts.end');

        Route::resource('deployments', MachineryProjectDeploymentController::class)->parameters(['deployments' => 'deployment'])->only(['index', 'create', 'store']);
        Route::post('deployments/{deployment}/end', [MachineryProjectDeploymentController::class, 'end'])->name('deployments.end');

        Route::resource('operators', MachineryOperatorController::class)->parameters(['operators' => 'employee'])->only(['index', 'create', 'store']);

        Route::resource('hire-in-contracts', MachineryHireInContractController::class)->parameters(['hire-in-contracts' => 'hireInContract'])->only(['index', 'create', 'store', 'show']);
        Route::post('hire-in-contracts/{hireInContract}/end', [MachineryHireInContractController::class, 'end'])->name('hire-in-contracts.end');

        Route::resource('maintenance', MachineryMaintenanceLogController::class)->only(['index', 'create', 'store']);
        Route::resource('trips', MachineryTripLogController::class)->only(['index', 'create', 'store']);
    });

    // Letters & Agreements used to live entirely inside the Machinery &
    // Equipment module/permission group above, so a company without that
    // paid add-on had no access to it at all — not even the nav link
    // showed, despite this being a general-purpose bilingual letter/
    // agreement generator with nothing machinery-specific about it
    // (machinery_asset_id etc. are all nullable). Un-gated into its own
    // ordinary permission; URL/route names kept under "machinery/letters"
    // unchanged so no existing bookmark or emailed link breaks.
    Route::middleware('permission:letters')->prefix('machinery')->name('machinery.')->group(function () {
        Route::resource('letters', CompanyLetterController::class)->parameters(['letters' => 'letter']);
        Route::get('letters/{letter}/pdf', [CompanyLetterController::class, 'pdf'])->middleware('throttle:pdf')->name('letters.pdf');
        Route::post('letters/{letter}/attachments', [CompanyLetterController::class, 'storeAttachment'])->name('letters.attachments.store');
        Route::delete('letters/{letter}/attachments/{attachment}', [CompanyLetterController::class, 'destroyAttachment'])->name('letters.attachments.destroy');
    });

    Route::middleware(['permission:repair_shop', 'module:repair_shop'])->group(function () {
        Route::get('repair-jobs', [RepairJobController::class, 'index'])->name('repair-jobs.index');
        Route::post('repair-jobs', [RepairJobController::class, 'store'])->name('repair-jobs.store');
        Route::get('repair-jobs/item-lookup', [RepairJobController::class, 'lookupItem'])->name('repair-jobs.item-lookup');
        Route::get('repair-jobs/{job}', [RepairJobController::class, 'show'])->name('repair-jobs.show');
        Route::post('repair-jobs/{job}/items', [RepairJobController::class, 'storeItems'])->name('repair-jobs.items.store');
        Route::post('repair-jobs/{job}/diagnosis', [RepairJobController::class, 'updateDiagnosis'])->name('repair-jobs.diagnosis');
        Route::post('repair-jobs/{job}/approve', [RepairJobController::class, 'approve'])->name('repair-jobs.approve');
        Route::post('repair-jobs/{job}/status', [RepairJobController::class, 'updateStatus'])->name('repair-jobs.status');
        Route::post('repair-jobs/{job}/checkout', [RepairJobController::class, 'checkout'])->name('repair-jobs.checkout');
        Route::post('repair-jobs/{job}/cancel', [RepairJobController::class, 'cancel'])->name('repair-jobs.cancel');
        Route::post('repair-jobs/{job}/notify-sms', [RepairJobController::class, 'notifySms'])->name('repair-jobs.notify-sms');
        Route::post('repair-jobs/{job}/notify-whatsapp', [RepairJobController::class, 'notifyWhatsapp'])->name('repair-jobs.notify-whatsapp');
    });

    Route::get('salespersons/commission', [\App\Http\Controllers\User\SalesCommissionController::class, 'index'])->middleware('permission:salespersons')->name('salespersons.commission');
    Route::get('salespersons/targets', [\App\Http\Controllers\User\SalesTargetController::class, 'index'])->middleware('permission:salespersons')->name('salespersons.targets');
    Route::get('salespersons/targets/edit', [\App\Http\Controllers\User\SalesTargetController::class, 'edit'])->middleware('permission:salespersons')->name('salespersons.targets.edit');
    Route::post('salespersons/targets', [\App\Http\Controllers\User\SalesTargetController::class, 'save'])->middleware('permission:salespersons')->name('salespersons.targets.save');
    Route::resource('salespersons', SalespersonController::class)->except(['show'])->middleware('permission:salespersons');

    Route::resource('projects', ProjectController::class)->middleware('permission:projects');
    Route::middleware('permission:projects')->group(function () {
        Route::post('projects/{project}/attachments', [ProjectController::class, 'storeAttachment'])->name('projects.attachments.store');
        Route::delete('projects/{project}/attachments/{attachment}', [ProjectController::class, 'destroyAttachment'])->name('projects.attachments.destroy');

        Route::post('projects/{project}/boq-items', [ProjectBoqItemController::class, 'store'])->name('projects.boq-items.store');
        Route::put('projects/{project}/boq-items/{boqItem}', [ProjectBoqItemController::class, 'update'])->name('projects.boq-items.update');
        Route::delete('projects/{project}/boq-items/{boqItem}', [ProjectBoqItemController::class, 'destroy'])->name('projects.boq-items.destroy');

        Route::post('projects/{project}/budget-lines', [ProjectBudgetLineController::class, 'store'])->name('projects.budget-lines.store');
        Route::post('projects/{project}/budget-lines/{budgetLine}/approve', [ProjectBudgetLineController::class, 'approve'])->name('projects.budget-lines.approve');
        Route::delete('projects/{project}/budget-lines/{budgetLine}', [ProjectBudgetLineController::class, 'destroy'])->name('projects.budget-lines.destroy');

        Route::post('projects/{project}/costs', [ProjectCostController::class, 'store'])->name('projects.costs.store');
        Route::delete('projects/{project}/costs/{cost}', [ProjectCostController::class, 'destroy'])->name('projects.costs.destroy');

        Route::post('projects/{project}/tasks', [ProjectTaskController::class, 'store'])->name('projects.tasks.store');
        Route::put('projects/{project}/tasks/{task}', [ProjectTaskController::class, 'update'])->name('projects.tasks.update');
        Route::delete('projects/{project}/tasks/{task}', [ProjectTaskController::class, 'destroy'])->name('projects.tasks.destroy');

        Route::post('projects/{project}/timesheets', [ProjectTimesheetController::class, 'store'])->name('projects.timesheets.store');
        Route::post('projects/{project}/timesheets/{timesheet}/approve', [ProjectTimesheetController::class, 'approve'])->name('projects.timesheets.approve');
        Route::delete('projects/{project}/timesheets/{timesheet}', [ProjectTimesheetController::class, 'destroy'])->name('projects.timesheets.destroy');

        Route::post('projects/{project}/material-issues', [ProjectMaterialIssueController::class, 'store'])->name('projects.material-issues.store');
        Route::delete('projects/{project}/material-issues/{materialIssue}', [ProjectMaterialIssueController::class, 'destroy'])->name('projects.material-issues.destroy');

        Route::post('projects/{project}/change-orders', [ProjectChangeOrderController::class, 'store'])->name('projects.change-orders.store');
        Route::post('projects/{project}/change-orders/{changeOrder}/approve', [ProjectChangeOrderController::class, 'approve'])->name('projects.change-orders.approve');
        Route::post('projects/{project}/change-orders/{changeOrder}/reject', [ProjectChangeOrderController::class, 'reject'])->name('projects.change-orders.reject');
        Route::delete('projects/{project}/change-orders/{changeOrder}', [ProjectChangeOrderController::class, 'destroy'])->name('projects.change-orders.destroy');

        Route::post('projects/{project}/site-diary', [ProjectSiteDiaryEntryController::class, 'store'])->name('projects.site-diary.store');
        Route::delete('projects/{project}/site-diary/{siteDiaryEntry}', [ProjectSiteDiaryEntryController::class, 'destroy'])->name('projects.site-diary.destroy');

        Route::post('projects/{project}/work-orders', [ProjectWorkOrderController::class, 'store'])->name('projects.work-orders.store');
        Route::put('projects/{project}/work-orders/{workOrder}', [ProjectWorkOrderController::class, 'update'])->name('projects.work-orders.update');
        Route::delete('projects/{project}/work-orders/{workOrder}', [ProjectWorkOrderController::class, 'destroy'])->name('projects.work-orders.destroy');

        Route::get('dispatch-board', [DispatchBoardController::class, 'index'])->name('dispatch-board.index');

        Route::post('projects/{project}/billing/progress', [ProjectBillingController::class, 'createProgress'])->name('projects.billing.progress');
        Route::post('projects/{project}/billing/time-and-material', [ProjectBillingController::class, 'createTimeAndMaterial'])->name('projects.billing.time-and-material');
        Route::post('projects/{project}/billing/fixed', [ProjectBillingController::class, 'createFixed'])->name('projects.billing.fixed');
        Route::post('projects/{project}/billing/advance', [ProjectBillingController::class, 'createAdvance'])->name('projects.billing.advance');
    });

    Route::middleware('role:owner')->group(function () {
        Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
        Route::post('billing/upgrade', [BillingController::class, 'upgrade'])->name('billing.upgrade');
        Route::get('billing/bank-transfer/{payment}', [BillingController::class, 'bankTransferInstructions'])->name('billing.bank-transfer');
        Route::get('billing/payments/{payment}/receipt', [BillingController::class, 'downloadReceipt'])->name('billing.receipt');
        Route::post('billing/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
        Route::post('billing/resume', [BillingController::class, 'resume'])->name('billing.resume');
        Route::get('activity', [UserActivityLogController::class, 'index'])->name('activity.index');
        Route::get('modules', [ModuleRequestController::class, 'index'])->name('modules.index');
        Route::post('modules/{key}/request', [ModuleRequestController::class, 'store'])->name('modules.request');
    });

    Route::middleware('permission:members_roles')->group(function () {
        Route::get('team', [TeamController::class, 'index'])->name('team.index');
        Route::post('team', [TeamController::class, 'store'])->name('team.store');
        Route::delete('team/{user}', [TeamController::class, 'destroy'])->name('team.destroy');
        Route::put('team/{user}/branch', [TeamController::class, 'updateBranch'])->name('team.branch');
        Route::post('team/{user}/resend-invite', [TeamController::class, 'resendInvite'])->name('team.resend-invite');

        Route::resource('roles', RoleController::class)->except(['show']);
        Route::get('roles/{role}', [RoleController::class, 'show'])->name('roles.show');
    });

    Route::middleware('permission:settings')->group(function () {
        Route::get('exchange-rates', [\App\Http\Controllers\User\ExchangeRateController::class, 'index'])->name('exchange-rates.index');
        Route::post('exchange-rates', [\App\Http\Controllers\User\ExchangeRateController::class, 'store'])->name('exchange-rates.store');
        Route::delete('exchange-rates/{exchangeRate}', [\App\Http\Controllers\User\ExchangeRateController::class, 'destroy'])->name('exchange-rates.destroy');
        Route::post('exchange-rates-auto', [\App\Http\Controllers\User\ExchangeRateController::class, 'toggleAuto'])->name('exchange-rates.auto');
        Route::post('exchange-rates-fetch', [\App\Http\Controllers\User\ExchangeRateController::class, 'fetchNow'])->name('exchange-rates.fetch');
    });
    Route::get('settings/delegations', [\App\Http\Controllers\User\ApprovalDelegationController::class, 'index'])->name('approval-delegations.index');
    Route::post('settings/delegations', [\App\Http\Controllers\User\ApprovalDelegationController::class, 'store'])->name('approval-delegations.store');
    Route::delete('settings/delegations/{approvalDelegation}', [\App\Http\Controllers\User\ApprovalDelegationController::class, 'destroy'])->name('approval-delegations.destroy');
    Route::get('text-snippets', [\App\Http\Controllers\User\TextSnippetController::class, 'index'])->name('text-snippets.index')->middleware('permission:settings');
    Route::post('text-snippets', [\App\Http\Controllers\User\TextSnippetController::class, 'store'])->name('text-snippets.store')->middleware('permission:settings');
    Route::put('text-snippets/{textSnippet}', [\App\Http\Controllers\User\TextSnippetController::class, 'update'])->name('text-snippets.update')->middleware('permission:settings');
    Route::delete('text-snippets/{textSnippet}', [\App\Http\Controllers\User\TextSnippetController::class, 'destroy'])->name('text-snippets.destroy')->middleware('permission:settings');
    Route::get('email-templates', [EmailTemplateController::class, 'index'])->name('email-templates.index')->middleware('permission:settings');
    Route::put('email-templates/{key}', [EmailTemplateController::class, 'update'])->name('email-templates.update')->middleware('permission:settings');
    Route::delete('email-templates/{key}', [EmailTemplateController::class, 'reset'])->name('email-templates.reset')->middleware('permission:settings');
    Route::put('settings', [SettingsController::class, 'update'])->name('settings.update')->middleware('permission:settings');
    Route::get('settings', [SettingsController::class, 'index'])->name('settings.index')->middleware('permission:settings');
    Route::put('settings/password', [SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::post('settings/sessions/logout-others', [SettingsController::class, 'logoutOtherSessions'])->name('settings.sessions.logout-others');
    Route::delete('settings/sessions/{sessionId}', [SettingsController::class, 'destroySession'])->name('settings.sessions.destroy');
    Route::post('settings/documents', [SettingsController::class, 'storeDocument'])->name('settings.documents.store')->middleware('permission:settings');
    Route::delete('settings/documents/{attachment}', [SettingsController::class, 'destroyDocument'])->name('settings.documents.destroy')->middleware('permission:settings');

    Route::get('settings/two-factor', [TwoFactorController::class, 'show'])->name('settings.two-factor');
    Route::post('settings/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor-confirm')->name('settings.two-factor.confirm');
    Route::post('settings/two-factor/disable', [TwoFactorController::class, 'disable'])->name('settings.two-factor.disable');
    Route::post('settings/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('settings.two-factor.recovery-codes');

    Route::middleware('permission:settings')->group(function () {
        Route::get('settings/api-tokens', [ApiTokenController::class, 'index'])->name('settings.api-tokens');
        Route::get('settings/privacy', [\App\Http\Controllers\User\PrivacyController::class, 'index'])->name('settings.privacy');
        Route::post('settings/privacy/export', [\App\Http\Controllers\User\PrivacyController::class, 'exportCompany'])->name('settings.privacy.export')->middleware('throttle:3,60');
        Route::get('settings/privacy/person/{type}/{id}/export', [\App\Http\Controllers\User\PrivacyController::class, 'exportPerson'])->name('settings.privacy.person-export')->whereNumber('id');
        Route::post('settings/privacy/person/{type}/{id}/erase', [\App\Http\Controllers\User\PrivacyController::class, 'erase'])->name('settings.privacy.person-erase')->whereNumber('id');
        Route::get('settings/api-docs', \App\Http\Controllers\User\ApiDocsController::class)->name('settings.api-docs');
        Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])->name('settings.api-tokens.store');
        Route::delete('settings/api-tokens/{tokenId}', [ApiTokenController::class, 'destroy'])->name('settings.api-tokens.destroy');
    });

    Route::middleware('permission:settings')->group(function () {
        Route::get('settings/webhooks', [WebhookController::class, 'index'])->name('settings.webhooks.index');
        Route::post('settings/webhooks', [WebhookController::class, 'store'])->name('settings.webhooks.store');
        Route::get('settings/webhooks/{webhook}', [WebhookController::class, 'show'])->name('settings.webhooks.show');
        Route::put('settings/webhooks/{webhook}', [WebhookController::class, 'update'])->name('settings.webhooks.update');
        Route::post('settings/webhooks/{webhook}/toggle', [WebhookController::class, 'toggle'])->name('settings.webhooks.toggle');
        Route::post('settings/webhooks/{webhook}/regenerate-secret', [WebhookController::class, 'regenerateSecret'])->name('settings.webhooks.regenerate-secret');
        Route::post('settings/webhooks/{webhook}/send-test', [WebhookController::class, 'sendTest'])->name('settings.webhooks.send-test');
        Route::delete('settings/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('settings.webhooks.destroy');

        Route::get('settings/payment-gateways', [PaymentGatewayController::class, 'index'])->name('settings.payment-gateways');
        Route::post('settings/payment-gateways/{provider}', [PaymentGatewayController::class, 'update'])->name('settings.payment-gateways.update');

        Route::get('settings/whatsapp', [WhatsappSettingsController::class, 'show'])->name('settings.whatsapp');
        Route::post('settings/whatsapp', [WhatsappSettingsController::class, 'update'])->name('settings.whatsapp.update');
        Route::post('settings/whatsapp/test', [WhatsappSettingsController::class, 'test'])->name('settings.whatsapp.test');

        Route::get('settings/sms', [SmsSettingsController::class, 'show'])->name('settings.sms');
        Route::post('settings/sms', [SmsSettingsController::class, 'update'])->name('settings.sms.update');
        Route::post('settings/sms/test', [SmsSettingsController::class, 'test'])->name('settings.sms.test');

        Route::get('settings/email-history', [\App\Http\Controllers\User\EmailHistoryController::class, 'index'])->name('settings.email-history');
        Route::get('settings/mail', [MailSettingsController::class, 'show'])->name('settings.mail');
        Route::post('settings/mail', [MailSettingsController::class, 'update'])->name('settings.mail.update');
        Route::post('settings/mail/test', [MailSettingsController::class, 'test'])->name('settings.mail.test');

        Route::get('approvals', \App\Http\Controllers\User\ApprovalInboxController::class)->name('approvals.inbox')->middleware('permission:approvals');
        Route::get('settings/approvals', [ApprovalSettingsController::class, 'show'])->name('settings.approvals');
        Route::post('settings/approvals', [ApprovalSettingsController::class, 'update'])->name('settings.approvals.update');
        Route::post('settings/approvals/close-period', [ApprovalSettingsController::class, 'closePeriod'])->name('settings.approvals.close-period');
        Route::post('settings/approvals/close-period/preview', [ApprovalSettingsController::class, 'previewClosePeriod'])->name('settings.approvals.close-period.preview');
        Route::post('settings/approvals/reopen-period', [ApprovalSettingsController::class, 'reopenPeriod'])->name('settings.approvals.reopen-period');
        Route::post('settings/approvals/staff-lock-date', [ApprovalSettingsController::class, 'updateStaffLockDate'])->name('settings.approvals.staff-lock-date');
        Route::post('settings/approvals/dunning', [ApprovalSettingsController::class, 'updateDunning'])->name('settings.approvals.dunning');
        Route::post('settings/approvals/financial-statements', [ApprovalSettingsController::class, 'updateFinancialStatementsAutoEmail'])->name('settings.approvals.financial-statements');
        Route::get('settings/barcode-sku', [ItemSettingsController::class, 'show'])->name('settings.barcode-sku');
        Route::post('settings/barcode-sku', [ItemSettingsController::class, 'update'])->name('settings.barcode-sku.update');
        Route::resource('settings/payment-modes', PaymentModeController::class)->except(['show', 'create', 'edit'])->names('settings.payment-modes');
        Route::post('settings/approvals/chain-steps', [ApprovalChainController::class, 'store'])->name('settings.approvals.chain-steps.store');
        Route::delete('settings/approvals/chain-steps/{approvalChainStep}', [ApprovalChainController::class, 'destroy'])->name('settings.approvals.chain-steps.destroy');
    });

    Route::middleware('permission:settings')->prefix('settings/custom-fields')->name('settings.custom-fields.')->group(function () {
        Route::get('/', [CustomFieldDefinitionController::class, 'index'])->name('index');
        Route::post('/', [CustomFieldDefinitionController::class, 'store'])->name('store');
        Route::put('{customField}', [CustomFieldDefinitionController::class, 'update'])->name('update');
        Route::delete('{customField}', [CustomFieldDefinitionController::class, 'destroy'])->name('destroy');
    });

    Route::resource('branches', BranchController::class)->except(['show'])->middleware('permission:branches');
    Route::post('branches/{branch}/make-default', [BranchController::class, 'makeDefault'])->name('branches.make-default')->middleware('permission:branches');

    Route::middleware('permission:settings')->prefix('invoice-templates')->name('invoice-templates.')->group(function () {
        Route::get('/', [InvoiceTemplateController::class, 'index'])->name('index');
        Route::get('gallery', [InvoiceTemplateController::class, 'gallery'])->name('gallery');
        Route::get('gallery/{preset}/preview', [InvoiceTemplateController::class, 'previewPreset'])->name('gallery.preview');
        Route::post('gallery/{preset}/activate', [InvoiceTemplateController::class, 'activatePreset'])->name('gallery.activate');
        Route::post('/', [InvoiceTemplateController::class, 'store'])->name('store');
        Route::post('use', [InvoiceTemplateController::class, 'useTemplate'])->name('use');
        Route::put('{invoiceTemplate}', [InvoiceTemplateController::class, 'update'])->name('update');
        Route::delete('{invoiceTemplate}', [InvoiceTemplateController::class, 'destroy'])->name('destroy');
        Route::post('{invoiceTemplate}/make-default', [InvoiceTemplateController::class, 'makeDefault'])->name('make-default');
    });

    // The dashboard and the top-level mode switch are reachable by every
    // company regardless of plan — Disabled/Phase 1 are meaningful choices
    // even without the zatca_phase2 plan feature, and a company needs to
    // be able to see (and select) that its plan doesn't include Phase 2
    // rather than 404 outright. Everything that actually talks to ZATCA
    // (the onboarding wizard's steps, sync settings, manual sync) stays
    // behind the feature gate below, same as before.
    Route::middleware('permission:zatca')->prefix('zatca')->name('zatca.')->group(function () {
        Route::get('/', [ZatcaController::class, 'dashboard'])->name('dashboard');
        Route::put('mode', [ZatcaController::class, 'updateMode'])->name('mode.update');
        Route::get('logs/{type}/{log}', [ZatcaController::class, 'showLog'])->name('logs.show');
    });

    Route::middleware(['permission:zatca', 'feature:zatca_phase2'])->prefix('zatca')->name('zatca.')->group(function () {
        Route::put('settings', [ZatcaController::class, 'updateSettings'])->name('settings.update');
        Route::post('csr', [ZatcaController::class, 'generateCsr'])->name('csr');
        Route::post('compliance-csid', [ZatcaController::class, 'issueComplianceCsid'])->name('compliance-csid');
        Route::post('compliance-check', [ZatcaController::class, 'runComplianceCheck'])->name('compliance-check');
        Route::post('production-csid', [ZatcaController::class, 'issueProductionCsid'])->name('production-csid');
        Route::post('reset', [ZatcaController::class, 'resetOnboarding'])->name('reset');
        Route::post('sync', [ZatcaController::class, 'sync'])->name('sync');
        Route::post('sync/invoices/{invoice}', [ZatcaController::class, 'syncInvoice'])->name('sync.invoice');
        Route::post('sync/prepayment-invoices/{prepaymentInvoice}', [ZatcaController::class, 'syncPrepaymentInvoice'])->name('sync.prepayment-invoice');
        Route::post('sync/credit-notes/{creditNote}', [ZatcaController::class, 'syncCreditNote'])->name('sync.credit-note');
        Route::post('sync/debit-notes/{debitNote}', [ZatcaController::class, 'syncDebitNote'])->name('sync.debit-note');
    });

    Route::middleware('permission:support')->prefix('tickets')->name('tickets.')->group(function () {
        Route::get('/', [TicketController::class, 'index'])->name('index');
        Route::get('create', [TicketController::class, 'create'])->name('create');
        Route::post('/', [TicketController::class, 'store'])->name('store');
        Route::get('{ticket}', [TicketController::class, 'show'])->name('show');
        Route::post('{ticket}/reply', [TicketController::class, 'reply'])->name('reply');
        Route::get('attachments/{attachment}', [TicketController::class, 'downloadAttachment'])->name('attachments.download');
    });
});

// Platform admin panel
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:super_admin,admin_staff', 'require.admin.2fa'])->group(function () {
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

    // Deliberately outside password.confirm.admin — this is the screen
    // that satisfies it, so guarding it too would be an infinite redirect.
    Route::get('confirm-password', [PasswordConfirmationController::class, 'show'])->name('password.confirm');
    Route::post('confirm-password', [PasswordConfirmationController::class, 'confirm'])->middleware('throttle:admin-password-confirm')->name('password.confirm.store');

    // Deliberately outside require.admin.2fa (registered below on this
    // whole group) for the same reason as confirm-password above — this
    // is the screen that satisfies it. Security audit finding D-6:
    // platform admin accounts previously had no way to even set up 2FA
    // (the company-side settings/two-factor routes 404 for them, since
    // company.member blocks a company_id-null user from the /app group).
    Route::get('settings/two-factor', [TwoFactorController::class, 'show'])->name('settings.two-factor');
    Route::post('settings/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor-confirm')->name('settings.two-factor.confirm');
    Route::post('settings/two-factor/disable', [TwoFactorController::class, 'disable'])->name('settings.two-factor.disable');
    Route::post('settings/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('settings.two-factor.recovery-codes');

    Route::middleware(['admin.permission:companies,manage', 'password.confirm.admin'])->group(function () {
        Route::post('companies/{company}/suspend', [CompanyController::class, 'suspend'])->name('companies.suspend');
        Route::post('companies/{company}/activate', [CompanyController::class, 'activate'])->name('companies.activate');
        Route::post('companies/{company}/change-plan', [CompanyController::class, 'changePlan'])->name('companies.change-plan');
        Route::post('companies/{company}/extend-trial', [CompanyController::class, 'extendTrial'])->name('companies.extend-trial');
        Route::post('companies/{company}/cancel-subscription', [CompanyController::class, 'cancelSubscription'])->name('companies.cancel-subscription');
        Route::post('companies/{company}/resume-subscription', [CompanyController::class, 'resumeSubscription'])->name('companies.resume-subscription');
        Route::post('companies/{company}/reset-settings', [CompanyController::class, 'resetSettings'])->name('companies.reset-settings');
        Route::post('companies/{company}/purge-ledger-orphans', [CompanyController::class, 'purgeLedgerOrphans'])->name('companies.purge-ledger-orphans');
        Route::post('companies/{company}/deactivate-orphaned-bank-accounts', [CompanyController::class, 'deactivateOrphanedBankAccounts'])->name('companies.deactivate-orphaned-bank-accounts');
        Route::post('companies/{company}/data-reset', [CompanyDataResetController::class, 'execute'])->name('companies.data-reset.execute');
        Route::post('companies/{company}/renumber-documents', [DocumentRenumberingController::class, 'execute'])->name('companies.renumber-documents.execute');
        Route::post('companies/{company}/upgrade-plan', [CompanyController::class, 'upgradePlan'])->name('companies.upgrade-plan');
        Route::post('companies/{company}/downgrade-plan', [CompanyController::class, 'downgradePlan'])->name('companies.downgrade-plan');
        Route::post('companies/{company}/add-grace-period', [CompanyController::class, 'addGracePeriod'])->name('companies.add-grace-period');
        Route::post('companies/{company}/pause-subscription', [CompanyController::class, 'pauseSubscription'])->name('companies.pause-subscription');
        Route::post('companies/{company}/reactivate-subscription', [CompanyController::class, 'reactivateSubscription'])->name('companies.reactivate-subscription');
        Route::post('companies/{company}/comp-account', [CompanyController::class, 'compAccount'])->name('companies.comp-account');
        Route::post('companies/{company}/overrides', [CompanyController::class, 'setOverride'])->name('companies.overrides.set');
        Route::delete('companies/{company}/overrides/{override}', [CompanyController::class, 'clearOverride'])->name('companies.overrides.clear');
        Route::post('module-requests/{moduleRequest}/approve', [AdminModuleRequestController::class, 'approve'])->name('module-requests.approve');
        Route::post('module-requests/{moduleRequest}/reject', [AdminModuleRequestController::class, 'reject'])->name('module-requests.reject');
    });

    Route::middleware('admin.permission:companies')->group(function () {
        Route::get('companies', [CompanyController::class, 'index'])->name('companies.index');
        Route::get('companies/{company}', [CompanyController::class, 'show'])->name('companies.show');
        Route::get('companies/{company}/data-reset', [CompanyDataResetController::class, 'show'])->name('companies.data-reset.show');
        Route::get('companies/{company}/renumber-documents', [DocumentRenumberingController::class, 'show'])->name('companies.renumber-documents.show');
        Route::get('module-requests', [AdminModuleRequestController::class, 'index'])->name('module-requests.index');
    });

    // Impersonation grants full access to a tenant's account — kept out of
    // the delegable 'companies' admin permission (above) and restricted to
    // super_admin only, so a granular admin role can never be used to gain
    // full access to a company's data.
    Route::middleware(['role:super_admin', 'password.confirm.admin'])->group(function () {
        Route::post('companies/{company}/impersonate', [CompanyController::class, 'impersonate'])->name('companies.impersonate');
    });

    Route::middleware('admin.permission:reports')->prefix('reports')->name('reports.')->group(function () {
        Route::get('vat', [AdminReportController::class, 'vat'])->name('vat');
    });

    Route::middleware('admin.permission:zatca')->prefix('zatca')->name('zatca.')->group(function () {
        Route::get('/', [AdminZatcaController::class, 'index'])->name('index');
        Route::get('logs', [AdminZatcaController::class, 'logs'])->name('logs');
        Route::get('logs/{type}/{log}', [AdminZatcaController::class, 'showLog'])->name('logs.show');
        Route::get('logs/{type}/{log}/xml', [AdminZatcaController::class, 'downloadXml'])->name('logs.xml');
        Route::get('companies/{company}/pending', [AdminZatcaController::class, 'pendingDocuments'])->name('companies.pending');

        Route::middleware(['admin.permission:zatca,manage', 'password.confirm.admin'])->group(function () {
            Route::post('logs/{type}/{log}/retry', [AdminZatcaController::class, 'retry'])->name('logs.retry');
            Route::post('companies/{company}/test-connection', [AdminZatcaController::class, 'testConnection'])->name('companies.test-connection');
            Route::post('companies/{company}/sync', [AdminZatcaController::class, 'syncPending'])->name('companies.sync');
            Route::post('invoices/{invoice}/sync', [AdminZatcaController::class, 'syncOneInvoice'])->name('invoices.sync');
            Route::post('credit-notes/{creditNote}/sync', [AdminZatcaController::class, 'syncOneCreditNote'])->name('credit-notes.sync');
            Route::post('debit-notes/{debitNote}/sync', [AdminZatcaController::class, 'syncOneDebitNote'])->name('debit-notes.sync');
            Route::post('companies/{company}/reset-onboarding', [AdminZatcaController::class, 'resetOnboarding'])->name('companies.reset-onboarding');
        });
    });

    Route::middleware('admin.permission:tickets')->prefix('tickets')->name('tickets.')->group(function () {
        Route::get('/', [AdminTicketController::class, 'index'])->name('index');
        Route::get('{ticket}', [AdminTicketController::class, 'show'])->name('show');
        Route::get('attachments/{attachment}', [AdminTicketController::class, 'downloadAttachment'])->name('attachments.download');

        Route::middleware('admin.permission:tickets,manage')->group(function () {
            Route::post('{ticket}/reply', [AdminTicketController::class, 'reply'])->name('reply');
            Route::post('{ticket}/note', [AdminTicketController::class, 'addNote'])->name('note');
            Route::post('{ticket}/assign', [AdminTicketController::class, 'assign'])->name('assign');
            Route::post('{ticket}/priority', [AdminTicketController::class, 'changePriority'])->name('priority');
            Route::post('{ticket}/status', [AdminTicketController::class, 'changeStatus'])->name('status');
        });
    });

    Route::middleware('admin.permission:partners')->prefix('partners')->name('partners.')->group(function () {
        Route::get('/', [AdminPartnerController::class, 'index'])->name('index');
        Route::get('{partner}', [AdminPartnerController::class, 'show'])->name('show');

        Route::middleware('admin.permission:partners,manage')->group(function () {
            Route::post('{partner}/approve', [AdminPartnerController::class, 'approve'])->name('approve');
            Route::post('{partner}/reject', [AdminPartnerController::class, 'reject'])->name('reject');
            Route::post('{partner}/suspend', [AdminPartnerController::class, 'suspend'])->name('suspend');
            Route::post('{partner}/reactivate', [AdminPartnerController::class, 'reactivate'])->name('reactivate');
            Route::post('{partner}/commission', [AdminPartnerController::class, 'updateCommission'])->name('commission');
            Route::post('referrals/{referral}', [AdminPartnerController::class, 'updateReferral'])->name('referrals.update');
            Route::post('payouts/{payout}', [AdminPartnerController::class, 'updatePayout'])->name('payouts.update');
        });
    });

    Route::middleware('admin.permission:leads')->prefix('leads')->name('leads.')->group(function () {
        Route::get('/', [AdminLeadController::class, 'index'])->name('index');
        Route::get('{lead}', [AdminLeadController::class, 'show'])->name('show');

        Route::middleware('admin.permission:leads,manage')->group(function () {
            Route::post('{lead}/note', [AdminLeadController::class, 'addNote'])->name('note');
            Route::post('{lead}/status', [AdminLeadController::class, 'changeStatus'])->name('status');
            Route::post('{lead}/assign', [AdminLeadController::class, 'assign'])->name('assign');
            Route::post('{lead}/follow-up', [AdminLeadController::class, 'scheduleFollowUp'])->name('follow-up');
            Route::post('{lead}/link-company', [AdminLeadController::class, 'linkCompany'])->name('link-company');
            Route::post('{lead}/setup-package', [AdminLeadController::class, 'updateSetupPackageStatus'])->name('setup-package.update');
        });
    });

    Route::middleware('admin.permission:sales_center')->prefix('sales-center')->name('sales-center.')->group(function () {
        Route::get('/', [SalesCenterController::class, 'plan'])->name('plan');
        Route::get('tools', [SalesCenterController::class, 'tools'])->name('tools');

        Route::middleware('admin.permission:sales_center,manage')->group(function () {
            Route::post('targets', [SalesCenterController::class, 'updateTargets'])->name('targets.update');
            Route::post('restart', [SalesCenterController::class, 'restart'])->name('restart');
        });
    });

    Route::middleware('admin.permission:plans')->group(function () {
        Route::resource('plans', PlanController::class)->only(['index', 'create', 'edit']);
    });
    Route::middleware('admin.permission:plans,manage')->group(function () {
        Route::resource('plans', PlanController::class)->only(['store', 'update', 'destroy']);
    });

    Route::middleware('admin.permission:coupons')->group(function () {
        Route::resource('coupons', CouponController::class)->only(['index', 'create', 'show', 'edit']);
    });
    Route::middleware('admin.permission:coupons,manage')->group(function () {
        Route::resource('coupons', CouponController::class)->only(['store', 'update', 'destroy']);
    });

    Route::middleware('admin.permission:payments')->group(function () {
        Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->name('payments.show');
        Route::get('payments/{payment}/receipt', [PaymentController::class, 'receipt'])->name('payments.receipt');
    });

    // Refunding, retrying, confirming, or fabricating a payment changes real
    // money-record state and a subscription's active/active status — the
    // same re-auth step required for the comparable-blast-radius Company
    // actions above (suspend, change-plan, impersonate).
    Route::middleware(['admin.permission:payments,manage', 'password.confirm.admin'])->group(function () {
        Route::post('payments/manual', [PaymentController::class, 'storeManual'])->name('payments.manual');
        Route::post('payments/{payment}/refund', [PaymentController::class, 'refund'])->name('payments.refund');
        Route::post('payments/{payment}/retry', [PaymentController::class, 'retry'])->name('payments.retry');
        Route::post('payments/{payment}/confirm-bank-transfer', [PaymentController::class, 'confirmBankTransfer'])->name('payments.confirm-bank-transfer');
    });

    Route::middleware('admin.permission:activity')->group(function () {
        Route::get('activity', [ActivityLogController::class, 'index'])->name('activity.index');
    });

    // Managing other admin accounts, admin roles, and platform-wide
    // settings stays super_admin only — never delegable, so a granular
    // admin role can never be used to escalate itself or another account.
    Route::middleware('role:super_admin')->group(function () {
            // Personal to the platform owner (never a company feature).
        Route::prefix('kafeel-payments')->name('kafeel-payments.')->group(function () {
        Route::get('/', [KafeelPaymentController::class, 'index'])->name('index');
        Route::get('create', [KafeelPaymentController::class, 'create'])->name('create');
        Route::post('/', [KafeelPaymentController::class, 'store'])->name('store');
        Route::get('import', [KafeelPaymentController::class, 'importForm'])->name('import.form');
        Route::post('import', [KafeelPaymentController::class, 'import'])->name('import');
        Route::get('{kafeelPayment}/edit', [KafeelPaymentController::class, 'edit'])->name('edit');
        Route::put('{kafeelPayment}', [KafeelPaymentController::class, 'update'])->name('update');
        Route::delete('{kafeelPayment}', [KafeelPaymentController::class, 'destroy'])->name('destroy');
        Route::post('{kafeelPayment}/attachments', [KafeelPaymentController::class, 'storeAttachment'])->name('attachments.store');
        Route::delete('{kafeelPayment}/attachments/{attachment}', [KafeelPaymentController::class, 'destroyAttachment'])->name('attachments.destroy');
        });
        Route::get('admins', [AdminUserController::class, 'index'])->name('admins.index');

        Route::middleware('password.confirm.admin')->group(function () {
            Route::post('admins', [AdminUserController::class, 'store'])->name('admins.store');
            Route::delete('admins/{user}', [AdminUserController::class, 'destroy'])->name('admins.destroy');

            Route::resource('admin-roles', AdminRoleController::class)->only(['store', 'update', 'destroy']);
        });
        Route::get('admin-roles', [AdminRoleController::class, 'index'])->name('admin-roles.index');

        Route::get('settings', [PlatformSettingsController::class, 'edit'])->name('settings.edit');
        Route::post('settings/general', [PlatformSettingsController::class, 'updateGeneral'])->name('settings.general.update');
        Route::post('settings/identity', [PlatformSettingsController::class, 'updateIdentity'])->name('settings.identity.update');
        Route::post('settings/branding', [PlatformSettingsController::class, 'updateBranding'])->name('settings.branding');
        Route::post('settings/signup', [PlatformSettingsController::class, 'updateSignup'])->name('settings.signup.update');
        Route::post('settings/maintenance', [PlatformSettingsController::class, 'updateMaintenance'])->name('settings.maintenance.update');
        Route::post('settings/features', [PlatformSettingsController::class, 'updateFeatures'])->name('settings.features.update');
        // SMTP credentials are the same class of secret as the S3/gateway
        // ones below — same re-auth requirement.
        Route::middleware('password.confirm.admin')->group(function () {
            Route::post('settings/mail', [PlatformSettingsController::class, 'updateMail'])->name('settings.mail.update');
            Route::post('settings/mail/test', [PlatformSettingsController::class, 'testMail'])->name('settings.mail.test');
        });
        // Storage credentials decide where every tenant's uploaded files
        // are written/read — same re-auth requirement as payment gateway
        // secrets above, since a hijacked/left-open admin session
        // shouldn't be able to repoint them without a fresh password.
        Route::middleware('password.confirm.admin')->post('settings/storage', [PlatformSettingsController::class, 'updateStorage'])->name('settings.storage.update');
        // The Wathq API key is the same class of secret as the ones above —
        // same re-auth requirement.
        Route::middleware('password.confirm.admin')->post('settings/integrations', [PlatformSettingsController::class, 'updateIntegrations'])->name('settings.integrations.update');
        Route::post('settings/system/{action}', [PlatformSettingsController::class, 'runSystemAction'])->name('settings.system.run');

        Route::get('settings/payment-gateways', [AdminPaymentGatewaySettingsController::class, 'index'])->name('settings.payment-gateways');
        // Live gateway API/webhook secrets decide where subscription money
        // flows — same re-auth requirement as the payment-mutation routes
        // above.
        Route::middleware('password.confirm.admin')->post('settings/payment-gateways/{provider}', [AdminPaymentGatewaySettingsController::class, 'update'])->name('settings.payment-gateways.update');

        Route::resource('certificates', PlatformDocumentController::class)->only(['index', 'store', 'destroy']);

        // Downloading or deleting a raw database dump is at least as
        // sensitive as the storage/payment-gateway secrets above — same
        // re-auth requirement. Listing and triggering a fresh one stay
        // available without it, same as the other system actions.
        Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
        Route::post('backups/run', [BackupController::class, 'runNow'])->name('backups.run');
        Route::post('backups/retention', [BackupController::class, 'updateRetention'])->name('backups.retention');
        Route::post('backups/dump-paths', [BackupController::class, 'updateDumpPaths'])->name('backups.dump-paths');
        Route::middleware('password.confirm.admin')->group(function () {
            Route::get('backups/{filename}/download', [BackupController::class, 'download'])->name('backups.download');
            Route::delete('backups/{filename}', [BackupController::class, 'destroy'])->name('backups.destroy');
        });

        Route::resource('currencies', CurrencyController::class)->except(['show']);
        Route::resource('partner-types', PartnerTypeController::class)->except(['show']);
        Route::resource('setup-packages', AdminSetupPackageController::class)->except(['show']);

        Route::get('translations', [TranslationController::class, 'index'])->name('translations.index');
        Route::post('translations', [TranslationController::class, 'update'])->name('translations.update');

        Route::prefix('cms')->name('cms.')->group(function () {
            Route::get('/', [CmsController::class, 'index'])->name('pages.index');
            Route::post('pages', [CmsController::class, 'storePage'])->name('pages.store');
            Route::put('pages/{cmsPage:slug}', [CmsController::class, 'updatePage'])->name('pages.update');
            Route::delete('pages/{cmsPage:slug}', [CmsController::class, 'destroyPage'])->name('pages.destroy');
            Route::get('{page}', [CmsController::class, 'show'])->name('pages.show');
            Route::post('{page}/sections', [CmsController::class, 'storeSection'])->name('sections.store');
            Route::get('sections/{section}/edit', [CmsController::class, 'editSection'])->name('sections.edit');
            Route::put('sections/{section}', [CmsController::class, 'updateSection'])->name('sections.update');
            Route::delete('sections/{section}', [CmsController::class, 'destroySection'])->name('sections.destroy');
            Route::post('sections/{section}/move', [CmsController::class, 'moveSection'])->name('sections.move');
        });

        Route::prefix('legal-documents')->name('legal-documents.')->group(function () {
            Route::get('/', [LegalDocumentController::class, 'index'])->name('index');
            Route::get('{legalDocument}/edit', [LegalDocumentController::class, 'edit'])->name('edit');
            Route::put('{legalDocument}', [LegalDocumentController::class, 'update'])->name('update');
        });

        Route::prefix('compliance')->name('compliance.')->group(function () {
            Route::get('/', [ComplianceController::class, 'index'])->name('index');
            Route::post('activities', [ComplianceController::class, 'storeActivity'])->name('activities.store');
            Route::delete('activities/{platformActivity}', [ComplianceController::class, 'destroyActivity'])->name('activities.destroy');
            Route::post('zatca-status', [ComplianceController::class, 'updateZatcaStatus'])->name('zatca-status.update');
        });
    });
});

// A partner (role=partner, company_id null) is neither a tenant company
// user nor a platform admin, so it gets its own minimal route group —
// none of the /app group's company-scoped middleware (company.member,
// company.active, plan limits) applies to it.
Route::prefix('partner')->name('partner.')->middleware(['auth', 'role:partner'])->group(function () {
    Route::get('/', [PartnerDashboardController::class, 'index'])->name('dashboard');
    Route::post('payout-method', [PartnerDashboardController::class, 'updatePayoutMethod'])->name('payout-method.update');
    Route::post('payouts/request', [PartnerDashboardController::class, 'requestPayout'])->name('payouts.request');
});
