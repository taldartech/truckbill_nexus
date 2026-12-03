<?php

declare(strict_types=1);

use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Models\Branch;
use App\Models\Company;

test('print banner is null for issued invoice with immutable gst snapshot', function (): void {
    $company = Company::factory()->create([
        'name' => 'Acme Transport',
        'gst_registration_type' => GstRegistrationType::Regular,
        'gstin' => '29AAAAA0000A1Z5',
        'state' => 'Karnataka',
    ]);
    $branch = Branch::factory()->for($company)->create();

    $presentation = new CustomerTaxInvoicePresentation;

    $banner = $presentation->printBanner(
        $company,
        $branch,
        isPreview: false,
        documentStatus: 'issued',
        gstRateSnapshot: [
            'gst_registration_type' => GstRegistrationType::Regular->value,
            'supplier_gstin' => '29AAAAA0000A1Z5',
            'gst_amount' => '180.00',
        ],
        workflowState: 'issued',
    );

    expect($banner)->toBeNull();
});

test('print banner warns on preview and cancelled documents', function (): void {
    $company = Company::factory()->create();
    $branch = Branch::factory()->for($company)->create();
    $presentation = new CustomerTaxInvoicePresentation;

    expect($presentation->printBanner($company, $branch, true, 'issued'))->toBe(
        CustomerTaxInvoicePresentation::PREVIEW_BANNER,
    );

    expect($presentation->printBanner($company, $branch, false, 'cancelled'))->toBe(
        CustomerTaxInvoicePresentation::CANCELLED_BANNER,
    );
});

test('initial workflow state is issued when supplier gst profile is ready', function (): void {
    $company = Company::factory()->create([
        'name' => 'Ready Co',
        'gst_registration_type' => GstRegistrationType::Regular,
        'gstin' => '29BBBBB0000B1Z5',
        'state' => 'Karnataka',
    ]);
    $branch = Branch::factory()->for($company)->create();

    $presentation = new CustomerTaxInvoicePresentation;

    expect($presentation->initialWorkflowState($company, $branch))->toBe('issued');
    expect($presentation->workspaceNotice($company, $branch))->toBeNull();
});
