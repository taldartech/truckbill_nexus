<?php

namespace Database\Seeders;

use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Delivery\BrokerDeliveryService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyCombinedPaymentService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\Enums\SupportTicketPriority;
use App\Domains\Crm\Enums\SupportTicketStatus;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\SupportTicketService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Enquiry\EnquiryAssignmentService;
use App\Domains\Enquiry\EnquiryBookingDetailsService;
use App\Domains\Enquiry\EnquiryConversionService;
use App\Domains\Enquiry\EnquiryQuotationService;
use App\Domains\Enquiry\EnquiryService;
use App\Domains\Geography\GeographyLookupService;
use App\Domains\Master\Catalogue\DefaultExpenseCategoryCatalogue;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Station\StationService;
use App\Domains\Master\TyreLayout\TyreLayoutService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\DocumentNumberConfigurationService;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportBatchStatus;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\ExpenseColumnMapper;
use App\Domains\OwnFleet\ExpenseImport\ExpenseImportPreviewService;
use App\Domains\OwnFleet\GeneralExpense\GeneralExpenseService;
use App\Domains\OwnFleet\Toll\TollPlazaMatcher;
use App\Domains\OwnFleet\Toll\TripTollSyncService;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyTripOrchestrator;
use App\Domains\OwnFleet\Trip\OwnFleetRouteService;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\OwnFleetAssets\Batteries\BatteryService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Maintenance\MaintenanceMasterService;
use App\Domains\OwnFleetAssets\Maintenance\ServiceScheduleService;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Print\InvoicePrintTerms;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\InternalSystemRoles;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceIssuanceService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\SupportTicketService as PlatformSupportTicketService;
use App\Domains\Ulip\Enums\TollCategory;
use App\Models\BankCashAccount;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\BrokerInvoice;
use App\Models\City;
use App\Models\CommunicationConsent;
use App\Models\CommunicationDeliveryRequest;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\DocumentNumberConfiguration;
use App\Models\Enquiry;
use App\Models\EnquiryExternalReference;
use App\Models\ExpenseImportBatch;
use App\Models\FleetStore;
use App\Models\GeneralExpense;
use App\Models\GstRate;
use App\Models\InternalRoleAssignment;
use App\Models\InventoryPurchase;
use App\Models\JobCard;
use App\Models\LinkedBiltyGroup;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\MaintenanceTaskMaster;
use App\Models\OwnerCatalogueItem;
use App\Models\OwnerTyreLayout;
use App\Models\Party;
use App\Models\PaymentIntent;
use App\Models\PaymentMode;
use App\Models\Permission;
use App\Models\PlatformBillingProfile;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SparePart;
use App\Models\State;
use App\Models\Station;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPromoCode;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportTicket as PlatformSupportTicket;
use App\Models\Support\SupportTicketAttachment;
use App\Models\TollPlaza;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\TripTollTransaction;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleDriverAssignment;
use App\Models\VehicleEchallan;
use App\Models\VehicleFastag;
use App\Models\VehicleMaintenanceRecord;
use App\Models\WhatsAppCompanySetting;
use App\Models\Workshop;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditWriter;
use App\Support\Database\SoftDeleteUniqueIndex;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Opt-in local/testing demo workspace (companies, roles, masters, enquiries).
 *
 * Never called by DatabaseSeeder. Refuse production.
 *
 *   LOCAL_DEMO_PASSWORD=... php artisan db:seed --class=LocalDemoWorkspaceSeeder
 *   LOCAL_DEMO_PROFILE=small|standard|large (default: standard)
 *
 * Passwords come only from LOCAL_DEMO_PASSWORD (required). Never logged.
 */
class LocalDemoWorkspaceSeeder extends Seeder
{
    public const FIXTURE_NAMESPACE = 'truckbill.local-demo';

    public const COMPANY_A_NAME = 'Demo Logistics Alpha';

    public const COMPANY_B_NAME = 'Demo Freight Beta';

    /** Single-branch (HO only) company owned by Owner A — multi-company Owner fixture. */
    public const COMPANY_C_NAME = 'Demo Solo Gamma';

    /** Deactivated company owned by Owner A — limited Owner Panel fixture. */
    public const COMPANY_D_NAME = 'Demo Suspended Delta';

    /** Broker-only company (no OwnFleet / Partload / Accounting) for capability & Driver Master demos. */
    public const COMPANY_BROKER_NAME = 'Demo Broker Express';

    public const OWNER_A_EMAIL = 'owner.alpha@demo.test';

    public const OWNER_B_EMAIL = 'owner.beta@demo.test';

    public const OWNER_BROKER_EMAIL = 'owner.broker@demo.test';

    public const MANAGER_A_EMAIL = 'manager.alpha@demo.test';

    public const OPERATOR_A_EMAIL = 'operator.alpha@demo.test';

    public const VIEWER_A_EMAIL = 'viewer.alpha@demo.test';

    public const RESTRICTED_A_EMAIL = 'restricted.alpha@demo.test';

    public const NO_ACCESS_EMAIL = 'noaccess.demo@demo.test';

    public const ROLE_MANAGER = 'demo.enquiry_manager';

    public const ROLE_OPERATOR = 'demo.enquiry_operator';

    public const ROLE_VIEWER = 'demo.enquiry_viewer';

    public function run(): void
    {
        if (! App::environment(['local', 'testing'])) {
            $this->command?->error('LocalDemoWorkspaceSeeder is blocked outside local/testing.');

            throw new RuntimeException('LocalDemoWorkspaceSeeder refused: environment is not local/testing.');
        }

        $password = trim((string) config('local_demo.password', ''));
        if ($password === '') {
            throw new RuntimeException(
                'Set LOCAL_DEMO_PASSWORD before seeding the local demo workspace (value is never committed).'
            );
        }

        $profile = strtolower((string) config('local_demo.profile', 'standard'));
        if (! in_array($profile, ['small', 'standard', 'large'], true)) {
            throw new RuntimeException('LOCAL_DEMO_PROFILE must be small, standard, or large.');
        }

        $this->call(RbacSeeder::class);
        $this->call(IndiaGeographySeeder::class);
        $this->call(PaymentModeSeeder::class);
        $this->call(GstRateSeeder::class);
        $this->call(SubscriptionCatalogueSeeder::class);
        $this->call(TdsReferenceRulesSeeder::class);
        $this->call(CommunicationFoundationSeeder::class);
        $this->call(UlipApiCatalogueSeeder::class);

        $this->ensureDemoRoles();

        $workspace = app(CompanyWorkspaceService::class);
        $access = app(CompanyAccessService::class);
        $rbac = app(RoleAssignmentService::class);
        $parties = app(PartyService::class);
        $enquiries = app(EnquiryService::class);
        $lorryReceipts = app(LorryReceiptService::class);
        $contracts = app(CompanySubscriptionContractService::class);

        $alpha = $this->seedCompanyWorkspace(
            workspace: $workspace,
            access: $access,
            rbac: $rbac,
            parties: $parties,
            enquiries: $enquiries,
            lorryReceipts: $lorryReceipts,
            contracts: $contracts,
            password: $password,
            profile: $profile,
            ownerEmail: self::OWNER_A_EMAIL,
            ownerName: 'Demo Alpha Owner',
            companyName: self::COMPANY_A_NAME,
            headOfficeName: 'Mumbai HO',
            secondBranchName: 'Pune Branch',
            withFullStaff: true,
        );

        $beta = $this->seedCompanyWorkspace(
            workspace: $workspace,
            access: $access,
            rbac: $rbac,
            parties: $parties,
            enquiries: $enquiries,
            lorryReceipts: $lorryReceipts,
            contracts: $contracts,
            password: $password,
            profile: $profile,
            ownerEmail: self::OWNER_B_EMAIL,
            ownerName: 'Demo Beta Owner',
            companyName: self::COMPANY_B_NAME,
            headOfficeName: 'Ahmedabad HO',
            secondBranchName: 'Surat Branch',
            withFullStaff: false,
        );

        // Owner A second company: HO only (no second branch) for multi-company switcher + capacity demos.
        $this->seedMinimalOwnedCompany(
            workspace: $workspace,
            ownerEmail: self::OWNER_A_EMAIL,
            companyName: self::COMPANY_C_NAME,
            headOfficeName: 'Gamma HO',
            createSecondBranch: false,
        );

        // Owner A deactivated company for limited Owner Panel (admin_billing_only) demos.
        $suspended = $this->seedMinimalOwnedCompany(
            workspace: $workspace,
            ownerEmail: self::OWNER_A_EMAIL,
            companyName: self::COMPANY_D_NAME,
            headOfficeName: 'Delta HO',
            createSecondBranch: false,
        );
        if ($suspended->deactivated_at === null) {
            $sa = $this->ensureSuperAdminUser('sa.demo.lifecycle@demo.test', 'Demo Lifecycle SA', $password);
            $workspace->deactivateCompany($sa, $suspended, 'Local demo: suspended company fixture');
        }

        $this->seedBrokerOnlyWorkspace(
            workspace: $workspace,
            access: $access,
            rbac: $rbac,
            parties: $parties,
            contracts: $contracts,
            password: $password,
        );

        $this->ensureCustomerUser(self::NO_ACCESS_EMAIL, 'Demo No Access', $password);

        $sa = $this->ensureSuperAdminUser('sa.demo.lifecycle@demo.test', 'Demo Lifecycle SA', $password);
        $this->ensureDemoPlatformBillingProfile($sa);
        $this->ensureDemoSubscriptionInvoice($sa, $alpha['company']);
        $this->ensureDemoBackdatedPendingInvoice($beta['company']);
        $this->ensureDemoCommunicationsFixtures($alpha['company'], $alpha['owner']);
        $this->seedCrmFixtures($sa, $password);
        $this->seedAuditCertificationPersonas($sa, $password, $alpha['company'], $alpha['owner']);
        $this->call(SupportCategorySeeder::class);
        $this->seedPlatformSupportDemo($alpha);
        $this->seedCertificationDynamicRouteFixtures($alpha);
        $this->seedDocumentNumberConfiguration($alpha['company'], $alpha['owner']);

        Auth::logout();

        $this->command?->info('Local demo workspace ready (profile='.$profile.').');
        $this->command?->info('Company A: '.self::COMPANY_A_NAME.' ('.$alpha['company']->id.')');
        $this->command?->info('Personas use @demo.test emails — set LOCAL_DEMO_PASSWORD to authenticate.');
        $this->command?->warn('Not invoked by DatabaseSeeder. Never run in production.');
    }

    /**
     * @return array{owner: User, company: Company, head: Branch, second: Branch}
     */
    private function seedCompanyWorkspace(
        CompanyWorkspaceService $workspace,
        CompanyAccessService $access,
        RoleAssignmentService $rbac,
        PartyService $parties,
        EnquiryService $enquiries,
        LorryReceiptService $lorryReceipts,
        CompanySubscriptionContractService $contracts,
        string $password,
        string $profile,
        string $ownerEmail,
        string $ownerName,
        string $companyName,
        string $headOfficeName,
        string $secondBranchName,
        bool $withFullStaff,
    ): array {
        $owner = $this->ensureCustomerUser($ownerEmail, $ownerName, $password);

        $company = Company::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', $companyName)
            ->first();

        if ($company === null) {
            $company = $workspace->createCompany($owner, $companyName, $headOfficeName);
        }

        // PO-MASTER-COMPANY-VISIBILITY demo: Alpha = Shared, Beta = Branch-wise Restricted.
        $visibility = str_contains(strtolower($companyName), 'beta')
            ? DataVisibility::BranchWiseRestricted
            : DataVisibility::SharedData;
        if ($company->data_visibility !== $visibility) {
            $company->forceFill(['data_visibility' => $visibility])->save();
        }

        $this->ensureDemoInvoiceTerms($company);

        $head = $company->branches()->where('name', $headOfficeName)->whereNull('deactivated_at')->first()
            ?? $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->firstOrFail();

        if ($head->name !== $headOfficeName) {
            $head->forceFill(['name' => $headOfficeName])->save();
        }

        $second = $company->branches()->where('name', $secondBranchName)->whereNull('deactivated_at')->first();
        if ($second === null) {
            $second = $workspace->createBranch($company, $secondBranchName, 'Local demo: create second branch');
        }

        $ownerMembership = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $owner->id)
            ->whereNull('deactivated_at')
            ->firstOrFail();

        $ownerHeadAssignment = $this->ensureBranchAssignment($workspace, $ownerMembership, $head);
        $this->ensureBranchRole($rbac, $owner, $ownerMembership, $head, $ownerHeadAssignment, self::ROLE_MANAGER);

        $ownerSecondAssignment = $this->ensureBranchAssignment($workspace, $ownerMembership, $second);
        $this->ensureBranchRole($rbac, $owner, $ownerMembership, $second, $ownerSecondAssignment, self::ROLE_MANAGER);

        if ($withFullStaff) {
            $this->seedStaffMember(
                $workspace,
                $rbac,
                $owner,
                $company,
                $head,
                self::MANAGER_A_EMAIL,
                'Demo Alpha Manager',
                $password,
                self::ROLE_MANAGER,
            );
            $this->seedStaffMember(
                $workspace,
                $rbac,
                $owner,
                $company,
                $head,
                self::OPERATOR_A_EMAIL,
                'Demo Alpha Operator',
                $password,
                self::ROLE_OPERATOR,
            );
            $this->seedStaffMember(
                $workspace,
                $rbac,
                $owner,
                $company,
                $second,
                self::VIEWER_A_EMAIL,
                'Demo Alpha Viewer',
                $password,
                self::ROLE_VIEWER,
            );
            $this->seedStaffMember(
                $workspace,
                $rbac,
                $owner,
                $company,
                $second,
                self::RESTRICTED_A_EMAIL,
                'Demo Alpha Restricted',
                $password,
                'customer.viewer_no_freight',
            );
        }

        Auth::login($owner);

        $catalogues = $this->ensureCatalogues($owner, $company);
        $customerParty = $this->ensureParty(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':customer-1',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Retail Customer' : 'Beta Industrial Customer',
            [PartyRoleType::Customer->value],
            $companyName === self::COMPANY_A_NAME ? 'Mumbai' : 'Ahmedabad',
        );
        // Bills the loaded return leg of the Round Trip fixture (PO-P4-ROUND-TRIP-CUSTOMER).
        $returnCustomerParty = $this->ensureParty(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':customer-2',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Return Customer' : 'Beta Return Customer',
            [PartyRoleType::Customer->value],
            $companyName === self::COMPANY_A_NAME ? 'Pune' : 'Surat',
        );
        if ($companyName === self::COMPANY_A_NAME && $customerParty->default_bilty_charge === null) {
            // Partload-entitled demo customer showcases the conditional Partload Default Charges section.
            $customerParty->forceFill([
                'default_bilty_charge' => '50.00',
                'default_bilty_charge_type' => 'fixed',
                'default_surcharge' => '2.50',
                'default_surcharge_type' => 'percentage',
            ])->save();
        }

        // Shared Data companies store masters with null branch_id so every
        // authorized branch can use them; Branch-wise Restricted keeps head scope.
        $masterScopeBranch = $visibility === DataVisibility::SharedData ? null : $head;

        $transporterParty = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $masterScopeBranch,
            'demo-party:'.$company->id.':transporter-1',
            $companyName === self::COMPANY_A_NAME ? 'Konkan Transporters' : 'Saurashtra Carriers',
            $this->payeeRoles([
                'pan' => 'ABCDE'.str_pad(substr((string) abs(crc32($company->id)), 0, 4), 4, '0').'F',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 4,
            ], truckOwner: true, transporter: true),
            $companyName === self::COMPANY_A_NAME ? 'Thane' : 'Rajkot',
            [
                'short_name' => $companyName === self::COMPANY_A_NAME ? 'Konkan' : 'Saurashtra',
                'bank_name' => 'State Bank of India',
                'bank_account_holder_name' => $companyName === self::COMPANY_A_NAME ? 'Konkan Transporters' : 'Saurashtra Carriers',
                'bank_account_number' => $companyName === self::COMPANY_A_NAME ? '30112233445566' : '30998877665544',
                'bank_ifsc' => 'SBIN0001234',
                'bank_short_name' => $companyName === self::COMPANY_A_NAME ? 'KONKAN SBI' : 'SAURASHTRA SBI',
            ],
        );

        $consignorParty = $this->ensureParty(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':consignor-1',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Consignor Mills' : 'Beta Consignor Works',
            [PartyRoleType::Customer->value],
            $companyName === self::COMPANY_A_NAME ? 'Pune' : 'Surat',
        );

        $consigneeParty = $this->ensureParty(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':consignee-1',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Consignee Depot' : 'Beta Consignee Yard',
            [PartyRoleType::Customer->value],
            $companyName === self::COMPANY_A_NAME ? 'Nagpur' : 'Vadodara',
        );

        $partyCount = match ($profile) {
            'small' => 2,
            'large' => 28,
            default => 8,
        };

        for ($i = 2; $i <= $partyCount; $i++) {
            $this->ensureParty(
                $parties,
                $owner,
                $company,
                $i % 2 === 0 ? $head : $second,
                'demo-party:'.$company->id.':extra-'.$i,
                'Demo Party '.$i.' '.$company->name,
                [PartyRoleType::Customer->value],
                $i % 2 === 0 ? 'Nashik' : 'Kolhapur',
            );
        }

        $primaryDriver = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':driver-primary',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Primary Driver' : 'Beta Primary Driver',
            [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'permanent',
                        'license_number' => $companyName === self::COMPANY_A_NAME
                            ? 'MH12 20180001234'
                            : 'MH12P5'.substr((string) abs(crc32($company->id.'p')), 0, 6),
                        'license_expiry' => CarbonImmutable::now()->addYears(2)->toDateString(),
                        'joining_date' => '2024-06-01',
                    ],
                ],
            ],
            $companyName === self::COMPANY_A_NAME ? 'Pune' : 'Ahmedabad',
        );
        $pendingTripDriver = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':driver-primary-pend',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Trip Driver' : 'Beta Trip Driver',
            [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'permanent',
                        'license_number' => 'MH12P6'.substr((string) abs(crc32($company->id.'pend')), 0, 6),
                        'license_expiry' => CarbonImmutable::now()->addYears(2)->toDateString(),
                        'joining_date' => '2024-06-01',
                    ],
                ],
            ],
            $companyName === self::COMPANY_A_NAME ? 'Pune' : 'Ahmedabad',
        );
        $freeVehicleDriver = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':driver-primary-free',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Fleet Driver' : 'Beta Fleet Driver',
            [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'permanent',
                        'license_number' => 'MH12P7'.substr((string) abs(crc32($company->id.'free')), 0, 6),
                        'license_expiry' => CarbonImmutable::now()->addYears(2)->toDateString(),
                        'joining_date' => '2024-06-01',
                    ],
                ],
            ],
            $companyName === self::COMPANY_A_NAME ? 'Pune' : 'Ahmedabad',
        );
        $substituteDriver = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':driver-sub',
            $companyName === self::COMPANY_A_NAME ? 'Alpha Substitute Driver' : 'Beta Substitute Driver',
            [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'temporary',
                        'license_number' => 'MH12S5'.substr((string) abs(crc32($company->id.'sub')), 0, 6),
                        'license_expiry' => CarbonImmutable::now()->addYears(2)->toDateString(),
                    ],
                ],
            ],
            $companyName === self::COMPANY_A_NAME ? 'Nashik' : 'Surat',
        );

        $vehicleHead = $this->ensureVehicle(
            $company,
            $head,
            'MH12DEMO'.substr((string) crc32($company->id.'1'), 0, 4),
            ownership: VehicleOwnership::Own,
            primaryDriverPartyId: $primaryDriver->id,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        // Separate Own vehicle for the Pending-trip demo fixture so invoice
        // fixtures can complete trips on $vehicleHead without violating Rules §9
        // (one active Pending/In Progress trip per Own vehicle).
        $vehiclePendingTrip = $this->ensureVehicle(
            $company,
            $head,
            'MH12PEND'.substr((string) crc32($company->id.'pend'), 0, 4),
            ownership: VehicleOwnership::Own,
            primaryDriverPartyId: $pendingTripDriver->id,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        // Dedicated free Own vehicle for browser / operator journeys — never
        // attached to seeded Pending or invoice trips (overlap protection stays on PEND).
        $vehicleFree = $this->ensureVehicle(
            $company,
            $head,
            'MH12FREE'.substr((string) crc32($company->id.'free'), 0, 4),
            ownership: VehicleOwnership::Own,
            primaryDriverPartyId: $freeVehicleDriver->id,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        // Official ULIP ECHALLAN staging sample used by Truck Master Fetch Details.
        $echallanVehicle = $this->ensureVehicle(
            $company,
            $head,
            'UP93BK9110',
            ownership: VehicleOwnership::Own,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        $this->ensureDemoEchallans($company, $echallanVehicle);
        // Official ULIP VAHAN/04 staging sample used by Truck Master Fetch Details.
        $this->ensureVehicle(
            $company,
            $head,
            'TN28AQ3165',
            ownership: VehicleOwnership::Own,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        // Official ULIP TGVAHAN/01 staging sample used by Truck Create Telangana fetch.
        $this->ensureVehicle(
            $company,
            $head,
            'TG08T1024',
            ownership: VehicleOwnership::Own,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        // Official ULIP VAHAN/05 staging sample used by Truck Create chassis fetch.
        $this->ensureVehicle(
            $company,
            $head,
            'UP32NY5563',
            ownership: VehicleOwnership::Own,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
            chassisNumber: 'MBJTYKL1SPK188136',
            engineNumber: '62242',
        );
        $vehicleRoundTrip = $this->ensureVehicle(
            $company,
            $head,
            'MH12RT'.substr((string) crc32($company->id.'rt'), 0, 4),
            ownership: VehicleOwnership::Own,
            primaryDriverPartyId: $primaryDriver->id,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        $vehicleMultiPoint = $this->ensureVehicle(
            $company,
            $head,
            'MH12MP'.substr((string) crc32($company->id.'mp'), 0, 4),
            ownership: VehicleOwnership::Own,
            primaryDriverPartyId: $freeVehicleDriver->id,
            truckTypeId: $catalogues['truck']->id,
            tyreLayoutId: $catalogues['tyre']->id,
        );
        foreach ([$vehicleHead, $vehiclePendingTrip, $vehicleFree, $vehicleRoundTrip, $vehicleMultiPoint] as $ownTruck) {
            $ownTruck->forceFill([
                'capacity_mt' => $ownTruck->capacity_mt ?? '16.000',
                'default_mileage_km_per_liter' => $ownTruck->default_mileage_km_per_liter ?? '4.50',
                'fuel_tank_capacity_ltr' => $ownTruck->fuel_tank_capacity_ltr ?? '320.00',
            ])->save();
        }
        $midStation = $companyName === self::COMPANY_A_NAME
            ? $this->ensureStation($owner, 'Pune Terminal', 'Maharashtra', 'Pune')
            : $this->ensureStation($owner, 'Surat Terminal', 'Gujarat', 'Surat');
        $this->ensureOwnFleetDriverHistoryFixtures(
            $company,
            $head,
            $owner,
            $vehicleFree,
            $substituteDriver,
        );
        $marketVehicle = $this->ensureVehicle(
            $company,
            $masterScopeBranch ?? $second,
            'MH14DEMO'.substr((string) crc32($company->id.'2'), 0, 4),
            ownership: VehicleOwnership::Market,
            primaryDriverPartyId: null,
            truckTypeId: $catalogues['truck']->id,
            ownerPartyId: $transporterParty->id,
            sharedScope: $visibility === DataVisibility::SharedData,
            registrationDate: '2022-06-15',
        );
        // Market master with only the Truck Number: owner / payee is chosen on the Bilty.
        $this->ensureVehicle(
            $company,
            $masterScopeBranch ?? $second,
            'MH14MKT'.substr((string) crc32($company->id.'ownerless'), 0, 4),
            ownership: VehicleOwnership::Market,
            sharedScope: $visibility === DataVisibility::SharedData,
        );
        $this->ensureBank($company, $head, 'demo-bank:'.$company->id.':1');
        $fromStation = $companyName === self::COMPANY_A_NAME
            ? $this->ensureStation($owner, 'Bhiwandi Hub', 'Maharashtra', 'Thane')
            : $this->ensureStation($owner, 'Vatva Hub', 'Gujarat', 'Ahmedabad');
        $toStation = $companyName === self::COMPANY_A_NAME
            ? $this->ensureStation($owner, 'Nagpur Depot', 'Maharashtra', 'Nagpur')
            : $this->ensureStation($owner, 'Vadodara Yard', 'Gujarat', 'Vadodara');

        $stationService = app(StationService::class);
        if ($stationService->effectiveDefaultTransporter($company, $head, $fromStation) === null) {
            $stationService->setDefaultTransporter(
                $owner,
                $fromStation,
                $company,
                null,
                $transporterParty,
                'Seed demo station default transporter',
            );
        }

        $modules = $companyName === self::COMPANY_A_NAME
            ? ['broker', 'ownfleet', 'partload']
            : ['broker', 'ownfleet'];
        $addonCodes = $companyName === self::COMPANY_A_NAME ? [
            'lorry_hire_voucher',
            'invoice',
            'challan_main_challan',
            'inward_dr',
            'accounting',
            'vehicle_documents',
            'tyre',
            'battery',
            'vehicle_maintenance',
            'spare_parts_store',
            'workshop_job_cards',
        ] : [
            'lorry_hire_voucher',
            'invoice',
        ];
        $this->ensureActiveSubscription($contracts, $owner, $company, $modules, $addonCodes);

        if ($companyName === self::COMPANY_A_NAME) {
            $this->ensureDemoGeneralExpenses(
                $owner,
                $company,
                $head,
                $this->ensureCash($company, $head, 'demo-cash:'.$company->id.':1'),
            );
            $this->ensureExtendedPartyFixtures($parties, $owner, $company, $head);
            $this->ensureDemoExpenseImportBatch($owner, $company, $head);
        }

        $manualCount = match ($profile) {
            'small' => 1,
            'large' => 12,
            default => 3,
        };

        for ($i = 1; $i <= $manualCount; $i++) {
            $branch = $i % 2 === 0 ? $second : $head;
            $access->activateContext($owner, $company, $branch);
            $this->ensureManualEnquiry(
                $enquiries,
                $company,
                $branch,
                $owner,
                $customerParty,
                $catalogues,
                $fromStation,
                $toStation,
                'demo-manual:'.$company->id.':'.$branch->id.':'.$i,
                $i,
            );
        }

        $lrCount = match ($profile) {
            'small' => 1,
            'large' => 4,
            default => 2,
        };

        for ($i = 1; $i <= $lrCount; $i++) {
            $branch = $i % 2 === 0 ? $second : $head;
            $access->activateContext($owner, $company, $branch);
            $this->ensureManualLorryReceipt(
                $lorryReceipts,
                $company,
                $branch,
                $owner,
                $consignorParty,
                $consigneeParty,
                $customerParty,
                $transporterParty,
                $catalogues,
                $marketVehicle,
                'demo-lr:'.$company->id.':'.$branch->id.':'.$i,
                $i,
            );
        }

        $access->activateContext($owner, $company, $head);
        $this->ensureOwnFleetTripFixtures(
            $lorryReceipts,
            app(TripService::class),
            $company,
            $head,
            $owner,
            $vehiclePendingTrip,
            $fromStation,
            $toStation,
            $customerParty,
            $catalogues,
            'demo-ownfleet:'.$company->id.':pending',
        );
        $this->ensureOwnFleetTripTypeFixtures(
            app(OwnFleetBiltyTripOrchestrator::class),
            app(TripService::class),
            app(TripMovementService::class),
            $company,
            $head,
            $owner,
            $vehicleHead,
            $vehicleRoundTrip,
            $vehicleMultiPoint,
            $fromStation,
            $midStation,
            $toStation,
            $customerParty,
            $returnCustomerParty,
            $consignorParty,
            $consigneeParty,
            $catalogues,
        );

        if ($companyName === self::COMPANY_A_NAME) {
            $bank = $this->ensureBank($company, $head, 'demo-bank:'.$company->id.':broker', 'Demo Broker Settlement Account');
            $cash = $this->ensureCash($company, $head, 'demo-cash:'.$company->id.':broker', 'Demo Broker Cash Account');
            $access->activateContext($owner, $company, $head);
            $this->ensureBrokerOperationalFixtures(
                $lorryReceipts,
                app(LorryHireService::class),
                app(TransporterVoucherService::class),
                app(BrokerAdjustmentService::class),
                app(BrokerDeliveryService::class),
                app(BrokerInvoiceService::class),
                app(LinkedBiltyGroupService::class),
                app(LinkedBiltyCombinedPaymentService::class),
                $parties,
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $catalogues,
                $bank,
                $cash,
            );
            $this->ensureLorryHireCustomAmountFixture(
                $lorryReceipts,
                app(LorryHireService::class),
                app(LorryHireRevisionService::class),
                $parties,
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $catalogues,
            );
            $this->ensureBrokerDeliveryStateFixtures(
                $lorryReceipts,
                app(LorryHireService::class),
                app(BrokerAdjustmentService::class),
                app(BrokerDeliveryService::class),
                $parties,
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $catalogues,
            );
            $this->ensureFtlInvoiceFixtures(
                $lorryReceipts,
                app(LorryHireService::class),
                app(BrokerDeliveryService::class),
                app(TripService::class),
                app(LorryReceiptOperationalStatusService::class),
                $parties,
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $vehicleHead,
                $fromStation,
                $toStation,
                $catalogues,
            );
            $this->ensurePartloadOperationalFixtures(
                $lorryReceipts,
                app(PartloadChallanService::class),
                app(PartloadMainChallanService::class),
                app(PartloadInwardService::class),
                app(PartloadDeliveryReceiptService::class),
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $transporterParty,
                $marketVehicle,
                $substituteDriver,
                $fromStation,
                $toStation,
                $catalogues,
                $bank,
            );
            $this->ensureDemoCustomerInvoiceFixtures(
                $lorryReceipts,
                app(TripService::class),
                app(LorryReceiptOperationalStatusService::class),
                app(FtlInvoiceService::class),
                app(BrokerInvoiceService::class),
                app(PartloadChallanService::class),
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $vehicleHead,
                $marketVehicle,
                $substituteDriver,
                $fromStation,
                $toStation,
                $catalogues,
            );
        }

        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: null,
            ownerId: (string) $company->owner_user_id,
        ));
        $this->ensureWebsiteEnquiry(
            $enquiries,
            $company,
            $catalogues,
            'demo-web-'.$this->slugCompany($companyName).'-001',
        );
        if ($companyName === self::COMPANY_A_NAME) {
            $access->activateContext($owner, $company, $head);
            $this->ensureEnquiryCdfDemoFixtures(
                $access,
                $enquiries,
                app(EnquiryAssignmentService::class),
                app(EnquiryQuotationService::class),
                app(EnquiryConversionService::class),
                $parties,
                $company,
                $head,
                $owner,
                $customerParty,
                $consignorParty,
                $consigneeParty,
                $transporterParty,
                $marketVehicle,
                $catalogues,
                $fromStation,
                $toStation,
            );
            $this->ensurePhase10VehicleDocumentFixtures(
                $company,
                $head,
                $owner,
                $vehicleHead,
            );
            $this->ensurePhase10InventoryFixtures(
                $company,
                $head,
                $second,
                $owner,
            );
            $this->ensureAuditLogFixtures($company, $head, $owner, $customerParty);
        }
        TenantContextHolder::clear();

        Auth::logout();

        return [
            'owner' => $owner,
            'company' => $company,
            'head' => $head,
            'second' => $second,
        ];
    }

    private function ensureDemoRoles(): void
    {
        $definitions = [
            self::ROLE_MANAGER => [
                'name' => 'Demo Enquiry Manager',
                'codes' => [
                    PermissionCodes::PLATFORM_VIEW,
                    PermissionCodes::PLATFORM_CREATE,
                    PermissionCodes::PLATFORM_EDIT,
                    PermissionCodes::PLATFORM_PRINT,
                    PermissionCodes::PLATFORM_VIEW_FREIGHT,
                    PermissionCodes::ENQUIRY_VIEW,
                    PermissionCodes::ENQUIRY_CREATE,
                    PermissionCodes::ENQUIRY_EDIT,
                    PermissionCodes::ENQUIRY_ASSIGN,
                    PermissionCodes::QUOTATION_BROADCAST,
                    PermissionCodes::QUOTATION_CREATE,
                    PermissionCodes::QUOTATION_EDIT,
                    PermissionCodes::QUOTATION_SELECT,
                    PermissionCodes::ENQUIRY_CONVERT,
                    PermissionCodes::LR_VIEW,
                    PermissionCodes::LR_CREATE,
                    PermissionCodes::LR_EDIT,
                    PermissionCodes::LR_CANCEL,
                    PermissionCodes::LR_DELETE,
                    PermissionCodes::TRIP_VIEW,
                    PermissionCodes::TRIP_CREATE,
                    PermissionCodes::TRIP_EDIT,
                    PermissionCodes::TRIP_DISPATCH,
                    PermissionCodes::TRIP_COMPLETE,
                    PermissionCodes::TRIP_CANCEL,
                    PermissionCodes::TRIP_DELETE,
                    PermissionCodes::GENERAL_EXPENSE_VIEW,
                    PermissionCodes::GENERAL_EXPENSE_CREATE,
                    PermissionCodes::GENERAL_EXPENSE_EDIT,
                    PermissionCodes::GENERAL_EXPENSE_DELETE,
                    PermissionCodes::INVOICE_VIEW,
                    PermissionCodes::INVOICE_CREATE,
                    PermissionCodes::INVOICE_EDIT,
                    PermissionCodes::INVOICE_CANCEL,
                    PermissionCodes::INVOICE_DELETE,
                    PermissionCodes::INVOICE_PRINT,
                    PermissionCodes::PAYMENT_VIEW,
                    PermissionCodes::PAYMENT_CREATE,
                    PermissionCodes::BROKER_LORRY_HIRE_VIEW,
                    PermissionCodes::BROKER_LORRY_HIRE_CREATE,
                    PermissionCodes::BROKER_LORRY_HIRE_EDIT,
                    PermissionCodes::BROKER_LORRY_HIRE_CANCEL,
                    PermissionCodes::BROKER_VOUCHER_VIEW,
                    PermissionCodes::BROKER_VOUCHER_CREATE,
                    PermissionCodes::BROKER_VOUCHER_EDIT,
                    PermissionCodes::BROKER_VOUCHER_STATUS,
                    PermissionCodes::BROKER_VOUCHER_BULK,
                    PermissionCodes::BROKER_DELIVERY_VIEW,
                    PermissionCodes::BROKER_DELIVERY_MANAGE,
                    PermissionCodes::BROKER_ADJUSTMENT_VIEW,
                    PermissionCodes::BROKER_ADJUSTMENT_CREATE,
                    PermissionCodes::BROKER_INVOICE_VIEW,
                    PermissionCodes::BROKER_INVOICE_CREATE,
                    PermissionCodes::BROKER_INVOICE_EDIT,
                    PermissionCodes::BROKER_INVOICE_CANCEL,
                    PermissionCodes::BROKER_INVOICE_PRINT,
                    PermissionCodes::BROKER_LINKED_BILTY_VIEW,
                    PermissionCodes::BROKER_LINKED_BILTY_CREATE,
                    PermissionCodes::BROKER_LINKED_BILTY_PAY,
                    PermissionCodes::BROKER_BOOK_BALANCE_VIEW,
                    PermissionCodes::BROKER_BOOK_BALANCE_MANAGE,
                    PermissionCodes::PARTLOAD_CHALLAN_VIEW,
                    PermissionCodes::PARTLOAD_CHALLAN_CREATE,
                    PermissionCodes::PARTLOAD_CHALLAN_DISPATCH,
                    PermissionCodes::PARTLOAD_CHALLAN_CANCEL,
                    PermissionCodes::PARTLOAD_INWARD_VIEW,
                    PermissionCodes::PARTLOAD_INWARD_CREATE,
                    PermissionCodes::PARTLOAD_DR_VIEW,
                    PermissionCodes::PARTLOAD_DR_CREATE,
                    PermissionCodes::PARTLOAD_DR_EDIT,
                    PermissionCodes::PARTLOAD_DR_DELETE,
                    PermissionCodes::BRANCH_ACCOUNTING_VIEW,
                    PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
                    PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
                    PermissionCodes::BRANCH_ACCOUNTING_APPROVE,
                    PermissionCodes::BRANCH_ACCOUNTING_REVERSE,
                    PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE,
                    PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL,
                    PermissionCodes::BRANCH_ACCOUNTING_TALLY_EXPORT,
                    ...PermissionCodes::customerPhase10FleetCatalogue(),
                ],
            ],
            self::ROLE_OPERATOR => [
                'name' => 'Demo Enquiry Operator',
                'codes' => [
                    PermissionCodes::PLATFORM_VIEW,
                    PermissionCodes::PLATFORM_CREATE,
                    PermissionCodes::PLATFORM_PRINT,
                    PermissionCodes::PLATFORM_VIEW_FREIGHT,
                    PermissionCodes::ENQUIRY_VIEW,
                    PermissionCodes::ENQUIRY_CREATE,
                    PermissionCodes::LR_VIEW,
                    PermissionCodes::LR_CREATE,
                    PermissionCodes::TRIP_VIEW,
                    PermissionCodes::TRIP_CREATE,
                    PermissionCodes::TRIP_EDIT,
                    PermissionCodes::TRIP_DISPATCH,
                    PermissionCodes::TRIP_COMPLETE,
                    PermissionCodes::INVOICE_VIEW,
                    PermissionCodes::INVOICE_CREATE,
                    PermissionCodes::PAYMENT_VIEW,
                    PermissionCodes::PAYMENT_CREATE,
                    PermissionCodes::FLEET_DOCUMENT_VIEW,
                    PermissionCodes::FLEET_DOCUMENT_MANAGE,
                    PermissionCodes::FLEET_TYRE_VIEW,
                    PermissionCodes::FLEET_TYRE_MANAGE,
                    PermissionCodes::FLEET_BATTERY_VIEW,
                    PermissionCodes::FLEET_BATTERY_MANAGE,
                    PermissionCodes::FLEET_MAINTENANCE_VIEW,
                    PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
                    PermissionCodes::FLEET_MAINTENANCE_COMPLETE,
                    PermissionCodes::FLEET_JOB_CARD_CREATE,
                    PermissionCodes::FLEET_JOB_CARD_MANAGE,
                    PermissionCodes::FLEET_INVENTORY_VIEW,
                    PermissionCodes::FLEET_INVENTORY_ISSUE,
                    PermissionCodes::FLEET_EXPENSE_VIEW,
                ],
            ],
            self::ROLE_VIEWER => [
                'name' => 'Demo Enquiry Viewer',
                'codes' => [
                    PermissionCodes::PLATFORM_VIEW,
                    PermissionCodes::PLATFORM_PRINT,
                    PermissionCodes::PLATFORM_VIEW_FREIGHT,
                    PermissionCodes::ENQUIRY_VIEW,
                    PermissionCodes::LR_VIEW,
                    PermissionCodes::TRIP_VIEW,
                    PermissionCodes::INVOICE_VIEW,
                    PermissionCodes::PAYMENT_VIEW,
                    PermissionCodes::FLEET_DOCUMENT_VIEW,
                    PermissionCodes::FLEET_TYRE_VIEW,
                    PermissionCodes::FLEET_BATTERY_VIEW,
                    PermissionCodes::FLEET_MAINTENANCE_VIEW,
                    PermissionCodes::FLEET_INVENTORY_VIEW,
                    PermissionCodes::FLEET_EXPENSE_VIEW,
                ],
            ],
        ];

        foreach ($definitions as $slug => $definition) {
            $role = Role::query()->firstOrCreate(
                [
                    'domain' => PermissionDomain::Customer->value,
                    'slug' => $slug,
                ],
                [
                    'id' => (string) Str::uuid(),
                    'name' => $definition['name'],
                    'description' => 'Local demo role only ('.self::FIXTURE_NAMESPACE.'). Not a production default.',
                    'is_default' => false,
                    'is_system' => false,
                    'deactivated_at' => null,
                ],
            );

            foreach ($definition['codes'] as $code) {
                $permission = Permission::query()->where('code', $code)->firstOrFail();
                RolePermission::query()->firstOrCreate(
                    [
                        'role_id' => $role->id,
                        'permission_id' => $permission->id,
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'deactivated_at' => null,
                    ],
                );
            }
        }
    }

    private function seedBrokerOnlyWorkspace(
        CompanyWorkspaceService $workspace,
        CompanyAccessService $access,
        RoleAssignmentService $rbac,
        PartyService $parties,
        CompanySubscriptionContractService $contracts,
        string $password,
    ): void {
        $owner = $this->ensureCustomerUser(self::OWNER_BROKER_EMAIL, 'Demo Broker Owner', $password);
        $company = $this->seedMinimalOwnedCompany(
            workspace: $workspace,
            ownerEmail: self::OWNER_BROKER_EMAIL,
            companyName: self::COMPANY_BROKER_NAME,
            headOfficeName: 'Pune Broker HO',
            createSecondBranch: false,
        );
        $head = $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->firstOrFail();

        $membership = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $owner->id)
            ->whereNull('deactivated_at')
            ->firstOrFail();
        $branchAssignment = $this->ensureBranchAssignment($workspace, $membership, $head);
        $this->ensureBranchRole($rbac, $owner, $membership, $head, $branchAssignment, self::ROLE_MANAGER);

        $this->ensureActiveSubscription($contracts, $owner, $company, ['broker'], ['lorry_hire_voucher']);

        Auth::login($owner);
        $access->activateContext($owner, $company, $head);

        $this->ensureCatalogue($owner, OwnerCatalogueType::GoodsType, 'Broker General Cargo', hsnCode: '2523');
        $this->ensureCatalogue($owner, OwnerCatalogueType::PackageType, 'Box');
        $this->ensureStation($owner, 'Pune Yard', 'Maharashtra', 'Pune');
        $this->ensureStation($owner, 'Nashik Hub', 'Maharashtra', 'Nashik');
        $bank = $this->ensureBank($company, $head, 'demo-bank:broker-only:1');

        $transporter = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':broker-transporter',
            'Broker Express Transporter',
            $this->payeeRoles([
                'pan' => 'BEXPT1234K',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 3,
            ], truckOwner: true),
            'Pune',
        );
        $driver = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':broker-driver',
            'Broker Express Driver',
            [[
                'role' => PartyRoleType::Driver->value,
                'attributes' => [
                    'driver_type' => 'temporary',
                    'license_number' => 'MH14EXP20261',
                    'license_expiry' => CarbonImmutable::now()->addYears(3)->toDateString(),
                ],
            ]],
            'Pune',
        );
        $this->ensureVehicle(
            $company,
            $head,
            'MH14EXP0001',
            ownership: VehicleOwnership::Market,
            primaryDriverPartyId: $driver->id,
            ownerPartyId: $transporter->id,
            sharedScope: true,
        );

        $bookBalances = app(TransporterBookBalanceService::class);
        $bookBalances->recordTransaction($company, $head, $owner, [
            'transporter_party_id' => $transporter->id,
            'transaction_type' => 'opening_balance',
            'amount' => '3000.00',
            'entry_date' => CarbonImmutable::now()->subDays(4)->toDateString(),
            'reference_number' => 'OB-EXP-01',
            'remark' => 'Demo broker-only opening Book Balance',
            'idempotency_key' => 'demo-broker-only-opening:'.$company->id,
        ]);
        $bookBalances->recordTransaction($company, $head, $owner, [
            'transporter_party_id' => $transporter->id,
            'transaction_type' => 'advance',
            'amount' => '2000.00',
            'entry_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
            'payment_mode' => 'bank',
            'bank_cash_account_id' => $bank->id,
            'reference_number' => 'ADV-EXP-01',
            'remark' => 'Demo broker-only advance without accounting',
            'idempotency_key' => 'demo-broker-only-advance:'.$company->id,
        ]);
    }

    private function seedMinimalOwnedCompany(
        CompanyWorkspaceService $workspace,
        string $ownerEmail,
        string $companyName,
        string $headOfficeName,
        bool $createSecondBranch,
        ?string $secondBranchName = null,
    ): Company {
        $owner = User::query()->where('email', $ownerEmail)->firstOrFail();

        $company = Company::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', $companyName)
            ->first();

        if ($company === null) {
            $company = $workspace->createCompany($owner, $companyName, $headOfficeName);
        }

        $this->ensureDemoInvoiceTerms($company);

        $head = $company->branches()->where('name', $headOfficeName)->whereNull('deactivated_at')->first()
            ?? $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->firstOrFail();

        if ($head->name !== $headOfficeName) {
            $head->forceFill(['name' => $headOfficeName])->save();
        }

        if ($createSecondBranch && $secondBranchName !== null) {
            $second = $company->branches()->where('name', $secondBranchName)->whereNull('deactivated_at')->first();
            if ($second === null) {
                $workspace->createBranch($company, $secondBranchName, 'Local demo: create second branch');
            }
        }

        app(DefaultExpenseCategoryCatalogue::class)->ensureForCompany($company);

        return $company->refresh();
    }

    private function ensureSuperAdminUser(string $email, string $name, string $password): User
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            return User::factory()->superAdmin()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        }

        $user->forceFill([
            'name' => $name,
            'password' => Hash::make($password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        InternalSystemRoles::assignSuperAdmin($user);

        return $user->refresh();
    }

    private function ensureCustomerUser(string $email, string $name, string $password): User
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            return User::factory()->customer()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        }

        $user->forceFill([
            'name' => $name,
            'password' => Hash::make($password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        return $user->refresh();
    }

    public const AUDIT_VIEW_ONLY_EMAIL = 'audit.viewonly@demo.test';

    /**
     * Internal view-only audit persona plus a redacted secret fixture for AUD-10.
     */
    private function seedAuditCertificationPersonas(
        User $sa,
        string $password,
        Company $company,
        User $owner,
    ): void {
        $rbac = app(RoleAssignmentService::class);
        $role = Role::query()->firstOrCreate(
            [
                'domain' => PermissionDomain::Internal->value,
                'slug' => 'internal.audit_view_only_demo',
            ],
            [
                'id' => (string) Str::uuid(),
                'name' => 'Audit View Only (Demo)',
                'description' => 'Platform audit view without export (AUD-08).',
                'is_system' => false,
            ],
        );

        $view = Permission::query()->where('code', PermissionCodes::INTERNAL_AUDIT_VIEW)->first();
        if ($view !== null) {
            RolePermission::query()->firstOrCreate(
                ['role_id' => $role->id, 'permission_id' => $view->id],
                ['deactivated_at' => null],
            );
        }

        $viewer = User::query()->where('email', self::AUDIT_VIEW_ONLY_EMAIL)->first()
            ?? User::factory()->internal()->create([
                'name' => 'Demo Audit View Only',
                'email' => self::AUDIT_VIEW_ONLY_EMAIL,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        $viewer->forceFill([
            'password' => Hash::make($password),
            'email_verified_at' => $viewer->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        if (! InternalRoleAssignment::query()
            ->where('user_id', $viewer->id)
            ->where('role_id', $role->id)
            ->whereNull('deactivated_at')
            ->exists()) {
            $rbac->assignInternalRole($sa, $viewer, $role, 'Local demo: AUD-08 view-only audit role');
        }

        $exists = AuditEntry::query()
            ->where('company_id', $company->id)
            ->where('remark', 'AUD-10 redaction fixture')
            ->exists();
        if (! $exists) {
            $branchId = $company->branches()->whereNull('deleted_at')->value('id');
            TenantContextHolder::inject(new TenantContext(
                companyId: $company->id,
                branchId: $branchId !== null ? (string) $branchId : null,
                ownerId: (string) $owner->id,
            ));
            Auth::login($owner);
            app(AuditWriter::class)->write(
                AuditAction::Updated,
                'broker_invoice',
                (string) Str::uuid(),
                'AUD-10 redaction fixture',
                ['api_token' => 'plain-secret-aud10', 'status' => 'draft'],
                ['api_token' => 'still-secret-aud10', 'status' => 'approved', 'invoice_number' => 'AUD10-INV'],
            );
            Auth::logout();
            TenantContextHolder::clear();
        }
    }

    private function seedCrmFixtures(User $sa, string $password): void
    {
        $sales = User::query()->where('email', 'sales.demo@demo.test')->first()
            ?? User::factory()->internal()->create([
                'name' => 'Demo Sales Executive',
                'email' => 'sales.demo@demo.test',
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        $sales->forceFill([
            'password' => Hash::make($password),
            'email_verified_at' => $sales->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        $admin = User::query()->where('email', 'admin.demo@demo.test')->first()
            ?? User::factory()->internal()->create([
                'name' => 'Demo Internal Admin',
                'email' => 'admin.demo@demo.test',
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
        $admin->forceFill([
            'password' => Hash::make($password),
            'email_verified_at' => $admin->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        $roles = app(RoleAssignmentService::class);
        $salesRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->first();
        if ($salesRole !== null && ! InternalRoleAssignment::query()->where('user_id', $sales->id)->where('role_id', $salesRole->id)->whereNull('deactivated_at')->exists()) {
            $roles->assignInternalRole($sa, $sales, $salesRole, 'Local demo: assign Sales Executive role');
        }
        $adminRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.admin')->first();
        if ($adminRole !== null && ! InternalRoleAssignment::query()->where('user_id', $admin->id)->where('role_id', $adminRole->id)->whereNull('deactivated_at')->exists()) {
            $roles->assignInternalRole($sa, $admin, $adminRole, 'Local demo: assign Internal Admin role');
        }

        $leads = app(LeadService::class);
        $tickets = app(SupportTicketService::class);

        $existingLead = Lead::query()->where('email', 'crm.lead@demo.test')->first();
        if ($existingLead === null) {
            $lead = $leads->create($sa, [
                'contact_name' => 'Demo CRM Lead',
                'email' => 'crm.lead@demo.test',
                'mobile' => '9876500123',
                'company_name' => 'Demo Prospect Transport',
                'source' => LeadSource::Website->value,
                'interested_product' => InterestedProduct::OwnFleet->value,
                'interested_products' => [InterestedProduct::OwnFleet->value],
                'remarks' => 'Local demo CRM lead',
                'assigned_to_user_id' => $sales->id,
            ]);
            $leads->scheduleFollowUp($sa, $lead, [
                'due_at' => now()->addDay()->toDateTimeString(),
                'notes' => 'Demo discovery call',
                'assigned_to_user_id' => $sales->id,
            ]);
            $leads->transition($sa, $lead, LeadStatus::Contacted, 'Demo contacted');
        }

        $qualified = Lead::query()->where('email', 'crm.qualified@demo.test')->first();
        if ($qualified === null) {
            $lead = $leads->create($sa, [
                'contact_name' => 'Demo Qualified Lead',
                'email' => 'crm.qualified@demo.test',
                'mobile' => '9876500456',
                'company_name' => 'Demo Qualified Logistics',
                'source' => LeadSource::Referral->value,
                'interested_product' => InterestedProduct::Broker->value,
                'interested_products' => [InterestedProduct::Broker->value],
                'assigned_to_user_id' => $sales->id,
            ]);
            $leads->transition($sa, $lead, LeadStatus::Contacted, 'Demo contacted');
            $leads->transition($sa, $lead->fresh(), LeadStatus::Qualified, 'Demo qualified');
        }

        $this->ensureDemoInvoiceFirstInvoice($sa);

        $existingTicket = PlatformSupportTicket::query()
            ->where('subject', 'Demo support: login help')
            ->where('source', SupportTicketSource::CrmCompat->value)
            ->first();
        if ($existingTicket === null) {
            $ticket = $tickets->create($sa, [
                'subject' => 'Demo support: login help',
                'description' => 'Local demo ticket for support workflow.',
                'category' => 'system',
                'priority' => SupportTicketPriority::Medium->value,
                'assigned_to_user_id' => $sales->id,
                'due_at' => now()->addDays(2)->toDateTimeString(),
            ]);
            $tickets->transition($sa, $ticket, SupportTicketStatus::InProgress, 'Demo in progress');
        }
    }

    /**
     * @param  array{owner: User, company: Company, head: Branch, second: Branch}  $alpha
     */
    private function seedPlatformSupportDemo(array $alpha): void
    {
        $category = SupportCategory::query()->where('slug', 'billing-subscription')->first();
        if ($category === null) {
            return;
        }

        $existing = PlatformSupportTicket::query()
            ->where('subject', 'Demo platform support: subscription renewal')
            ->first();
        if ($existing !== null) {
            return;
        }

        app(PlatformSupportTicketService::class)->createCustomerTicket(
            $alpha['owner'],
            $alpha['company'],
            $alpha['head'],
            SupportTicketSource::Branch,
            [
                'category_id' => $category->id,
                'subject' => 'Demo platform support: subscription renewal',
                'description' => 'Local demo fixture for App\\Domains\\Support platform tickets.',
                'priority' => 'normal',
            ],
        );
    }

    /**
     * Soft-deleted masters and a support attachment so dynamic archived/attachment GET routes resolve.
     *
     * @param  array{owner: User, company: Company, head: Branch, second: Branch}  $alpha
     */
    private function seedCertificationDynamicRouteFixtures(array $alpha): void
    {
        $company = $alpha['company'];
        $branch = $alpha['head'];
        $partloadPrefix = 'demo-partload:'.$company->id.':';

        $this->archiveLorryReceiptClone(
            $company,
            $branch,
            'demo-archive-lr:'.$company->id,
            static fn ($query) => $query->where('workflow_context', LrWorkflowContext::Broker),
        );
        $this->archiveLorryReceiptClone(
            $company,
            $branch,
            $partloadPrefix.'archived',
            static fn ($query) => $query->where('external_gr_number', 'like', $partloadPrefix.'%'),
        );

        if (! Vehicle::query()->where('company_id', $company->id)->where('branch_id', $branch->id)->onlyTrashed()->exists()) {
            $source = Vehicle::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->first();
            if ($source !== null) {
                $this->insertAlreadyArchivedClone($source, [
                    'id' => (string) Str::uuid(),
                    'registration_number' => 'TBARCH01',
                ]);
            }
        }

        if (! Trip::query()->where('company_id', $company->id)->where('branch_id', $branch->id)->onlyTrashed()->exists()) {
            $source = Trip::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->first();
            if ($source !== null) {
                $this->insertAlreadyArchivedClone($source, [
                    'id' => (string) Str::uuid(),
                ]);
            }
        }

        if (! BrokerInvoice::query()->where('company_id', $company->id)->where('branch_id', $branch->id)->onlyTrashed()->exists()) {
            $source = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->first();
            if ($source !== null) {
                $this->insertAlreadyArchivedClone($source, [
                    'id' => (string) Str::uuid(),
                    'invoice_number' => 'ARCHCERT01',
                    'manual_invoice_number' => null,
                ]);
            }
        }

        $subscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->first();
        PaymentIntent::query()->firstOrCreate(
            ['idempotency_key' => 'demo-checkout-unpaid-'.$company->id],
            [
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'purpose' => 'subscription_renewal',
                'currency' => 'INR',
                'amount' => '100.00',
                'status' => 'created',
                'verification_status' => 'unverified',
                'company_subscription_id' => $subscription?->id,
                'gateway' => 'demo_seed',
                'meta' => [
                    'simulated' => true,
                    'mode' => 'demo_certification_checkout',
                ],
            ],
        );

        if (SupportTicketAttachment::query()->exists()) {
            return;
        }

        $category = SupportCategory::query()->where('slug', 'billing-subscription')->first();
        if ($category === null) {
            return;
        }

        Auth::login($alpha['owner']);
        app(PlatformSupportTicketService::class)->createCustomerTicket(
            $alpha['owner'],
            $company,
            $branch,
            SupportTicketSource::Branch,
            [
                'category_id' => $category->id,
                'subject' => 'Demo certification attachment fixture',
                'description' => 'Local demo file for dynamic route certification.',
                'priority' => 'normal',
            ],
            [UploadedFile::fake()->create('certification-fixture.pdf', 32, 'application/pdf')],
        );
        Auth::logout();
    }

    /**
     * @param  callable(Builder<LorryReceipt>): mixed  $scope
     */
    private function archiveLorryReceiptClone(
        Company $company,
        Branch $branch,
        string $marker,
        callable $scope,
    ): void {
        $archived = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->onlyTrashed();
        $scope($archived);
        if ($archived->exists()) {
            return;
        }

        $sourceQuery = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at');
        $scope($sourceQuery);
        $source = $sourceQuery->orderByDesc('created_at')->first();
        if ($source === null) {
            return;
        }

        $this->insertAlreadyArchivedClone($source, [
            'id' => (string) Str::uuid(),
            'lr_number' => 'ARCH-'.$marker,
            'external_gr_number' => $marker,
        ]);
    }

    /**
     * Persist a soft-deleted clone for certification archived routes.
     *
     * MySQL SoftDeleteUniqueIndex helpers use VIRTUAL generated columns (`*_ak`).
     * Eloquent replicate() copies those attributes from the source SELECT, and MySQL
     * rejects INSERT values into generated columns (HY000 3105). Exclude them on every
     * driver so PostgreSQL and MySQL share one clone path.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function insertAlreadyArchivedClone(Model $source, array $overrides): void
    {
        $generatedColumns = SoftDeleteUniqueIndex::generatedColumnNames($source->getTable());
        $clone = $source->replicate(except: $generatedColumns);
        foreach ($generatedColumns as $column) {
            $clone->offsetUnset($column);
        }
        $clone->forceFill([
            ...$overrides,
            'deleted_at' => now(),
        ]);
        $clone->save();
    }

    private function seedStaffMember(
        CompanyWorkspaceService $workspace,
        RoleAssignmentService $rbac,
        User $owner,
        Company $company,
        Branch $branch,
        string $email,
        string $name,
        string $password,
        string $roleSlug,
    ): void {
        $user = $this->ensureCustomerUser($email, $name, $password);
        $membership = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->whereNull('deactivated_at')
            ->first();

        if ($membership === null) {
            $membership = $workspace->addMembership($company, $user, 'Local demo: add membership');
        }

        $assignment = $this->ensureBranchAssignment($workspace, $membership, $branch);
        $this->ensureBranchRole($rbac, $owner, $membership, $branch, $assignment, $roleSlug);
    }

    private function ensureBranchAssignment(
        CompanyWorkspaceService $workspace,
        CompanyMembership $membership,
        Branch $branch,
    ): BranchAssignment {
        $existing = BranchAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deactivated_at')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $workspace->assignBranch($membership, $branch, 'Local demo: branch assignment');
    }

    private function ensureBranchRole(
        RoleAssignmentService $rbac,
        User $actor,
        CompanyMembership $membership,
        Branch $branch,
        BranchAssignment $assignment,
        string $roleSlug,
    ): void {
        $exists = BranchRoleAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->exists();

        if ($exists) {
            return;
        }

        $role = Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', $roleSlug)
            ->firstOrFail();

        $rbac->assignCustomerBranchRole(
            $actor,
            $membership,
            $branch,
            $assignment,
            $role,
            'Local demo: assign '.$roleSlug,
        );
    }

    /**
     * @return array{truck: OwnerCatalogueItem, tyre: OwnerTyreLayout, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}
     */
    private function ensureCatalogues(User $owner, Company $company): array
    {
        $truck = $this->ensureCatalogue($owner, OwnerCatalogueType::TruckType, 'Tata 407');
        $goods = $this->ensureCatalogue($owner, OwnerCatalogueType::GoodsType, 'General Cargo', hsnCode: '2523');
        $this->ensureCatalogue($owner, OwnerCatalogueType::GoodsType, 'Ceramic Tiles', hsnCode: '6907');
        $package = $this->ensureCatalogue($owner, OwnerCatalogueType::PackageType, 'Bag');
        $this->ensureCatalogue($owner, OwnerCatalogueType::DocumentType, 'PAN Card', 'PAN');
        app(DefaultExpenseCategoryCatalogue::class)->ensureForCompany($company);
        $tyre = $this->ensureDemoTyreLayout($owner, $company);

        return ['truck' => $truck, 'tyre' => $tyre, 'goods' => $goods, 'package' => $package];
    }

    private function ensureDemoGeneralExpenses(
        User $owner,
        Company $company,
        Branch $branch,
        BankCashAccount $cashAccount,
    ): void {
        CompanyCapabilityResolver::invalidate($company);

        if (GeneralExpense::query()->where('company_id', $company->id)->exists()) {
            return;
        }

        $paymentMode = PaymentMode::query()->where('code', 'cash')->where('is_active', true)->first()
            ?? PaymentMode::query()->where('is_active', true)->orderBy('sort_order')->first();

        if ($paymentMode === null) {
            return;
        }

        $access = app(CompanyAccessService::class);
        $access->activateContext($owner, $company, $branch);

        app(GeneralExpenseService::class)->add($owner, $company, $branch, [
            'expense_date' => now()->toDateString(),
            'amount' => '12500.00',
            'payment_mode_id' => $paymentMode->id,
            'paid_from_bank_cash_account_id' => $cashAccount->id,
            'paid_to' => 'Demo Landlord',
            'remarks' => 'Local demo general expense (office rent)',
        ]);
    }

    private function ensureDemoExpenseImportBatch(User $owner, Company $company, Branch $branch): void
    {
        if (ExpenseImportBatch::query()->where('company_id', $company->id)->exists()) {
            return;
        }

        $vehicle = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('registration_number')
            ->first();
        $registration = $vehicle->registration_number ?? 'MH12DEMO0001';
        $vendors = (new ExpenseImportPreviewService)->vendors($company, $branch);
        $vendorId = array_key_first($vendors);
        $today = CompanyBusinessClock::today($company);
        $headers = ['Date & Time', 'Vehicle Number', 'Litres', 'Rate', 'Amount', 'Transaction ID', 'Fuel Station', 'Vendor Due'];
        $csv = implode(',', $headers)."\n"
            .$today.' 09:30,'.$registration.",40,95.50,,DEMO-FUEL-1,Demo Fuel Station,No\n"
            .$today.' 15:00,'.$registration.',20,95.50,,DEMO-FUEL-2,,'.($vendorId !== null ? 'Yes' : 'No')."\n";
        $path = 'expense-imports/'.$company->id.'/demo-fuel-statement.csv';
        Storage::disk('local')->put($path, $csv);

        ExpenseImportBatch::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'kind' => ExpenseImportKind::Fuel,
            'status' => ExpenseImportBatchStatus::Uploaded,
            'original_filename' => 'demo-fuel-statement.csv',
            'stored_path' => $path,
            'content_hash' => hash('sha256', $csv),
            'header_row' => 0,
            'column_map' => (new ExpenseColumnMapper)->suggest($headers, ExpenseImportKind::Fuel),
            'defaults' => [
                'headers' => $headers,
                'vendor_party_id' => $vendorId,
                'statement_date' => $today,
                'statement_date_to' => $today,
            ],
            'created_by_user_id' => $owner->id,
        ]);
    }

    private function ensureCatalogue(
        User $owner,
        OwnerCatalogueType $type,
        string $name,
        ?string $code = null,
        ?string $hsnCode = null,
    ): OwnerCatalogueItem {
        $match = [
            'owner_user_id' => $owner->id,
            'catalogue_type' => $type->value,
        ];

        if ($type->usesCode()) {
            $match['code'] = $code ?? strtoupper(Str::slug($name, '_'));
        } else {
            $match['name'] = $name;
        }

        $item = OwnerCatalogueItem::query()->firstOrCreate(
            $match,
            [
                'id' => (string) Str::uuid(),
                'name' => $name,
                'code' => $type->usesCode() ? ($code ?? strtoupper(Str::slug($name, '_'))) : null,
                'hsn_code' => $type === OwnerCatalogueType::GoodsType ? $hsnCode : null,
                'attributes' => [],
                'is_active' => true,
                'sort_order' => 10,
            ],
        );

        if ($type === OwnerCatalogueType::GoodsType && $hsnCode !== null && $item->hsn_code !== $hsnCode) {
            $item->forceFill(['hsn_code' => $hsnCode])->save();
        }

        return $item;
    }

    private function ensureDemoTyreLayout(User $owner, Company $company): OwnerTyreLayout
    {
        $existing = OwnerTyreLayout::query()
            ->where('owner_user_id', $owner->id)
            ->whereRaw('lower(name) = ?', ['6-wheel layout'])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return app(TyreLayoutService::class)->create($owner, $company, [
            'name' => '6-Wheel Layout',
            'spare_tyre_count' => 1,
            'axles' => [
                ['sequence' => 1, 'configuration' => 'single'],
                ['sequence' => 2, 'configuration' => 'dual'],
                ['sequence' => 3, 'configuration' => 'dual'],
            ],
            'remark' => 'Local demo tyre layout',
        ]);
    }

    /**
     * @param  list<string>  $roleNames
     */
    private function ensureParty(
        PartyService $parties,
        User $owner,
        Company $company,
        ?Branch $branch,
        string $fixtureKey,
        string $name,
        array $roleNames,
        string $city,
    ): Party {
        $rolePayload = [];
        foreach ($roleNames as $roleName) {
            $rolePayload[] = ['role' => $roleName, 'attributes' => []];
        }

        return $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            $fixtureKey,
            $name,
            $rolePayload,
            $city,
        );
    }

    /**
     * @param  list<array{role: string, attributes?: array<string, mixed>}>  $rolePayload
     * @param  array<string, string>  $extraAttributes  Party-level fixtures such as short name and bank details.
     */
    private function ensurePartyWithRoles(
        PartyService $parties,
        User $owner,
        Company $company,
        ?Branch $branch,
        string $fixtureKey,
        string $name,
        array $rolePayload,
        string $city,
        array $extraAttributes = [],
    ): Party {
        // Keep local-part ≤64 chars (RFC) — fixture keys include company UUIDs.
        $email = 'p'.substr(hash('sha256', $fixtureKey), 0, 20).'@party.demo.test';

        $existing = Party::query()
            ->where('company_id', $company->id)
            ->where('email', $email)
            ->first();

        if ($existing !== null) {
            // Align historical demo fixtures with current company visibility scope.
            if ($existing->branch_id !== ($branch?->id)) {
                $existing->forceFill(['branch_id' => $branch?->id])->save();
            }

            $missing = array_filter(
                $extraAttributes,
                fn (string $value, string $key): bool => blank($existing->{$key}) || ($key === 'short_name' && $existing->short_name === $existing->name),
                ARRAY_FILTER_USE_BOTH,
            );
            if ($missing !== []) {
                $existing->forceFill($missing)->save();
            }

            return $existing->fresh() ?? $existing;
        }

        $pan = null;
        foreach ($rolePayload as $role) {
            if (in_array($role['role'], PartyRoleType::payableFamilyValues(), true)) {
                $pan = $role['attributes']['pan'] ?? null;
                break;
            }
        }

        return $parties->create(
            actor: $owner,
            company: $company,
            branch: $branch,
            attributes: [
                'name' => $name,
                'contact_person' => 'Demo Contact',
                'contact_number' => '98'.str_pad(substr((string) abs(crc32($fixtureKey)), 0, 8), 8, '0'),
                'email' => $email,
                'pan' => $pan,
                'state' => $this->stateForDemoCity($city),
                'city' => $city,
                'address' => 'Demo address for '.$fixtureKey,
                'is_gst_applicable' => false,
                ...$extraAttributes,
            ],
            roles: $rolePayload,
            remark: 'Local demo: create party '.$fixtureKey,
        );
    }

    /**
     * Demo fixtures use short city labels; map them to the correct State Master
     * so PartyService geography resolution can bind city_id.
     */
    private function stateForDemoCity(string $city): string
    {
        return match (true) {
            in_array($city, ['Ahmedabad', 'Surat', 'Rajkot', 'Vadodara'], true) => 'Gujarat',
            default => 'Maharashtra',
        };
    }

    private function ensureVehicle(
        Company $company,
        Branch $branch,
        string $registration,
        VehicleOwnership $ownership,
        ?string $primaryDriverPartyId = null,
        ?string $truckTypeId = null,
        ?string $tyreLayoutId = null,
        ?string $ownerPartyId = null,
        bool $sharedScope = false,
        ?string $registrationDate = null,
        ?string $chassisNumber = null,
        ?string $engineNumber = null,
    ): Vehicle {
        $existing = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('registration_number', $registration)
            ->first();

        $isMarket = $ownership === VehicleOwnership::Market;
        $attributes = [
            'ownership' => $ownership->value,
            'truck_type_id' => $truckTypeId,
            'tyre_layout_id' => $isMarket ? null : $tyreLayoutId,
            'owner_party_id' => $isMarket ? $ownerPartyId : null,
            'primary_driver_party_id' => $primaryDriverPartyId,
            'registration_date' => $registrationDate,
            'is_active' => true,
            'branch_id' => $sharedScope ? null : $branch->id,
        ];
        if ($chassisNumber !== null) {
            $attributes['chassis_number'] = $chassisNumber;
        }
        if ($engineNumber !== null) {
            $attributes['engine_number'] = $engineNumber;
        }

        if ($existing !== null) {
            $existing->forceFill($attributes)->save();
            $vehicle = $existing->fresh() ?? $existing;
        } else {
            $vehicle = Vehicle::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $sharedScope ? null : $branch->id,
                'registration_number' => $registration,
                ...($isMarket ? [] : [
                    'vehicle_type' => 'truck',
                    'make' => 'Tata',
                    'model' => '407',
                    'manufacture_year' => 2021,
                ]),
                ...$attributes,
            ]);
        }

        if ($ownership === VehicleOwnership::Own && $vehicle->primary_driver_party_id !== null) {
            $hasOpenAssignment = VehicleDriverAssignment::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicle->id)
                ->where('is_primary', true)
                ->whereNull('assigned_to')
                ->whereNull('deleted_at')
                ->exists();

            if (! $hasOpenAssignment) {
                VehicleDriverAssignment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'vehicle_id' => $vehicle->id,
                    'driver_party_id' => $vehicle->primary_driver_party_id,
                    'assigned_from' => CarbonImmutable::now()->subDays(30)->toDateString(),
                    'assigned_to' => null,
                    'is_primary' => true,
                    'remarks' => 'Initial primary driver assignment',
                ]);
            }
        }

        return $vehicle;
    }

    private function ensureDemoTolls(Company $company, Vehicle $vehicle, string $tripMarker): void
    {
        $fetchedAt = CarbonImmutable::now('UTC');
        VehicleFastag::query()->firstOrCreate(
            ['company_id' => $company->id, 'vehicle_id' => $vehicle->id, 'tag_id' => '34161FA820DEMO0000000001'],
            [
                'registration_number' => $vehicle->registration_number,
                'vehicle_class' => 'VC11',
                'tag_status' => 'A',
                'exception_code' => '00',
                'bank_id' => '607569',
                'issued_on' => '2024-04-01',
                'is_commercial' => true,
                'is_selected' => ! VehicleFastag::query()->where('vehicle_id', $vehicle->id)->where('is_selected', true)->exists(),
                'last_fetched_at' => $fetchedAt,
            ],
        );
        if ($vehicle->toll_category === null) {
            $vehicle->forceFill(['toll_category' => TollCategory::BusTruck])->save();
        }

        $trip = Trip::query()
            ->where('company_id', $company->id)
            ->whereHas('lorryReceipt', fn ($query) => $query->where('external_gr_number', $tripMarker))
            ->first();
        $start = $trip === null ? null : TripTollSyncService::windowStart($trip);
        if ($trip === null || $start === null || ! TripTollSyncService::supports($trip)) {
            return;
        }

        $rates = ['single' => '350.00', 'return' => '525.00', 'monthly' => '11600.00', 'commercial_registration' => '175.00'];
        $effective = $start->timezone('Asia/Kolkata')->subMonth()->toDateString();
        $plaza = TollPlaza::query()->firstOrCreate(
            ['company_id' => $company->id, 'toll_code' => '9999001'],
            [
                'toll_name' => 'Demo Highway',
                'normalized_name' => TollPlazaMatcher::normalize('Demo Highway'),
                'state_name' => 'MAHARASHTRA',
                'latitude' => 18.75,
                'longitude' => 73.4,
                'effective_from' => $effective,
                'revision_on' => $start->addYear()->toDateString(),
                'rates' => [TollCategory::BusTruck->value => $rates],
                'fetched_at' => $fetchedAt,
            ],
        );

        $crossing = [
            'trip_id' => $trip->id,
            'crossed_at' => $start,
            'lane_direction' => 'N',
            'vehicle_type' => 'VC11',
            'vehicle_reg_no' => $vehicle->registration_number,
            'toll_category' => TollCategory::BusTruck,
            'last_fetched_at' => $fetchedAt,
        ];
        $scope = ['company_id' => $company->id, 'vehicle_id' => $trip->vehicle_id];
        TripTollTransaction::query()->firstOrCreate([...$scope, 'seq_no' => 'demo-toll-1'], [
            ...$crossing,
            'toll_plaza_name' => 'Demo Highway Toll Plaza',
            'toll_plaza_id' => $plaza->id,
            'matched_toll_code' => $plaza->toll_code,
            'matched_toll_name' => $plaza->toll_name,
            'matched_state_name' => $plaza->state_name,
            'estimated_charge' => $rates['single'],
            'rate_effective_from' => $plaza->effective_from,
            'rate_revision_on' => $plaza->revision_on,
            'rate_snapshot' => $rates,
        ]);
        TripTollTransaction::query()->firstOrCreate([...$scope, 'seq_no' => 'demo-toll-2'], [
            ...$crossing,
            'toll_plaza_name' => 'Demo Bypass Toll Plaza',
            'plaza_candidate_ids' => [],
            'rate_unavailable_reason' => 'Toll plaza not matched.',
        ]);
        if ($trip->toll_last_fetched_at === null) {
            $trip->forceFill(['toll_last_fetched_at' => $fetchedAt])->saveQuietly();
        }
    }

    private function ensureDemoEchallans(Company $company, Vehicle $vehicle): void
    {
        $fetchedAt = now();
        $rows = [
            [
                'challan_no' => 'UP93DEMO0001',
                'list_bucket' => VehicleEchallan::BUCKET_PENDING,
                'challan_status' => 'Pending',
                'challan_date_time' => '01-09-2023 17:36:00',
                'challan_place' => 'Lucknow',
                'state_code' => 'UP',
                'department' => 'Traffic',
                'owner_name' => 'Demo Owner',
                'name_of_violator' => 'Demo Violator',
                'driver_name' => 'Demo Driver',
                'dl_no' => 'UP9320230001234',
                'fine_imposed' => '500',
                'received_amount' => null,
                'offence_details' => [[
                    'act' => 'S130(4)',
                    'name' => 'Demo pending offence',
                ]],
            ],
            [
                'challan_no' => 'UP93DEMO0002',
                'list_bucket' => VehicleEchallan::BUCKET_DISPOSED,
                'challan_status' => 'Disposed',
                'challan_date_time' => '11-03-2022 11:38:21',
                'challan_place' => 'Lucknow',
                'state_code' => 'UP',
                'department' => 'Traffic',
                'owner_name' => 'Demo Owner',
                'name_of_violator' => 'Demo Violator',
                'driver_name' => 'Demo Driver',
                'fine_imposed' => '1',
                'received_amount' => '1',
                'remark' => 'NA',
                'offence_details' => [[
                    'act' => null,
                    'name' => 'Demo disposed offence',
                ]],
            ],
        ];

        foreach ($rows as $row) {
            VehicleEchallan::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'vehicle_id' => $vehicle->id,
                    'challan_no' => $row['challan_no'],
                ],
                [
                    ...$row,
                    'last_fetched_at' => $fetchedAt,
                ],
            );
        }
    }

    private function ensureOwnFleetDriverHistoryFixtures(
        Company $company,
        Branch $branch,
        User $actor,
        Vehicle $vehicle,
        Party $substituteDriver,
    ): void {
        $hasHistory = VehicleDriverAssignment::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereNotNull('assigned_to')
            ->whereNull('deleted_at')
            ->exists();

        if (! $hasHistory) {
            VehicleDriverAssignment::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'vehicle_id' => $vehicle->id,
                'driver_party_id' => $substituteDriver->id,
                'assigned_from' => CarbonImmutable::now()->subDays(90)->toDateString(),
                'assigned_to' => CarbonImmutable::now()->subDays(31)->toDateString(),
                'is_primary' => true,
                'remarks' => 'Prior driver assignment replaced after handover',
                'created_by_user_id' => $actor->id,
            ]);
        }
    }

    /**
     * Earlier seeds named the account after its fixture key; those rows are renamed in place.
     */
    private function ensureBank(
        Company $company,
        Branch $branch,
        string $fixtureKey,
        string $name = 'Demo Operating Account',
    ): BankCashAccount {
        $legacyNames = array_values(array_unique([
            $fixtureKey,
            'Demo Operating Account '.$fixtureKey,
        ]));

        $existing = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->whereIn('name', array_merge([$name], $legacyNames))
            ->orderByRaw('CASE WHEN name = ? THEN 0 ELSE 1 END', [$name])
            ->first();

        if ($existing !== null) {
            if ($existing->name !== $name) {
                $existing->update(['name' => $name]);
            }

            $this->retireLegacyBankNames($company, $existing, $legacyNames, $name);

            return $existing->fresh() ?? $existing;
        }

        return BankCashAccount::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'account_kind' => 'bank',
            'name' => $name,
            'bank_name' => 'Demo Bank of India',
            'account_number' => 'DEMO'.substr((string) crc32($fixtureKey), 0, 10),
            'ifsc' => 'DEMO0001234',
            'account_holder_name' => 'Demo Account Holder',
            'is_active' => true,
        ]);
    }

    /**
     * Earlier seeds named the cash account after its fixture key; those rows are renamed in place.
     */
    private function ensureCash(
        Company $company,
        Branch $branch,
        string $fixtureKey,
        string $name = 'Demo Cash Account',
    ): BankCashAccount {
        $legacyNames = array_values(array_unique([
            $fixtureKey,
            'Demo Cash Account '.$fixtureKey,
        ]));

        $existing = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', 'cash')
            ->whereIn('name', array_merge([$name], $legacyNames))
            ->orderByRaw('CASE WHEN name = ? THEN 0 ELSE 1 END', [$name])
            ->first();

        if ($existing !== null) {
            if ($existing->name !== $name) {
                $existing->update(['name' => $name]);
            }

            $this->retireLegacyCashNames($company, $existing, $legacyNames, $name);

            return $existing->fresh() ?? $existing;
        }

        return BankCashAccount::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'account_kind' => 'cash',
            'name' => $name,
            'is_active' => true,
        ]);
    }

    /**
     * A duplicate row still stored under the fixture key cannot share the display name.
     *
     * @param  list<string>  $legacyNames
     */
    private function retireLegacyBankNames(Company $company, BankCashAccount $kept, array $legacyNames, string $name): void
    {
        $leftovers = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', 'bank')
            ->whereIn('name', $legacyNames)
            ->where('id', '!=', $kept->id)
            ->orderBy('id')
            ->get();

        foreach ($leftovers as $index => $leftover) {
            $suffix = $index === 0 ? 'earlier' : 'earlier '.($index + 1);
            $replacement = $name.' ('.$suffix.')';
            $taken = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where('account_kind', 'bank')
                ->where('name', $replacement)
                ->where('id', '!=', $leftover->id)
                ->exists();
            if ($taken) {
                $replacement .= ' '.substr((string) $leftover->id, 0, 4);
            }
            $leftover->update(['name' => $replacement]);
        }
    }

    /**
     * @param  list<string>  $legacyNames
     */
    private function retireLegacyCashNames(Company $company, BankCashAccount $kept, array $legacyNames, string $name): void
    {
        $leftovers = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', 'cash')
            ->whereIn('name', $legacyNames)
            ->where('id', '!=', $kept->id)
            ->orderBy('id')
            ->get();

        foreach ($leftovers as $index => $leftover) {
            $suffix = $index === 0 ? 'earlier' : 'earlier '.($index + 1);
            $replacement = $name.' ('.$suffix.')';
            $taken = BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where('account_kind', 'cash')
                ->where('name', $replacement)
                ->where('id', '!=', $leftover->id)
                ->exists();
            if ($taken) {
                $replacement .= ' '.substr((string) $leftover->id, 0, 4);
            }
            $leftover->update(['name' => $replacement]);
        }
    }

    /**
     * Demo stations always carry Master geography; earlier placeholder fixtures are repaired in place.
     */
    private function ensureStation(User $owner, string $name, string $stateName, string $cityName): Station
    {
        $geography = new GeographyLookupService;
        $stateId = $geography->findActiveStateIdByName($stateName);
        $cityId = $stateId !== null ? $geography->findActiveCityIdByName($stateId, $cityName) : null;
        if ($stateId === null || $cityId === null) {
            throw new RuntimeException("Demo station geography {$cityName}, {$stateName} is missing; run IndiaGeographySeeder first.");
        }

        $resolved = $geography->resolveAddressFields($stateId, $cityId);
        $attributes = [
            'state_id' => $resolved['state_id'],
            'state' => $resolved['state'],
            'city_id' => $resolved['city_id'],
            'city' => $resolved['city'],
        ];

        $existing = Station::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', $name)
            ->first();

        if ($existing !== null) {
            if ($existing->state_id === null || $existing->city_id === null) {
                $existing->forceFill($attributes)->save();
            }

            return $existing;
        }

        return Station::query()->create([
            'id' => (string) Str::uuid(),
            'owner_user_id' => $owner->id,
            'name' => $name,
            ...$attributes,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>  $modules  SubscriptionModule values (broker|ownfleet|partload)
     * @param  list<string>  $addonCodes
     */
    private function ensureActiveSubscription(
        CompanySubscriptionContractService $contracts,
        User $owner,
        Company $company,
        array $modules,
        array $addonCodes = [],
    ): void {
        $activeSub = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->first();

        $catalogue = app(EffectiveCatalogueResolver::class)->resolveLive();
        if ($catalogue === null) {
            return;
        }

        if ($activeSub !== null) {
            foreach ($modules as $module) {
                $planExists = $activeSub->items()
                    ->where('item_type', 'plan')
                    ->where('module', $module)
                    ->exists();
                if ($planExists) {
                    continue;
                }

                $plan = SubscriptionPlan::query()
                    ->where('catalogue_version_id', $catalogue->id)
                    ->where('module', $module)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->first();

                if ($plan === null) {
                    continue;
                }

                $activeSub->items()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'item_type' => 'plan',
                    'plan_id' => $plan->id,
                    'addon_id' => null,
                    'module' => $plan->module,
                    'code' => $plan->code,
                    'name' => $plan->name,
                    'annual_price_snapshot' => $plan->annual_price,
                    'period_price_snapshot' => $plan->annual_price,
                    'capacity_units_snapshot' => $plan->capacity_units,
                    'quantity' => 1,
                ]);
            }

            foreach ($addonCodes as $code) {
                $exists = $activeSub->items()->where('item_type', 'addon')->where('code', $code)->exists();
                if ($exists) {
                    continue;
                }
                $addon = SubscriptionAddon::query()
                    ->where('catalogue_version_id', $catalogue->id)
                    ->where('code', $code)
                    ->where('is_active', true)
                    ->first();
                if ($addon !== null) {
                    $activeSub->items()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'item_type' => 'addon',
                        'addon_id' => $addon->id,
                        'code' => $addon->code,
                        'name' => $addon->name,
                        'quantity' => 1,
                        'annual_price_snapshot' => $addon->annual_price,
                        'period_price_snapshot' => $addon->annual_price,
                        'parent_mode_snapshot' => $addon->parent_mode,
                        'required_parent_modules_snapshot' => $addon->required_parent_modules,
                        'required_parent_addon_codes_snapshot' => $addon->required_parent_addon_codes,
                    ]);
                }
            }
            CompanyCapabilityResolver::invalidate($company);

            return;
        }

        $planIds = [];
        foreach ($modules as $module) {
            $plan = SubscriptionPlan::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('module', $module)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->first();
            if ($plan !== null) {
                $planIds[] = (string) $plan->id;
            }
        }

        if ($planIds === []) {
            return;
        }

        $addonIds = [];
        foreach ($addonCodes as $code) {
            $addon = SubscriptionAddon::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('code', $code)
                ->where('is_active', true)
                ->first();
            if ($addon !== null) {
                $addonIds[] = (string) $addon->id;
            }
        }

        $paidThrough = CarbonImmutable::now()->addYear();
        $draft = $contracts->createDraftContract(
            actor: $owner,
            company: $company,
            catalogue: $catalogue,
            planIds: $planIds,
            addonIds: $addonIds,
            tenure: SubscriptionTenure::Yearly,
            commonRenewalDate: $paidThrough,
            remark: 'Local demo: subscription draft for activation',
        );

        app(SubscriptionLifecycleService::class)
            ->activateAfterVerifiedPayment(
                $draft,
                $paidThrough,
                $owner,
                'Local demo: activate verified subscription fixture',
            );
    }

    private function ensureDemoPlatformBillingProfile(User $sa): void
    {
        $billing = app(PlatformBillingProfileService::class);

        if ($billing->subscriptionTaxSetting() === null) {
            $gstRate = GstRate::query()->where('is_active', true)->where('rate_percent', 18)->first()
                ?? GstRate::query()->where('is_active', true)->orderByDesc('rate_percent')->first();
            if ($gstRate !== null) {
                $billing->updateSubscriptionGstRate($sa, $gstRate->id);
            }
        }

        if (PlatformBillingProfile::currentActive() !== null) {
            return;
        }

        $state = State::query()->where('gst_code', '27')->where('is_active', true)->first();
        if ($state === null) {
            return;
        }

        $city = City::query()
            ->where('state_id', $state->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->first()
            ?? City::query()->create([
                'id' => (string) Str::uuid(),
                'state_id' => $state->id,
                'name' => 'Pune',
                'name_normalized' => 'pune',
                'is_active' => true,
            ]);

        $billing->create($sa, [
            'legal_name' => 'Taldar Tech Consultancy Demo Pvt Ltd',
            'pan' => 'AABCT1234E',
            'contact_number' => '9800000001',
            'email' => 'billing@truckbill.demo.test',
            'registered_address' => '101 Tech Park, Baner Road',
            'state_id' => $state->id,
            'city_id' => $city->id,
            'pin_code' => '411045',
            'gstin' => '27AABCT1234E1Z5',
            'bank_name' => 'HDFC Bank',
            'bank_account_name' => 'Taldar Tech Consultancy Demo Pvt Ltd',
            'bank_account_number' => '50200012345678',
            'bank_ifsc' => 'HDFC0001234',
            'website' => 'https://truckbill.in',
            'notes_terms' => 'Subscription charges are non-refundable except as governed by statutory GST credit notes.',
            'print_invoice_terms' => true,
        ]);

        SubscriptionPromoCode::query()->firstOrCreate(
            ['code' => 'TRUCK10'],
            [
                'id' => (string) Str::uuid(),
                'discount_type' => SubscriptionPromoCode::TYPE_PERCENTAGE,
                'discount_value' => '10.00',
                'extra_months' => 0,
                'applicable_modules' => ['broker', 'ownfleet', 'partload'],
                'starts_on' => now()->subDay()->toDateString(),
                'ends_on' => now()->addYear()->toDateString(),
                'max_uses' => 500,
                'uses_count' => 0,
                'is_active' => true,
                'created_by_user_id' => $sa->id,
            ],
        );
    }

    private function ensureDemoInvoiceFirstInvoice(User $sa): void
    {
        if (SubscriptionInvoice::query()->where('collection_mode', SubscriptionInvoice::COLLECTION_INVOICE_FIRST)->exists()) {
            return;
        }

        $lead = Lead::query()->where('email', 'crm.qualified@demo.test')->first();
        $profile = PlatformBillingProfile::currentActive();
        $plan = SubscriptionPlan::query()
            ->where('module', 'broker')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();
        if ($lead === null || $profile === null || $plan === null) {
            return;
        }

        try {
            app(SubscriptionInvoiceIssuanceService::class)->create($sa, [
                'crm_lead' => $lead->id,
                'customer_name' => $lead->company_name ?: $lead->contact_name,
                'email' => $lead->email,
                'contact_number' => $lead->mobile,
                'plan_ids' => [$plan->id],
                'addon_ids' => [],
                'tenure' => 'yearly',
                'invoice_date' => now('Asia/Kolkata')->toDateString(),
                'platform_billing_profile_id' => $profile->id,
                'remarks' => 'Local demo invoice-first tax invoice for a prospective customer.',
            ]);
        } catch (SubscriptionDomainException) {
            // Demo catalogue or GST setup may be incomplete in some local profiles.
        }
    }

    private function ensureDemoSubscriptionInvoice(User $sa, Company $company): void
    {
        $approvedExists = SubscriptionInvoice::query()
            ->where('company_id', $company->id)
            ->whereIn('status', ['approved', 'issued'])
            ->exists();
        if ($approvedExists) {
            return;
        }

        $profile = PlatformBillingProfile::currentActive();
        if ($profile === null) {
            return;
        }

        $billing = app(PlatformBillingProfileService::class);
        $tax = $billing->computeTaxForCompany($company, '10000.00', $profile);
        $grandTotal = $tax['grand_total'];

        $subscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->first();

        $idempotencyKey = 'demo-sub-inv-v2-'.$company->id;
        $intent = PaymentIntent::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'purpose' => 'subscription_activation',
                'currency' => 'INR',
                'amount' => $grandTotal,
                'status' => 'paid',
                'verification_status' => 'verified',
                'company_subscription_id' => $subscription?->id,
                'gateway' => 'demo_seed',
                'gateway_order_id' => 'order_demo_v2_'.$company->id,
                'gateway_payment_id' => 'pay_demo_v2_'.$company->id,
                'meta' => [
                    'simulated' => true,
                    'mode' => 'demo_seed',
                    'quote' => [
                        'subtotal_amount' => '10000.00',
                        'discount_amount' => '0.00',
                        'taxable_amount' => '10000.00',
                        'gst' => $tax,
                        'total_payable' => $grandTotal,
                        'tenure' => 'annual',
                        'included_capacity' => [
                            'included_branches' => 2,
                            'branches_unlimited' => false,
                            'included_seats' => 6,
                            'seats_unlimited' => false,
                            'seats_per_included_branch' => 3,
                            'included_storage_gb' => 10,
                            'storage_unlimited' => false,
                            'ownfleet_vehicles' => 5,
                            'vehicles_unlimited' => false,
                            'lr_credits_broker' => 300,
                            'broker_credits_unlimited' => false,
                            'lr_credits_partload' => 300,
                            'partload_credits_unlimited' => false,
                        ],
                    ],
                ],
            ],
        );

        $invoices = app(SubscriptionInvoiceService::class);
        $pending = SubscriptionInvoice::query()->where('payment_intent_id', $intent->id)->first()
            ?? $invoices->createPendingApprovalFromPayment($intent, [[
                'description' => 'TruckBill Annual Subscription (Broker, OwnFleet, Partload & Accounting)',
                'quantity' => 1,
                'amount' => '10000.00',
                'sac_code' => '998315',
                'currency' => 'INR',
            ]]);

        if ($pending->isApprovedForCustomer()) {
            return;
        }

        $istToday = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $fy = $invoices->financialYear(CarbonImmutable::now('Asia/Kolkata'));
        $number = sprintf('TB-DEMO/%s/0001', $fy);

        if (SubscriptionInvoice::query()->where('approved_number', $number)->exists()) {
            $number = sprintf('TB-DEMO/%s/%s', $fy, strtoupper(substr($company->id, 0, 4)));
        }

        $invoices->approveInvoice(
            $sa,
            $pending,
            $profile->id,
            $number,
            $istToday,
        );
    }

    private function ensureDemoBackdatedPendingInvoice(Company $company): void
    {
        $existing = SubscriptionInvoice::query()
            ->where('company_id', $company->id)
            ->where('status', SubscriptionInvoice::STATUS_PENDING_APPROVAL)
            ->whereDate('invoice_date', '2026-03-15')
            ->exists();
        if ($existing) {
            return;
        }

        $profile = PlatformBillingProfile::currentActive();
        if ($profile === null) {
            return;
        }

        $billing = app(PlatformBillingProfileService::class);
        $tax = $billing->computeTaxForCompany($company, '10000.00', $profile);
        $subscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->orderByDesc('created_at')
            ->first();
        $paymentAt = CarbonImmutable::parse('2026-03-12 10:00:00', 'Asia/Kolkata')->utc();

        $intent = PaymentIntent::query()->firstOrCreate(
            ['idempotency_key' => 'demo-sub-inv-backdated-'.$company->id],
            [
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'purpose' => 'subscription_activation',
                'currency' => 'INR',
                'amount' => $tax['grand_total'],
                'status' => 'paid',
                'verification_status' => 'verified',
                'company_subscription_id' => $subscription?->id,
                'gateway' => 'demo_seed',
                'gateway_order_id' => 'order_demo_backdated_'.$company->id,
                'gateway_payment_id' => 'pay_demo_backdated_'.$company->id,
                'meta' => [
                    'simulated' => true,
                    'mode' => 'demo_seed',
                    'invoice_date' => '2026-03-15',
                    'subscription_start_date' => '2026-03-10',
                    'quote' => [
                        'subtotal_amount' => '10000.00',
                        'discount_amount' => '0.00',
                        'taxable_amount' => '10000.00',
                        'gst' => $tax,
                        'total_payable' => $tax['grand_total'],
                        'tenure' => 'annual',
                        'service_period_start' => '2026-03-10',
                        'service_period_end' => '2027-03-09',
                    ],
                ],
            ],
        );
        $intent->timestamps = false;
        $intent->forceFill(['updated_at' => $paymentAt])->save();

        $invoices = app(SubscriptionInvoiceService::class);
        $pending = SubscriptionInvoice::query()->where('payment_intent_id', $intent->id)->first()
            ?? $invoices->createPendingApprovalFromPayment($intent, [[
                'description' => 'TruckBill Annual Subscription (historical demo invoice)',
                'quantity' => 1,
                'amount' => '10000.00',
                'sac_code' => '998315',
                'currency' => 'INR',
            ]]);

        if ($pending->invoice_date?->toDateString() !== '2026-03-15') {
            $pending->forceFill([
                'invoice_date' => '2026-03-15',
                'financial_year' => $invoices->financialYear(CarbonImmutable::parse('2026-03-15', 'Asia/Kolkata')),
                'payment_at' => $paymentAt,
                'service_period_start' => '2026-03-10',
                'service_period_end' => '2027-03-09',
            ])->save();
        }
    }

    private function ensureExtendedPartyFixtures(
        PartyService $parties,
        User $owner,
        Company $company,
        Branch $branch,
    ): void {
        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':driver-permanent',
            'Alpha Permanent Driver',
            [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'permanent',
                        'license_number' => 'MH12DEMO1001',
                        'joining_date' => '2024-01-15',
                    ],
                ],
            ],
            'Pune',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':driver-market',
            'Alpha Temporary Driver',
            [
                [
                    'role' => PartyRoleType::Driver->value,
                    'attributes' => [
                        'driver_type' => 'temporary',
                    ],
                ],
            ],
            'Nashik',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':pump-vendor',
            'Alpha Pump Vendor',
            [
                [
                    'role' => PartyRoleType::PumpVendor->value,
                    'attributes' => [],
                ],
            ],
            'Pune',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':general-vendor',
            'Alpha General Vendor',
            [
                [
                    'role' => PartyRoleType::GeneralVendor->value,
                    'attributes' => [],
                ],
            ],
            'Mumbai',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            null,
            'demo-party:'.$company->id.':multi-role',
            'Alpha Customer Consignor',
            [
                ['role' => PartyRoleType::Customer->value, 'attributes' => []],
            ],
            'Pune',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':transporter-invalid-pan',
            'Alpha Inactive PAN Transporter',
            [
                [
                    'role' => PartyRoleType::Transporter->value,
                    'attributes' => [
                        'pan' => 'ABCDE1234F',
                        'pan_status' => 'inactive',
                        'declaration' => false,
                        'goods_vehicles_count' => 2,
                    ],
                ],
            ],
            'Thane',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':transporter-agency',
            'Alpha No Declaration Transporter',
            [
                [
                    'role' => PartyRoleType::Transporter->value,
                    'attributes' => [
                        'pan' => 'AABCP5678K',
                        'pan_status' => 'active',
                        'declaration' => false,
                        'goods_vehicles_count' => 3,
                    ],
                ],
            ],
            'Nagpur',
        );

        $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':transporter-fleet-heavy',
            'Alpha Heavy Fleet Transporter',
            [
                [
                    'role' => PartyRoleType::Transporter->value,
                    'attributes' => [
                        'pan' => 'AAHPP9012L',
                        'pan_status' => 'active',
                        'declaration' => true,
                        'goods_vehicles_count' => 15,
                    ],
                ],
            ],
            'Nashik',
        );
    }

    /**
     * Batch A OwnFleet fixture: pending OwnFleet LR + linked Pending Trip.
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureOwnFleetTripFixtures(
        LorryReceiptService $lorryReceipts,
        TripService $trips,
        Company $company,
        Branch $branch,
        User $actor,
        Vehicle $vehicle,
        Station $fromStation,
        Station $toStation,
        Party $billingCustomer,
        array $catalogues,
        string $fixtureKey,
    ): void {
        $existingLr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::OwnFleet->value)
            ->whereNull('deleted_at')
            ->whereHas('goodsRows', function ($query) use ($fixtureKey): void {
                $query->where('goods_description', 'like', '%'.$fixtureKey.'%');
            })
            ->first();

        if ($existingLr === null) {
            $existingLr = $lorryReceipts->create($company, $branch, $actor, [
                'workflow_context' => LrWorkflowContext::OwnFleet->value,
                'vehicle_id' => $vehicle->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'number_mode' => 'auto',
                'lr_date' => CarbonImmutable::now()->subDay()->toDateString(),
                'from_station_id' => $fromStation->id,
                'to_station_id' => $toStation->id,
                'goods' => [
                    [
                        'goods_type_id' => $catalogues['goods']->id,
                        'package_type_id' => $catalogues['package']->id,
                        'goods_description' => 'OwnFleet demo cargo '.$fixtureKey,
                        'package_count' => 8,
                        'actual_weight' => 1200,
                        'charged_weight' => 1200,
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => 18000,
                        'goods_value' => 275000,
                    ],
                ],
            ]);
        }

        $existingTrip = Trip::query()
            ->where('company_id', $company->id)
            ->where('lorry_receipt_id', $existingLr->id)
            ->whereNull('deleted_at')
            ->first();

        if ($existingTrip !== null) {
            return;
        }

        if ($vehicle->primary_driver_party_id === null) {
            return;
        }

        $trip = $trips->createFromLorryReceipt($existingLr, $actor, [
            'vehicle_id' => $vehicle->id,
        ]);

        $movements = app(TripMovementService::class);
        $pickupA = $movements->addPickup($trip, $actor, [
            'station_id' => $fromStation->id,
            'weight' => '800',
            'pickup_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'goods_description' => 'Demo OwnFleet pickup A',
        ]);
        $pickupB = $movements->addPickup($trip, $actor, [
            'station_id' => $fromStation->id,
            'weight' => '400',
            'pickup_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'goods_description' => 'Demo OwnFleet pickup B (partial example keeps 100 unallocated)',
        ]);
        $dropA = $movements->addDrop($trip, $actor, [
            'station_id' => $toStation->id,
        ]);
        $dropB = $movements->addDrop($trip, $actor, [
            'station_id' => $toStation->id,
        ]);

        $movements->upsertAllocation($trip, $actor, [
            'trip_pickup_id' => $pickupA->id,
            'trip_drop_id' => $dropA->id,
            'allocation_weight' => '500',
            'freight' => '9000',
        ]);
        $movements->upsertAllocation($trip, $actor, [
            'trip_pickup_id' => $pickupA->id,
            'trip_drop_id' => $dropB->id,
            'allocation_weight' => '300',
            'freight' => '5400',
        ]);
        $movements->upsertAllocation($trip, $actor, [
            'trip_pickup_id' => $pickupB->id,
            'trip_drop_id' => $dropA->id,
            'allocation_weight' => '300',
            'freight' => '0',
            'rate' => '0',
        ]);
    }

    /**
     * Valid OwnFleet fixtures for every Trip Type (One Way completed + Round Trip & Multi-Point pending).
     * The Round Trip's loaded return leg bills a different customer on its own Bilty; an older single-Bilty
     * fixture still Pending is upgraded in place.
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureOwnFleetTripTypeFixtures(
        OwnFleetBiltyTripOrchestrator $orchestrator,
        TripService $trips,
        TripMovementService $movements,
        Company $company,
        Branch $branch,
        User $actor,
        Vehicle $oneWayVehicle,
        Vehicle $roundTripVehicle,
        Vehicle $multiPointVehicle,
        Station $fromStation,
        Station $midStation,
        Station $toStation,
        Party $billingCustomer,
        Party $returnBillingCustomer,
        Party $consignor,
        Party $consignee,
        array $catalogues,
    ): void {
        $today = CarbonImmutable::now();

        $oneWayMarker = 'demo-ownfleet:'.$company->id.':one-way-completed';
        if (! LorryReceipt::query()->where('company_id', $company->id)->where('external_gr_number', $oneWayMarker)->whereNull('deleted_at')->exists()) {
            $created = $orchestrator->create($company, $branch, $actor, [
                'workflow_context' => LrWorkflowContext::OwnFleet->value,
                'vehicle_id' => $oneWayVehicle->id,
                'driver_party_id' => $oneWayVehicle->primary_driver_party_id,
                'billing_customer_party_id' => $billingCustomer->id,
                'number_mode' => 'auto',
                'lr_date' => $today->subDays(3)->toDateString(),
                'from_station_id' => $fromStation->id,
                'to_station_id' => $toStation->id,
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'external_gr_number' => $oneWayMarker,
                'trip_type' => 'one_way',
                'start_at' => $today->subDays(3)->setTime(8, 30)->format('Y-m-d\TH:i'),
                'expected_end_at' => $today->subDays(2)->setTime(19, 0)->format('Y-m-d\TH:i'),
                'planned_starting_odometer' => '4360.0',
                'expected_distance' => '420.0',
                'planned_mileage_km_per_liter' => '4.50',
                'planned_diesel_liters' => '93.33',
                'diesel_rate_per_liter' => '95.00',
                'diesel_budget' => '8866.35',
                'planned_driver_advance' => '4500.00',
                'planning_notes' => 'Demo One Way completed trip with full planning',
                'goods' => [[
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'One Way OwnFleet steel coils',
                    'package_count' => 12,
                    'actual_weight' => '6000.000',
                    'charged_weight' => '6000.000',
                    'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '3200.00',
                    'goods_value' => '420000.00',
                ]],
            ]);
            $trip = $created['trip'];
            if ($trip !== null) {
                $pickup = $movements->addPickup($trip, $actor, [
                    'station_id' => $fromStation->id,
                    'weight' => '6000.000',
                    'pickup_date' => $today->subDays(3)->toDateString(),
                    'goods_description' => 'One Way steel coils',
                ]);
                $drop = $movements->addDrop($trip, $actor, ['station_id' => $toStation->id]);
                $movements->upsertAllocation($trip, $actor, [
                    'trip_pickup_id' => $pickup->id,
                    'trip_drop_id' => $drop->id,
                    'allocation_weight' => '6000.000',
                    'freight' => '19200.00',
                ]);
                $dispatched = $trips->dispatch($trip->fresh(), $actor, ['starting_odometer' => '4360']);
                $trips->complete($dispatched->fresh(), $actor, ['ending_odometer' => '4780']);
            }
        }
        $this->ensureDemoTolls($company, $oneWayVehicle, $oneWayMarker);

        $roundTripMarker = 'demo-ownfleet:'.$company->id.':round-trip-pending';
        $roundTripPayload = [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => $roundTripVehicle->id,
            'driver_party_id' => $roundTripVehicle->primary_driver_party_id,
            'billing_customer_party_id' => $billingCustomer->id,
            'number_mode' => 'auto',
            'lr_date' => $today->toDateString(),
            'external_gr_number' => $roundTripMarker,
            'trip_type' => 'round_trip',
            'expected_end_at' => $today->addDays(1)->toDateString(),
            'planned_starting_odometer' => '12450.0',
            'expected_distance' => '320.0',
            'planned_mileage_km_per_liter' => '4.50',
            'planned_diesel_liters' => '71.11',
            'diesel_rate_per_liter' => '95.00',
            'diesel_budget' => '6755.45',
            'planned_driver_advance' => '3500.00',
            'planning_notes' => 'Demo Round Trip Origin→Mid→Dest→Origin with per-segment Billing Customer',
            'route_legs' => [
                [
                    'from_station_id' => $fromStation->id,
                    'to_station_id' => $midStation->id,
                    'consignor_party_id' => $consignor->id,
                    'consignee_party_id' => $consignee->id,
                    'pickup_date' => $today->toDateString(),
                    'billing_customer_party_id' => $billingCustomer->id,
                    'is_return_leg' => false,
                    'is_empty_leg' => false,
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Outward machinery crates',
                    'package_count' => 10,
                    'actual_weight' => '5000.000',
                    'charged_weight' => '5000.000',
                    'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '2800.00',
                    'goods_value' => '320000.00',
                    'distance_km' => '120.0',
                ],
                [
                    'from_station_id' => $midStation->id,
                    'to_station_id' => $toStation->id,
                    'consignor_party_id' => $consignee->id,
                    'consignee_party_id' => $consignor->id,
                    'pickup_date' => $today->toDateString(),
                    'is_return_leg' => false,
                    'is_empty_leg' => true,
                    'distance_km' => '40.0',
                ],
                [
                    'from_station_id' => $toStation->id,
                    'to_station_id' => $fromStation->id,
                    'consignor_party_id' => $consignee->id,
                    'consignee_party_id' => $consignor->id,
                    'pickup_date' => $today->addDay()->toDateString(),
                    'billing_customer_party_id' => $returnBillingCustomer->id,
                    'is_return_leg' => true,
                    'is_empty_leg' => false,
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Return pallets cargo',
                    'package_count' => 7,
                    'actual_weight' => '3500.000',
                    'charged_weight' => '3500.000',
                    'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '2600.00',
                    'goods_value' => '180000.00',
                    'distance_km' => '160.0',
                ],
            ],
        ];
        $roundTripLead = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('external_gr_number', $roundTripMarker)
            ->whereNull('deleted_at')
            ->first();
        $roundTripTrip = $roundTripLead === null ? null : $trips->tripForLorryReceipt($roundTripLead);
        if ($roundTripLead === null) {
            $hasActiveRoundTripVehicle = Trip::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $roundTripVehicle->id)
                ->whereIn('status', ['pending', 'in_progress'])
                ->whereNull('deleted_at')
                ->exists();
            if (! $hasActiveRoundTripVehicle) {
                $orchestrator->create($company, $branch, $actor, $roundTripPayload);
            }
        } elseif (
            $roundTripTrip?->trip_type === 'round_trip'
            && $orchestrator->tripStructuralLockReason($roundTripTrip) === null
            && app(OwnFleetRouteService::class)->returnLegBilty($roundTripTrip) === null
        ) {
            $orchestrator->update($roundTripLead, $actor, $roundTripPayload);
        }

        $multiPointMarker = 'demo-ownfleet:'.$company->id.':multi-point-pending';
        $hasActiveMultiPointVehicle = Trip::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $multiPointVehicle->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereNull('deleted_at')
            ->exists();
        if (! $hasActiveMultiPointVehicle && ! LorryReceipt::query()->where('company_id', $company->id)->where('external_gr_number', $multiPointMarker)->whereNull('deleted_at')->exists()) {
            $orchestrator->create($company, $branch, $actor, [
                'workflow_context' => LrWorkflowContext::OwnFleet->value,
                'vehicle_id' => $multiPointVehicle->id,
                'driver_party_id' => $multiPointVehicle->primary_driver_party_id,
                'billing_customer_party_id' => $billingCustomer->id,
                'number_mode' => 'auto',
                'lr_date' => $today->toDateString(),
                'external_gr_number' => $multiPointMarker,
                'trip_type' => 'multi_point',
                'multi_point_mode' => 'builder',
                'start_at' => $today->setTime(7, 30)->format('Y-m-d\TH:i'),
                'expected_end_at' => $today->addDays(2)->setTime(20, 0)->format('Y-m-d\TH:i'),
                'planned_starting_odometer' => '18400.0',
                'expected_distance' => '740.0',
                'planned_mileage_km_per_liter' => '4.50',
                'planned_diesel_liters' => '164.44',
                'diesel_rate_per_liter' => '95.00',
                'diesel_budget' => '15621.80',
                'planned_driver_advance' => '6000.00',
                'planning_notes' => 'Demo Multi-Point N→N fixture generating 3 connected Bilties',
                'multi_point_pickups' => [
                    [
                        'pickup_code' => 'P001',
                        'station_id' => $fromStation->id,
                        'consignor_party_id' => $consignor->id,
                        'goods_type_id' => $catalogues['goods']->id,
                        'goods_description' => 'Batch P001 Polymer Bags',
                        'weight' => '5000.000',
                        'pickup_date' => $today->toDateString(),
                    ],
                    [
                        'pickup_code' => 'P002',
                        'station_id' => $midStation->id,
                        'consignor_party_id' => $consignor->id,
                        'goods_type_id' => $catalogues['goods']->id,
                        'goods_description' => 'Batch P002 Drums',
                        'weight' => '3000.000',
                        'pickup_date' => $today->toDateString(),
                    ],
                ],
                'multi_point_drops' => [
                    [
                        'drop_code' => 'D001',
                        'station_id' => $toStation->id,
                        'consignee_party_id' => $consignee->id,
                        'allocations' => [
                            [
                                'pickup_index' => 0,
                                'goods_type_id' => $catalogues['goods']->id,
                                'package_type_id' => $catalogues['package']->id,
                                'goods_description' => 'P001 Polymer Bags to Nagpur',
                                'package_count' => 60,
                                'actual_weight' => '3000.000',
                                'charged_weight' => '3000.000',
                                'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                                'freight_rate' => '3100.00',
                                'distance' => '480.0',
                                'goods_value' => '190000.00',
                            ],
                            [
                                'pickup_index' => 1,
                                'goods_type_id' => $catalogues['goods']->id,
                                'package_type_id' => $catalogues['package']->id,
                                'goods_description' => 'P002 Drums to Nagpur',
                                'package_count' => 24,
                                'actual_weight' => '3000.000',
                                'charged_weight' => '3000.000',
                                'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                                'freight_rate' => '2900.00',
                                'distance' => '180.0',
                                'goods_value' => '160000.00',
                            ],
                        ],
                    ],
                    [
                        'drop_code' => 'D002',
                        'station_id' => $midStation->id,
                        'consignee_party_id' => $consignee->id,
                        'allocations' => [
                            [
                                'pickup_index' => 0,
                                'goods_type_id' => $catalogues['goods']->id,
                                'package_type_id' => $catalogues['package']->id,
                                'goods_description' => 'P001 Partial Bags to Terminal',
                                'package_count' => 40,
                                'actual_weight' => '2000.000',
                                'charged_weight' => '2000.000',
                                'freight_rate_type' => FreightRateType::FixedAmount->value,
                                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                                'freight_rate' => '6500.00',
                                'distance' => '80.0',
                                'goods_value' => '120000.00',
                            ],
                        ],
                    ],
                ],
            ]);
        }
    }

    /**
     * OwnFleet demo invoices: one partial and one paid (Batch F–G).
     */
    /**
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    /**
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureManualLorryReceipt(
        LorryReceiptService $lorryReceipts,
        Company $company,
        Branch $branch,
        User $actor,
        Party $consignor,
        Party $consignee,
        Party $billingCustomer,
        Party $marketPayee,
        array $catalogues,
        Vehicle $vehicle,
        string $fixtureKey,
        int $index,
    ): void {
        $existing = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('external_gr_number', $fixtureKey)
            ->whereNull('deleted_at')
            ->first();

        if ($existing !== null) {
            return;
        }

        $lorryReceipts->create($company, $branch, $actor, [
            'workflow_context' => 'broker',
            'vehicle_id' => $vehicle->id,
            'billing_customer_party_id' => $billingCustomer->id,
            'intended_payee_type' => 'owner',
            'intended_payee_party_id' => $marketPayee->id,
            'number_mode' => 'auto',
            'lr_date' => CarbonImmutable::now()->subDays($index)->toDateString(),
            'from_text' => 'Demo From '.$fixtureKey,
            'external_gr_number' => $fixtureKey,
            'to_text' => 'Demo To '.$fixtureKey,
            'consignor_party_id' => $consignor->id,
            'consignee_party_id' => $consignee->id,
            'goods' => [
                [
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Demo LR cargo '.$index,
                    'package_count' => 10 + $index,
                    'actual_weight' => 250 + ($index * 25),
                    'charged_weight' => 260 + ($index * 25),
                    'freight_rate_type' => FreightRateType::PerPackageUnit->value,
                    'freight_rate' => 150,
                    'goods_value' => 25000 + ($index * 1000),
                ],
            ],
            'eway_bills' => [
                [
                    'ewb_number' => $index === 1 ? '101000609218' : 'EWB'.substr((string) abs(crc32($fixtureKey)), 0, 10),
                    'ewb_date' => CarbonImmutable::now()->subDays($index)->toDateString(),
                    'valid_until' => CarbonImmutable::now()->addDays(7 + $index)->toDateString(),
                ],
            ],
            'additional_charges' => $index === 1 ? [
                [
                    'description' => 'Loading surcharge',
                    'amount' => 500,
                ],
            ] : [],
        ]);
    }

    /**
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureManualEnquiry(
        EnquiryService $enquiries,
        Company $company,
        Branch $branch,
        User $actor,
        Party $customer,
        array $catalogues,
        Station $fromStation,
        Station $toStation,
        string $fixtureKey,
        int $index,
    ): void {
        $marker = '['.$fixtureKey.']';
        $existing = Enquiry::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('instructions', 'like', '%'.$fixtureKey.'%')
            ->whereNull('deleted_at')
            ->first();

        if ($existing !== null) {
            return;
        }

        $route = $index % 2 === 0
            ? $this->enquiryRoute($toStation, $fromStation)
            : $this->enquiryRoute($fromStation, $toStation);

        $enquiries->createManual($company, $branch, $actor, [
            'customer_party_id' => $customer->id,
            ...$route,
            'vehicle_type_id' => $catalogues['truck']->id,
            'vehicle_quantity' => $index === 1 ? 1 : 2,
            'expected_loading_date' => CarbonImmutable::now()->addDays(3 + $index)->toDateString(),
            'instructions' => 'Local demo manual enquiry '.$marker,
            'goods_type_id' => $catalogues['goods']->id,
            'weight_mt' => (string) (8 + $index),
        ]);
    }

    /**
     * Manual enquiries route between Master State/City pairs, taken from the demo stations.
     *
     * @return array{from_state_id: string, from_city_id: string, to_state_id: string, to_city_id: string}
     */
    private function enquiryRoute(Station $from, Station $to): array
    {
        return [
            'from_state_id' => (string) $from->state_id,
            'from_city_id' => (string) $from->city_id,
            'to_state_id' => (string) $to->state_id,
            'to_city_id' => (string) $to->city_id,
        ];
    }

    /**
     * Deterministic Company A fixture:
     * Manual Enquiry → Assign (already branch-scoped) → Quote → Preferred → Convert → LRs.
     *
     * Never select conversion candidates by created_at order alone (MySQL timestamp ties).
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureEnquiryCdfDemoFixtures(
        CompanyAccessService $access,
        EnquiryService $enquiries,
        EnquiryAssignmentService $assignments,
        EnquiryQuotationService $quotations,
        EnquiryConversionService $conversions,
        PartyService $parties,
        Company $company,
        Branch $branch,
        User $actor,
        Party $customerParty,
        Party $consignorParty,
        Party $consigneeParty,
        Party $transporterParty,
        Vehicle $marketVehicle,
        array $catalogues,
        Station $fromStation,
        Station $toStation,
    ): void {
        $demoBetaTransporter = $this->ensurePartyWithRoles(
            $parties,
            $actor,
            $company,
            $branch,
            'demo-beta-transporter:'.$company->id,
            'Demo Beta Transporters',
            [[
                'role' => PartyRoleType::Transporter->value,
                'attributes' => [
                    'pan' => 'AABCB1234D',
                    'pan_status' => 'active',
                    'declaration' => true,
                    'goods_vehicles_count' => 3,
                ],
            ]],
            'Pune',
            ['contact_number' => '9822001122', 'short_name' => 'DBT'],
        );
        $demoGammaTransporter = $this->ensurePartyWithRoles(
            $parties,
            $actor,
            $company,
            $branch,
            'demo-gamma-transporter:'.$company->id,
            'Demo Gamma Roadlines',
            [[
                'role' => PartyRoleType::Transporter->value,
                'attributes' => [
                    'pan' => 'AACCG1234E',
                    'pan_status' => 'active',
                    'declaration' => true,
                    'goods_vehicles_count' => 2,
                ],
            ]],
            'Mumbai',
            ['contact_number' => '9822003344', 'short_name' => 'DGR'],
        );

        foreach ([$transporterParty, $demoBetaTransporter, $demoGammaTransporter] as $demoTransporter) {
            foreach ([CommunicationChannel::WhatsApp, CommunicationChannel::Sms, CommunicationChannel::Email] as $channel) {
                CommunicationConsent::query()->updateOrCreate(
                    [
                        'company_id' => $company->id,
                        'subject_type' => 'party',
                        'subject_id' => $demoTransporter->id,
                        'channel' => $channel->value,
                    ],
                    [
                        'status' => 'granted',
                        'consented_at' => CarbonImmutable::now(),
                        'revoked_at' => null,
                    ],
                );
            }
        }

        $assignMarker = 'demo-cdf-assign:'.$company->id;
        $convertFixtureKey = 'demo-cdf-convert:'.$company->id;

        $unassigned = Enquiry::query()
            ->where('company_id', $company->id)
            ->whereNull('branch_id')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first();
        if ($unassigned !== null) {
            $assignments->assign($company, $branch, $unassigned, $actor, [
                'to_branch_id' => $branch->id,
                'to_assigned_user_id' => $actor->id,
                'remark' => 'Demo assign website enquiry '.$assignMarker,
            ]);
        }

        $convertEnquiry = Enquiry::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('instructions', 'like', '%'.$convertFixtureKey.'%')
            ->whereNull('deleted_at')
            ->first();

        if ($convertEnquiry === null) {
            $convertEnquiry = $enquiries->createManual($company, $branch, $actor, [
                'customer_party_id' => $customerParty->id,
                'consignor_party_id' => $consignorParty->id,
                'consignee_party_id' => $consigneeParty->id,
                ...$this->enquiryRoute($fromStation, $toStation),
                'vehicle_type_id' => $catalogues['truck']->id,
                'vehicle_quantity' => 1,
                'expected_loading_date' => CarbonImmutable::now()->addDays(4)->toDateString(),
                'instructions' => 'Deterministic Option C conversion fixture ['.$convertFixtureKey.']',
                'goods_type_id' => $catalogues['goods']->id,
                'weight_mt' => '12',
            ]);
        }

        $convertEnquiry = $convertEnquiry->fresh() ?? $convertEnquiry;

        if ($convertEnquiry->status->value === 'converted' || $convertEnquiry->conversion()->exists()) {
            return;
        }

        $quote = $convertEnquiry->quotations()
            ->where('transporter_party_id', $transporterParty->id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first();

        if ($quote === null) {
            $quote = $quotations->create($company, $branch, $convertEnquiry, $actor, [
                'transporter_party_id' => $transporterParty->id,
                'quoted_freight' => 18500,
                'rate_basis' => FreightRateType::FixedAmount->value,
            ]);
        }

        if ($convertEnquiry->fresh()?->status->value !== 'selected' && $convertEnquiry->fresh()?->status->value !== 'booking_details_pending') {
            $quotations->finalizeTransporter(
                $company,
                $branch,
                $convertEnquiry->fresh() ?? $convertEnquiry,
                $quote,
                $actor,
                agreedFreight: 18500,
                remark: 'Demo preferred quote '.$convertFixtureKey,
            );
        }

        $convertEnquiry = $convertEnquiry->fresh() ?? $convertEnquiry;
        $access->activateContext($actor, $company, $branch);

        app(EnquiryBookingDetailsService::class)->saveDraft($company, $branch, $convertEnquiry, $actor, [
            'lr_date' => CarbonImmutable::now()->toDateString(),
            'billing_customer_party_id' => $customerParty->id,
            'consignor_party_id' => $consignorParty->id,
            'consignee_party_id' => $consigneeParty->id,
            'vehicle_id' => $marketVehicle->id,
            'goods' => [
                [
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Demo converted freight cargo',
                    'package_count' => 10,
                    'actual_weight' => '12000',
                    'charged_weight' => '12000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '24000.00',
                ],
            ],
            'lorry_hire_goods_lines' => [
                [
                    'goods_type_id' => $catalogues['goods']->id,
                    'goods_description' => 'Demo hire freight',
                    'actual_weight' => '12000',
                    'charged_weight' => '12000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '18500.00',
                ],
            ],
        ]);

        $convertEnquiry = $convertEnquiry->fresh() ?? $convertEnquiry;
        $result = $conversions->convert($company, $branch, $convertEnquiry, $actor, [
            'workflow_context' => LrWorkflowContext::Broker->value,
            'idempotency_key' => 'demo-convert-'.$convertFixtureKey,
            'remark' => 'Demo combined Broker conversion '.$convertFixtureKey,
        ]);

        if ($result['conversion']->lorryReceiptLinks()->whereNotNull('lorry_hire_id')->count() < 1) {
            throw new RuntimeException(
                'Local demo CDF conversion did not create paired Bilty and Lorry Hire ('.$convertFixtureKey.').'
            );
        }
    }

    /**
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureWebsiteEnquiry(
        EnquiryService $enquiries,
        Company $company,
        array $catalogues,
        string $externalReference,
    ): void {
        $exists = EnquiryExternalReference::query()
            ->where('company_id', $company->id)
            ->where('external_reference', $externalReference)
            ->exists();

        if ($exists) {
            return;
        }

        $enquiries->createFromWebsite($company, [
            'external_reference' => $externalReference,
            'customer_name' => 'Website Lead '.$externalReference,
            'customer_phone' => '9123456780',
            'customer_email' => 'lead.'.strtolower($externalReference).'@demo.test',
            'pickup_location' => 'Website Pickup Yard',
            'delivery_location' => 'Website Delivery Gate',
            'vehicle_type_id' => $catalogues['truck']->id,
            'vehicle_quantity' => 1,
            'expected_loading_date' => CarbonImmutable::now()->addDays(5)->toDateString(),
            'instructions' => 'Local demo website enquiry ['.$externalReference.']',
            'goods' => [
                [
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Website booked cargo',
                    'package_count' => 8,
                    'actual_weight' => 80,
                    'charged_weight' => 90,
                ],
            ],
        ]);
    }

    /**
     * Phase 6 Batch H–J: Broker domain fixtures via real services (Company A, local/testing only).
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureBrokerOperationalFixtures(
        LorryReceiptService $lorryReceipts,
        LorryHireService $lorryHires,
        TransporterVoucherService $vouchers,
        BrokerAdjustmentService $adjustments,
        BrokerDeliveryService $deliveries,
        BrokerInvoiceService $invoices,
        LinkedBiltyGroupService $linkedGroups,
        LinkedBiltyCombinedPaymentService $combinedPayments,
        PartyService $parties,
        Company $company,
        Branch $branch,
        User $owner,
        Party $billingCustomer,
        Party $consignor,
        Party $consignee,
        array $catalogues,
        BankCashAccount $bankAccount,
        BankCashAccount $cashAccount,
    ): void {
        $fixtureRoot = 'demo-broker:'.$company->id;
        $linkedMarker = 'demo-broker-linked:'.$company->id;

        $hasActiveHire = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereHas('lorryReceipt', fn ($query) => $query->where('external_gr_number', $fixtureRoot.':active'))
            ->exists();
        $hasPaidLinkedGroup = LinkedBiltyGroup::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('members.lorryReceipt', fn ($query) => $query->where('external_gr_number', 'like', $linkedMarker.':%'))
            ->whereExists(function ($query) use ($company): void {
                $query->selectRaw('1')
                    ->from('transporter_vouchers')
                    ->whereColumn('transporter_vouchers.linked_bilty_group_id', 'linked_bilty_groups.id')
                    ->where('transporter_vouchers.company_id', $company->id)
                    ->whereNull('transporter_vouchers.deleted_at');
            })
            ->exists();

        if ($hasActiveHire && $hasPaidLinkedGroup) {
            return;
        }

        $ownerTransporter = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':broker-owner-transporter',
            'Demo Broker Owner Transporter',
            $this->payeeRoles([
                'pan' => 'BRKOW1234A',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 5,
            ], truckOwner: true),
            'Thane',
        );

        ['transporter' => $agencyTransporter, 'vehicle' => $agencyVehicle] = $this->ensureBrokerAgencyPayee($parties, $owner, $company, $branch);

        $substituteDriver = Party::query()
            ->where('company_id', $company->id)
            ->where('name', 'Alpha Substitute Driver')
            ->first();

        $temporaryDriver = Party::query()
            ->where('company_id', $company->id)
            ->where('name', 'Alpha Temporary Driver')
            ->whereNull('deleted_at')
            ->first();

        $ownerVehicle = $this->ensureVehicle(
            $company,
            $branch,
            'MH12BRKOWN'.substr((string) crc32($company->id.'broker-owner'), 0, 2),
            ownership: VehicleOwnership::Market,
            primaryDriverPartyId: $temporaryDriver?->id,
            ownerPartyId: $ownerTransporter->id,
        );

        $pendingFrom = $fixtureRoot.':pending';
        $pendingLr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('external_gr_number', $pendingFrom)
            ->whereNull('deleted_at')
            ->first();

        if ($pendingLr === null) {
            $pendingLr = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::Broker->value,
                'vehicle_id' => $ownerVehicle->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'intended_payee_type' => 'owner',
                'intended_payee_party_id' => $ownerTransporter->id,
                'number_mode' => 'auto',
                'lr_date' => CarbonImmutable::now()->subDays(3)->toDateString(),
                'from_text' => $pendingFrom,
                'external_gr_number' => $pendingFrom,
                'client_invoice_number' => 'DEMO-INV-PENDING',
                'client_reference_number' => 'PO-2026/458',
                'lc_number' => 'DEMO-LC-1001',
                'lc_date' => now()->subDays(2)->toDateString(),
                'seal_number' => 'SEAL-DEMO-01',
                'to_text' => 'Demo Broker pending destination',
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'goods' => [
                    [
                        'goods_type_id' => $catalogues['goods']->id,
                        'package_type_id' => $catalogues['package']->id,
                        'goods_description' => 'Broker pending line A',
                        'package_count' => 12,
                        'actual_weight' => 600,
                        'charged_weight' => 600,
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => 9000,
                    ],
                    [
                        'goods_type_id' => $catalogues['goods']->id,
                        'package_type_id' => $catalogues['package']->id,
                        'goods_description' => 'Broker pending line B',
                        'package_count' => 8,
                        'actual_weight' => 400,
                        'charged_weight' => 400,
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => 5500,
                    ],
                ],
            ]);
        }

        if ($pendingLr->lorryHire()->whereNull('deleted_at')->doesntExist()) {
            $lorryHires->createFromLorryReceipt($pendingLr, $owner, [
                'transporter_party_id' => $pendingLr->intended_payee_party_id ?? $pendingLr->vehicle?->owner_party_id,
                'goods_lines' => $this->brokerGoodsLinesFromLorryReceipt($pendingLr),
            ]);
        }

        $activeFrom = $fixtureRoot.':active';
        $activeLr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('external_gr_number', $activeFrom)
            ->whereNull('deleted_at')
            ->first();

        if ($activeLr === null) {
            $activeLr = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::Broker->value,
                'vehicle_id' => $agencyVehicle->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'intended_payee_type' => 'agency',
                'intended_payee_party_id' => $agencyTransporter->id,
                'number_mode' => 'auto',
                'lr_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                'from_text' => $activeFrom,
                'external_gr_number' => $activeFrom,
                'to_text' => 'Demo Broker active destination',
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'goods' => [
                    [
                        'goods_type_id' => $catalogues['goods']->id,
                        'package_type_id' => $catalogues['package']->id,
                        'goods_description' => 'Broker active mixed goods',
                        'package_count' => 20,
                        'actual_weight' => 1000,
                        'charged_weight' => 1000,
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'freight_rate' => 14500,
                    ],
                ],
            ]);
        } elseif ($activeLr->billing_customer_party_id === null || $activeLr->intended_payee_party_id === null) {
            $activeLr->forceFill([
                'billing_customer_party_id' => $billingCustomer->id,
                'intended_payee_type' => 'agency',
                'intended_payee_party_id' => $agencyTransporter->id,
            ])->save();
        }

        $activeHire = $activeLr->lorryHire()->whereNull('deleted_at')->first();
        if ($activeHire === null) {
            $activeHire = $lorryHires->createFromLorryReceipt($activeLr, $owner, [
                'transporter_party_id' => $activeLr->intended_payee_party_id ?? $activeLr->vehicle?->owner_party_id,
                'goods_lines' => $this->brokerGoodsLinesFromLorryReceipt($activeLr),
            ]);
        }

        if ($activeHire->adjustments()->whereNull('deleted_at')->count() === 0) {
            $adjustments->createDetention($activeHire, $owner, ['amount' => '350.00', 'reason' => 'Demo detention '.$fixtureRoot]);
            $adjustments->createMiscExpense($activeHire, $owner, ['amount' => '150.00', 'reason' => 'Demo toll']);
            $adjustments->createShortage($activeHire, $owner, [
                'quantity' => '2',
                'rate' => '250',
                'reason' => 'Demo shortage cartons',
            ]);
        }

        $advanceKey = 'demo-broker-voucher-advance:'.$company->id;
        if (! TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('lorry_hire_id', $activeHire->id)
            ->where('remark', $advanceKey)
            ->exists()) {
            $cashAdvance = $vouchers->createForLorryHire($activeHire->fresh(), $owner, [
                'amount' => '2000.00',
                'payment_type' => VoucherPaymentType::Advance->value,
                'payment_mode' => VoucherPaymentMode::Cash->value,
                'bank_cash_account_id' => $cashAccount->id,
                'remark' => $advanceKey,
            ]);
            $vouchers->transitionStatus($cashAdvance, $owner, VoucherStatus::Paid, [
                'bank_cash_account_id' => $cashAccount->id,
            ]);
        }

        $bankKey = 'demo-broker-voucher-bank:'.$company->id;
        if (! TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('remark', $bankKey)
            ->exists()) {
            $vouchers->createForLorryHire($activeHire->fresh(), $owner, [
                'amount' => '1500.00',
                'payment_type' => VoucherPaymentType::Partial->value,
                'payment_mode' => VoucherPaymentMode::Bank->value,
                'bank_cash_account_id' => $bankAccount->id,
                'remark' => $bankKey,
            ]);
        }

        $bookBalances = app(TransporterBookBalanceService::class);
        $bookBalances->recordTransaction($company, $branch, $owner, [
            'transporter_party_id' => $activeHire->transporter_party_id,
            'transaction_type' => 'opening_balance',
            'amount' => '4000.00',
            'entry_date' => CarbonImmutable::now()->subDays(5)->toDateString(),
            'reference_number' => 'OB-DEMO-01',
            'remark' => 'Demo transporter opening Book Balance',
            'idempotency_key' => 'demo-bb-opening:'.$company->id,
        ]);
        $bookBalances->recordTransaction($company, $branch, $owner, [
            'transporter_party_id' => $activeHire->transporter_party_id,
            'transaction_type' => 'advance',
            'amount' => '8000.00',
            'entry_date' => CarbonImmutable::now()->subDays(3)->toDateString(),
            'payment_mode' => 'bank',
            'bank_cash_account_id' => $bankAccount->id,
            'reference_number' => 'ADV-DEMO-01',
            'remark' => 'Demo direct transporter advance',
            'idempotency_key' => 'demo-bb-advance:'.$company->id,
        ]);
        $bookBalances->recordTransaction($company, $branch, $owner, [
            'transporter_party_id' => $activeHire->transporter_party_id,
            'transaction_type' => 'recovery',
            'amount' => '2000.00',
            'entry_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
            'payment_mode' => 'cash',
            'reference_number' => 'REC-DEMO-01',
            'remark' => 'Demo transporter balance recovery',
            'idempotency_key' => 'demo-bb-recovery:'.$company->id,
        ]);

        if (! TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('lorry_hire_id', $activeHire->id)
            ->where('payment_mode', VoucherPaymentMode::AdjustInAdvance->value)
            ->exists()) {
            $vouchers->createForLorryHire($activeHire->fresh(), $owner, [
                'amount' => '300.00',
                'payment_type' => VoucherPaymentType::Advance->value,
                'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
                'remark' => 'demo-broker-book-balance:'.$company->id,
            ]);
        }

        $activeLr = $activeLr->fresh(['delivery']);
        if ($activeLr->delivery === null) {
            $deliveries->assignMemoPod($company, $branch, $owner, [
                'lorry_receipt_ids' => [$activeLr->id],
                'memo_number' => 'DEMO-MEMO-'.$activeLr->id,
                'memo_date' => CarbonImmutable::now()->subDay()->toDateString(),
            ]);
        }

        $activeLr = $activeLr->fresh();
        if ($activeLr->delivered_at === null) {
            $deliveries->recordDelivery($activeLr, $owner, [
                'delivery_date' => CarbonImmutable::now()->subDay()->toDateString(),
            ]);
        }

        $activeLr = $activeLr->fresh();
        if (! BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereHas('lines', fn ($query) => $query->where('lorry_receipt_id', $activeLr->id))
            ->exists()) {
            $brokerInvoice = $invoices->createInvoice($company, $branch, $owner, [
                'billing_customer_party_id' => $billingCustomer->id,
                'lorry_receipt_ids' => [$activeLr->id],
            ]);
            $invoices->recordPayment($brokerInvoice, $owner, [
                'amount_received' => '2500.00',
                'tds_amount' => '0',
            ]);
        }

        $linkedGroup = LinkedBiltyGroup::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('members.lorryReceipt', fn ($query) => $query->where('external_gr_number', 'like', $linkedMarker.':%'))
            ->first();

        if ($linkedGroup === null) {
            $linkedMember = fn (string $suffix, string $description, int $freight): array => [
                'billing_customer_party_id' => $billingCustomer->id,
                'from_text' => $linkedMarker.':'.$suffix,
                'to_text' => 'Linked demo '.strtoupper($suffix),
                'external_gr_number' => $linkedMarker.':'.$suffix,
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'goods' => [[
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => $description,
                    'package_count' => 6,
                    'actual_weight' => 300,
                    'charged_weight' => 300,
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => $freight,
                ]],
            ];

            $linkedGroup = $linkedGroups->createWithBilties($owner, $company, $branch, [
                'creation_idempotency_key' => $linkedMarker,
                'lr_date' => CarbonImmutable::now()->subDay()->toDateString(),
                'vehicle_id' => $ownerVehicle->id,
                'intended_payee_type' => 'owner',
                'intended_payee_party_id' => $ownerTransporter->id,
                'lrs' => [
                    $linkedMember('a', 'Linked bilty A', 6200),
                    $linkedMember('b', 'Linked bilty B', 3800),
                ],
            ]);
        }

        foreach ($linkedGroup->members as $linkedMemberRow) {
            $linkedReceipt = $linkedMemberRow->lorryReceipt;
            if ($linkedReceipt !== null && $linkedReceipt->lorryHire()->whereNull('deleted_at')->doesntExist()) {
                $lorryHires->createFromLorryReceipt($linkedReceipt, $owner, [
                    'transporter_party_id' => $linkedReceipt->intended_payee_party_id ?? $linkedReceipt->vehicle?->owner_party_id,
                    'goods_lines' => $this->brokerGoodsLinesFromLorryReceipt($linkedReceipt),
                ]);
            }
        }

        if (! TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('linked_bilty_group_id', $linkedGroup->id)
            ->whereNull('deleted_at')
            ->exists()) {
            $combinedPayment = $combinedPayments->pay($linkedGroup->fresh() ?? $linkedGroup, $owner, [
                'amount' => '500.00',
                'payment_type' => VoucherPaymentType::Advance->value,
                'payment_mode' => VoucherPaymentMode::Cash->value,
                'bank_cash_account_id' => $cashAccount->id,
                'voucher_date' => $linkedGroup->group_date?->toDateString() ?? CarbonImmutable::now()->subDay()->toDateString(),
                'remark' => 'demo-broker-linked-pay:'.$company->id,
                'idempotency_key' => 'demo-broker-linked-pay:'.$company->id,
            ]);

            $combinedPayments->transitionStatus($combinedPayment, $owner, VoucherStatus::Paid, [
                'bank_cash_account_id' => $cashAccount->id,
            ]);
        }
    }

    /**
     * Truck Owner and Transporter are independent roles sharing one tax / TDS profile.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<array{role: string, attributes: array<string, mixed>}>
     */
    private function payeeRoles(array $attributes, bool $truckOwner = false, bool $transporter = false): array
    {
        $roles = [];
        if ($truckOwner) {
            $roles[] = ['role' => PartyRoleType::TruckOwner->value, 'attributes' => $attributes];
        }
        if ($transporter) {
            $roles[] = ['role' => PartyRoleType::Transporter->value, 'attributes' => $attributes];
        }

        return $roles;
    }

    /**
     * No-declaration (2% TDS) agency transporter and its Market truck shared by the Broker fixtures.
     *
     * @return array{transporter: Party, vehicle: Vehicle}
     */
    private function ensureBrokerAgencyPayee(PartyService $parties, User $owner, Company $company, Branch $branch): array
    {
        $transporter = $this->ensurePartyWithRoles(
            $parties,
            $owner,
            $company,
            $branch,
            'demo-party:'.$company->id.':broker-agency-transporter',
            'Demo Broker No Declaration Transporter',
            $this->payeeRoles([
                'pan' => 'BRKAG5678C',
                'pan_status' => 'active',
                'declaration' => false,
                'goods_vehicles_count' => 3,
            ], truckOwner: true, transporter: true),
            'Nashik',
        );

        $vehicle = $this->ensureVehicle(
            $company,
            $branch,
            'MH12BRKAGY'.substr((string) crc32($company->id.'broker-agency'), 0, 2),
            ownership: VehicleOwnership::Market,
            primaryDriverPartyId: null,
            ownerPartyId: $transporter->id,
        );

        return ['transporter' => $transporter, 'vehicle' => $vehicle];
    }

    /**
     * Per Charged Weight hire booked at a Custom Amount, then edited once (Rules §37 demo).
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureLorryHireCustomAmountFixture(
        LorryReceiptService $lorryReceipts,
        LorryHireService $lorryHires,
        LorryHireRevisionService $revisions,
        PartyService $parties,
        Company $company,
        Branch $branch,
        User $owner,
        Party $billingCustomer,
        Party $consignor,
        Party $consignee,
        array $catalogues,
    ): void {
        $marker = 'demo-broker:'.$company->id.':custom-amount';
        $lr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('external_gr_number', $marker)
            ->whereNull('deleted_at')
            ->first();

        if ($lr === null) {
            ['transporter' => $transporter, 'vehicle' => $vehicle] = $this->ensureBrokerAgencyPayee($parties, $owner, $company, $branch);
            $lr = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::Broker->value,
                'vehicle_id' => $vehicle->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'intended_payee_type' => 'agency',
                'intended_payee_party_id' => $transporter->id,
                'number_mode' => 'auto',
                'lr_date' => CarbonImmutable::now()->toDateString(),
                'from_text' => 'Demo Broker custom amount origin',
                'external_gr_number' => $marker,
                'to_text' => 'Demo Broker custom amount destination',
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'goods' => [[
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Broker custom amount steel',
                    'package_count' => 15,
                    'actual_weight' => 9000,
                    'charged_weight' => 9000,
                    'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                    'freight_rate' => 1500,
                ]],
            ]);
        }

        $hire = $lr->lorryHire()->whereNull('deleted_at')->first();
        if ($hire === null) {
            $row = $lr->goodsRows()->firstOrFail();
            $hire = $lorryHires->createFromLorryReceipt($lr, $owner, [
                'remarks' => 'Demo Custom Amount hire',
                'goods_lines' => [[
                    'lr_goods_row_id' => (string) $row->id,
                    'rate_type' => FreightRateType::PerChargedWeight->value,
                    'rate' => '1200',
                ]],
                'custom_amounts' => [[
                    'description' => 'Transporter surcharge (demo)',
                    'amount' => '200',
                ]],
            ]);
        }

        if ($hire->revisions()->doesntExist()) {
            $line = $hire->goodsLines()->firstOrFail();
            $revisions->revise($hire, $owner, [
                'remarks' => $hire->remarks,
                'edit_remark' => 'Demo: transporter agreed a revised lump sum',
                'goods_lines' => [[
                    'lr_goods_row_id' => $line->lr_goods_row_id,
                    'rate_type' => $line->rate_type->value,
                    'rate' => $line->rate,
                ]],
                'custom_amounts' => [[
                    'description' => 'Transporter surcharge (demo)',
                    'amount' => '1500',
                ]],
            ]);
        }
    }

    /**
     * Delivery and Memo / POD are independent (Rules §36): one Bilty Delivered without a memo
     * (with a shortage, for the Selected Bilties totals) and one In Progress with a memo.
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureBrokerDeliveryStateFixtures(
        LorryReceiptService $lorryReceipts,
        LorryHireService $lorryHires,
        BrokerAdjustmentService $adjustments,
        BrokerDeliveryService $deliveries,
        PartyService $parties,
        Company $company,
        Branch $branch,
        User $owner,
        Party $billingCustomer,
        Party $consignor,
        Party $consignee,
        array $catalogues,
    ): void {
        foreach (['delivered-no-memo', 'memo-in-progress'] as $state) {
            $marker = 'demo-broker:'.$company->id.':'.$state;
            $lr = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('external_gr_number', $marker)
                ->whereNull('deleted_at')
                ->first();

            if ($lr !== null) {
                continue;
            }

            ['transporter' => $transporter, 'vehicle' => $vehicle] = $this->ensureBrokerAgencyPayee($parties, $owner, $company, $branch);
            $lr = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::Broker->value,
                'vehicle_id' => $vehicle->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'intended_payee_type' => 'agency',
                'intended_payee_party_id' => $transporter->id,
                'number_mode' => 'auto',
                'lr_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                'from_text' => 'Demo Broker delivery origin',
                'external_gr_number' => $marker,
                'to_text' => 'Demo Broker delivery destination',
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'goods' => [[
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Broker delivery state cartons',
                    'package_count' => 40,
                    'actual_weight' => 6000,
                    'charged_weight' => 6000,
                    'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                    'freight_rate' => 1250,
                ]],
            ]);

            $hire = $lorryHires->createFromLorryReceipt($lr, $owner, [
                'remarks' => 'Demo delivery state hire ('.$state.')',
                'goods_lines' => $this->brokerGoodsLinesFromLorryReceipt($lr),
            ]);

            if ($state === 'delivered-no-memo') {
                $adjustments->createShortage($hire, $owner, [
                    'quantity' => '2',
                    'rate' => '300',
                    'reason' => 'Demo shortage cartons',
                ]);
                $deliveries->recordDelivery($lr->fresh(), $owner, [
                    'delivery_date' => CarbonImmutable::now()->subDay()->toDateString(),
                ]);

                continue;
            }

            $deliveries->assignMemoPod($company, $branch, $owner, [
                'lorry_receipt_ids' => [$lr->id],
                'memo_number' => 'DEMO-MEMO-OPEN-'.substr($lr->id, 0, 8),
                'memo_date' => CarbonImmutable::now()->toDateString(),
            ]);
        }
    }

    /**
     * @return list<array{lr_goods_row_id: string, rate_type: string, rate: string, is_fixed_amount: bool}>
     */
    private function brokerGoodsLinesFromLorryReceipt(LorryReceipt $lr): array
    {
        $lr->loadMissing('goodsRows');
        $lines = [];

        foreach ($lr->goodsRows as $row) {
            $lines[] = [
                'lr_goods_row_id' => (string) $row->id,
                'rate_type' => $row->freight_rate_type->value,
                'rate' => (string) $row->freight_rate,
                'is_fixed_amount' => $row->freight_rate_type === FreightRateType::FixedAmount,
            ];
        }

        return $lines;
    }

    /**
     * Independent Partload workflow fixtures (Booking → Challan → Inward → DR → Invoice) for Company A.
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensurePartloadOperationalFixtures(
        LorryReceiptService $lorryReceipts,
        PartloadChallanService $challans,
        PartloadMainChallanService $mainChallans,
        PartloadInwardService $inwards,
        PartloadDeliveryReceiptService $deliveryReceipts,
        Company $company,
        Branch $branch,
        User $owner,
        Party $customer,
        Party $consignor,
        Party $consignee,
        Party $transporter,
        Vehicle $vehicle,
        Party $driver,
        Station $fromStation,
        Station $toStation,
        array $catalogues,
        BankCashAccount $bank,
    ): void {
        $markerPrefix = 'demo-partload:'.$company->id.':';
        $alreadySeeded = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('external_gr_number', 'like', $markerPrefix.'%')
            ->whereNull('deleted_at')
            ->exists();

        if ($alreadySeeded) {
            return;
        }

        $makePartloadBilty = fn (string $key, PartloadFreightPaymentTerm $term, string $desc, float $amount): LorryReceipt => $lorryReceipts->create(
            $company,
            $branch,
            $owner,
            [
                'workflow_context' => LrWorkflowContext::Partload->value,
                'lr_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                'from_station_id' => $fromStation->id,
                'to_station_id' => $toStation->id,
                'billing_customer_party_id' => $customer->id,
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'external_gr_number' => $markerPrefix.$key,
                'lc_number' => 'DEMO-PL-LC-'.strtoupper($key),
                'lc_date' => CarbonImmutable::now()->subDays(3)->toDateString(),
                'seal_number' => 'SEAL-PL-'.strtoupper($key),
                'freight_payment_term' => $term->value,
                'goods' => [[
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => $desc,
                    'package_count' => 8,
                    'actual_weight' => 400,
                    'charged_weight' => 400,
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => $amount,
                    'freight_amount' => $amount,
                ]],
            ],
        );

        // 1. Pending Loading & Paid Bilties
        $makePartloadBilty('pending', PartloadFreightPaymentTerm::ToPay, 'Partload pending cargo', 1800);
        $makePartloadBilty('paid', PartloadFreightPaymentTerm::Paid, 'Partload paid booking cartons', 1200);

        // Created Challan waiting for Main Challan selection (stays Created until saved on a Main Challan).
        $eligibleLr = $makePartloadBilty('mc-eligible', PartloadFreightPaymentTerm::ToPay, 'Partload created challan awaiting main', 1900);
        $challans->create($company, $branch, $owner, [
            'challan_date' => CarbonImmutable::now()->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'lorry_receipt_ids' => [$eligibleLr->id],
            'labour_charge' => 40,
            'kat' => 10,
            'home_delivery_charge' => 25,
            'truck_freight' => 500,
            'crossing_freight' => 75,
            'cartage_dalali_pf' => 30,
            'gst_amount' => 18,
            'cash_payment' => 20,
            'cash_received' => 10,
        ]);

        // 2. Created Challan moved In Progress by a Main Challan (in-transit register)
        $transitLr = $makePartloadBilty('transit', PartloadFreightPaymentTerm::ToPay, 'Partload in-transit parcels', 2200);
        $transitChallan = $challans->create($company, $branch, $owner, [
            'challan_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'lorry_receipt_ids' => [$transitLr->id],
            'truck_freight' => 1100,
        ]);
        $mainChallans->create($company, $branch, $owner, [
            'main_challan_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'partload_challan_ids' => [$transitChallan->id],
            'truck_freight' => 1100,
        ]);

        // 3. Created Main Challan fixture (child Challans move to In Progress)
        $mainLr = $makePartloadBilty('main', PartloadFreightPaymentTerm::ToPay, 'Partload main challan batch', 2600);
        $childChallan = $challans->create($company, $branch, $owner, [
            'challan_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'lorry_receipt_ids' => [$mainLr->id],
        ]);
        $mainChallans->create($company, $branch, $owner, [
            'main_challan_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'partload_challan_ids' => [$childChallan->id],
            'truck_freight' => 1300,
        ]);

        // 4. Inwarded Pending Delivery + Delivered Due DR + Partload Invoice
        $pendingDrLr = $makePartloadBilty('pending-dr', PartloadFreightPaymentTerm::ToPay, 'Partload awaiting delivery receipt', 1600);
        $deliveredLr = $makePartloadBilty('delivered', PartloadFreightPaymentTerm::ToPay, 'Partload delivered DR billed', 2400);
        $inwardChallan = $challans->create($company, $branch, $owner, [
            'challan_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'lorry_receipt_ids' => [$pendingDrLr->id, $deliveredLr->id],
        ]);
        $mainChallans->create($company, $branch, $owner, [
            'main_challan_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
            'from_station_id' => $fromStation->id,
            'to_station_id' => $toStation->id,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driver->id,
            'partload_challan_ids' => [$inwardChallan->id],
            'truck_freight' => 900,
        ]);
        $externalGrLine = static function (LorryReceipt $lr, Party $agent) use ($catalogues): array {
            $lr->loadMissing('goodsRows');
            $goodsRow = $lr->goodsRows->whereNull('deleted_at')->sortBy('position')->firstOrFail();

            return [
                'gr_number' => $lr->lr_number,
                'gr_date' => $lr->lr_date?->toDateString() ?? CarbonImmutable::now()->toDateString(),
                'from_station_id' => $lr->from_station_id,
                'to_station_id' => $lr->to_station_id,
                'consignor_party_id' => $lr->consignor_party_id,
                'consignee_party_id' => $lr->consignee_party_id,
                'goods_type_id' => $goodsRow->goods_type_id ?? $catalogues['goods']->id,
                'packages' => max((float) $goodsRow->package_count, 0.001),
                'weight_kg' => max((float) ($goodsRow->charged_weight ?? $goodsRow->actual_weight), 0.001),
                'basis_of_booking' => $lr->freight_payment_term?->label() === 'Paid' ? 'Paid' : 'To Pay',
                'freight' => max((float) $lr->freight_total, 0.01),
                'agent_party_id' => $agent->id,
            ];
        };

        $inwardChallan->loadMissing(['vehicle', 'driver']);
        $inward = $inwards->createExternal($company, $branch, $owner, [
            'challan_number' => $inwardChallan->challan_number,
            'challan_date' => $inwardChallan->challan_date?->toDateString() ?? CarbonImmutable::now()->subDays(2)->toDateString(),
            'from_station_id' => $inwardChallan->from_station_id,
            'to_station_id' => $inwardChallan->to_station_id,
            'vehicle_id' => $inwardChallan->vehicle_id,
            'driver_party_id' => $inwardChallan->driver_party_id,
            'inward_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'lines' => [
                $externalGrLine($pendingDrLr, $transporter),
                $externalGrLine($deliveredLr, $transporter),
            ],
        ]);
        $deliveredInwardLine = $inward->lines()->where('gr_number', $deliveredLr->lr_number)->firstOrFail();

        $dr = $deliveryReceipts->create($company, $branch, $owner, [
            'lorry_receipt_id' => $deliveredLr->id,
            'partload_inward_line_id' => $deliveredInwardLine->id,
            'dr_date' => CarbonImmutable::now()->subDay()->toDateString(),
            'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
            'payment_due_from_party_id' => $customer->id,
            'freight' => 2400,
            'handling_charge' => 100,
            'gst_amount' => 0,
        ]);

        $makePartloadBilty('tbb', PartloadFreightPaymentTerm::ToBeBilled, 'Partload TBB corporate freight', 3000);
    }

    /**
     * Print and payment fixtures for unified customer invoices. OwnFleet FTL awaiting-invoice
     * Bilties (own-a / own-b) stay uninvoiced. The partial OwnFleet invoice uses a dedicated
     * delivered Trip; the Partload invoice uses a dedicated To-Be-Billed Bilty on a Challan.
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureDemoCustomerInvoiceFixtures(
        LorryReceiptService $lorryReceipts,
        TripService $trips,
        LorryReceiptOperationalStatusService $statuses,
        FtlInvoiceService $ftlInvoices,
        BrokerInvoiceService $payments,
        PartloadChallanService $challans,
        Company $company,
        Branch $branch,
        User $owner,
        Party $billingCustomer,
        Party $consignor,
        Party $consignee,
        Vehicle $ownVehicle,
        Vehicle $marketVehicle,
        Party $driver,
        Station $fromStation,
        Station $toStation,
        array $catalogues,
    ): void {
        $today = CarbonImmutable::now()->toDateString();

        if (! BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('invoice_number', 'DEMO-OF-INV-PARTIAL')
            ->whereNull('deleted_at')
            ->exists()) {
            $marker = 'demo-ftl:'.$company->id.':own-invoice-partial';
            $lr = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('external_gr_number', $marker)
                ->whereNull('deleted_at')
                ->first();

            if ($lr === null) {
                $lr = $lorryReceipts->create($company, $branch, $owner, [
                    'workflow_context' => LrWorkflowContext::OwnFleet->value,
                    'vehicle_id' => $ownVehicle->id,
                    'billing_customer_party_id' => $billingCustomer->id,
                    'number_mode' => 'auto',
                    'lr_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                    'from_station_id' => $fromStation->id,
                    'to_station_id' => $toStation->id,
                    'external_gr_number' => $marker,
                    'consignor_party_id' => $consignor->id,
                    'consignee_party_id' => $consignee->id,
                    'goods' => [[
                        'goods_type_id' => $catalogues['goods']->id,
                        'package_type_id' => $catalogues['package']->id,
                        'goods_description' => 'FTL demo OwnFleet partial invoice coils',
                        'package_count' => 10,
                        'actual_weight' => 6000,
                        'charged_weight' => 6000,
                        'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                        'freight_rate' => 1500,
                    ]],
                ]);
                $trips->createFromLorryReceipt($lr, $owner, ['vehicle_id' => $ownVehicle->id]);
                $statuses->changeStatus($lr->fresh(), $owner, [
                    'status' => LrStatus::InProgress->value,
                    'starting_odometer' => '5330',
                ]);
                $lr = $statuses->changeStatus($lr->fresh(), $owner, [
                    'status' => LrStatus::Delivered->value,
                    'ending_odometer' => '5480',
                ]);
            }

            $suggested = $ftlInvoices->suggestedInvoiceNumber($company, $branch->id, $today);
            $invoice = $ftlInvoices->create($owner, $company, $branch, [
                'billing_customer_party_id' => $billingCustomer->id,
                'lorry_receipt_ids' => [$lr->id],
                'invoice_date' => $today,
                'invoice_number' => 'DEMO-OF-INV-PARTIAL',
                'suggested_invoice_number' => $suggested,
                'remark' => 'demo-ownfleet-partial-invoice',
            ]);
            $payments->recordPayment($invoice, $owner, [
                'amount_received' => '1000.00',
                'tds_amount' => '0',
            ]);
        }

        $partloadInvoiced = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereHas('lines.lorryReceipt', fn ($query) => $query->where('workflow_context', LrWorkflowContext::Partload->value))
            ->exists();

        if ($partloadInvoiced) {
            return;
        }

        $marker = 'demo-partload:'.$company->id.':tbb-invoice';
        $partloadLr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('external_gr_number', $marker)
            ->whereNull('deleted_at')
            ->first();

        if ($partloadLr === null) {
            $partloadLr = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::Partload->value,
                'lr_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                'from_station_id' => $fromStation->id,
                'to_station_id' => $toStation->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'external_gr_number' => $marker,
                'lc_number' => 'DEMO-PL-LC-TBB-INVOICE',
                'lc_date' => CarbonImmutable::now()->subDays(3)->toDateString(),
                'seal_number' => 'SEAL-PL-TBB-INVOICE',
                'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
                'goods' => [[
                    'goods_type_id' => $catalogues['goods']->id,
                    'package_type_id' => $catalogues['package']->id,
                    'goods_description' => 'Partload TBB invoice freight',
                    'package_count' => 8,
                    'actual_weight' => 400,
                    'charged_weight' => 400,
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => 3000,
                    'freight_amount' => 3000,
                ]],
            ]);
            $challans->create($company, $branch, $owner, [
                'challan_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                'from_station_id' => $fromStation->id,
                'to_station_id' => $toStation->id,
                'vehicle_id' => $marketVehicle->id,
                'driver_party_id' => $driver->id,
                'lorry_receipt_ids' => [$partloadLr->id],
            ]);
        }

        $suggested = $ftlInvoices->suggestedInvoiceNumber($company, $branch->id, $today);
        $ftlInvoices->create($owner, $company, $branch, [
            'billing_customer_party_id' => $billingCustomer->id,
            'lorry_receipt_ids' => [$partloadLr->id],
            'invoice_date' => $today,
            'invoice_number' => $suggested,
            'suggested_invoice_number' => $suggested,
            'remark' => 'demo-partload-invoice',
        ]);
    }

    /**
     * Unified FTL invoice fixtures (PO unified FTL invoice): Delivered Broker Bilties on two
     * Memo / POD numbers (one with two goods rates) and Delivered OwnFleet Bilties without a memo
     * (NO POD) for the same billing customer, all awaiting invoice.
     *
     * @param  array{truck: OwnerCatalogueItem, goods: OwnerCatalogueItem, package: OwnerCatalogueItem}  $catalogues
     */
    private function ensureFtlInvoiceFixtures(
        LorryReceiptService $lorryReceipts,
        LorryHireService $lorryHires,
        BrokerDeliveryService $deliveries,
        TripService $trips,
        LorryReceiptOperationalStatusService $statuses,
        PartyService $parties,
        Company $company,
        Branch $branch,
        User $owner,
        Party $billingCustomer,
        Party $consignor,
        Party $consignee,
        Vehicle $ownVehicle,
        Station $fromStation,
        Station $toStation,
        array $catalogues,
    ): void {
        $markerPrefix = 'demo-ftl:'.$company->id.':';
        $exists = fn (string $key): bool => LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('external_gr_number', $markerPrefix.$key)
            ->whereNull('deleted_at')
            ->exists();
        $goodsRow = fn (string $description, int $weightKg, int $ratePerMt): array => [
            'goods_type_id' => $catalogues['goods']->id,
            'package_type_id' => $catalogues['package']->id,
            'goods_description' => $description,
            'package_count' => 10,
            'actual_weight' => $weightKg,
            'charged_weight' => $weightKg,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => $ratePerMt,
        ];

        $memos = [
            'DEMO-FTL-MEMO-01' => [
                'memo-01-a' => [$goodsRow('FTL demo cement bags', 8000, 1400)],
                'memo-01-b' => [$goodsRow('FTL demo cement bags', 7500, 1400)],
            ],
            'DEMO-FTL-MEMO-02' => [
                'memo-02-multi-rate' => [
                    $goodsRow('FTL demo steel rods', 5000, 1600),
                    $goodsRow('FTL demo steel plates', 3000, 1750),
                ],
            ],
        ];

        foreach ($memos as $memoNumber => $bilties) {
            if ($exists((string) array_key_first($bilties))) {
                continue;
            }

            $ids = [];
            foreach ($bilties as $key => $goods) {
                ['transporter' => $transporter, 'vehicle' => $vehicle] = $this->ensureBrokerAgencyPayee($parties, $owner, $company, $branch);
                $lr = $lorryReceipts->create($company, $branch, $owner, [
                    'workflow_context' => LrWorkflowContext::Broker->value,
                    'vehicle_id' => $vehicle->id,
                    'billing_customer_party_id' => $billingCustomer->id,
                    'intended_payee_type' => 'agency',
                    'intended_payee_party_id' => $transporter->id,
                    'number_mode' => 'auto',
                    'lr_date' => CarbonImmutable::now()->subDays(3)->toDateString(),
                    'from_text' => $fromStation->name,
                    'to_text' => $toStation->name,
                    'external_gr_number' => $markerPrefix.$key,
                    'consignor_party_id' => $consignor->id,
                    'consignee_party_id' => $consignee->id,
                    'goods' => $goods,
                ]);
                $lorryHires->createFromLorryReceipt($lr, $owner, [
                    'remarks' => 'Demo FTL invoice hire',
                    'goods_lines' => $this->brokerGoodsLinesFromLorryReceipt($lr),
                ]);
                $ids[] = $lr->id;
            }

            $deliveries->assignMemoPod($company, $branch, $owner, [
                'lorry_receipt_ids' => $ids,
                'memo_number' => $memoNumber,
                'memo_date' => CarbonImmutable::now()->subDay()->toDateString(),
                'mark_delivered' => true,
            ]);
        }

        foreach (['own-a' => ['5000', '5180'], 'own-b' => ['5180', '5330']] as $key => [$startOdometer, $endOdometer]) {
            if ($exists($key)) {
                continue;
            }

            $lr = $lorryReceipts->create($company, $branch, $owner, [
                'workflow_context' => LrWorkflowContext::OwnFleet->value,
                'vehicle_id' => $ownVehicle->id,
                'billing_customer_party_id' => $billingCustomer->id,
                'number_mode' => 'auto',
                'lr_date' => CarbonImmutable::now()->subDays(2)->toDateString(),
                'from_station_id' => $fromStation->id,
                'to_station_id' => $toStation->id,
                'external_gr_number' => $markerPrefix.$key,
                'consignor_party_id' => $consignor->id,
                'consignee_party_id' => $consignee->id,
                'goods' => [$goodsRow('FTL demo OwnFleet coils', 6000, 1500)],
            ]);
            $trips->createFromLorryReceipt($lr, $owner, ['vehicle_id' => $ownVehicle->id]);
            $statuses->changeStatus($lr->fresh(), $owner, [
                'status' => LrStatus::InProgress->value,
                'starting_odometer' => $startOdometer,
            ]);
            $statuses->changeStatus($lr->fresh(), $owner, [
                'status' => LrStatus::Delivered->value,
                'ending_odometer' => $endOdometer,
            ]);
        }
    }

    private function ensureDemoCommunicationsFixtures(Company $company, User $owner): void
    {
        $credits = app(CommunicationCreditService::class);
        foreach ([CommunicationChannel::Email, CommunicationChannel::Sms, CommunicationChannel::WhatsApp] as $channel) {
            if ($credits->availableMicros($company, $channel) <= 0) {
                $credits->record(
                    $company,
                    $channel,
                    CommunicationCreditEntryType::Included,
                    25_000_000,
                    referenceType: 'local_demo_seed',
                    referenceId: $company->id,
                    remark: 'Local demo communication credit allowance',
                    actor: $owner,
                    settlementKey: 'demo_seed:'.$company->id.':'.$channel->value,
                );
            }
        }

        $this->ensureDemoWhatsAppHistory($company, $owner);
    }

    /**
     * Finished messages for the history and usage screens. They are stored
     * directly and never queued, and WhatsApp stays switched off for the company.
     */
    private function ensureDemoWhatsAppHistory(Company $company, User $owner): void
    {
        WhatsAppCompanySetting::query()->firstOrCreate(['company_id' => $company->id]);

        /** @var list<array{string, string, string, CommunicationDeliveryStatus, string|null}> $messages */
        $messages = [
            ['fleet.document.expiring', 'MH12-DEMO insurance', $owner->name, CommunicationDeliveryStatus::Read, null],
            ['broker.invoice.issued', 'Invoice DEMO-WA-1', 'Demo Customer', CommunicationDeliveryStatus::Delivered, null],
            ['broker.invoice.issued', 'Invoice DEMO-WA-2', 'Demo Customer', CommunicationDeliveryStatus::Failed, 'The number is not registered on WhatsApp.'],
        ];

        foreach ($messages as $index => [$eventCode, $reference, $recipientName, $status, $error]) {
            $sentAt = CarbonImmutable::now();
            CommunicationDeliveryRequest::query()->firstOrCreate(
                ['company_id' => $company->id, 'dedupe_key' => 'demo-whatsapp:'.$company->id.':'.$index],
                [
                    'event_code' => $eventCode,
                    'channel' => CommunicationChannel::WhatsApp->value,
                    'provider_key' => 'meta_whatsapp',
                    'status' => $status->value,
                    'initiated_by_user_id' => $eventCode === 'broker.invoice.issued' ? $owner->id : null,
                    'message_category' => 'UTILITY',
                    'credit_micros' => 0,
                    'payload' => ['to_whatsapp' => '+919800000001', 'subject' => $reference],
                    'recipient_snapshot' => ['recipient_name' => $recipientName],
                    'last_error_message' => $error,
                    'queued_at' => $sentAt,
                    'completed_at' => $sentAt,
                    'sent_at' => $error === null ? $sentAt : null,
                    'delivered_at' => $error === null ? $sentAt : null,
                    'read_at' => $status === CommunicationDeliveryStatus::Read ? $sentAt : null,
                ],
            );
        }
    }

    private function ensurePhase10VehicleDocumentFixtures(
        Company $company,
        Branch $branch,
        User $owner,
        Vehicle $vehicle,
    ): void {
        if (VehicleDocument::query()->where('company_id', $company->id)->exists()) {
            return;
        }

        $today = CompanyBusinessClock::now($company)->startOfDay();
        if ((float) ($vehicle->current_odometer_km ?? 0) < 45200.0) {
            app(VehicleOdometerService::class)->recordReading(
                $company,
                $branch,
                $vehicle,
                $owner,
                45200.0,
                'local_demo_seed',
            );
        }

        $types = app(VehicleDocumentTypeService::class)->listForCompany($owner, $company, $branch);
        $docs = app(VehicleDocumentService::class);

        $rcType = $types->firstWhere('code', 'registration_certificate');
        if ($rcType !== null) {
            $docs->register($owner, $company, $branch, [
                'vehicle_id' => $vehicle->id,
                'vehicle_document_type_id' => $rcType->id,
                'document_number' => 'RC-DEMO-MH12-001',
                'issuing_authority' => 'RTO Pune',
                'issue_date' => $today->subYears(2)->toDateString(),
                'remarks' => 'Demo vehicle registration certificate',
            ]);
        }

        $insType = $types->firstWhere('code', 'insurance');
        if ($insType !== null) {
            $docs->register($owner, $company, $branch, [
                'vehicle_id' => $vehicle->id,
                'vehicle_document_type_id' => $insType->id,
                'document_number' => 'INS-DEMO-2026-01',
                'issuing_authority' => 'New India Assurance',
                'issue_date' => $today->subMonths(11)->toDateString(),
                'effective_date' => $today->subMonths(11)->toDateString(),
                'expiry_date' => $today->addDays(20)->toDateString(),
                'document_amount' => '28500.00',
                'payment_status' => 'na',
                'remarks' => 'Demo expiring soon policy',
            ]);
        }
    }

    private function ensurePhase10InventoryFixtures(
        Company $company,
        Branch $head,
        Branch $second,
        User $owner,
    ): void {
        if (FleetStore::query()->where('company_id', $company->id)->exists()) {
            return;
        }

        $storeService = app(FleetStoreService::class);
        $partService = app(SparePartService::class);
        $ledgerService = app(StockLedgerService::class);

        $mainStore = $storeService->create($owner, $company, $head, [
            'store_code' => 'STR-MAIN',
            'name' => 'Central Workshop Store',
            'branch_id' => $head->id,
            'location' => 'Pune Central Yard Bay 1',
            'responsible_user_id' => $owner->id,
        ]);

        $storeService->create($owner, $company, $head, [
            'store_code' => 'STR-YARD2',
            'name' => 'Secondary Branch Store',
            'branch_id' => $second->id,
            'location' => 'Mumbai Yard Depot',
            'responsible_user_id' => $owner->id,
        ]);

        $oil = SparePart::query()->where('company_id', $company->id)->where('part_code', 'ENG-OIL-15W40')->first()
            ?? $partService->create($owner, $company, $head, [
                'part_code' => 'ENG-OIL-15W40',
                'name' => '15W-40 Diesel Engine Oil',
                'category_name' => 'Lubricants',
                'part_classification' => SparePartClassification::Consumable->value,
                'manufacturer' => 'Castrol',
                'manufacturer_part_number' => 'CRB-15W40',
                'unit_of_measurement' => 'litre',
                'allows_fractional_qty' => true,
                'hsn_code' => '27101980',
                'gst_rate_percent' => '18',
                'reorder_level' => '20',
                'minimum_stock' => '10',
                'storage_location' => 'Bay-A1',
            ]);

        $filter = SparePart::query()->where('company_id', $company->id)->where('part_code', 'FLT-OIL-01')->first()
            ?? $partService->create($owner, $company, $head, [
                'part_code' => 'FLT-OIL-01',
                'name' => 'Heavy Truck Oil Filter',
                'category_name' => 'Filters',
                'part_classification' => SparePartClassification::Consumable->value,
                'manufacturer' => 'Fleetguard',
                'manufacturer_part_number' => 'LF-3349',
                'unit_of_measurement' => 'piece',
                'allows_fractional_qty' => false,
                'hsn_code' => '84212300',
                'gst_rate_percent' => '18',
                'reorder_level' => '5',
                'minimum_stock' => '2',
                'storage_location' => 'Rack-B2',
            ]);

        $today = CompanyBusinessClock::today($company);
        $ledgerService->recordOpeningStock($owner, $company, $head, $mainStore, $oil, '100', '280.00', $today, 'OPEN-OIL-01', 'Seeded engine oil opening balance');
        $ledgerService->recordOpeningStock($owner, $company, $head, $mainStore, $filter, '12', '450.00', $today, 'OPEN-FLT-01', 'Seeded oil filter opening balance');

        if (! InventoryPurchase::query()->where('company_id', $company->id)->exists()) {
            $vendor = Party::query()
                ->where('company_id', $company->id)
                ->whereHas('roles', fn ($q) => $q->where('role', PartyRoleType::GeneralVendor->value))
                ->first();

            if ($vendor !== null) {
                app(InventoryPurchaseService::class)->createPurchase($owner, $company, $head, [
                    'store_id' => $mainStore->id,
                    'supplier_party_id' => $vendor->id,
                    'supplier_invoice_number' => 'DEMO-SUP-INV-001',
                    'supplier_invoice_date' => $today,
                    'receipt_date' => $today,
                    'gst_type' => 'intra_state',
                    'additional_charges' => '150.00',
                    'payment_status' => 'credit',
                    'remarks' => 'Demo spare parts procurement invoice',
                    'items' => [
                        [
                            'spare_part_id' => $filter->id,
                            'quantity' => '8',
                            'unit_rate' => '475.00',
                            'gst_rate_percent' => '18',
                        ],
                    ],
                ]);
            }
        }

        if (! Tyre::query()->where('company_id', $company->id)->exists()) {
            $tyrePart = SparePart::query()->where('company_id', $company->id)->where('part_code', 'TYR-1000R20')->first()
                ?? $partService->create($owner, $company, $head, [
                    'part_code' => 'TYR-1000R20',
                    'name' => 'MRF Steel Muscle 10.00R20 Radial Tyre',
                    'category_name' => 'Tyres',
                    'part_classification' => SparePartClassification::Tyre->value,
                    'manufacturer' => 'MRF',
                    'manufacturer_part_number' => 'SM-1000R20',
                    'unit_of_measurement' => 'piece',
                    'allows_fractional_qty' => false,
                    'hsn_code' => '40112010',
                    'gst_rate_percent' => '28',
                    'reorder_level' => '2',
                    'minimum_stock' => '1',
                    'storage_location' => 'Tyre-Bay-1',
                ]);

            $tyreService = app(TyreService::class);
            $tyreOne = $tyreService->registerTyre($owner, $company, $head, [
                'serial_number' => 'MRF-DEMO-1001',
                'spare_part_id' => $tyrePart->id,
                'store_id' => $mainStore->id,
                'record_store_receipt' => true,
                'brand' => 'MRF',
                'model' => 'Steel Muscle',
                'size' => '10.00R20',
                'tyre_type' => 'Radial',
                'purchase_date' => $today,
                'purchase_cost' => '22500.00',
                'expected_life_km' => '80000',
                'initial_tread_depth_mm' => '16.5',
            ]);

            $ownVehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->where('ownership', VehicleOwnership::Own->value)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('registration_number')
                ->first();

            if ($ownVehicle !== null) {
                $positions = $tyreService->positionsForVehicle($ownVehicle);
                $firstPosition = $positions[0]['position_key'] ?? 'FL';
                $tyreService->install($owner, $company, $head, $tyreOne, $ownVehicle, $firstPosition, [
                    'installed_at' => $today,
                    'odometer_km' => '120000',
                    'condition' => 'New',
                    'tread_depth_mm' => '16.5',
                    'remarks' => 'Initial demo tyre fitment',
                ]);
            }

            $tyreService->registerTyre($owner, $company, $head, [
                'serial_number' => 'MRF-DEMO-1002',
                'spare_part_id' => $tyrePart->id,
                'store_id' => $mainStore->id,
                'record_store_receipt' => true,
                'brand' => 'MRF',
                'model' => 'Steel Muscle',
                'size' => '10.00R20',
                'tyre_type' => 'Radial',
                'purchase_date' => $today,
                'purchase_cost' => '22500.00',
                'expected_life_km' => '80000',
                'initial_tread_depth_mm' => '16.5',
            ]);
        }

        if (! Battery::query()->where('company_id', $company->id)->exists()) {
            $batteryPart = SparePart::query()->where('company_id', $company->id)->where('part_code', 'BAT-12V-150AH')->first()
                ?? $partService->create($owner, $company, $head, [
                    'part_code' => 'BAT-12V-150AH',
                    'name' => 'Exide Xpress Heavy Duty 12V 150Ah Battery',
                    'category_name' => 'Batteries',
                    'part_classification' => SparePartClassification::Battery->value,
                    'manufacturer' => 'Exide',
                    'manufacturer_part_number' => 'EXP-1500',
                    'unit_of_measurement' => 'piece',
                    'allows_fractional_qty' => false,
                    'hsn_code' => '85071000',
                    'gst_rate_percent' => '28',
                    'reorder_level' => '2',
                    'minimum_stock' => '1',
                    'storage_location' => 'Battery-Rack-1',
                ]);

            $batteryService = app(BatteryService::class);
            $batteryOne = $batteryService->registerBattery($owner, $company, $head, [
                'serial_number' => 'EXD-DEMO-2001',
                'spare_part_id' => $batteryPart->id,
                'store_id' => $mainStore->id,
                'record_store_receipt' => true,
                'brand' => 'Exide',
                'model' => 'Xpress 1500',
                'battery_type' => 'Lead-Acid',
                'voltage' => '12V',
                'capacity_ah' => '150Ah',
                'purchase_date' => $today,
                'purchase_cost' => '14500.00',
                'warranty_start_date' => $today,
                'warranty_expiry_date' => now()->addMonths(24)->toDateString(),
                'expected_life_months' => 30,
            ]);

            $ownVehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->where('ownership', VehicleOwnership::Own->value)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('registration_number')
                ->first();

            if ($ownVehicle !== null) {
                $batteryService->install($owner, $company, $head, $batteryOne, $ownVehicle, 'BAT-1', [
                    'installed_at' => $today,
                    'odometer_km' => '120000',
                    'condition' => 'New',
                    'remarks' => 'Initial demo battery installation',
                ]);
                $batteryService->recordInspection($owner, $company, $head, $batteryOne->fresh() ?? $batteryOne, [
                    'inspection_date' => $today,
                    'odometer_km' => '120000',
                    'voltage_reading' => '12.70',
                    'condition' => 'Good',
                    'charging_condition' => 'Alternator Normal',
                    'next_inspection_date' => now()->addDays(90)->toDateString(),
                ]);
            }

            $batteryService->registerBattery($owner, $company, $head, [
                'serial_number' => 'EXD-DEMO-2002',
                'spare_part_id' => $batteryPart->id,
                'store_id' => $mainStore->id,
                'record_store_receipt' => true,
                'brand' => 'Exide',
                'model' => 'Xpress 1500',
                'battery_type' => 'Lead-Acid',
                'voltage' => '12V',
                'capacity_ah' => '150Ah',
                'purchase_date' => $today,
                'purchase_cost' => '14500.00',
                'warranty_start_date' => $today,
                'warranty_expiry_date' => now()->addMonths(24)->toDateString(),
                'expected_life_months' => 30,
            ]);
        }

        if (! VehicleMaintenanceRecord::query()->where('company_id', $company->id)->exists()) {
            $maintMaster = app(MaintenanceMasterService::class);
            $maintMaster->ensureDefaultsSeeded($company, $owner);

            $periodicCat = $maintMaster->categories($company, true)->firstWhere('code', 'PERIODIC_SERVICE');
            $brakeCat = $maintMaster->categories($company, true)->firstWhere('code', 'BRAKES');

            $task = MaintenanceTaskMaster::query()->where('company_id', $company->id)->where('code', 'STD_OIL_SERVICE')->first()
                ?? $maintMaster->createTask($owner, $company, $head, [
                    'code' => 'STD_OIL_SERVICE',
                    'name' => 'Engine Oil & Filter Service',
                    'maintenance_category_id' => $periodicCat?->id,
                    'standard_instructions' => 'Drain oil, replace oil filter, top up 15W40 and inspect belts.',
                    'expected_labour_amount' => '1200.00',
                    'recommended_interval_days' => 90,
                    'recommended_interval_km' => '10000',
                ]);

            $ownVehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->where('ownership', VehicleOwnership::Own->value)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('registration_number')
                ->first();

            if ($ownVehicle !== null) {
                app(VehicleMaintenanceService::class)->recordMaintenance($owner, $company, $head, [
                    'vehicle_id' => $ownVehicle->id,
                    'workflow_mode' => 'quick',
                    'complete_immediately' => true,
                    'maintenance_category_id' => $periodicCat?->id,
                    'maintenance_task_id' => $task->id,
                    'maintenance_date' => $today,
                    'odometer_km' => '120000',
                    'work_description' => '120,000 km scheduled engine oil & filter preventive service',
                    'labour_charges' => '1200.00',
                    'other_charges' => '250.00',
                    'schedule_next_service' => true,
                    'next_service' => [
                        'schedule_title' => 'Engine Oil & Filter Service',
                        'schedule_basis' => 'first_of',
                        'interval_days' => 90,
                        'interval_km' => '10000',
                    ],
                ]);

                app(ServiceScheduleService::class)->create($owner, $company, $head, [
                    'vehicle_id' => $ownVehicle->id,
                    'maintenance_category_id' => $brakeCat?->id,
                    'schedule_title' => 'Brake Shoe & Drum Inspection',
                    'schedule_basis' => 'first_of',
                    'interval_days' => 60,
                    'interval_km' => '15000',
                    'last_service_date' => $today,
                    'last_service_odometer_km' => '120000',
                ]);
            }
        }

        if (! Workshop::query()->where('company_id', $company->id)->exists()) {
            $workshopService = app(WorkshopService::class);
            $internalWs = $workshopService->create($owner, $company, $head, [
                'code' => 'HO-WS',
                'name' => 'Head Office Workshop',
                'workshop_type' => WorkshopType::Internal->value,
                'associated_store_id' => $mainStore->id,
                'contact_person' => 'Workshop Supervisor',
                'contact_phone' => '9822001122',
            ]);

            if (! JobCard::query()->where('company_id', $company->id)->exists()) {
                $ownVehicle = Vehicle::query()
                    ->where('company_id', $company->id)
                    ->where('ownership', VehicleOwnership::Own->value)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->orderBy('registration_number')
                    ->first();

                if ($ownVehicle !== null) {
                    app(JobCardService::class)->create($owner, $company, $head, [
                        'vehicle_id' => $ownVehicle->id,
                        'workshop_id' => $internalWs->id,
                        'workflow_type' => 'preventive',
                        'reported_issues' => 'Demo Job Card — periodic greasing and filter inspection',
                        'opening_odometer_km' => (string) ($ownVehicle->current_odometer_km ?? '120000'),
                        'start_date' => $today,
                        'assigned_to_name' => 'Workshop Bay 1',
                        'tasks' => [
                            ['task_title' => 'Inspect air filter'],
                            ['task_title' => 'Chassis greasing'],
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * A few Owner-visible audit fixtures for the audit workspace (idempotent).
     */
    private function ensureAuditLogFixtures(
        Company $company,
        Branch $branch,
        User $owner,
        Party $party,
    ): void {
        $marker = 'demo-audit:'.$company->id.':party-update';
        if (AuditEntry::query()
            ->where('company_id', $company->id)
            ->where('remark', $marker)
            ->exists()) {
            return;
        }

        Auth::login($owner);
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $owner->id,
            isOwnerScope: true,
        ));

        $writer = app(AuditWriter::class);
        $writer->write(
            action: AuditAction::Updated,
            subjectType: Party::class,
            subjectId: $party->id,
            remark: $marker,
            before: ['name' => $party->name, 'gstin' => null],
            after: ['name' => $party->name, 'gstin' => (string) ($party->gstin ?? '22AAAAA0000A1Z5')],
        );
        $writer->write(
            action: AuditAction::Created,
            subjectType: 'lorry_receipt',
            subjectId: (string) Str::uuid(),
            remark: null,
            after: [
                'lr_number' => 'DEMO-AUD-001',
                'status' => 'pending',
                'api_token' => 'should-never-appear',
            ],
        );
        $writer->write(
            action: AuditAction::Updated,
            subjectType: 'transporter_voucher',
            subjectId: (string) Str::uuid(),
            remark: 'demo-audit:'.$company->id.':voucher-update',
            before: ['status' => 'draft', 'voucher_number' => 'V-DEMO-1'],
            after: ['status' => 'approved', 'voucher_number' => 'V-DEMO-1', 'amount' => '12500.00'],
        );

        Auth::logout();
        TenantContextHolder::clear();
    }

    private function seedDocumentNumberConfiguration(Company $company, User $owner): void
    {
        $exists = DocumentNumberConfiguration::query()
            ->where('company_id', $company->id)
            ->where('document_type', DocumentNumberType::LorryReceipt->value)
            ->whereNull('branch_id')
            ->exists();
        if ($exists) {
            return;
        }

        $service = app(DocumentNumberConfigurationService::class);
        $format = $service->resolvedFormat($company->id, DocumentNumberType::LorryReceipt, null);
        $scope = $company->data_visibility === DataVisibility::SharedData
            ? DocumentNumberScopeType::Company
            : DocumentNumberScopeType::Branch;
        $headOfficeId = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderByDesc('is_head_office')
            ->value('id');
        $next = $service->currentNextValue(
            $company,
            DocumentNumberType::LorryReceipt,
            $scope,
            $scope === DocumentNumberScopeType::Branch ? $headOfficeId : null,
            $format['reset_frequency'],
        );

        $service->save($company, $owner, DocumentNumberType::LorryReceipt, [
            'numbering_scope' => $scope->value,
            'numbering_pattern' => '{NUMBER}',
            'starting_number' => 1,
            'number_of_digits' => 0,
            'next_number' => $next,
            'reset_frequency' => 'never',
            'remark' => 'Local demo: keep existing bilty numbering',
        ]);
    }

    private function ensureDemoInvoiceTerms(Company $company): void
    {
        $company->forceFill([
            'invoice_terms_enabled' => true,
            'invoice_terms' => "1. Payment is due within the agreed credit period.\n2. Interest may apply on overdue invoices.\n3. Subject to local jurisdiction.",
            'invoice_print_phone' => '9876543210',
            'invoice_print_email' => 'accounts@example.com',
        ])->save();

        $snapshot = app(InvoicePrintTerms::class)->snapshotForCompany($company->fresh() ?? $company);
        BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereNull('print_terms_snapshot')
            ->each(function (BrokerInvoice $invoice) use ($snapshot): void {
                $invoice->forceFill(['print_terms_snapshot' => $snapshot])->save();
            });
    }

    private function slugCompany(string $name): string
    {
        return strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? 'company');
    }
}
