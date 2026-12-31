<?php

use App\Domains\Document\DocumentParentTypes;
use App\Http\Controllers\Admin\CommunicationDeliveryController;
use App\Http\Controllers\Admin\CommunicationProviderController;
use App\Http\Controllers\Admin\CommunicationTemplateController;
use App\Http\Controllers\Admin\CompanyEnquiryWebhookController;
use App\Http\Controllers\Admin\CompanyLifecycleController;
use App\Http\Controllers\Admin\Crm\CrmDashboardController;
use App\Http\Controllers\Admin\Crm\CrmLeadAssignmentSettingsController;
use App\Http\Controllers\Admin\Crm\LeadController as CrmLeadController;
use App\Http\Controllers\Admin\Crm\LeadUlipVerificationController;
use App\Http\Controllers\Admin\Crm\SupportTicketController as CrmSupportTicketController;
use App\Http\Controllers\Admin\DirectSubscriptionPaymentController;
use App\Http\Controllers\Admin\GstRateController;
use App\Http\Controllers\Admin\IdentityLifecycleController;
use App\Http\Controllers\Admin\InternalUserController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\OwnershipTransferController;
use App\Http\Controllers\Admin\PaymentGatewayConfigController;
use App\Http\Controllers\Admin\PlatformAuditController;
use App\Http\Controllers\Admin\PlatformBillingProfileController;
use App\Http\Controllers\Admin\RolePermissionController;
use App\Http\Controllers\Admin\SubscriptionCalculatorController;
use App\Http\Controllers\Admin\SubscriptionCatalogueController;
use App\Http\Controllers\Admin\SubscriptionInvoiceController;
use App\Http\Controllers\Admin\SubscriptionPreInvoiceController;
use App\Http\Controllers\Admin\SubscriptionPromoCodeController;
use App\Http\Controllers\Admin\SummaryDashboardController;
use App\Http\Controllers\Admin\Support\PlatformSupportTicketController;
use App\Http\Controllers\Admin\Support\SupportCategoryController;
use App\Http\Controllers\Admin\Support\SupportConfigurationController;
use App\Http\Controllers\Admin\Support\SupportReportController;
use App\Http\Controllers\Admin\Support\SupportTicketAttachmentController as AdminSupportTicketAttachmentController;
use App\Http\Controllers\Admin\TdsRuleController;
use App\Http\Controllers\Admin\Ulip\UlipCatalogueController;
use App\Http\Controllers\Admin\Ulip\UlipLogsController;
use App\Http\Controllers\Admin\Ulip\UlipMcaSearchController;
use App\Http\Controllers\Admin\WhatsAppController as AdminWhatsAppController;
use App\Http\Controllers\Api\EnquiryV1ApiController;
use App\Http\Controllers\Api\GeographyController;
use App\Http\Controllers\Api\GeographyQuickCreateController;
use App\Http\Controllers\Api\PublicLeadController;
use App\Http\Controllers\Api\PublicLeadOnboardingController;
use App\Http\Controllers\Branch\Accounting\AccountingAccountGroupController;
use App\Http\Controllers\Branch\Accounting\AccountingActivationController;
use App\Http\Controllers\Branch\Accounting\AccountingCashBankBookController;
use App\Http\Controllers\Branch\Accounting\AccountingCostCentreController;
use App\Http\Controllers\Branch\Accounting\AccountingFundTransferController;
use App\Http\Controllers\Branch\Accounting\AccountingLedgerController;
use App\Http\Controllers\Branch\Accounting\AccountingLedgerQuickCreateController;
use App\Http\Controllers\Branch\Accounting\AccountingOpeningBalanceController;
use App\Http\Controllers\Branch\Accounting\AccountingOutstandingController;
use App\Http\Controllers\Branch\Accounting\AccountingPeriodController;
use App\Http\Controllers\Branch\Accounting\AccountingReportController;
use App\Http\Controllers\Branch\Accounting\AccountingReportExportController;
use App\Http\Controllers\Branch\Accounting\AccountingVoucherController;
use App\Http\Controllers\Branch\Accounting\AccountingWorkspaceController;
use App\Http\Controllers\Branch\Accounting\TallyExportController;
use App\Http\Controllers\Branch\Accounting\TdsPeriodController;
use App\Http\Controllers\Branch\BankCashAccountController;
use App\Http\Controllers\Branch\BranchSettingsController;
use App\Http\Controllers\Branch\BrokerAdjustmentController;
use App\Http\Controllers\Branch\BrokerDailyPaymentsController;
use App\Http\Controllers\Branch\BrokerDeliveryController;
use App\Http\Controllers\Branch\BrokerInvoiceController;
use App\Http\Controllers\Branch\BrokerReportController;
use App\Http\Controllers\Branch\CatalogueController;
use App\Http\Controllers\Branch\CustomerInvoiceController;
use App\Http\Controllers\Branch\DocumentAttachmentController;
use App\Http\Controllers\Branch\DocumentCommunicationController;
use App\Http\Controllers\Branch\DocumentPdfController;
use App\Http\Controllers\Branch\DriverAdvanceController;
use App\Http\Controllers\Branch\DriverMasterController;
use App\Http\Controllers\Branch\EnquiryController;
use App\Http\Controllers\Branch\ExpenseImportController;
use App\Http\Controllers\Branch\FtlInvoiceController;
use App\Http\Controllers\Branch\GeneralExpenseController;
use App\Http\Controllers\Branch\LinkedBiltyGroupController;
use App\Http\Controllers\Branch\LorryHireController;
use App\Http\Controllers\Branch\LorryHireEditController;
use App\Http\Controllers\Branch\LorryReceiptController;
use App\Http\Controllers\Branch\MastersHubController;
use App\Http\Controllers\Branch\OwnFleetAssets\BatteryController;
use App\Http\Controllers\Branch\OwnFleetAssets\FleetAssetHistoryController;
use App\Http\Controllers\Branch\OwnFleetAssets\FleetAssetReportController;
use App\Http\Controllers\Branch\OwnFleetAssets\FleetStoreController;
use App\Http\Controllers\Branch\OwnFleetAssets\InventoryPurchaseController;
use App\Http\Controllers\Branch\OwnFleetAssets\JobCardController;
use App\Http\Controllers\Branch\OwnFleetAssets\MaintenanceController;
use App\Http\Controllers\Branch\OwnFleetAssets\ServiceScheduleController;
use App\Http\Controllers\Branch\OwnFleetAssets\SparePartController;
use App\Http\Controllers\Branch\OwnFleetAssets\StockAdjustmentController;
use App\Http\Controllers\Branch\OwnFleetAssets\StockRegisterController;
use App\Http\Controllers\Branch\OwnFleetAssets\StockTransferController;
use App\Http\Controllers\Branch\OwnFleetAssets\TyreController;
use App\Http\Controllers\Branch\OwnFleetAssets\VehicleDocumentController;
use App\Http\Controllers\Branch\OwnFleetAssets\WorkshopController;
use App\Http\Controllers\Branch\OwnFleetReportController;
use App\Http\Controllers\Branch\PartloadBiltyController;
use App\Http\Controllers\Branch\PartloadChallanController;
use App\Http\Controllers\Branch\PartloadDeliveryReceiptController;
use App\Http\Controllers\Branch\PartloadInTransitController;
use App\Http\Controllers\Branch\PartloadInwardController;
use App\Http\Controllers\Branch\PartloadLoadingReportController;
use App\Http\Controllers\Branch\PartloadMainChallanController;
use App\Http\Controllers\Branch\PartloadPendingDeliveryController;
use App\Http\Controllers\Branch\PartloadPendingLoadingController;
use App\Http\Controllers\Branch\PartloadReportController;
use App\Http\Controllers\Branch\PartyController;
use App\Http\Controllers\Branch\QuickBiltySearchController;
use App\Http\Controllers\Branch\StationController;
use App\Http\Controllers\Branch\StationeryDocumentPdfController;
use App\Http\Controllers\Branch\SupportTicketAttachmentController as BranchSupportTicketAttachmentController;
use App\Http\Controllers\Branch\SupportTicketController as BranchSupportTicketController;
use App\Http\Controllers\Branch\TransporterBookBalanceController;
use App\Http\Controllers\Branch\TransporterVoucherController;
use App\Http\Controllers\Branch\TripController;
use App\Http\Controllers\Branch\TripTollController;
use App\Http\Controllers\Branch\TyreLayoutController;
use App\Http\Controllers\Branch\VehicleController;
use App\Http\Controllers\Branch\VehicleDriverController;
use App\Http\Controllers\Branch\VehicleFastagController;
use App\Http\Controllers\Branch\VendorExpensePaymentController;
use App\Http\Controllers\Branch\WhatsAppDocumentController;
use App\Http\Controllers\CommunicationCallbackController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EchallanLookupController;
use App\Http\Controllers\EwaybillLookupController;
use App\Http\Controllers\GstinLookupController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LegacyPanelUrlController;
use App\Http\Controllers\NotificationCentreController;
use App\Http\Controllers\Owner\OwnerAuditController;
use App\Http\Controllers\Owner\OwnerBranchesController;
use App\Http\Controllers\Owner\OwnerCommunicationSettingsController;
use App\Http\Controllers\Owner\OwnerCompaniesController;
use App\Http\Controllers\Owner\OwnerDocumentNumberConfigurationController;
use App\Http\Controllers\Owner\OwnerGlobalAuditController;
use App\Http\Controllers\Owner\OwnerGlobalBranchesController;
use App\Http\Controllers\Owner\OwnerGlobalUsersController;
use App\Http\Controllers\Owner\OwnerPrintTemplatesController;
use App\Http\Controllers\Owner\OwnerSettingsController;
use App\Http\Controllers\Owner\OwnerStationeryLayoutsController;
use App\Http\Controllers\Owner\OwnerSubscriptionController;
use App\Http\Controllers\Owner\OwnerSubscriptionsController;
use App\Http\Controllers\Owner\OwnerUsersController;
use App\Http\Controllers\Owner\OwnerWhatsAppController;
use App\Http\Controllers\Owner\SupportTicketAttachmentController as OwnerSupportTicketAttachmentController;
use App\Http\Controllers\Owner\SupportTicketController as OwnerSupportTicketController;
use App\Http\Controllers\SarathiLookupController;
use App\Http\Controllers\TgvahanLookupController;
use App\Http\Controllers\UdyamLookupController;
use App\Http\Controllers\VahanChassisLookupController;
use App\Http\Controllers\VahanLookupController;
use App\Http\Controllers\Webhooks\EnquiryWebhookController;
use App\Http\Controllers\Webhooks\RazorpayWebhookController;
use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use App\Http\Controllers\Workspace\EnterBranchController;
use App\Http\Controllers\Workspace\EnterCompanyController;
use App\Http\Controllers\Workspace\SelectBranchController;
use App\Http\Controllers\Workspace\SelectCompanyController;
use App\Http\Controllers\Workspace\WorkspaceContextController;
use App\Http\Controllers\Workspace\WorkspaceLandingController;
use App\Http\Controllers\Workspace\WorkspaceNoAccessController;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Http\Middleware\LeadOnboardingCors;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::get('/health/ready', [HealthController::class, 'ready'])->name('health.ready');

Route::post('/webhooks/razorpay', RazorpayWebhookController::class)
    ->withoutMiddleware([EnforceWebSessionPolicy::class])
    ->name('webhooks.razorpay');
Route::post('/webhooks/enquiries', EnquiryWebhookController::class)
    ->withoutMiddleware([EnforceWebSessionPolicy::class])
    ->name('webhooks.enquiries');
Route::post('/webhooks/communications/{provider}', [CommunicationCallbackController::class, 'handle'])
    ->withoutMiddleware([EnforceWebSessionPolicy::class])
    ->name('webhooks.communications');
Route::middleware('whatsapp.enabled')
    ->withoutMiddleware([EnforceWebSessionPolicy::class])
    ->group(function (): void {
        Route::get('/api/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
            ->name('webhooks.whatsapp.verify');
        Route::post('/api/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
            ->name('webhooks.whatsapp.receive');
    });
Route::post('/api/v1/enquiries', EnquiryV1ApiController::class)
    ->withoutMiddleware([EnforceWebSessionPolicy::class])
    ->name('api.v1.enquiries.store');

Route::post('/api/v1/public/leads', [PublicLeadController::class, 'store'])
    ->middleware(['website.lead.key', 'throttle:30,1'])
    ->name('api.public.leads.store');

Route::middleware([LeadOnboardingCors::class])->prefix('api/v1/public/onboarding/{token}')->group(function () {
    Route::match(['GET', 'OPTIONS'], '/', [PublicLeadOnboardingController::class, 'show'])
        ->name('api.public.onboarding.show');
    Route::match(['POST', 'OPTIONS'], '/otp/send', [PublicLeadOnboardingController::class, 'sendOtp'])
        ->middleware('throttle:5,1')
        ->name('api.public.onboarding.otp.send');
    Route::match(['POST', 'OPTIONS'], '/otp/verify', [PublicLeadOnboardingController::class, 'verifyOtp'])
        ->middleware('throttle:10,1')
        ->name('api.public.onboarding.otp.verify');
    Route::match(['POST', 'OPTIONS'], '/policy/accept', [PublicLeadOnboardingController::class, 'acceptPolicies'])
        ->middleware('throttle:10,1')
        ->name('api.public.onboarding.policy');
    Route::match(['POST', 'OPTIONS'], '/password', [PublicLeadOnboardingController::class, 'setPassword'])
        ->middleware('throttle:10,1')
        ->name('api.public.onboarding.password');
    Route::match(['POST', 'OPTIONS'], '/complete', [PublicLeadOnboardingController::class, 'complete'])
        ->middleware('throttle:10,1')
        ->name('api.public.onboarding.complete');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // Single dashboard URL — Internal, Owner, or Branch panel from session.
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::get('/notifications', [NotificationCentreController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationCentreController::class, 'markRead'])
        ->name('notifications.mark-read');
    Route::post('/notifications/mark-all-read', [NotificationCentreController::class, 'markAllRead'])
        ->name('notifications.mark-all-read');

    Route::get('/api/geography/states', [GeographyController::class, 'states'])
        ->name('geography.states');
    Route::get('/api/geography/cities', [GeographyController::class, 'cities'])
        ->name('geography.cities');
    Route::post('/api/geography/states', [GeographyQuickCreateController::class, 'storeState'])
        ->middleware('throttle:20,1')
        ->name('geography.states.store');
    Route::post('/api/geography/cities', [GeographyQuickCreateController::class, 'storeCity'])
        ->middleware('throttle:30,1')
        ->name('geography.cities.store');

    // P2-WS-8 Customer workspace — company/branch from route model binding only.
    Route::get('/workspace', WorkspaceLandingController::class)->name('workspace.landing');
    Route::get('/workspace/no-access', WorkspaceNoAccessController::class)->name('workspace.no-access');
    Route::get('/workspace/companies/select', SelectCompanyController::class)->name('workspace.companies.select');
    Route::post('/workspace/companies/{company}/enter', EnterCompanyController::class)->name('workspace.companies.enter');
    Route::get('/workspace/companies/{company}/branches/select', SelectBranchController::class)->name('workspace.branches.select');
    Route::post('/workspace/companies/{company}/branches/{branch}/enter', EnterBranchController::class)
        ->scopeBindings()
        ->name('workspace.branches.enter');

    // Explicit session context switches (CSRF + authorization). IDs never authorize CRUD alone.
    Route::post('/workspace/context/companies/{company}', [WorkspaceContextController::class, 'company'])
        ->name('workspace.context.company');
    Route::post('/workspace/context/companies/{company}/branches/{branch}', [WorkspaceContextController::class, 'branch'])
        ->scopeBindings()
        ->name('workspace.context.branch');
    Route::post('/workspace/context/clear', [WorkspaceContextController::class, 'clear'])
        ->name('workspace.context.clear');
    Route::post('/workspace/context/leave-branch', [WorkspaceContextController::class, 'leaveBranch'])
        ->name('workspace.context.leave-branch');

    // Any active Customer may create a company, including members already in a branch.
    Route::get('/companies/create', [OwnerCompaniesController::class, 'create'])->name('owner.companies.create');
    Route::post('/companies', [OwnerCompaniesController::class, 'store'])->name('owner.companies.store');

    Route::middleware('owner.panel')->group(function () {
        /*
        |--------------------------------------------------------------------------
        | Owner Panel — session has no branch. Route names remain owner.*
        |--------------------------------------------------------------------------
        */
        Route::get('/companies', [OwnerCompaniesController::class, 'index'])->name('owner.companies.index');
        Route::get('/branches', OwnerGlobalBranchesController::class)->name('owner.branches.all');
        // Global Create Branch — explicit Company target via route/query (not WorkspaceSession).
        Route::get('/branches/create', [OwnerBranchesController::class, 'createGlobal'])
            ->name('owner.branches.create.global');
        Route::get('/companies/{company}/branches/create', [OwnerBranchesController::class, 'createForCompany'])
            ->name('owner.companies.branches.create');
        Route::post('/companies/{company}/branches', [OwnerBranchesController::class, 'storeForCompany'])
            ->name('owner.companies.branches.store');
        Route::get('/users', [OwnerGlobalUsersController::class, 'index'])->name('owner.users.all');
        Route::get('/users/create', [OwnerGlobalUsersController::class, 'createGlobal'])->name('owner.users.create.global');
        Route::post('/users', [OwnerGlobalUsersController::class, 'storeGlobal'])->name('owner.users.store.global');
        Route::get('/users/{user}', [OwnerGlobalUsersController::class, 'manage'])->name('owner.users.manage');
        Route::get('/users/{user}/assign-company', [OwnerGlobalUsersController::class, 'assignCompanyForm'])->name('owner.users.assign-company');
        Route::post('/users/{user}/assign-company', [OwnerGlobalUsersController::class, 'storeCompanyAssignment'])->name('owner.users.assign-company.store');
        Route::post('/users/{user}/profile', [OwnerGlobalUsersController::class, 'updateProfile'])->name('owner.users.manage.profile');
        Route::post('/users/{user}/deactivate', [OwnerGlobalUsersController::class, 'deactivateAccount'])->name('owner.users.manage.deactivate');
        Route::post('/users/{user}/reactivate', [OwnerGlobalUsersController::class, 'reactivateAccount'])->name('owner.users.manage.reactivate');
        Route::post('/users/{user}/invalidate-sessions', [OwnerGlobalUsersController::class, 'invalidateSessions'])->name('owner.users.manage.invalidate-sessions');
        Route::get('/subscriptions', [OwnerSubscriptionsController::class, 'index'])->name('owner.subscriptions.index');
        // Simplified single-screen Subscription Purchase / Upgrade / Renewal (explicit Company; never session-dependent).
        Route::get('/subscriptions/purchase', [OwnerSubscriptionController::class, 'purchaseGlobal'])
            ->name('owner.subscription.purchase');
        Route::get('/companies/{company}/subscription/purchase', [OwnerSubscriptionController::class, 'purchaseForCompany'])
            ->name('owner.companies.subscription.purchase');
        Route::post('/companies/{company}/subscription/quote', [OwnerSubscriptionController::class, 'quote'])
            ->name('owner.companies.subscription.quote');
        Route::post('/companies/{company}/subscription/purchase', [OwnerSubscriptionController::class, 'storePurchase'])
            ->name('owner.companies.subscription.store');
        Route::get('/companies/{company}/subscription/checkout/{intent}', [OwnerSubscriptionController::class, 'checkoutIntent'])
            ->name('owner.companies.subscription.checkout');
        Route::post('/companies/{company}/subscription/checkout/{intent}/verify', [OwnerSubscriptionController::class, 'verifyCheckoutIntent'])
            ->name('owner.companies.subscription.checkout.verify');
        Route::get('/audit-logs', [OwnerGlobalAuditController::class, 'index'])->name('owner.audit.all');
        Route::get('/audit-logs/export', [OwnerGlobalAuditController::class, 'export'])->name('owner.audit.export');
        Route::get('/audit-logs/{uuid}', [OwnerGlobalAuditController::class, 'show'])->name('owner.audit.show');

        Route::get('/help/tickets', [OwnerSupportTicketController::class, 'index'])->name('owner.support.tickets.index');
        Route::get('/help/tickets/create', [OwnerSupportTicketController::class, 'create'])->name('owner.support.tickets.create');
        Route::post('/help/tickets', [OwnerSupportTicketController::class, 'store'])->name('owner.support.tickets.store');
        Route::get('/help/tickets/{ticket}', [OwnerSupportTicketController::class, 'show'])->name('owner.support.tickets.show');
        Route::post('/help/tickets/{ticket}/reply', [OwnerSupportTicketController::class, 'reply'])->name('owner.support.tickets.reply');
        Route::get('/help/attachments/{attachment}', [OwnerSupportTicketAttachmentController::class, 'download'])
            ->name('owner.support.attachments.download');

        /*
        |--------------------------------------------------------------------------
        | Owner Panel — explicit company context (no WorkspaceSession company)
        |--------------------------------------------------------------------------
        */
        Route::get('/companies/{company}/settings', [OwnerSettingsController::class, 'show'])
            ->name('owner.companies.settings');
        Route::post('/companies/{company}/settings', [OwnerSettingsController::class, 'update'])
            ->name('owner.companies.settings.update');
        Route::get('/companies/{company}/settings/signature', [OwnerSettingsController::class, 'signature'])
            ->name('owner.companies.settings.signature');
        Route::get('/companies/{company}/settings/logo', [OwnerSettingsController::class, 'logo'])
            ->name('owner.companies.settings.logo');
        Route::get('/companies/{company}/document-number-configuration', [OwnerDocumentNumberConfigurationController::class, 'show'])
            ->name('owner.companies.document-number-configuration');
        Route::post('/companies/{company}/document-number-configuration', [OwnerDocumentNumberConfigurationController::class, 'update'])
            ->name('owner.companies.document-number-configuration.update');
        Route::get('/print-configuration', [OwnerPrintTemplatesController::class, 'index'])
            ->name('owner.print-configuration.index');
        Route::post('/print-configuration', [OwnerPrintTemplatesController::class, 'storeGlobal'])
            ->name('owner.print-configuration.store');
        Route::post('/print-configuration/save-all', [OwnerPrintTemplatesController::class, 'saveAll'])
            ->name('owner.print-configuration.save-all');
        Route::post('/print-configuration/set-all-default', [OwnerPrintTemplatesController::class, 'setAllDefault'])
            ->name('owner.print-configuration.set-all-default');
        Route::post('/print-configuration/reset', [OwnerPrintTemplatesController::class, 'reset'])
            ->name('owner.print-configuration.reset');
        Route::match(['get', 'post'], '/print-configuration/preview', [OwnerPrintTemplatesController::class, 'preview'])
            ->name('owner.print-configuration.preview');
        Route::post('/print-configuration/invoice-terms', [OwnerPrintTemplatesController::class, 'saveInvoiceTerms'])
            ->name('owner.print-configuration.invoice-terms');
        Route::get('/companies/{company}/print-templates', [OwnerPrintTemplatesController::class, 'show'])
            ->name('owner.companies.print-templates');
        Route::post('/companies/{company}/print-templates', [OwnerPrintTemplatesController::class, 'store'])
            ->name('owner.companies.print-templates.store');
        Route::post('/companies/{company}/print-templates/reset', [OwnerPrintTemplatesController::class, 'resetForCompany'])
            ->name('owner.companies.print-templates.reset');

        Route::get('/stationery-layouts', [OwnerStationeryLayoutsController::class, 'index'])
            ->name('owner.stationery-layouts.index');
        Route::get('/companies/{company}/stationery-layouts/create', [OwnerStationeryLayoutsController::class, 'create'])
            ->name('owner.stationery-layouts.create');
        Route::post('/companies/{company}/stationery-layouts', [OwnerStationeryLayoutsController::class, 'store'])
            ->name('owner.stationery-layouts.store');
        Route::post('/companies/{company}/stationery-layouts/import', [OwnerStationeryLayoutsController::class, 'import'])
            ->name('owner.stationery-layouts.import');
        Route::post('/companies/{company}/stationery-layouts/calibration', [OwnerStationeryLayoutsController::class, 'storeCalibration'])
            ->name('owner.stationery-layouts.calibration.store');
        Route::post('/companies/{company}/stationery-layouts/calibration/{calibration}/delete', [OwnerStationeryLayoutsController::class, 'destroyCalibration'])
            ->name('owner.stationery-layouts.calibration.destroy');
        Route::get('/companies/{company}/stationery-layouts/{layout}/edit', [OwnerStationeryLayoutsController::class, 'edit'])
            ->name('owner.stationery-layouts.edit');
        Route::post('/companies/{company}/stationery-layouts/{layout}', [OwnerStationeryLayoutsController::class, 'update'])
            ->name('owner.stationery-layouts.update');
        Route::post('/companies/{company}/stationery-layouts/{layout}/duplicate', [OwnerStationeryLayoutsController::class, 'duplicate'])
            ->name('owner.stationery-layouts.duplicate');
        Route::post('/companies/{company}/stationery-layouts/{layout}/archive', [OwnerStationeryLayoutsController::class, 'archive'])
            ->name('owner.stationery-layouts.archive');
        Route::post('/companies/{company}/stationery-layouts/{layout}/assign-default', [OwnerStationeryLayoutsController::class, 'assignDefault'])
            ->name('owner.stationery-layouts.assign-default');
        Route::get('/companies/{company}/stationery-layouts/{layout}/export', [OwnerStationeryLayoutsController::class, 'export'])
            ->name('owner.stationery-layouts.export');
        Route::post('/companies/{company}/stationery-layouts/{layout}/background', [OwnerStationeryLayoutsController::class, 'uploadBackground'])
            ->name('owner.stationery-layouts.upload-background');
        Route::post('/companies/{company}/stationery-layouts/{layout}/background/clear', [OwnerStationeryLayoutsController::class, 'clearBackground'])
            ->name('owner.stationery-layouts.clear-background');
        Route::get('/companies/{company}/stationery-layouts/{layout}/test-print', [OwnerStationeryLayoutsController::class, 'testPrint'])
            ->name('owner.stationery-layouts.test-print');

        Route::get('/companies/{company}/communication-settings', [OwnerCommunicationSettingsController::class, 'index'])
            ->name('owner.communication-settings.index');
        Route::post('/companies/{company}/communication-settings/preferences', [OwnerCommunicationSettingsController::class, 'savePreferences'])
            ->name('owner.communication-settings.preferences');
        Route::post('/companies/{company}/communication-settings/deliveries/{deliveryRequest}/retry', [OwnerCommunicationSettingsController::class, 'retryDelivery'])
            ->name('owner.communication-settings.deliveries.retry');

        Route::middleware('whatsapp.enabled')->group(function (): void {
            Route::get('/companies/{company}/whatsapp', [OwnerWhatsAppController::class, 'show'])
                ->name('owner.whatsapp.show');
            Route::put('/companies/{company}/whatsapp', [OwnerWhatsAppController::class, 'update'])
                ->name('owner.whatsapp.update');
        });

        Route::get('/companies/{company}/users/{membership}', [OwnerUsersController::class, 'show'])
            ->name('owner.companies.users.show');
        Route::post('/companies/{company}/users/{membership}/deactivate', [OwnerUsersController::class, 'deactivateMembership'])
            ->name('owner.companies.users.deactivate');
        Route::post('/companies/{company}/users/{membership}/branches/{branch}/assign', [OwnerUsersController::class, 'assignBranch'])
            ->name('owner.companies.users.assign-branch');
        Route::post('/companies/{company}/users/{membership}/branches/{branch}/roles', [OwnerUsersController::class, 'assignRole'])
            ->name('owner.companies.users.assign-role');
        Route::post('/companies/{company}/users/roles/{roleAssignment}/revoke', [OwnerUsersController::class, 'revokeRole'])
            ->name('owner.companies.users.roles.revoke');

        Route::get('/companies/{company}/branches', [OwnerBranchesController::class, 'index'])
            ->name('owner.companies.branches.index');
        Route::get('/companies/{company}/branches/{branch}', [OwnerBranchesController::class, 'show'])
            ->name('owner.companies.branches.show');
        Route::get('/companies/{company}/branches/{branch}/logo', [OwnerBranchesController::class, 'logo'])
            ->name('owner.companies.branches.logo');
        Route::post('/companies/{company}/branches/{branch}', [OwnerBranchesController::class, 'update'])
            ->name('owner.companies.branches.update');
        Route::post('/companies/{company}/branches/{branch}/deactivate', [OwnerBranchesController::class, 'deactivate'])
            ->name('owner.companies.branches.deactivate');
        Route::post('/companies/{company}/branches/{branch}/reactivate', [OwnerBranchesController::class, 'reactivate'])
            ->name('owner.companies.branches.reactivate');

        Route::get('/companies/{company}/subscription', [OwnerSubscriptionController::class, 'overview'])
            ->name('owner.companies.subscription');
        Route::get('/companies/{company}/subscription/credits', [OwnerSubscriptionController::class, 'credits'])
            ->name('owner.companies.subscription.credits');
        Route::get('/companies/{company}/subscription/payments', [OwnerSubscriptionController::class, 'payments'])
            ->name('owner.companies.subscription.payments');
        Route::get('/companies/{company}/subscription/invoices', [OwnerSubscriptionController::class, 'invoices'])
            ->name('owner.companies.subscription.invoices');
        Route::get('/companies/{company}/subscription/invoices/{invoice}', [OwnerSubscriptionController::class, 'invoiceShow'])
            ->name('owner.companies.subscription.invoices.show');
        Route::get('/companies/{company}/subscription/invoices/{invoice}/download', [OwnerSubscriptionController::class, 'invoiceDownload'])
            ->name('owner.companies.subscription.invoices.download');
        Route::post('/companies/{company}/subscription/invoices/{invoice}/email', [OwnerSubscriptionController::class, 'invoiceEmail'])
            ->name('owner.companies.subscription.invoices.email');
        Route::post('/companies/{company}/subscription/cancel', [OwnerSubscriptionController::class, 'requestCancellation'])
            ->name('owner.companies.subscription.cancel');
        Route::post('/companies/{company}/subscription/cancel/withdraw', [OwnerSubscriptionController::class, 'withdrawCancellation'])
            ->name('owner.companies.subscription.cancel.withdraw');
        Route::get('/companies/{company}/subscription/checkout/{subscription}', [OwnerSubscriptionController::class, 'checkout'])
            ->name('owner.companies.subscription.legacy-checkout');
        Route::post('/companies/{company}/subscription/checkout/{subscription}/verify', [OwnerSubscriptionController::class, 'verifyCheckout'])
            ->name('owner.companies.subscription.legacy-checkout.verify');
        Route::post('/companies/{company}/subscription/renew', [OwnerSubscriptionController::class, 'renew'])
            ->name('owner.companies.subscription.renew');

        Route::get('/companies/{company}/audit', OwnerAuditController::class)
            ->name('owner.companies.audit');

        // Legacy session-scoped Owner route names now resolve to explicit Owner Panel lists.
        Route::redirect('/legacy/owner/settings', '/companies')->name('owner.settings');
        Route::post('/legacy/owner/settings', fn () => redirect('/companies'))->name('owner.settings.update');
        Route::get('/legacy/owner/signature', fn () => redirect('/companies'))->name('owner.settings.signature');
        Route::get('/legacy/owner/logo', fn () => redirect('/companies'))->name('owner.settings.logo');
        Route::get('/legacy/owner/audit', fn () => redirect('/audit-logs'))->name('owner.audit');
        Route::get('/legacy/owner/branches', fn () => redirect('/branches'))->name('owner.branches');
        Route::get('/legacy/owner/branches/create', fn () => redirect('/branches/create'))->name('owner.branches.create');
        Route::post('/legacy/owner/branches', fn () => redirect('/branches'))->name('owner.branches.store');
        Route::get('/legacy/owner/branches/{branch}', fn () => redirect('/branches'))->name('owner.branches.show');
        Route::get('/legacy/owner/branches/{branch}/logo', fn () => redirect('/branches'))->name('owner.branches.logo');
        Route::post('/legacy/owner/branches/{branch}', fn () => redirect('/branches'))->name('owner.branches.update');
        Route::post('/legacy/owner/branches/{branch}/deactivate', fn () => redirect('/branches'))->name('owner.branches.deactivate');
        Route::get('/legacy/owner/users', fn () => redirect('/users'))->name('owner.users');
        Route::get('/legacy/owner/users/{membership}', fn () => redirect('/users'))->name('owner.users.show');
        Route::post('/legacy/owner/users/{membership}/deactivate', fn () => redirect('/users'))->name('owner.users.deactivate');
        Route::post('/legacy/owner/users/{membership}/branches/{branch}/assign', fn () => redirect('/users'))->name('owner.users.assign-branch');
        Route::post('/legacy/owner/users/{membership}/branches/{branch}/roles', fn () => redirect('/users'))->name('owner.users.assign-role');
        Route::post('/legacy/owner/users/roles/{roleAssignment}/revoke', fn () => redirect('/users'))->name('owner.users.roles.revoke');
        Route::get('/subscriptions/legacy', fn () => redirect('/subscriptions'))->name('owner.subscription');
        Route::get('/subscriptions/legacy/credits', fn () => redirect('/subscriptions'))->name('owner.subscription.credits');
        Route::get('/subscriptions/legacy/payments', fn () => redirect('/subscriptions'))->name('owner.subscription.payments');
        Route::get('/subscriptions/legacy/invoices', fn () => redirect('/subscriptions'))->name('owner.subscription.invoices');
        Route::get('/subscriptions/legacy/invoices/{invoice}', fn () => redirect('/subscriptions'))->name('owner.subscription.invoices.show');
        Route::get('/subscriptions/legacy/invoices/{invoice}/download', fn () => redirect('/subscriptions'))->name('owner.subscription.invoices.download');
        Route::post('/subscriptions/legacy/invoices/{invoice}/email', fn () => redirect('/subscriptions'))->name('owner.subscription.invoices.email');
        Route::post('/subscriptions/legacy/cancel', fn () => redirect('/subscriptions'))->name('owner.subscription.cancel');
        Route::post('/subscriptions/legacy/cancel/withdraw', fn () => redirect('/subscriptions'))->name('owner.subscription.cancel.withdraw');
        Route::get('/subscriptions/legacy/checkout/{subscription}', fn () => redirect('/subscriptions'))->name('owner.subscription.checkout');
        Route::post('/subscriptions/legacy/checkout/{subscription}/verify', fn () => redirect('/subscriptions'))->name('owner.subscription.checkout.verify');
        Route::post('/subscriptions/legacy/renew', fn () => redirect('/subscriptions'))->name('owner.subscription.renew');

    });

    Route::post('/gstin-lookup', GstinLookupController::class)
        ->middleware(['ulip.enabled:gstin_lookup', 'throttle:30,1'])
        ->name('gstin.lookup');
    Route::post('/ewaybill-lookup', EwaybillLookupController::class)
        ->middleware(['ulip.enabled:ewaybill_lookup', 'throttle:30,1'])
        ->name('ewaybill.lookup');
    Route::post('/sarathi-lookup', SarathiLookupController::class)
        ->middleware(['ulip.enabled:sarathi_lookup', 'throttle:30,1'])
        ->name('sarathi.lookup');
    Route::post('/udyam-lookup', UdyamLookupController::class)
        ->middleware(['ulip.enabled:udyam_lookup', 'throttle:30,1'])
        ->name('udyam.lookup');
    Route::post('/echallan-lookup', EchallanLookupController::class)
        ->middleware(['ulip.enabled:echallan_lookup', 'throttle:30,1'])
        ->name('echallan.lookup');
    Route::post('/vahan-lookup', VahanLookupController::class)
        ->middleware(['ulip.enabled:vahan_lookup', 'throttle:30,1'])
        ->name('vahan.lookup');
    Route::post('/vahan-chassis-lookup', VahanChassisLookupController::class)
        ->middleware(['ulip.enabled:vahan_chassis_lookup', 'throttle:30,1'])
        ->name('vahan.chassis-lookup');
    Route::post('/tgvahan-lookup', TgvahanLookupController::class)
        ->middleware(['ulip.enabled:tgvahan_lookup', 'throttle:30,1'])
        ->name('tgvahan.lookup');

    /*
    |--------------------------------------------------------------------------
    | Operations Panel — session company/branch; clean URLs (no /branch prefix)
    |--------------------------------------------------------------------------
    */
    Route::get('/operations', fn () => redirect()->route('dashboard'))->name('branch.dashboard');

    Route::middleware(['branch.workspace', 'branch.new-operations'])->group(function () {
        Route::get('/settings/branch', BranchSettingsController::class)->name('branch.settings');
        Route::get('/company/logo', [BranchSettingsController::class, 'logo'])->name('branch.company.logo');
        Route::get('/company/signature', [BranchSettingsController::class, 'signature'])->name('branch.company.signature');
        Route::get('/print/{subjectType}/{subjectId}/pdf', DocumentPdfController::class)->name('branch.documents.pdf');
        Route::get('/print/{subjectType}/{subjectId}/stationery-pdf', StationeryDocumentPdfController::class)
            ->name('branch.documents.stationery-pdf');
        Route::post('/communications/share', [DocumentCommunicationController::class, 'share'])->name('branch.communications.share');
        Route::post('/communications/consent', [DocumentCommunicationController::class, 'recordConsent'])->name('branch.communications.consent');
        Route::post('/communications/{deliveryRequest}/retry', [DocumentCommunicationController::class, 'retry'])->name('branch.communications.retry');
        Route::middleware('whatsapp.enabled')->prefix('whatsapp')->name('branch.whatsapp.')->group(function (): void {
            Route::get('/documents/{subjectType}/{subjectId}', [WhatsAppDocumentController::class, 'prepare'])
                ->whereUuid('subjectId')
                ->name('documents.prepare');
            Route::post('/documents/{subjectType}/{subjectId}', [WhatsAppDocumentController::class, 'send'])
                ->whereUuid('subjectId')
                ->middleware('throttle:20,1')
                ->name('documents.send');
            Route::post('/parties/{party}/consent', [WhatsAppDocumentController::class, 'recordConsent'])->name('consent.store');
            Route::delete('/parties/{party}/consent', [WhatsAppDocumentController::class, 'withdrawConsent'])->name('consent.destroy');
        });

        Route::middleware('company.capability:platform.support')->group(function () {
            Route::get('/support/tickets', [BranchSupportTicketController::class, 'index'])->name('branch.support.tickets.index');
            Route::get('/support/tickets/create', [BranchSupportTicketController::class, 'create'])->name('branch.support.tickets.create');
            Route::post('/support/tickets', [BranchSupportTicketController::class, 'store'])->name('branch.support.tickets.store');
            Route::get('/support/tickets/{ticket}', [BranchSupportTicketController::class, 'show'])->name('branch.support.tickets.show');
            Route::post('/support/tickets/{ticket}/reply', [BranchSupportTicketController::class, 'reply'])->name('branch.support.tickets.reply');
            Route::get('/support/attachments/{attachment}', [BranchSupportTicketAttachmentController::class, 'download'])
                ->name('branch.support.attachments.download');
        });

        Route::middleware('company.capability:enquiries')->group(function () {
            Route::get('/enquiries', [EnquiryController::class, 'index'])->name('branch.enquiries.index');
            Route::get('/enquiries/create', [EnquiryController::class, 'create'])->name('branch.enquiries.create');
            Route::get('/enquiries/transporters', [EnquiryController::class, 'transporters'])->name('branch.enquiries.transporters');
            Route::post('/enquiries', [EnquiryController::class, 'store'])->name('branch.enquiries.store');
            Route::get('/enquiries/{enquiry}', [EnquiryController::class, 'show'])->name('branch.enquiries.show');
            Route::patch('/enquiries/{enquiry}', [EnquiryController::class, 'update'])->name('branch.enquiries.update');
            Route::post('/enquiries/{enquiry}/link-customer', [EnquiryController::class, 'linkCustomer'])->name('branch.enquiries.link-customer');
            Route::post('/enquiries/{enquiry}/status', [EnquiryController::class, 'changeStatus'])->name('branch.enquiries.status');
            Route::post('/enquiries/{enquiry}/assign', [EnquiryController::class, 'assign'])->name('branch.enquiries.assign');
            Route::post('/enquiries/{enquiry}/follow-ups', [EnquiryController::class, 'storeFollowUp'])->name('branch.enquiries.follow-ups.store');
            Route::post('/enquiries/{enquiry}/follow-ups/{followUp}/complete', [EnquiryController::class, 'completeFollowUp'])->name('branch.enquiries.follow-ups.complete');
            Route::get('/enquiries/{enquiry}/request-quotations', [EnquiryController::class, 'createQuotationRequest'])->name('branch.enquiries.quotation-requests.create');
            Route::post('/enquiries/{enquiry}/quotation-requests', [EnquiryController::class, 'storeQuotationRequests'])->name('branch.enquiries.quotation-requests.store');
            Route::post('/enquiries/{enquiry}/quotation-requests/{link}/resend', [EnquiryController::class, 'resendQuotationRequest'])->name('branch.enquiries.quotation-requests.resend');
            Route::post('/enquiries/{enquiry}/quotations', [EnquiryController::class, 'storeQuotation'])->name('branch.enquiries.quotations.store');
            Route::patch('/enquiries/{enquiry}/quotations/{quotation}', [EnquiryController::class, 'updateQuotation'])->name('branch.enquiries.quotations.update');
            Route::post('/enquiries/{enquiry}/quotations/{quotation}/select', [EnquiryController::class, 'selectQuotation'])->name('branch.enquiries.quotations.select');
            Route::post('/enquiries/{enquiry}/quotations/{quotation}/finalize', [EnquiryController::class, 'finalizeTransporter'])->name('branch.enquiries.quotations.finalize');
            Route::post('/enquiries/{enquiry}/quotations/{quotation}/change-transporter', [EnquiryController::class, 'changeFinalizedTransporter'])->name('branch.enquiries.quotations.change-transporter');
            Route::post('/enquiries/{enquiry}/quotation-broadcasts', [EnquiryController::class, 'storeQuotationBroadcast'])->name('branch.enquiries.quotation-broadcasts.store');
            Route::patch('/enquiries/{enquiry}/booking-details', [EnquiryController::class, 'saveBookingDetails'])->name('branch.enquiries.booking-details.update');
            Route::post('/enquiries/{enquiry}/pending-details-requests', [EnquiryController::class, 'requestPendingDetails'])->name('branch.enquiries.pending-details-requests.store');
            Route::get('/enquiries/{enquiry}/conversion-preview', [EnquiryController::class, 'conversionPreview'])->name('branch.enquiries.conversion-preview');
            Route::post('/enquiries/{enquiry}/convert', [EnquiryController::class, 'convert'])->name('branch.enquiries.convert');
        });

        Route::get('/trips/archived', [TripController::class, 'archivedIndex'])->name('branch.trips.archived');

        Route::middleware('company.capability:lr.unified+partload.lr')->group(function () {
            Route::get('/quick-bilty-search', [QuickBiltySearchController::class, 'index'])->name('branch.quick-bilty-search.index');
            Route::get('/quick-bilty-search/results', [QuickBiltySearchController::class, 'results'])->name('branch.quick-bilty-search.results');
            Route::get('/quick-bilty-search/{lorryReceipt}', [QuickBiltySearchController::class, 'show'])->name('branch.quick-bilty-search.show');
        });

        Route::middleware('company.capability:lr.unified')->group(function () {
            Route::get('/lorry-receipts', [LorryReceiptController::class, 'index'])->name('branch.lorry-receipts.index');
            Route::get('/lorry-receipts/create', [LorryReceiptController::class, 'create'])->name('branch.lorry-receipts.create');
            Route::post('/lorry-receipts', [LorryReceiptController::class, 'store'])->name('branch.lorry-receipts.store');
            Route::get('/lorry-receipts/archived/{lorryReceipt}', [LorryReceiptController::class, 'archivedShow'])->name('branch.lorry-receipts.archived.show');
            Route::get('/lorry-receipts/{lorryReceipt}', [LorryReceiptController::class, 'show'])->name('branch.lorry-receipts.show');
            Route::get('/lorry-receipts/{lorryReceipt}/edit', [LorryReceiptController::class, 'edit'])->name('branch.lorry-receipts.edit');
            Route::patch('/lorry-receipts/{lorryReceipt}', [LorryReceiptController::class, 'update'])->name('branch.lorry-receipts.update');
            Route::delete('/lorry-receipts/{lorryReceipt}', [LorryReceiptController::class, 'destroy'])->name('branch.lorry-receipts.destroy');
            Route::post('/lorry-receipts/{lorryReceipt}/change-status', [LorryReceiptController::class, 'changeStatus'])->name('branch.lorry-receipts.change-status');
            Route::post('/lorry-receipts/{lorryReceipt}/cancel', [LorryReceiptController::class, 'cancel'])->name('branch.lorry-receipts.cancel');
            Route::get('/lorry-receipts/{lorryReceipt}/print', [LorryReceiptController::class, 'print'])->name('branch.lorry-receipts.print');
        });

        Route::middleware('company.capability:ownfleet.trips')->group(function () {
            // Compatibility redirect only — OwnFleet Trip creation is embedded atomically inside Bilty creation.
            Route::get('/lorry-receipts/{lorryReceipt}/create-trip', [TripController::class, 'createFromLorryReceipt'])->name('branch.trips.create-from-lr');
        });

        Route::middleware('company.capability:broker.lorry_hire')->group(function () {
            Route::get('/lorry-receipts/{lorryReceipt}/create-lorry-hire', [LorryHireController::class, 'createFromLorryReceipt'])->name('branch.broker.lorry-hires.create-from-lr');
            Route::post('/lorry-receipts/{lorryReceipt}/lorry-hires', [LorryHireController::class, 'storeFromLorryReceipt'])->name('branch.broker.lorry-hires.store-from-lr');
        });

        Route::middleware('company.capability:broker.lr')->group(function () {
            Route::get('/broker/reports', [BrokerReportController::class, 'index'])->name('branch.broker.reports.index');
            Route::get('/broker/reports/export', [BrokerReportController::class, 'export'])->name('branch.broker.reports.export');
            Route::get('/broker/reports/lr-copy-export', [BrokerReportController::class, 'lrCopyExport'])->name('branch.broker.reports.lr-copy-export');
            Route::get('/broker/reports/memo-copy-print', [BrokerReportController::class, 'memoCopyPrint'])->name('branch.broker.reports.memo-copy-print');
        });

        Route::middleware('company.capability:broker.lorry_hire')->group(function () {
            Route::get('/broker/lorry-hires', [LorryHireController::class, 'index'])->name('branch.broker.lorry-hires.index');
            Route::get('/broker/lorry-hires/{lorryHire}/print', [LorryHireController::class, 'print'])->name('branch.broker.lorry-hires.print');
            Route::get('/broker/lorry-hires/{lorryHire}/memo-print', [LorryHireController::class, 'printMemo'])->name('branch.broker.lorry-hires.memo-print');
            Route::get('/broker/lorry-hires/{lorryHire}', [LorryHireController::class, 'show'])->name('branch.broker.lorry-hires.show');
            Route::get('/broker/lorry-hires/{lorryHire}/edit', [LorryHireEditController::class, 'edit'])->name('branch.broker.lorry-hires.edit');
            Route::post('/broker/lorry-hires/{lorryHire}/revision-preview', [LorryHireEditController::class, 'preview'])->name('branch.broker.lorry-hires.revision-preview');
            Route::put('/broker/lorry-hires/{lorryHire}', [LorryHireEditController::class, 'update'])->name('branch.broker.lorry-hires.update');
            Route::post('/broker/lorry-hires/{lorryHire}/cancel', [LorryHireController::class, 'cancel'])->name('branch.broker.lorry-hires.cancel');
            Route::post('/broker/lorry-hires/{lorryHire}/memo-number', [LorryHireController::class, 'updateMemoNumber'])->name('branch.broker.lorry-hires.memo-update');
            Route::get('/broker/lorry-hires/{lorryHire}/adjustments', [BrokerAdjustmentController::class, 'index'])->name('branch.broker.lorry-hires.adjustments.index');
            Route::post('/broker/lorry-hires/{lorryHire}/adjustments', [BrokerAdjustmentController::class, 'store'])->name('branch.broker.lorry-hires.adjustments.store');
        });

        Route::middleware('company.capability:broker.deliveries')->group(function () {
            Route::get('/broker/deliveries', [BrokerDeliveryController::class, 'index'])->name('branch.broker.deliveries.index');
            Route::get('/broker/deliveries/memo-context', [BrokerDeliveryController::class, 'memoContext'])->name('branch.broker.deliveries.memo-context');
            Route::post('/broker/deliveries/memo', [BrokerDeliveryController::class, 'assignMemo'])->name('branch.broker.deliveries.memo');
            Route::post('/broker/deliveries/{lorryReceipt}/complete', [BrokerDeliveryController::class, 'complete'])->name('branch.broker.deliveries.complete');
            Route::post('/broker/deliveries/{brokerDelivery}/pod', [BrokerDeliveryController::class, 'attachPod'])->name('branch.broker.deliveries.pod');
        });

        Route::middleware('company.capability:broker.vouchers')->group(function () {
            Route::get('/broker/vouchers', [TransporterVoucherController::class, 'index'])->name('branch.broker.vouchers.index');
            Route::get('/broker/vouchers/export-payout', [TransporterVoucherController::class, 'exportPayout'])->name('branch.broker.vouchers.export-payout');
            Route::get('/broker/vouchers/payment-context', [TransporterVoucherController::class, 'paymentContext'])->name('branch.broker.vouchers.payment-context');
            Route::post('/broker/vouchers', [TransporterVoucherController::class, 'store'])->name('branch.broker.vouchers.store');
            Route::get('/broker/vouchers/{voucher}/print', [TransporterVoucherController::class, 'print'])->name('branch.broker.vouchers.print');
            Route::get('/broker/vouchers/{voucher}/edit', [TransporterVoucherController::class, 'edit'])->name('branch.broker.vouchers.edit');
            Route::match(['put', 'patch'], '/broker/vouchers/{voucher}', [TransporterVoucherController::class, 'update'])->name('branch.broker.vouchers.update');
            Route::get('/broker/vouchers/{voucher}', [TransporterVoucherController::class, 'show'])->name('branch.broker.vouchers.show');
            Route::post('/broker/vouchers/{voucher}/status', [TransporterVoucherController::class, 'updateStatus'])->name('branch.broker.vouchers.status');
        });

        Route::middleware('company.capability:broker.daily_payments')->group(function () {
            Route::get('/broker/daily-payments', [BrokerDailyPaymentsController::class, 'index'])->name('branch.broker.daily-payments.index');
            Route::post('/broker/daily-payments/bulk-status', [BrokerDailyPaymentsController::class, 'bulkStatus'])->name('branch.broker.daily-payments.bulk-status');
        });

        Route::middleware('company.capability:broker.book_balance')->group(function () {
            Route::get('/broker/transporter-balances', [TransporterBookBalanceController::class, 'index'])->name('branch.broker.transporter-balances.index');
            Route::get('/broker/transporter-balances/context', [TransporterBookBalanceController::class, 'context'])->name('branch.broker.transporter-balances.context');
            Route::post('/broker/transporter-balances', [TransporterBookBalanceController::class, 'store'])
                ->middleware('company.capability:broker.book_balance,mutate')
                ->name('branch.broker.transporter-balances.store');
        });

        Route::middleware('company.capability:broker.invoices')->group(function () {
            Route::get('/broker/invoices', [BrokerInvoiceController::class, 'index'])->name('branch.broker.invoices.index');
            Route::get('/broker/invoices/archived/{brokerInvoice}', [BrokerInvoiceController::class, 'archivedShow'])->name('branch.broker.invoices.archived.show');
            Route::get('/broker/invoices/create', [BrokerInvoiceController::class, 'create'])->name('branch.broker.invoices.create');
            Route::get('/broker/custom-invoices/create', [BrokerInvoiceController::class, 'createCustom'])->name('branch.broker.custom-invoices.create');
            Route::get('/broker/custom-invoices/lr-by-number', [BrokerInvoiceController::class, 'lrByNumber'])->name('branch.broker.custom-invoices.lr-by-number');
            Route::post('/broker/custom-invoices', [BrokerInvoiceController::class, 'storeCustom'])->name('branch.broker.custom-invoices.store');
        });

        // Unified FTL BrokerInvoice settlement (OwnFleet and/or Broker source workflows).
        Route::middleware('company.capability:broker.invoices+customer_invoices')->group(function () {
            Route::get('/broker/invoices/{brokerInvoice}', [BrokerInvoiceController::class, 'show'])->name('branch.broker.invoices.show');
            Route::get('/broker/invoices/{brokerInvoice}/edit', [BrokerInvoiceController::class, 'edit'])->name('branch.broker.invoices.edit');
            Route::match(['put', 'patch'], '/broker/invoices/{brokerInvoice}', [BrokerInvoiceController::class, 'update'])->name('branch.broker.invoices.update');
            Route::delete('/broker/invoices/{brokerInvoice}', [BrokerInvoiceController::class, 'destroy'])->name('branch.broker.invoices.destroy');
            Route::get('/broker/invoices/{brokerInvoice}/print', [BrokerInvoiceController::class, 'print'])->name('branch.broker.invoices.print');
            Route::post('/broker/invoices/{brokerInvoice}/cancel', [BrokerInvoiceController::class, 'cancel'])->name('branch.broker.invoices.cancel');
            Route::post('/broker/invoices/{brokerInvoice}/payments', [BrokerInvoiceController::class, 'storePayment'])->name('branch.broker.invoices.payments.store');
            Route::post('/broker/invoices/{brokerInvoice}/payments/{payment}/reverse', [BrokerInvoiceController::class, 'reversePayment'])->name('branch.broker.invoices.payments.reverse');
            Route::get('/broker/invoices/{brokerInvoice}/payments/{payment}/print', [BrokerInvoiceController::class, 'printPaymentReceipt'])->name('branch.broker.invoices.payments.print');
        });

        Route::middleware('company.capability:broker.linked_bilties')->group(function () {
            Route::get('/broker/linked-bilties', [LinkedBiltyGroupController::class, 'index'])->name('branch.broker.linked-bilties.index');
            Route::get('/broker/linked-bilties/create', [LinkedBiltyGroupController::class, 'create'])->name('branch.broker.linked-bilties.create');
            Route::post('/broker/linked-bilties', [LinkedBiltyGroupController::class, 'store'])->name('branch.broker.linked-bilties.store');
            Route::get('/broker/linked-bilties/{linkedBiltyGroup}', [LinkedBiltyGroupController::class, 'show'])->name('branch.broker.linked-bilties.show');
            Route::get('/broker/linked-bilties/{linkedBiltyGroup}/edit', [LinkedBiltyGroupController::class, 'edit'])->name('branch.broker.linked-bilties.edit');
            Route::put('/broker/linked-bilties/{linkedBiltyGroup}', [LinkedBiltyGroupController::class, 'update'])->name('branch.broker.linked-bilties.update');
            Route::get('/broker/linked-bilties/{linkedBiltyGroup}/pay/context', [LinkedBiltyGroupController::class, 'payContext'])->name('branch.broker.linked-bilties.pay.context');
            Route::post('/broker/linked-bilties/{linkedBiltyGroup}/pay/preview', [LinkedBiltyGroupController::class, 'payPreview'])->name('branch.broker.linked-bilties.pay.preview');
            Route::post('/broker/linked-bilties/{linkedBiltyGroup}/pay', [LinkedBiltyGroupController::class, 'payStore'])->name('branch.broker.linked-bilties.pay.store');
            Route::post('/broker/linked-bilties/{linkedBiltyGroup}/payments/{linkedBiltyGroupPayment}/status', [LinkedBiltyGroupController::class, 'paymentStatus'])->name('branch.broker.linked-bilties.payments.status');
        });

        Route::middleware('company.capability:partload.lr')->group(function () {
            Route::get('/partload/bilties', [PartloadBiltyController::class, 'index'])->name('branch.partload.bilties.index');
            Route::get('/partload/bilties/create', [PartloadBiltyController::class, 'create'])->name('branch.partload.bilties.create');
            Route::post('/partload/bilties', [PartloadBiltyController::class, 'store'])->name('branch.partload.bilties.store');
            Route::get('/partload/bilties/archived/{lorryReceipt}', [PartloadBiltyController::class, 'archivedShow'])->name('branch.partload.bilties.archived.show');
            Route::get('/partload/bilties/{lorryReceipt}', [PartloadBiltyController::class, 'show'])->name('branch.partload.bilties.show');
            Route::get('/partload/bilties/{lorryReceipt}/edit', [PartloadBiltyController::class, 'edit'])->name('branch.partload.bilties.edit');
            Route::patch('/partload/bilties/{lorryReceipt}', [PartloadBiltyController::class, 'update'])->name('branch.partload.bilties.update');
            Route::delete('/partload/bilties/{lorryReceipt}', [PartloadBiltyController::class, 'destroy'])->name('branch.partload.bilties.destroy');
            Route::post('/partload/bilties/{lorryReceipt}/cancel', [PartloadBiltyController::class, 'cancel'])->name('branch.partload.bilties.cancel');
            Route::get('/partload/bilties/{lorryReceipt}/print', [PartloadBiltyController::class, 'print'])->name('branch.partload.bilties.print');
            Route::get('/partload/reports', [PartloadReportController::class, 'index'])->name('branch.partload.reports.index');
            Route::get('/partload/reports/export', [PartloadReportController::class, 'export'])->name('branch.partload.reports.export');
        });

        Route::middleware('company.capability:partload.challans')->group(function () {
            Route::get('/partload/challans', [PartloadChallanController::class, 'index'])->name('branch.partload.challans.index');
            Route::get('/partload/challans/create', [PartloadChallanController::class, 'create'])->name('branch.partload.challans.create');
            Route::post('/partload/challans', [PartloadChallanController::class, 'store'])->name('branch.partload.challans.store');
            Route::get('/partload/challans/{partloadChallan}/edit', [PartloadChallanController::class, 'edit'])->name('branch.partload.challans.edit');
            Route::match(['put', 'patch'], '/partload/challans/{partloadChallan}', [PartloadChallanController::class, 'update'])->name('branch.partload.challans.update');
            Route::get('/partload/challans/{partloadChallan}/print', [PartloadChallanController::class, 'print'])->name('branch.partload.challans.print');
            Route::get('/partload/challans/{partloadChallan}', [PartloadChallanController::class, 'show'])->name('branch.partload.challans.show');
            Route::post('/partload/challans/{partloadChallan}/dispatch', [PartloadChallanController::class, 'dispatch'])->name('branch.partload.challans.dispatch');
            Route::post('/partload/challans/{partloadChallan}/cancel', [PartloadChallanController::class, 'cancel'])->name('branch.partload.challans.cancel');
        });

        Route::middleware('company.capability:partload.pending_loading')->group(function () {
            Route::get('/partload/pending-loading', [PartloadPendingLoadingController::class, 'index'])->name('branch.partload.pending-loading.index');
            Route::get('/partload/loading-reports/create', [PartloadLoadingReportController::class, 'create'])->name('branch.partload.loading-reports.create');
            Route::post('/partload/loading-reports/print', [PartloadLoadingReportController::class, 'print'])->name('branch.partload.loading-reports.print');
        });
        Route::middleware('company.capability:partload.in_transit')->group(function () {
            Route::get('/partload/in-transit', [PartloadInTransitController::class, 'index'])->name('branch.partload.in-transit.index');
        });
        Route::middleware('company.capability:partload.pending_delivery')->group(function () {
            Route::get('/partload/pending-delivery', [PartloadPendingDeliveryController::class, 'index'])->name('branch.partload.pending-delivery.index');
        });

        Route::middleware('company.capability:partload.main_challans')->group(function () {
            Route::get('/partload/main-challans', [PartloadMainChallanController::class, 'index'])->name('branch.partload.main-challans.index');
            Route::get('/partload/main-challans/create', [PartloadMainChallanController::class, 'create'])->name('branch.partload.main-challans.create');
            Route::post('/partload/main-challans', [PartloadMainChallanController::class, 'store'])->name('branch.partload.main-challans.store');
            Route::get('/partload/main-challans/{partloadMainChallan}/edit', [PartloadMainChallanController::class, 'edit'])->name('branch.partload.main-challans.edit');
            Route::match(['put', 'patch'], '/partload/main-challans/{partloadMainChallan}', [PartloadMainChallanController::class, 'update'])->name('branch.partload.main-challans.update');
            Route::get('/partload/main-challans/{partloadMainChallan}/print', [PartloadMainChallanController::class, 'print'])->name('branch.partload.main-challans.print');
            Route::get('/partload/main-challans/{partloadMainChallan}', [PartloadMainChallanController::class, 'show'])->name('branch.partload.main-challans.show');
            Route::post('/partload/main-challans/{partloadMainChallan}/dispatch', [PartloadMainChallanController::class, 'dispatch'])->name('branch.partload.main-challans.dispatch');
            Route::post('/partload/main-challans/{partloadMainChallan}/cancel', [PartloadMainChallanController::class, 'cancel'])->name('branch.partload.main-challans.cancel');
        });
        Route::middleware('company.capability:partload.inwards')->group(function () {
            Route::get('/partload/inwards', [PartloadInwardController::class, 'index'])->name('branch.partload.inwards.index');
            Route::get('/partload/inwards/create', [PartloadInwardController::class, 'create'])->name('branch.partload.inwards.create');
            Route::post('/partload/inwards', [PartloadInwardController::class, 'store'])->name('branch.partload.inwards.store');
            Route::get('/partload/inwards/{partloadInward}/edit', [PartloadInwardController::class, 'edit'])->name('branch.partload.inwards.edit');
            Route::match(['put', 'patch'], '/partload/inwards/{partloadInward}', [PartloadInwardController::class, 'update'])->name('branch.partload.inwards.update');
            Route::delete('/partload/inwards/{partloadInward}', [PartloadInwardController::class, 'destroy'])->name('branch.partload.inwards.destroy');
            Route::get('/partload/inwards/{partloadInward}', [PartloadInwardController::class, 'show'])->name('branch.partload.inwards.show');
        });
        Route::middleware('company.capability:partload.delivery_receipts')->group(function () {
            Route::get('/partload/delivery-receipts', [PartloadDeliveryReceiptController::class, 'index'])->name('branch.partload.delivery-receipts.index');
            Route::get('/partload/delivery-receipts/gr-lookup', [PartloadDeliveryReceiptController::class, 'grLookup'])->name('branch.partload.delivery-receipts.gr-lookup');
            Route::get('/partload/delivery-receipts/create', [PartloadDeliveryReceiptController::class, 'create'])->name('branch.partload.delivery-receipts.create');
            Route::post('/partload/delivery-receipts', [PartloadDeliveryReceiptController::class, 'store'])->name('branch.partload.delivery-receipts.store');
            Route::get('/partload/delivery-receipts/{partloadDeliveryReceipt}/print', [PartloadDeliveryReceiptController::class, 'print'])->name('branch.partload.delivery-receipts.print');
            Route::get('/partload/delivery-receipts/{partloadDeliveryReceipt}/edit', [PartloadDeliveryReceiptController::class, 'edit'])->name('branch.partload.delivery-receipts.edit');
            Route::get('/partload/delivery-receipts/{partloadDeliveryReceipt}', [PartloadDeliveryReceiptController::class, 'show'])->name('branch.partload.delivery-receipts.show');
            Route::match(['put', 'patch'], '/partload/delivery-receipts/{partloadDeliveryReceipt}', [PartloadDeliveryReceiptController::class, 'update'])->name('branch.partload.delivery-receipts.update');
            Route::delete('/partload/delivery-receipts/{partloadDeliveryReceipt}', [PartloadDeliveryReceiptController::class, 'destroy'])->name('branch.partload.delivery-receipts.destroy');
        });

        Route::middleware('company.capability:accounting')->group(function () {
            Route::get('/accounting', [AccountingWorkspaceController::class, 'index'])->name('branch.accounting.workspace');
            Route::get('/accounting/vouchers', [AccountingVoucherController::class, 'index'])->name('branch.accounting.vouchers.index');
            Route::get('/accounting/vouchers/create', [AccountingVoucherController::class, 'create'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.vouchers.create');
            Route::post('/accounting/vouchers', [AccountingVoucherController::class, 'store'])->name('branch.accounting.vouchers.store');
            Route::get('/accounting/vouchers/{accountingVoucher}', [AccountingVoucherController::class, 'show'])->name('branch.accounting.vouchers.show');
            Route::post('/accounting/vouchers/{accountingVoucher}/reverse', [AccountingVoucherController::class, 'reverse'])->name('branch.accounting.vouchers.reverse');
            Route::get('/accounting/account-groups', [AccountingAccountGroupController::class, 'index'])->name('branch.accounting.account-groups.index');
            Route::post('/accounting/account-groups', [AccountingAccountGroupController::class, 'store'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.account-groups.store');
            Route::get('/accounting/cost-centres', [AccountingCostCentreController::class, 'index'])->name('branch.accounting.cost-centres.index');
            Route::post('/accounting/cost-centres', [AccountingCostCentreController::class, 'store'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.cost-centres.store');
            Route::get('/accounting/periods', [AccountingPeriodController::class, 'index'])->name('branch.accounting.periods.index');
            Route::post('/accounting/periods/{accountingPeriod}/close', [AccountingPeriodController::class, 'close'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.periods.close');
            Route::post('/accounting/periods/{accountingPeriod}/reopen', [AccountingPeriodController::class, 'reopen'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.periods.reopen');
            Route::get('/accounting/tds-periods', [TdsPeriodController::class, 'index'])->name('branch.accounting.tds-periods.index');
            Route::post('/accounting/tds-periods/{companyTdsPeriod}/lock', [TdsPeriodController::class, 'lock'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.tds-periods.lock');
            Route::post('/accounting/tds-periods/{companyTdsPeriod}/submit', [TdsPeriodController::class, 'submit'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.tds-periods.submit');
            Route::post('/accounting/tds-periods/{companyTdsPeriod}/reopen', [TdsPeriodController::class, 'reopen'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.tds-periods.reopen');
            Route::get('/accounting/ledgers', [AccountingLedgerController::class, 'index'])->name('branch.accounting.ledgers.index');
            Route::post('/accounting/ledgers/quick', [AccountingLedgerQuickCreateController::class, 'store'])->name('branch.accounting.ledgers.quick-store');
            Route::get('/accounting/ledgers/{glLedger}/pending-invoices', [AccountingVoucherController::class, 'pendingInvoices'])->name('branch.accounting.ledgers.pending-invoices');
            Route::get('/accounting/ledgers/{glLedger}', [AccountingLedgerController::class, 'show'])->name('branch.accounting.ledgers.show');
            Route::get('/accounting/reports/export', [AccountingReportExportController::class, 'export'])->name('branch.accounting.reports.export');
            Route::get('/accounting/tally', [TallyExportController::class, 'index'])->name('branch.accounting.tally.index');
            Route::post('/accounting/tally/preview', [TallyExportController::class, 'preview'])->name('branch.accounting.tally.preview');
            Route::get('/accounting/tally/export', [TallyExportController::class, 'export'])->name('branch.accounting.tally.export');
            Route::post('/accounting/tally/generate', [TallyExportController::class, 'generate'])->name('branch.accounting.tally.generate');
            Route::get('/accounting/tally/batches/{tallyExportBatch}/download', [TallyExportController::class, 'downloadBatch'])->name('branch.accounting.tally.batches.download');
            Route::post('/accounting/tally/batches/{tallyExportBatch}/confirm-import', [TallyExportController::class, 'confirmImport'])->name('branch.accounting.tally.batches.confirm-import');
            Route::get('/accounting/reports/trial-balance', [AccountingReportController::class, 'trialBalance'])->name('branch.accounting.reports.trial-balance');
            Route::get('/accounting/reports/profit-and-loss', [AccountingReportController::class, 'profitAndLoss'])->name('branch.accounting.reports.profit-and-loss');
            Route::get('/accounting/reports/balance-sheet', [AccountingReportController::class, 'balanceSheet'])->name('branch.accounting.reports.balance-sheet');
            Route::get('/accounting/reports/cash-flow', [AccountingReportController::class, 'cashFlow'])->name('branch.accounting.reports.cash-flow');
            Route::get('/accounting/reports/funds-flow', [AccountingReportController::class, 'fundsFlow'])->name('branch.accounting.reports.funds-flow');
            Route::get('/accounting/reports/cash-book', [AccountingCashBankBookController::class, 'cash'])->name('branch.accounting.reports.cash-book');
            Route::get('/accounting/reports/bank-book', [AccountingCashBankBookController::class, 'bank'])->name('branch.accounting.reports.bank-book');
            Route::get('/accounting/reports/bank-reconciliation', [AccountingCashBankBookController::class, 'bankReconciliation'])->name('branch.accounting.reports.bank-reconciliation');
            Route::post('/accounting/reports/bank-reconciliation/clear', [AccountingCashBankBookController::class, 'clearBankReconciliation'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.reports.bank-reconciliation.clear');
            Route::post('/accounting/reports/bank-reconciliation/import', [AccountingCashBankBookController::class, 'importBankStatement'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.reports.bank-reconciliation.import');
            Route::get('/accounting/reports/outstanding', [AccountingOutstandingController::class, 'index'])->name('branch.accounting.reports.outstanding');
            Route::get('/accounting/reports/tax-summary', [AccountingOutstandingController::class, 'tax'])->name('branch.accounting.reports.tax-summary');
            Route::get('/accounting/reports/reconciliation', [AccountingActivationController::class, 'reconciliation'])->name('branch.accounting.reports.reconciliation');
            Route::get('/accounting/activation', [AccountingActivationController::class, 'show'])->name('branch.accounting.activation.show');
            Route::post('/accounting/activation/dry-run', [AccountingActivationController::class, 'dryRun'])->name('branch.accounting.activation.dry-run');
            Route::post('/accounting/activation/confirm', [AccountingActivationController::class, 'confirm'])->name('branch.accounting.activation.confirm');
            Route::post('/accounting/activation/catch-up', [AccountingActivationController::class, 'catchUp'])->name('branch.accounting.activation.catch-up');
            Route::get('/accounting/fund-transfers/create', [AccountingFundTransferController::class, 'create'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.fund-transfers.create');
            Route::post('/accounting/fund-transfers', [AccountingFundTransferController::class, 'store'])->name('branch.accounting.fund-transfers.store');
            Route::get('/accounting/opening-balances/create', [AccountingOpeningBalanceController::class, 'create'])
                ->middleware('company.capability:accounting,mutate')
                ->name('branch.accounting.opening-balances.create');
            Route::post('/accounting/opening-balances', [AccountingOpeningBalanceController::class, 'store'])->name('branch.accounting.opening-balances.store');
        });

        Route::middleware('company.capability:ownfleet.trips')->group(function () {
            Route::get('/trips', [TripController::class, 'index'])->name('branch.trips.index');
            Route::get('/trips/archived/{trip}', [TripController::class, 'archivedShow'])->name('branch.trips.archived.show');
            Route::get('/trips/{trip}', [TripController::class, 'show'])->name('branch.trips.show');
            Route::get('/trips/{trip}/multi-point', [TripController::class, 'multiPoint'])->name('branch.trips.multi-point');
            Route::get('/trips/{trip}/expenses', [TripController::class, 'expenses'])->name('branch.trips.expenses');
            Route::post('/trips/{trip}/dispatch', [TripController::class, 'dispatch'])->name('branch.trips.dispatch');
            Route::post('/trips/{trip}/complete', [TripController::class, 'complete'])->name('branch.trips.complete');
            Route::post('/trips/{trip}/cancel', [TripController::class, 'cancel'])->name('branch.trips.cancel');
            Route::delete('/trips/{trip}', [TripController::class, 'destroy'])->name('branch.trips.destroy');
            Route::post('/trips/{trip}/pickups', [TripController::class, 'storePickup'])->name('branch.trips.pickups.store');
            Route::delete('/trips/{trip}/pickups/{pickup}', [TripController::class, 'destroyPickup'])->name('branch.trips.pickups.destroy');
            Route::post('/trips/{trip}/drops', [TripController::class, 'storeDrop'])->name('branch.trips.drops.store');
            Route::delete('/trips/{trip}/drops/{drop}', [TripController::class, 'destroyDrop'])->name('branch.trips.drops.destroy');
            Route::post('/trips/{trip}/allocations', [TripController::class, 'storeAllocation'])->name('branch.trips.allocations.store');
            Route::delete('/trips/{trip}/allocations/{allocation}', [TripController::class, 'destroyAllocation'])->name('branch.trips.allocations.destroy');
            Route::middleware(['ulip.enabled:fastag_crossings', 'company.capability:ownfleet.trips,mutate'])->group(function () {
                Route::post('/trips/{trip}/tolls/fetch', [TripTollController::class, 'fetch'])
                    ->middleware('throttle:30,1')
                    ->name('branch.trips.tolls.fetch');
                Route::post('/trips/{trip}/tolls/{transaction}/assign', [TripTollController::class, 'confirmAssignment'])
                    ->whereUuid('transaction')
                    ->name('branch.trips.tolls.assign');
                Route::post('/trips/{trip}/tolls/expenses', [TripTollController::class, 'recordExpenses'])
                    ->name('branch.trips.tolls.expenses');
                Route::middleware('ulip.enabled:toll_rates')->group(function () {
                    Route::post('/trips/{trip}/tolls/rates', [TripTollController::class, 'refreshRates'])
                        ->middleware('throttle:30,1')
                        ->name('branch.trips.tolls.rates');
                    Route::post('/trips/{trip}/tolls/category', [TripTollController::class, 'confirmCategory'])
                        ->name('branch.trips.tolls.category');
                    Route::post('/trips/{trip}/tolls/{transaction}/plaza-search', [TripTollController::class, 'searchPlaza'])
                        ->whereUuid('transaction')
                        ->middleware('throttle:30,1')
                        ->name('branch.trips.tolls.plaza-search');
                    Route::post('/trips/{trip}/tolls/{transaction}/plaza', [TripTollController::class, 'confirmPlaza'])
                        ->whereUuid('transaction')
                        ->name('branch.trips.tolls.plaza');
                });
            });
            Route::post('/trips/{trip}/expenses', [TripController::class, 'storeExpense'])->name('branch.trips.expenses.store');
            Route::patch('/trips/{trip}/expenses/{expense}', [TripController::class, 'updateExpense'])->name('branch.trips.expenses.update');
            Route::delete('/trips/{trip}/expenses/{expense}', [TripController::class, 'destroyExpense'])->name('branch.trips.expenses.destroy');
            Route::get('/trips/{trip}/driver-settlement/print', [TripController::class, 'printDriverSettlement'])->name('branch.trips.driver-settlement.print');
            Route::get('/ownfleet/reports', [OwnFleetReportController::class, 'index'])->name('branch.ownfleet.reports.index');
            Route::get('/ownfleet/reports/export', [OwnFleetReportController::class, 'export'])->name('branch.ownfleet.reports.export');
        });

        Route::middleware('company.capability:customer_invoices')->group(function () {
            Route::get('/invoices', [CustomerInvoiceController::class, 'index'])->name('branch.invoices.index');
            Route::get('/invoices/archived', [CustomerInvoiceController::class, 'archivedIndex'])->name('branch.invoices.archived');
            Route::delete('/invoices/{source}/{invoice}', [CustomerInvoiceController::class, 'destroy'])
                ->whereIn('source', ['own_fleet', 'broker', 'partload'])
                ->name('branch.invoices.destroy');
            Route::get('/invoices/ftl/create', [FtlInvoiceController::class, 'create'])->name('branch.ftl-invoices.create');
            Route::post('/invoices/ftl/preview', [FtlInvoiceController::class, 'preview'])->name('branch.ftl-invoices.preview');
            Route::post('/invoices/ftl', [FtlInvoiceController::class, 'store'])->name('branch.ftl-invoices.store');
            Route::get('/invoices/ftl/{brokerInvoice}/edit', [FtlInvoiceController::class, 'edit'])->name('branch.ftl-invoices.edit');
            Route::put('/invoices/ftl/{brokerInvoice}', [FtlInvoiceController::class, 'update'])->name('branch.ftl-invoices.update');
        });

        Route::middleware('company.capability:customer_payments')->group(function () {
            Route::get('/payments', [CustomerInvoiceController::class, 'paymentsIndex'])->name('branch.payments.index');
        });

        Route::get('/masters', MastersHubController::class)->name('branch.masters.index');

        Route::middleware('company.capability:masters.parties')->group(function () {
            Route::get('/parties', [PartyController::class, 'index'])->name('branch.parties.index');
            Route::get('/parties/bulk-upload/template', [PartyController::class, 'bulkUploadTemplate'])
                ->middleware('company.capability:masters.parties,mutate')
                ->name('branch.parties.bulk-upload.template');
            Route::post('/parties/bulk-upload', [PartyController::class, 'bulkUpload'])
                ->middleware('company.capability:masters.parties,mutate')
                ->name('branch.parties.bulk-upload');
            Route::get('/parties/options', [PartyController::class, 'options'])->name('branch.parties.options');
            Route::get('/parties/tds-for-payee', [PartyController::class, 'tdsForPayee'])->name('branch.parties.tds-for-payee');
            Route::get('/parties/create', [PartyController::class, 'create'])
                ->middleware('company.capability:masters.parties,mutate')
                ->name('branch.parties.create');
            Route::post('/parties/tds-preview', [PartyController::class, 'previewTds'])->name('branch.parties.tds-preview');
            Route::post('/parties', [PartyController::class, 'store'])->name('branch.parties.store');
            Route::get('/parties/{party}', [PartyController::class, 'show'])->name('branch.parties.show');
            Route::get('/parties/{party}/edit', [PartyController::class, 'edit'])
                ->middleware('company.capability:masters.parties,mutate')
                ->name('branch.parties.edit');
            Route::post('/parties/{party}/refresh-tds', [PartyController::class, 'refreshTds'])->name('branch.parties.refresh-tds');
            Route::patch('/parties/{party}', [PartyController::class, 'update'])->name('branch.parties.update');
            Route::delete('/parties/{party}', [PartyController::class, 'destroy'])->name('branch.parties.destroy');

            Route::middleware('company.capability:masters.parties.driver_role')->group(function () {
                Route::get('/drivers', [DriverMasterController::class, 'index'])->name('branch.drivers.index');
                Route::get('/drivers/create', [DriverMasterController::class, 'create'])
                    ->middleware('company.capability:masters.parties,mutate')
                    ->name('branch.drivers.create');
                Route::get('/drivers/{party}', [DriverMasterController::class, 'show'])->name('branch.drivers.show');
                Route::get('/drivers/{party}/edit', [DriverMasterController::class, 'edit'])
                    ->middleware('company.capability:masters.parties,mutate')
                    ->name('branch.drivers.edit');
            });
        });

        Route::middleware('company.capability:masters.vehicles')->group(function () {
            Route::get('/vehicles', [VehicleController::class, 'index'])->name('branch.vehicles.index');
            Route::get('/vehicles/bulk-upload/template', [VehicleController::class, 'bulkUploadTemplate'])
                ->middleware('company.capability:masters.vehicles,mutate')
                ->name('branch.vehicles.bulk-upload.template');
            Route::post('/vehicles/bulk-upload', [VehicleController::class, 'bulkUpload'])
                ->middleware('company.capability:masters.vehicles,mutate')
                ->name('branch.vehicles.bulk-upload');
            Route::get('/vehicles/archived', [VehicleController::class, 'archivedIndex'])->name('branch.vehicles.archived');
            Route::get('/vehicles/archived/{vehicle}', [VehicleController::class, 'archivedShow'])->name('branch.vehicles.archived.show');
            Route::get('/vehicles/options', [VehicleController::class, 'options'])->name('branch.vehicles.options');
            Route::get('/vehicles/create', [VehicleController::class, 'create'])
                ->middleware('company.capability:masters.vehicles,mutate')
                ->name('branch.vehicles.create');
            Route::post('/vehicles', [VehicleController::class, 'store'])->name('branch.vehicles.store');
            Route::get('/vehicles/{vehicle}', [VehicleController::class, 'show'])->name('branch.vehicles.show');
            Route::get('/vehicles/{vehicle}/edit', [VehicleController::class, 'edit'])
                ->middleware('company.capability:masters.vehicles,mutate')
                ->name('branch.vehicles.edit');
            Route::patch('/vehicles/{vehicle}', [VehicleController::class, 'update'])->name('branch.vehicles.update');
            Route::post('/vehicles/{vehicle}/odometer', [VehicleController::class, 'updateOdometer'])->name('branch.vehicles.odometer.store');
            Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->name('branch.vehicles.destroy');
            Route::middleware(['ulip.enabled:fastag_details', 'company.capability:masters.vehicles,mutate'])->group(function () {
                Route::post('/vehicles/{vehicle}/fastag', [VehicleFastagController::class, 'fetch'])
                    ->middleware('throttle:30,1')
                    ->name('branch.vehicles.fastag.fetch');
                Route::post('/vehicles/{vehicle}/fastag/select', [VehicleFastagController::class, 'select'])
                    ->name('branch.vehicles.fastag.select');
                Route::post('/vehicles/{vehicle}/fastag/toll-category', [VehicleFastagController::class, 'updateTollCategory'])
                    ->middleware('ulip.enabled:toll_rates')
                    ->name('branch.vehicles.fastag.toll-category');
            });
        });

        Route::middleware('company.capability:masters.bank_cash')->group(function () {
            Route::get('/bank-cash', [BankCashAccountController::class, 'index'])->name('branch.bank-cash.index');
            Route::get('/bank-cash/create', [BankCashAccountController::class, 'create'])->name('branch.bank-cash.create');
            Route::post('/bank-cash', [BankCashAccountController::class, 'store'])->name('branch.bank-cash.store');
            Route::get('/bank-cash/{bankCashAccount}', [BankCashAccountController::class, 'show'])->name('branch.bank-cash.show');
            Route::get('/bank-cash/{bankCashAccount}/edit', [BankCashAccountController::class, 'edit'])->name('branch.bank-cash.edit');
            Route::patch('/bank-cash/{bankCashAccount}', [BankCashAccountController::class, 'update'])->name('branch.bank-cash.update');
            Route::delete('/bank-cash/{bankCashAccount}', [BankCashAccountController::class, 'destroy'])->name('branch.bank-cash.destroy');
        });

        Route::middleware('company.capability:masters.stations')->group(function () {
            Route::get('/stations', [StationController::class, 'index'])->name('branch.stations.index');
            Route::get('/stations/bulk-upload/template', [StationController::class, 'bulkUploadTemplate'])
                ->middleware('company.capability:masters.stations,mutate')
                ->name('branch.stations.bulk-upload.template');
            Route::post('/stations/bulk-upload', [StationController::class, 'bulkUpload'])
                ->middleware('company.capability:masters.stations,mutate')
                ->name('branch.stations.bulk-upload');
            Route::get('/stations/create', [StationController::class, 'create'])->name('branch.stations.create');
            Route::post('/stations', [StationController::class, 'store'])->name('branch.stations.store');
            Route::get('/stations/{station}', [StationController::class, 'show'])->name('branch.stations.show');
            Route::get('/stations/{station}/edit', [StationController::class, 'edit'])->name('branch.stations.edit');
            Route::patch('/stations/{station}', [StationController::class, 'update'])->name('branch.stations.update');
            Route::delete('/stations/{station}', [StationController::class, 'destroy'])->name('branch.stations.destroy');
            Route::post('/stations/{station}/default-transporter', [StationController::class, 'setDefaultTransporter'])
                ->name('branch.stations.default-transporter');
        });

        Route::middleware('company.capability:masters.goods_types')->group(function () {
            Route::get('/catalogues', [CatalogueController::class, 'legacyIndex'])->name('branch.catalogues.index');
            Route::get('/goods-types', [CatalogueController::class, 'goodsTypes'])->name('branch.goods-types.index');
            Route::post('/goods-types', [CatalogueController::class, 'storeGoodsTypes'])->name('branch.goods-types.store');
        });

        Route::middleware('company.capability:masters.document_types')->group(function () {
            Route::get('/document-types', [CatalogueController::class, 'documentTypes'])->name('branch.document-types.index');
            Route::post('/document-types', [CatalogueController::class, 'storeDocumentTypes'])->name('branch.document-types.store');
        });

        Route::middleware('company.capability:masters.package_types')->group(function () {
            Route::get('/package-types', [CatalogueController::class, 'packageTypes'])->name('branch.package-types.index');
            Route::post('/package-types', [CatalogueController::class, 'storePackageTypes'])->name('branch.package-types.store');
        });

        Route::patch('/catalogues/{catalogueItem}', [CatalogueController::class, 'update'])->name('branch.catalogues.update');
        Route::delete('/catalogues/{catalogueItem}', [CatalogueController::class, 'destroy'])->name('branch.catalogues.destroy');

        Route::middleware('company.capability:ownfleet.truck_types')->group(function () {
            Route::get('/truck-types', [CatalogueController::class, 'truckTypes'])->name('branch.truck-types.index');
            Route::post('/truck-types', [CatalogueController::class, 'storeTruckTypes'])->name('branch.truck-types.store');
        });

        Route::middleware('company.capability:ownfleet.tyre_layouts')->group(function () {
            Route::get('/tyre-layouts', [TyreLayoutController::class, 'index'])->name('branch.tyre-layouts.index');
            Route::post('/tyre-layouts', [TyreLayoutController::class, 'store'])->name('branch.tyre-layouts.store');
            Route::patch('/tyre-layouts/{tyreLayout}', [TyreLayoutController::class, 'update'])->name('branch.tyre-layouts.update');
            Route::delete('/tyre-layouts/{tyreLayout}', [TyreLayoutController::class, 'destroy'])->name('branch.tyre-layouts.destroy');
        });

        Route::middleware('company.capability:ownfleet.expense_categories')->group(function () {
            Route::get('/expense-categories', [CatalogueController::class, 'expenseCategories'])->name('branch.expense-categories.index');
            Route::post('/expense-categories', [CatalogueController::class, 'storeExpenseCategories'])->name('branch.expense-categories.store');
        });

        Route::middleware('company.capability:ownfleet.trip_expenses')->group(function () {
            Route::get('/expense-imports', [ExpenseImportController::class, 'index'])->name('branch.expense-imports.index');
            Route::get('/expense-imports/template', [ExpenseImportController::class, 'template'])->name('branch.expense-imports.template');
            Route::post('/expense-imports', [ExpenseImportController::class, 'upload'])->name('branch.expense-imports.upload');
            Route::post('/expense-imports/{expenseImportBatch}/preview', [ExpenseImportController::class, 'preview'])->name('branch.expense-imports.preview');
            Route::get('/expense-imports/{expenseImportBatch}', [ExpenseImportController::class, 'show'])->name('branch.expense-imports.show');
            Route::patch('/expense-imports/{expenseImportBatch}', [ExpenseImportController::class, 'update'])->name('branch.expense-imports.update');
            Route::patch('/expense-imports/{expenseImportBatch}/rows/{expenseImportRow}', [ExpenseImportController::class, 'updateRow'])->name('branch.expense-imports.rows.update');
            Route::post('/expense-imports/{expenseImportBatch}/commit', [ExpenseImportController::class, 'commit'])->name('branch.expense-imports.commit');
        });

        Route::middleware('company.capability:ownfleet.general_expenses')->group(function () {
            Route::get('/general-expenses', [GeneralExpenseController::class, 'index'])->name('branch.general-expenses.index');
            Route::get('/general-expenses/report', [GeneralExpenseController::class, 'report'])->name('branch.general-expenses.report');
            Route::get('/general-expenses/report/export', [GeneralExpenseController::class, 'exportReport'])->name('branch.general-expenses.report.export');
            Route::get('/general-expenses/create', [GeneralExpenseController::class, 'create'])->name('branch.general-expenses.create');
            Route::post('/general-expenses', [GeneralExpenseController::class, 'store'])->name('branch.general-expenses.store');
            Route::get('/general-expenses/{generalExpense}/edit', [GeneralExpenseController::class, 'edit'])->name('branch.general-expenses.edit');
            Route::patch('/general-expenses/{generalExpense}', [GeneralExpenseController::class, 'update'])->name('branch.general-expenses.update');
            Route::delete('/general-expenses/{generalExpense}', [GeneralExpenseController::class, 'destroy'])->name('branch.general-expenses.destroy');
        });

        Route::middleware('company.capability:ownfleet.trip_expenses')->group(function () {
            Route::post('/vendor-payments', [VendorExpensePaymentController::class, 'store'])->name('branch.vendor-payments.store');
        });

        Route::middleware('company.capability:ownfleet.vehicle_drivers')->group(function () {
            Route::get('/vehicle-drivers', [VehicleDriverController::class, 'index'])->name('branch.vehicle-drivers.index');
            Route::get('/vehicle-drivers/{vehicle}/history', [VehicleDriverController::class, 'history'])->name('branch.vehicle-drivers.history');
            Route::post('/vehicle-drivers/{vehicle}/assign', [VehicleDriverController::class, 'assign'])->name('branch.vehicle-drivers.assign');
            Route::post('/vehicle-drivers/{vehicle}/remove', [VehicleDriverController::class, 'remove'])->name('branch.vehicle-drivers.remove');
            Route::post('/driver-advances', [DriverAdvanceController::class, 'store'])->name('branch.driver-advances.store');
        });

        Route::middleware('company.capability:ownfleet.vehicle_documents')->group(function () {
            Route::get('/fleet/documents', [VehicleDocumentController::class, 'index'])->name('branch.fleet.documents.index');
            Route::post('/fleet/documents', [VehicleDocumentController::class, 'store'])->name('branch.fleet.documents.store');
            Route::get('/fleet/documents/{document}/history', [VehicleDocumentController::class, 'history'])->name('branch.fleet.documents.history');
            Route::post('/fleet/documents/{document}/renew', [VehicleDocumentController::class, 'renew'])->name('branch.fleet.documents.renew');
            Route::patch('/fleet/documents/{document}/renewal-pending', [VehicleDocumentController::class, 'renewalPending'])->name('branch.fleet.documents.renewal-pending');
            Route::patch('/fleet/documents/{document}', [VehicleDocumentController::class, 'update'])->name('branch.fleet.documents.update');
            Route::delete('/fleet/documents/{document}', [VehicleDocumentController::class, 'destroy'])->name('branch.fleet.documents.destroy');
            Route::post('/fleet/document-types', [VehicleDocumentController::class, 'storeType'])->name('branch.fleet.document-types.store');
            Route::patch('/fleet/document-types/{documentType}', [VehicleDocumentController::class, 'updateType'])->name('branch.fleet.document-types.update');
            Route::delete('/fleet/document-types/{documentType}', [VehicleDocumentController::class, 'destroyType'])->name('branch.fleet.document-types.destroy');
        });

        Route::middleware('company.capability:ownfleet.tyres')->group(function () {
            Route::get('/fleet/tyres', [TyreController::class, 'index'])->name('branch.fleet.tyres.index');
            Route::post('/fleet/tyres', [TyreController::class, 'store'])->name('branch.fleet.tyres.store');
            Route::post('/fleet/tyres/install', [TyreController::class, 'install'])->name('branch.fleet.tyres.install');
            Route::post('/fleet/tyres/replace', [TyreController::class, 'replace'])->name('branch.fleet.tyres.replace');
            Route::post('/fleet/tyres/rotate', [TyreController::class, 'rotate'])->name('branch.fleet.tyres.rotate');
            Route::post('/fleet/tyres/{tyre}/remove', [TyreController::class, 'remove'])->name('branch.fleet.tyres.remove');
            Route::post('/fleet/tyres/{tyre}/transfer', [TyreController::class, 'transfer'])->name('branch.fleet.tyres.transfer');
            Route::post('/fleet/tyres/{tyre}/retread', [TyreController::class, 'sendRetread'])->name('branch.fleet.tyres.retread');
            Route::post('/fleet/tyres/retreads/{retread}/receive', [TyreController::class, 'receiveRetread'])->name('branch.fleet.tyres.retreads.receive');
            Route::post('/fleet/tyres/{tyre}/repair', [TyreController::class, 'repair'])->name('branch.fleet.tyres.repair');
            Route::post('/fleet/tyres/{tyre}/warranty', [TyreController::class, 'submitWarranty'])->name('branch.fleet.tyres.warranty.store');
            Route::post('/fleet/tyres/warranty/{claim}/resolve', [TyreController::class, 'resolveWarranty'])->name('branch.fleet.tyres.warranty.resolve');
            Route::post('/fleet/tyres/{tyre}/dispose', [TyreController::class, 'dispose'])->name('branch.fleet.tyres.dispose');
            Route::post('/fleet/tyres/catalogues', [TyreController::class, 'storeCatalogue'])->name('branch.fleet.tyres.catalogues.store');
            Route::patch('/fleet/tyres/catalogues/{catalogue}', [TyreController::class, 'toggleCatalogue'])->name('branch.fleet.tyres.catalogues.toggle');
        });

        Route::middleware('company.capability:ownfleet.batteries')->group(function () {
            Route::get('/fleet/batteries', [BatteryController::class, 'index'])->name('branch.fleet.batteries.index');
            Route::post('/fleet/batteries', [BatteryController::class, 'store'])->name('branch.fleet.batteries.store');
            Route::post('/fleet/batteries/install', [BatteryController::class, 'install'])->name('branch.fleet.batteries.install');
            Route::post('/fleet/batteries/replace', [BatteryController::class, 'replace'])->name('branch.fleet.batteries.replace');
            Route::post('/fleet/batteries/{battery}/remove', [BatteryController::class, 'remove'])->name('branch.fleet.batteries.remove');
            Route::post('/fleet/batteries/{battery}/inspect', [BatteryController::class, 'inspect'])->name('branch.fleet.batteries.inspect');
            Route::post('/fleet/batteries/{battery}/transfer', [BatteryController::class, 'transfer'])->name('branch.fleet.batteries.transfer');
            Route::post('/fleet/batteries/{battery}/repair', [BatteryController::class, 'repair'])->name('branch.fleet.batteries.repair');
            Route::post('/fleet/batteries/{battery}/warranty', [BatteryController::class, 'submitWarranty'])->name('branch.fleet.batteries.warranty.store');
            Route::post('/fleet/batteries/warranty/{claim}/resolve', [BatteryController::class, 'resolveWarranty'])->name('branch.fleet.batteries.warranty.resolve');
            Route::post('/fleet/batteries/{battery}/dispose', [BatteryController::class, 'dispose'])->name('branch.fleet.batteries.dispose');
            Route::patch('/fleet/batteries/vehicles/{vehicle}/slots', [BatteryController::class, 'updateVehicleSlots'])->name('branch.fleet.batteries.vehicle-slots');
            Route::post('/fleet/batteries/catalogues', [BatteryController::class, 'storeCatalogue'])->name('branch.fleet.batteries.catalogues.store');
            Route::patch('/fleet/batteries/catalogues/{catalogue}', [BatteryController::class, 'toggleCatalogue'])->name('branch.fleet.batteries.catalogues.toggle');
        });

        Route::middleware('company.capability:ownfleet.maintenance')->group(function () {
            Route::get('/fleet/maintenance', [MaintenanceController::class, 'index'])->name('branch.fleet.maintenance.index');
            Route::post('/fleet/maintenance', [MaintenanceController::class, 'store'])->name('branch.fleet.maintenance.store');
            Route::post('/fleet/maintenance/{record}/complete', [MaintenanceController::class, 'complete'])->name('branch.fleet.maintenance.complete');
            Route::post('/fleet/maintenance/{record}/cancel', [MaintenanceController::class, 'cancel'])->name('branch.fleet.maintenance.cancel');
            Route::post('/fleet/maintenance/categories', [MaintenanceController::class, 'storeCategory'])->name('branch.fleet.maintenance.categories.store');
            Route::patch('/fleet/maintenance/categories/{category}', [MaintenanceController::class, 'toggleCategory'])->name('branch.fleet.maintenance.categories.toggle');
            Route::post('/fleet/maintenance/tasks', [MaintenanceController::class, 'storeTask'])->name('branch.fleet.maintenance.tasks.store');
            Route::patch('/fleet/maintenance/tasks/{task}', [MaintenanceController::class, 'toggleTask'])->name('branch.fleet.maintenance.tasks.toggle');

            Route::get('/fleet/service-schedules', [ServiceScheduleController::class, 'index'])->name('branch.fleet.service-schedules.index');
            Route::post('/fleet/service-schedules', [ServiceScheduleController::class, 'store'])->name('branch.fleet.service-schedules.store');
            Route::post('/fleet/service-schedules/{schedule}/cancel', [ServiceScheduleController::class, 'cancel'])->name('branch.fleet.service-schedules.cancel');
        });

        Route::middleware('company.capability:ownfleet.workshop_job_cards')->group(function () {
            Route::get('/fleet/workshops', [WorkshopController::class, 'index'])->name('branch.fleet.workshops.index');
            Route::post('/fleet/workshops', [WorkshopController::class, 'store'])->name('branch.fleet.workshops.store');
            Route::patch('/fleet/workshops/{workshop}', [WorkshopController::class, 'toggle'])->name('branch.fleet.workshops.toggle');

            Route::get('/fleet/job-cards', [JobCardController::class, 'index'])->name('branch.fleet.job-cards.index');
            Route::post('/fleet/job-cards', [JobCardController::class, 'store'])->name('branch.fleet.job-cards.store');
            Route::get('/fleet/job-cards/{jobCard}', [JobCardController::class, 'show'])->name('branch.fleet.job-cards.show');
            Route::post('/fleet/job-cards/{jobCard}/start', [JobCardController::class, 'start'])->name('branch.fleet.job-cards.start');
            Route::post('/fleet/job-cards/{jobCard}/tasks', [JobCardController::class, 'storeTask'])->name('branch.fleet.job-cards.tasks.store');
            Route::post('/fleet/job-cards/{jobCard}/tasks/{task}/complete', [JobCardController::class, 'completeTask'])->name('branch.fleet.job-cards.tasks.complete');
            Route::post('/fleet/job-cards/{jobCard}/parts', [JobCardController::class, 'storePart'])->name('branch.fleet.job-cards.parts.store');
            Route::post('/fleet/job-cards/{jobCard}/parts/{item}/return', [JobCardController::class, 'returnPart'])->name('branch.fleet.job-cards.parts.return');
            Route::post('/fleet/job-cards/{jobCard}/labour', [JobCardController::class, 'storeLabour'])->name('branch.fleet.job-cards.labour.store');
            Route::post('/fleet/job-cards/{jobCard}/assets', [JobCardController::class, 'storeAssetOperation'])->name('branch.fleet.job-cards.assets.store');
            Route::post('/fleet/job-cards/{jobCard}/complete', [JobCardController::class, 'complete'])->name('branch.fleet.job-cards.complete');
            Route::post('/fleet/job-cards/{jobCard}/cancel', [JobCardController::class, 'cancel'])->name('branch.fleet.job-cards.cancel');
            Route::get('/fleet/job-cards/{jobCard}/print', [JobCardController::class, 'print'])->name('branch.fleet.job-cards.print');
            Route::get('/fleet/job-cards/{jobCard}/pdf', [JobCardController::class, 'pdf'])->name('branch.fleet.job-cards.pdf');
        });

        Route::middleware('company.capability:ownfleet.lr')->group(function () {
            Route::get('/fleet/asset-history', [FleetAssetHistoryController::class, 'index'])->name('branch.fleet.asset-history.index');
            Route::get('/fleet/reports', [FleetAssetReportController::class, 'index'])->name('branch.fleet.reports.index');
            Route::get('/fleet/reports/export', [FleetAssetReportController::class, 'export'])->name('branch.fleet.reports.export');
        });

        Route::middleware('company.capability:ownfleet.inventory')->group(function () {
            Route::get('/fleet/stores', [FleetStoreController::class, 'index'])->name('branch.fleet.stores.index');
            Route::post('/fleet/stores', [FleetStoreController::class, 'store'])->name('branch.fleet.stores.store');
            Route::patch('/fleet/stores/{store}', [FleetStoreController::class, 'update'])->name('branch.fleet.stores.update');
            Route::delete('/fleet/stores/{store}', [FleetStoreController::class, 'destroy'])->name('branch.fleet.stores.destroy');

            Route::get('/fleet/spare-parts', [SparePartController::class, 'index'])->name('branch.fleet.spare-parts.index');
            Route::get('/fleet/spare-parts/options', [SparePartController::class, 'options'])->name('branch.fleet.spare-parts.options');
            Route::post('/fleet/spare-parts', [SparePartController::class, 'store'])->name('branch.fleet.spare-parts.store');
            Route::patch('/fleet/spare-parts/{sparePart}', [SparePartController::class, 'update'])->name('branch.fleet.spare-parts.update');
            Route::delete('/fleet/spare-parts/{sparePart}', [SparePartController::class, 'destroy'])->name('branch.fleet.spare-parts.destroy');

            Route::get('/fleet/stock-register', [StockRegisterController::class, 'index'])->name('branch.fleet.stock-register.index');
            Route::post('/fleet/stock-register/opening-stock', [StockRegisterController::class, 'storeOpeningStock'])->name('branch.fleet.stock-register.opening-stock');
            Route::get('/fleet/stock-register/reconcile', [StockRegisterController::class, 'reconcile'])->name('branch.fleet.stock-register.reconcile');
            Route::get('/fleet/stock-register/export', [StockRegisterController::class, 'export'])->name('branch.fleet.stock-register.export');

            Route::get('/fleet/stock-transfers', [StockTransferController::class, 'index'])->name('branch.fleet.stock-transfers.index');
            Route::post('/fleet/stock-transfers', [StockTransferController::class, 'store'])->name('branch.fleet.stock-transfers.store');
            Route::post('/fleet/stock-transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('branch.fleet.stock-transfers.receive');
            Route::post('/fleet/stock-transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->name('branch.fleet.stock-transfers.cancel');

            Route::get('/fleet/stock-adjustments', [StockAdjustmentController::class, 'index'])->name('branch.fleet.stock-adjustments.index');
            Route::post('/fleet/stock-adjustments', [StockAdjustmentController::class, 'store'])->name('branch.fleet.stock-adjustments.store');
            Route::post('/fleet/stock-adjustments/{adjustment}/reverse', [StockAdjustmentController::class, 'reverse'])->name('branch.fleet.stock-adjustments.reverse');

            Route::get('/fleet/purchases', [InventoryPurchaseController::class, 'index'])->name('branch.fleet.purchases.index');
            Route::post('/fleet/purchases', [InventoryPurchaseController::class, 'store'])->name('branch.fleet.purchases.store');
            Route::post('/fleet/purchases/{purchase}/pay', [InventoryPurchaseController::class, 'pay'])->name('branch.fleet.purchases.pay');
            Route::post('/fleet/purchases/{purchase}/return', [InventoryPurchaseController::class, 'returnItems'])->name('branch.fleet.purchases.return');
            Route::post('/fleet/purchases/{purchase}/cancel', [InventoryPurchaseController::class, 'cancel'])->name('branch.fleet.purchases.cancel');
            Route::get('/fleet/purchases/export', [InventoryPurchaseController::class, 'export'])->name('branch.fleet.purchases.export');
        });

        Route::middleware('company.capability:documents')->group(function () {
            Route::post('/documents/attachments/{attachment}/replace', [DocumentAttachmentController::class, 'replace'])
                ->name('branch.documents.replace');
            Route::get('/documents/attachments/{attachment}/download', [DocumentAttachmentController::class, 'download'])
                ->name('branch.documents.download');
            Route::delete('/documents/attachments/{attachment}', [DocumentAttachmentController::class, 'destroy'])
                ->name('branch.documents.destroy');
            Route::get('/documents/{parentType}/{parentId}', [DocumentAttachmentController::class, 'index'])
                ->where('parentType', DocumentParentTypes::routeConstraint())
                ->name('branch.documents.index');
            Route::post('/documents/{parentType}/{parentId}', [DocumentAttachmentController::class, 'store'])
                ->where('parentType', DocumentParentTypes::routeConstraint())
                ->name('branch.documents.store');
        });
    });

    Route::get('/management/{any?}', LegacyPanelUrlController::class)->where('any', '.*')->name('owner.home');
    Route::match(['post', 'put', 'patch', 'delete'], '/management/{any?}', LegacyPanelUrlController::class)->where('any', '.*');

    // Legacy Owner URLs → current Owner Panel paths (no silent company switch).
    Route::redirect('/owner', '/dashboard', 301);
    Route::get('/owner/{any?}', function (?string $any = null) {
        $target = '/'.ltrim((string) $any, '/');
        if ($any !== null && preg_match('#^companies/[0-9a-f-]{36}(/|$)#i', $any)) {
            return redirect('/companies', 302);
        }

        return redirect($target === '/' ? '/dashboard' : $target, 301);
    })->where('any', '.*');

    // Legacy Branch UUID URLs — do not silently switch session context.
    Route::get('/branch/companies/{company}/branches/{branch}/{any?}', function () {
        return redirect()
            ->route('workspace.landing')
            ->with('error', 'Open the branch from the Owner Panel or Workspace to continue. Context is not changed from legacy links.');
    })->where('any', '.*');

    // Legacy /branch/* operational URLs → clean session paths (context unchanged).
    Route::get('/branch/{any?}', function (?string $any = null) {
        $path = trim((string) $any, '/');

        if ($path === '') {
            return redirect('/dashboard', 301);
        }

        if ($path === 'settings') {
            return redirect('/settings/branch', 301);
        }

        if ($path === 'masters') {
            return redirect('/parties', 301);
        }

        $segments = explode('/', $path);
        $root = $segments[0];
        $allowed = [
            'enquiries',
            'lorry-receipts',
            'parties',
            'vehicles',
            'bank-cash',
            'stations',
            'catalogues',
            'documents',
        ];

        if (in_array($root, $allowed, true)) {
            return redirect('/'.$path, 301);
        }

        return redirect('/dashboard', 301);
    })->where('any', '.*');

    Route::get('/admin/companies', [CompanyLifecycleController::class, 'index'])
        ->name('admin.companies.index');
    Route::get('/admin/companies/{company}', [CompanyLifecycleController::class, 'show'])
        ->name('admin.companies.show');
    Route::post('/admin/companies/{company}/deactivate', [CompanyLifecycleController::class, 'deactivate'])
        ->name('admin.companies.deactivate');
    Route::post('/admin/companies/{company}/reactivate', [CompanyLifecycleController::class, 'reactivate'])
        ->name('admin.companies.reactivate');
    Route::post('/admin/companies/{company}/ownership-transfers', [OwnershipTransferController::class, 'store'])
        ->name('admin.companies.ownership-transfers.store');
    Route::post('/admin/companies/{company}/enquiry-webhook-credentials', [CompanyEnquiryWebhookController::class, 'store'])
        ->name('admin.companies.enquiry-webhook-credentials.store');
    Route::post('/admin/companies/{company}/enquiry-webhook-credentials/{credential}/rotate', [CompanyEnquiryWebhookController::class, 'rotate'])
        ->name('admin.companies.enquiry-webhook-credentials.rotate');
    Route::post('/admin/companies/{company}/enquiry-webhook-credentials/{credential}/revoke', [CompanyEnquiryWebhookController::class, 'revoke'])
        ->name('admin.companies.enquiry-webhook-credentials.revoke');
    Route::patch('/admin/companies/{company}/enquiry-webhook-credentials/{credential}', [CompanyEnquiryWebhookController::class, 'update'])
        ->name('admin.companies.enquiry-webhook-credentials.update');

    // Customer Identities register removed (PO 25 Nov 2026). Lifecycle show/deactivate
    // remains for deep links from Users / company administration.
    Route::get('/admin/identities/{user}', [IdentityLifecycleController::class, 'show'])
        ->name('admin.identities.show');
    Route::post('/admin/identities/{user}/deactivate', [IdentityLifecycleController::class, 'deactivate'])
        ->name('admin.identities.deactivate');
    Route::post('/admin/identities/{user}/reactivate', [IdentityLifecycleController::class, 'reactivate'])
        ->name('admin.identities.reactivate');

    Route::get('/admin/internal-users', [InternalUserController::class, 'index'])
        ->name('admin.internal-users.index');
    Route::post('/admin/internal-users', [InternalUserController::class, 'store'])
        ->name('admin.internal-users.store');
    Route::get('/admin/internal-users/{user}/edit', [InternalUserController::class, 'edit'])
        ->name('admin.internal-users.edit');
    Route::put('/admin/internal-users/{user}', [InternalUserController::class, 'update'])
        ->name('admin.internal-users.update');
    Route::post('/admin/internal-users/{user}/deactivate', [InternalUserController::class, 'deactivate'])
        ->name('admin.internal-users.deactivate');
    Route::post('/admin/internal-users/{user}/reactivate', [InternalUserController::class, 'reactivate'])
        ->name('admin.internal-users.reactivate');
    Route::delete('/admin/internal-users/{user}', [InternalUserController::class, 'destroy'])
        ->name('admin.internal-users.destroy');

    Route::get('/admin/audit', [PlatformAuditController::class, 'index'])
        ->name('admin.audit.index');
    Route::get('/admin/audit/export', [PlatformAuditController::class, 'export'])
        ->name('admin.audit.export');
    Route::get('/admin/audit/{uuid}', [PlatformAuditController::class, 'show'])
        ->name('admin.audit.show');

    Route::get('/admin/crm', CrmDashboardController::class)
        ->name('admin.crm.dashboard');
    Route::get('/admin/crm/settings', [CrmLeadAssignmentSettingsController::class, 'edit'])
        ->name('admin.crm.settings.edit');
    Route::put('/admin/crm/settings', [CrmLeadAssignmentSettingsController::class, 'update'])
        ->name('admin.crm.settings.update');
    Route::get('/admin/summary-dashboard', SummaryDashboardController::class)
        ->name('admin.summary-dashboard');
    Route::get('/admin/crm/leads', [CrmLeadController::class, 'index'])
        ->name('admin.crm.leads.index');
    Route::get('/admin/crm/leads/create', [CrmLeadController::class, 'create'])
        ->name('admin.crm.leads.create');
    Route::post('/admin/crm/leads', [CrmLeadController::class, 'store'])
        ->name('admin.crm.leads.store');
    Route::get('/admin/crm/leads/{lead}/edit', [CrmLeadController::class, 'edit'])
        ->name('admin.crm.leads.edit');
    Route::match(['put', 'patch'], '/admin/crm/leads/{lead}', [CrmLeadController::class, 'update'])
        ->name('admin.crm.leads.update');
    Route::delete('/admin/crm/leads/{lead}', [CrmLeadController::class, 'destroy'])
        ->name('admin.crm.leads.destroy');
    Route::get('/admin/crm/leads/{lead}', [CrmLeadController::class, 'show'])
        ->name('admin.crm.leads.show');
    Route::post('/admin/crm/leads/{lead}/transition', [CrmLeadController::class, 'transition'])
        ->name('admin.crm.leads.transition');
    Route::post('/admin/crm/leads/{lead}/assign', [CrmLeadController::class, 'assign'])
        ->name('admin.crm.leads.assign');
    Route::post('/admin/crm/leads/{lead}/follow-ups', [CrmLeadController::class, 'storeFollowUp'])
        ->name('admin.crm.leads.follow-ups.store');
    Route::post('/admin/crm/leads/{lead}/follow-ups/{followUp}/complete', [CrmLeadController::class, 'completeFollowUp'])
        ->name('admin.crm.leads.follow-ups.complete');
    Route::post('/admin/crm/leads/{lead}/notes', [CrmLeadController::class, 'storeNote'])
        ->name('admin.crm.leads.notes.store');
    Route::post('/admin/crm/leads/{lead}/invite', [CrmLeadController::class, 'invite'])
        ->name('admin.crm.leads.invite');
    Route::post('/admin/crm/leads/{lead}/invite/resend', [CrmLeadController::class, 'resendInvite'])
        ->name('admin.crm.leads.invite.resend');
    Route::post('/admin/crm/leads/{lead}/invite/revoke', [CrmLeadController::class, 'revokeInvite'])
        ->name('admin.crm.leads.invite.revoke');
    Route::middleware('ulip.enabled:mca')->group(function () {
        Route::post('/admin/crm/leads/{lead}/ulip/verify', [LeadUlipVerificationController::class, 'verify'])
            ->name('admin.crm.leads.ulip.verify');
        Route::post('/admin/crm/leads/{lead}/ulip/apply', [LeadUlipVerificationController::class, 'apply'])
            ->name('admin.crm.leads.ulip.apply');
    });

    Route::middleware('ulip.enabled')->prefix('admin/ulip')->group(function () {
        Route::redirect('/', '/admin/ulip/mca')->name('admin.ulip.dashboard');
        Route::get('/catalogue', [UlipCatalogueController::class, 'index'])
            ->name('admin.ulip.catalogue');
        Route::match(['put', 'patch', 'post'], '/catalogue/{api}', [UlipCatalogueController::class, 'update'])
            ->name('admin.ulip.catalogue.update');
        Route::get('/logs', [UlipLogsController::class, 'index'])
            ->name('admin.ulip.logs');
        Route::middleware('ulip.enabled:mca')->group(function () {
            Route::get('/mca', [UlipMcaSearchController::class, 'index'])
                ->name('admin.ulip.mca.index');
            Route::post('/mca/company', [UlipMcaSearchController::class, 'company'])
                ->name('admin.ulip.mca.company');
            Route::post('/mca/directors', [UlipMcaSearchController::class, 'directors'])
                ->name('admin.ulip.mca.directors');
            Route::post('/mca/director', [UlipMcaSearchController::class, 'director'])
                ->name('admin.ulip.mca.director');
            Route::post('/mca/add-to-lead', [UlipMcaSearchController::class, 'addToLead'])
                ->name('admin.ulip.mca.add-to-lead');
        });
    });

    Route::get('/admin/crm/tickets', [CrmSupportTicketController::class, 'index'])
        ->name('admin.crm.tickets.index');
    Route::get('/admin/crm/tickets/create', [CrmSupportTicketController::class, 'create'])
        ->name('admin.crm.tickets.create');
    Route::post('/admin/crm/tickets', [CrmSupportTicketController::class, 'store'])
        ->name('admin.crm.tickets.store');
    Route::get('/admin/crm/tickets/{ticket}', [CrmSupportTicketController::class, 'show'])
        ->name('admin.crm.tickets.show');
    Route::post('/admin/crm/tickets/{ticket}/transition', [CrmSupportTicketController::class, 'transition'])
        ->name('admin.crm.tickets.transition');
    Route::post('/admin/crm/tickets/{ticket}/assign', [CrmSupportTicketController::class, 'assign'])
        ->name('admin.crm.tickets.assign');

    Route::get('/admin/support/tickets', [PlatformSupportTicketController::class, 'index'])
        ->name('admin.support.tickets.index');
    Route::get('/admin/support/tickets/assigned', [PlatformSupportTicketController::class, 'assigned'])
        ->name('admin.support.tickets.assigned');
    Route::get('/admin/support/tickets/create', [PlatformSupportTicketController::class, 'create'])
        ->name('admin.support.tickets.create');
    Route::post('/admin/support/tickets', [PlatformSupportTicketController::class, 'store'])
        ->name('admin.support.tickets.store');
    Route::get('/admin/support/tickets/{ticket}', [PlatformSupportTicketController::class, 'show'])
        ->name('admin.support.tickets.show');
    Route::post('/admin/support/tickets/{ticket}/assign', [PlatformSupportTicketController::class, 'assign'])
        ->name('admin.support.tickets.assign');
    Route::post('/admin/support/tickets/{ticket}/reply', [PlatformSupportTicketController::class, 'reply'])
        ->name('admin.support.tickets.reply');
    Route::post('/admin/support/tickets/{ticket}/internal-note', [PlatformSupportTicketController::class, 'internalNote'])
        ->name('admin.support.tickets.internal-note');
    Route::post('/admin/support/tickets/{ticket}/transition', [PlatformSupportTicketController::class, 'transition'])
        ->name('admin.support.tickets.transition');
    Route::post('/admin/support/tickets/{ticket}/escalate', [PlatformSupportTicketController::class, 'escalate'])
        ->name('admin.support.tickets.escalate');
    Route::get('/admin/support/attachments/{attachment}', [AdminSupportTicketAttachmentController::class, 'download'])
        ->name('admin.support.attachments.download');
    Route::get('/admin/support/categories', [SupportCategoryController::class, 'index'])
        ->name('admin.support.categories.index');
    Route::post('/admin/support/categories', [SupportCategoryController::class, 'store'])
        ->name('admin.support.categories.store');
    Route::get('/admin/support/configuration', [SupportConfigurationController::class, 'show'])
        ->name('admin.support.configuration.show');
    Route::post('/admin/support/configuration', [SupportConfigurationController::class, 'update'])
        ->name('admin.support.configuration.update');
    Route::get('/admin/support/reports', [SupportReportController::class, 'index'])
        ->name('admin.support.reports.index');

    Route::get('/admin/billing-profile', [PlatformBillingProfileController::class, 'legacyRedirect'])
        ->name('admin.billing-profile');
    Route::get('/admin/billing-profiles', [PlatformBillingProfileController::class, 'index'])
        ->name('admin.billing-profiles.index');
    Route::get('/admin/billing-profiles/create', [PlatformBillingProfileController::class, 'create'])
        ->name('admin.billing-profiles.create');
    Route::post('/admin/billing-profiles', [PlatformBillingProfileController::class, 'store'])
        ->name('admin.billing-profiles.store');
    Route::get('/admin/billing-profiles/{profile}', [PlatformBillingProfileController::class, 'show'])
        ->name('admin.billing-profiles.show');
    Route::get('/admin/billing-profiles/{profile}/edit', [PlatformBillingProfileController::class, 'edit'])
        ->name('admin.billing-profiles.edit');
    Route::match(['put', 'post'], '/admin/billing-profiles/{profile}', [PlatformBillingProfileController::class, 'update'])
        ->name('admin.billing-profiles.update');
    Route::post('/admin/billing-profiles/{profile}/deactivate', [PlatformBillingProfileController::class, 'deactivate'])
        ->name('admin.billing-profiles.deactivate');
    Route::post('/admin/billing-profiles/{profile}/reactivate', [PlatformBillingProfileController::class, 'reactivate'])
        ->name('admin.billing-profiles.reactivate');
    Route::get('/admin/billing-profiles/{profile}/logo', [PlatformBillingProfileController::class, 'logo'])
        ->name('admin.billing-profiles.logo');

    Route::get('/admin/roles', [RolePermissionController::class, 'index'])
        ->name('admin.roles.index');
    Route::post('/admin/roles', [RolePermissionController::class, 'store'])
        ->name('admin.roles.store');
    Route::get('/admin/roles/{role}/edit', [RolePermissionController::class, 'edit'])
        ->name('admin.roles.edit');
    Route::put('/admin/roles/{role}', [RolePermissionController::class, 'update'])
        ->name('admin.roles.update');
    Route::put('/admin/roles/{role}/permissions', [RolePermissionController::class, 'syncPermissions'])
        ->name('admin.roles.permissions.sync');
    Route::post('/admin/roles/{role}/toggle', [RolePermissionController::class, 'toggle'])
        ->name('admin.roles.toggle');

    Route::get('/admin/subscription-invoices', [SubscriptionInvoiceController::class, 'index'])
        ->name('admin.subscription-invoices');
    Route::get('/admin/subscription-invoices/create', [SubscriptionPreInvoiceController::class, 'create'])
        ->name('admin.subscription-invoices.create');
    Route::post('/admin/subscription-invoices/quote', [SubscriptionPreInvoiceController::class, 'quote'])
        ->name('admin.subscription-invoices.quote');
    Route::post('/admin/subscription-invoices', [SubscriptionPreInvoiceController::class, 'store'])
        ->name('admin.subscription-invoices.store');
    Route::get('/admin/subscription-invoices/{invoice}', [SubscriptionInvoiceController::class, 'show'])
        ->name('admin.subscription-invoices.show');
    Route::get('/admin/subscription-invoices/{invoice}/edit', [SubscriptionPreInvoiceController::class, 'edit'])
        ->name('admin.subscription-invoices.edit');
    Route::put('/admin/subscription-invoices/{invoice}', [SubscriptionPreInvoiceController::class, 'update'])
        ->name('admin.subscription-invoices.update');
    Route::get('/admin/subscription-invoices/{invoice}/suggested-number', [SubscriptionInvoiceController::class, 'suggestedNumber'])
        ->name('admin.subscription-invoices.suggested-number');
    Route::get('/admin/subscription-invoices/{invoice}/download', [SubscriptionInvoiceController::class, 'download'])
        ->name('admin.subscription-invoices.download');
    Route::post('/admin/subscription-invoices/{invoice}/approve', [SubscriptionInvoiceController::class, 'approve'])
        ->name('admin.subscription-invoices.approve');
    Route::post('/admin/subscription-invoices/{invoice}/credit-note', [SubscriptionInvoiceController::class, 'issueCreditNote'])
        ->name('admin.subscription-invoices.credit-note');
    Route::post('/admin/subscription-invoices/{invoice}/cancel', [SubscriptionPreInvoiceController::class, 'cancel'])
        ->name('admin.subscription-invoices.cancel');
    Route::post('/admin/subscription-invoices/{invoice}/email', [SubscriptionPreInvoiceController::class, 'email'])
        ->name('admin.subscription-invoices.email');
    Route::post('/admin/subscription-invoices/{invoice}/payments', [SubscriptionPreInvoiceController::class, 'recordPayment'])
        ->name('admin.subscription-invoices.payments.store');
    Route::post('/admin/subscription-invoices/{invoice}/payments/{payment}/verify', [SubscriptionPreInvoiceController::class, 'verifyPayment'])
        ->name('admin.subscription-invoices.payments.verify');
    Route::post('/admin/subscription-invoices/{invoice}/payments/{payment}/reject', [SubscriptionPreInvoiceController::class, 'rejectPayment'])
        ->name('admin.subscription-invoices.payments.reject');
    Route::get('/admin/subscription-invoices/{invoice}/payments/{payment}/proof', [SubscriptionPreInvoiceController::class, 'proof'])
        ->name('admin.subscription-invoices.payments.proof');
    Route::post('/admin/subscription-invoices/{invoice}/link-company', [SubscriptionPreInvoiceController::class, 'linkCompany'])
        ->name('admin.subscription-invoices.link-company');
    Route::post('/admin/subscription-invoices/{invoice}/activate', [SubscriptionPreInvoiceController::class, 'activate'])
        ->name('admin.subscription-invoices.activate');

    Route::get('/admin/direct-payments', [DirectSubscriptionPaymentController::class, 'index'])
        ->name('admin.direct-payments.index');
    Route::get('/admin/direct-payments/create', [DirectSubscriptionPaymentController::class, 'create'])
        ->name('admin.direct-payments.create');
    Route::post('/admin/direct-payments/quote', [DirectSubscriptionPaymentController::class, 'quote'])
        ->name('admin.direct-payments.quote');
    Route::post('/admin/direct-payments', [DirectSubscriptionPaymentController::class, 'store'])
        ->name('admin.direct-payments.store');
    Route::get('/admin/direct-payments/{receipt}', [DirectSubscriptionPaymentController::class, 'show'])
        ->name('admin.direct-payments.show');
    Route::post('/admin/direct-payments/{receipt}/verify', [DirectSubscriptionPaymentController::class, 'verify'])
        ->name('admin.direct-payments.verify');
    Route::post('/admin/direct-payments/{receipt}/reject', [DirectSubscriptionPaymentController::class, 'reject'])
        ->name('admin.direct-payments.reject');
    Route::get('/admin/direct-payments/{receipt}/proof', [DirectSubscriptionPaymentController::class, 'proof'])
        ->name('admin.direct-payments.proof');

    Route::get('/admin/pre-invoices', [SubscriptionPreInvoiceController::class, 'index'])
        ->name('admin.pre-invoices.index');
    Route::get('/admin/pre-invoices/create', fn () => redirect()->route('admin.subscription-invoices.create', request()->query()))
        ->name('admin.pre-invoices.create');
    Route::get('/admin/pre-invoices/{pre_invoice}', [SubscriptionPreInvoiceController::class, 'show'])
        ->name('admin.pre-invoices.show');

    Route::get('/admin/subscription-catalogue', [SubscriptionCatalogueController::class, 'index'])
        ->name('admin.subscription-catalogue');
    Route::post('/admin/subscription-catalogue/plans', [SubscriptionCatalogueController::class, 'storePlan'])
        ->name('admin.subscription-catalogue.plans.store');
    Route::put('/admin/subscription-catalogue/plans/{plan}', [SubscriptionCatalogueController::class, 'updatePlan'])
        ->name('admin.subscription-catalogue.plans.update');
    Route::put('/admin/subscription-catalogue/plans/{plan}/period-prices', [SubscriptionCatalogueController::class, 'syncPlanPeriodPrices'])
        ->name('admin.subscription-catalogue.plans.period-prices');
    Route::post('/admin/subscription-catalogue/addons', [SubscriptionCatalogueController::class, 'storeAddon'])
        ->name('admin.subscription-catalogue.addons.store');
    Route::put('/admin/subscription-catalogue/addons/{addon}', [SubscriptionCatalogueController::class, 'updateAddon'])
        ->name('admin.subscription-catalogue.addons.update');
    Route::put('/admin/subscription-catalogue/addons/{addon}/period-prices', [SubscriptionCatalogueController::class, 'syncAddonPeriodPrices'])
        ->name('admin.subscription-catalogue.addons.period-prices');
    Route::post('/admin/subscription-catalogue/billing-periods', [SubscriptionCatalogueController::class, 'storeBillingPeriod'])
        ->name('admin.subscription-catalogue.billing-periods.store');
    Route::put('/admin/subscription-catalogue/billing-periods/{period}', [SubscriptionCatalogueController::class, 'updateBillingPeriod'])
        ->name('admin.subscription-catalogue.billing-periods.update');
    Route::post('/admin/subscription-catalogue/capacity-rules', [SubscriptionCatalogueController::class, 'storeCapacityRule'])
        ->name('admin.subscription-catalogue.capacity-rules.store');
    Route::put('/admin/subscription-catalogue/capacity-rules/{rule}', [SubscriptionCatalogueController::class, 'updateCapacityRule'])
        ->name('admin.subscription-catalogue.capacity-rules.update');
    Route::put('/admin/subscription-catalogue/lifecycle-policy', [SubscriptionCatalogueController::class, 'updateLifecyclePolicy'])
        ->name('admin.subscription-catalogue.lifecycle-policy.update');
    Route::put('/admin/subscription-catalogue/pricing-policy', [SubscriptionCatalogueController::class, 'updatePricingPolicy'])
        ->name('admin.subscription-catalogue.pricing-policy.update');
    Route::post('/admin/subscription-catalogue/discount-rules', [SubscriptionCatalogueController::class, 'storeDiscountRule'])
        ->name('admin.subscription-catalogue.discount-rules.store');
    Route::put('/admin/subscription-catalogue/discount-rules/{rule}', [SubscriptionCatalogueController::class, 'updateDiscountRule'])
        ->name('admin.subscription-catalogue.discount-rules.update');
    Route::post('/admin/subscription-catalogue/versions/draft', [SubscriptionCatalogueController::class, 'createDraftVersion'])
        ->name('admin.subscription-catalogue.versions.draft');
    Route::get('/admin/subscription-catalogue/versions/{version}/impact', [SubscriptionCatalogueController::class, 'previewVersionImpact'])
        ->name('admin.subscription-catalogue.versions.impact');
    Route::post('/admin/subscription-catalogue/versions/{version}/publish', [SubscriptionCatalogueController::class, 'publishVersion'])
        ->name('admin.subscription-catalogue.versions.publish');
    Route::put('/admin/subscription-catalogue/gst', [SubscriptionCatalogueController::class, 'updateGst'])
        ->name('admin.subscription-catalogue.gst.update');
    Route::get('/admin/subscription-calculator', [SubscriptionCalculatorController::class, 'index'])
        ->name('admin.subscription-calculator');
    Route::post('/admin/subscription-calculator/quote', [SubscriptionCalculatorController::class, 'quote'])
        ->name('admin.subscription-calculator.quote');
    Route::get('/admin/subscription-promo-codes', [SubscriptionPromoCodeController::class, 'index'])
        ->name('admin.subscription-promo-codes.index');
    Route::post('/admin/subscription-promo-codes', [SubscriptionPromoCodeController::class, 'store'])
        ->name('admin.subscription-promo-codes.store');
    Route::put('/admin/subscription-promo-codes/{promoCode}', [SubscriptionPromoCodeController::class, 'update'])
        ->name('admin.subscription-promo-codes.update');
    Route::delete('/admin/subscription-promo-codes/{promoCode}', [SubscriptionPromoCodeController::class, 'destroy'])
        ->name('admin.subscription-promo-codes.destroy');

    Route::get('/admin/gst-rates', [GstRateController::class, 'index'])
        ->name('admin.gst-rates');
    Route::get('/admin/communication-templates', [CommunicationTemplateController::class, 'index'])
        ->name('admin.communication-templates.index');
    Route::post('/admin/communication-templates', [CommunicationTemplateController::class, 'store'])
        ->name('admin.communication-templates.store');
    Route::post('/admin/communication-templates/preview', [CommunicationTemplateController::class, 'preview'])
        ->name('admin.communication-templates.preview');
    Route::put('/admin/communication-templates/{communicationTemplate}', [CommunicationTemplateController::class, 'update'])
        ->name('admin.communication-templates.update');
    Route::get('/admin/communication-providers', [CommunicationProviderController::class, 'index'])
        ->name('admin.communication-providers.index');
    Route::put('/admin/communication-providers/{providerKey}', [CommunicationProviderController::class, 'update'])
        ->name('admin.communication-providers.update');
    Route::post('/admin/communication-providers/{providerKey}/health', [CommunicationProviderController::class, 'checkHealth'])
        ->name('admin.communication-providers.health');
    Route::get('/admin/payment-gateway/razorpay', [PaymentGatewayConfigController::class, 'edit'])
        ->name('admin.payment-gateway.razorpay.edit');
    Route::put('/admin/payment-gateway/razorpay', [PaymentGatewayConfigController::class, 'update'])
        ->name('admin.payment-gateway.razorpay.update');
    Route::post('/admin/payment-gateway/razorpay/health', [PaymentGatewayConfigController::class, 'checkHealth'])
        ->name('admin.payment-gateway.razorpay.health');
    Route::get('/admin/communication-deliveries', [CommunicationDeliveryController::class, 'index'])
        ->name('admin.communication-deliveries.index');
    Route::post('/admin/communication-deliveries/{deliveryRequest}/reconcile', [CommunicationDeliveryController::class, 'reconcile'])
        ->name('admin.communication-deliveries.reconcile');
    Route::middleware('whatsapp.enabled')->prefix('admin/whatsapp')->name('admin.whatsapp.')->group(function (): void {
        Route::get('/settings', [AdminWhatsAppController::class, 'settings'])->name('settings');
        Route::post('/settings/test', [AdminWhatsAppController::class, 'testConnection'])
            ->middleware('throttle:10,1')
            ->name('test-connection');
        Route::get('/templates', [AdminWhatsAppController::class, 'templates'])->name('templates');
        Route::post('/templates/sync', [AdminWhatsAppController::class, 'syncTemplates'])
            ->middleware('throttle:10,1')
            ->name('templates.sync');
        Route::put('/template-mappings', [AdminWhatsAppController::class, 'saveMapping'])->name('mappings.save');
        Route::delete('/template-mappings/{mapping}', [AdminWhatsAppController::class, 'removeMapping'])->name('mappings.remove');
        Route::get('/history', [AdminWhatsAppController::class, 'history'])->name('history');
        Route::get('/usage', [AdminWhatsAppController::class, 'usage'])->name('usage');
    });
    Route::post('/admin/gst-rates', [GstRateController::class, 'store'])
        ->name('admin.gst-rates.store');
    Route::post('/admin/gst-rates/{rate}/deactivate', [GstRateController::class, 'deactivate'])
        ->name('admin.gst-rates.deactivate');

    Route::get('/admin/locations', [LocationController::class, 'index'])
        ->name('admin.locations.index');
    Route::post('/admin/locations/cities', [LocationController::class, 'storeCity'])
        ->name('admin.locations.cities.store');
    Route::post('/admin/locations/cities/{city}/toggle', [LocationController::class, 'toggleCity'])
        ->name('admin.locations.cities.toggle');

    Route::get('/admin/states', [LocationController::class, 'statesIndex'])
        ->name('admin.states.index');
    Route::post('/admin/states', [LocationController::class, 'storeState'])
        ->name('admin.states.store');
    Route::post('/admin/states/{state}/toggle', [LocationController::class, 'toggleState'])
        ->name('admin.states.toggle');

    Route::get('/admin/cities', [LocationController::class, 'citiesIndex'])
        ->name('admin.cities.index');
    Route::post('/admin/cities', [LocationController::class, 'storeCity'])
        ->name('admin.cities.store');
    Route::post('/admin/cities/{city}/toggle', [LocationController::class, 'toggleCity'])
        ->name('admin.cities.toggle');

    Route::get('/admin/tds-rules', [TdsRuleController::class, 'index'])
        ->name('admin.tds-rules');
    Route::post('/admin/tds-rules', [TdsRuleController::class, 'store'])
        ->name('admin.tds-rules.store');
    Route::put('/admin/tds-rules/{rule}', [TdsRuleController::class, 'update'])
        ->name('admin.tds-rules.update');
    Route::post('/admin/tds-rules/evaluate', [TdsRuleController::class, 'evaluate'])
        ->name('admin.tds-rules.evaluate');
});

require __DIR__.'/settings.php';
