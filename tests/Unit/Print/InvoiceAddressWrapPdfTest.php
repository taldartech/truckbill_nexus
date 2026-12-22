<?php

declare(strict_types=1);

use App\Domains\Print\Pdf\TrueTypeUnicodeFont;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

beforeEach(function (): void {
    $basePath = dirname(__DIR__, 3);
    $app = new Application($basePath);
    Container::setInstance($app);
});

test('invoice pdf address wrapping keeps the full company address without ellipsis', function (): void {
    $address = 'mavli in front bob, udaipur, rajasthan, 313203';
    $font = new TrueTypeUnicodeFont(resource_path('fonts/FreeSans.ttf'), 'FreeSans');
    $halfPageWidth = 240.0;
    $lines = $font->wrapText($address, 9.0, $halfPageWidth);

    expect($lines)->not->toBeEmpty()
        ->and(implode(' ', $lines))->toBe($address)
        ->and(collect($lines)->contains(fn (string $line): bool => str_contains($line, '…') || str_contains($line, '...')))->toBeFalse();

    $renderer = new UnifiedPdfRenderer;
    foreach (['standard_transportation_bill', 'broker_classic_party_bill'] as $layout) {
        $sectionKey = $layout === 'broker_classic_party_bill' ? 'classic_party_bill' : 'standard_party_bill';
        $pdf = $renderer->render([
            'document_type' => 'customer_invoice',
            'template_key' => $layout === 'broker_classic_party_bill' ? 'broker_classic' : 'standard',
            'layout_variant' => $layout === 'broker_classic_party_bill' ? 'broker_classic' : null,
            'paper_size' => 'A4',
            'orientation' => 'portrait',
            'title' => 'TRANSPORTATION BILL',
            'document_number' => 'INV-ADDR-1',
            'document_date' => '22-12-2026',
            'company' => [
                'name' => 'Demo Logistics Alpha',
                'address' => $address,
            ],
            'pages' => [[
                'layout_style' => $layout,
                $sectionKey => [
                    'company_name' => 'Demo Logistics Alpha',
                    'company_address' => $address,
                    'phone' => '6376181900',
                    'branch_name' => 'Mumbai HO',
                    'customer_name' => 'Alpha Retail Customer',
                    'customer_address' => 'Shop 12, Main Market Road, Udaipur, Rajasthan',
                    'customer_gstin' => '08AAAAA0000A1Z5',
                    'customer_pan' => 'AAAAA0000A',
                    'customer_state' => 'Rajasthan',
                    'company_pan' => 'ABCPSI234F',
                    'company_gstin' => '08AABCD1234E1Z5',
                    'bill_no' => 'INV-ADDR-1',
                    'bill_date' => '22-12-2026',
                    'reverse_charge' => 'Yes',
                    'sac_code' => '996511',
                    'hide_gst_details' => false,
                    'detail_rows' => [],
                    'totals' => [],
                    'amount_in_words' => null,
                    'bank_details' => [],
                    'payment_status' => 'UNPAID',
                    'document_heading' => 'TAX INVOICE',
                ],
            ]],
        ]);

        expect(str_starts_with($pdf, '%PDF-1.4'))->toBeTrue();
    }
});
