<?php

declare(strict_types=1);

namespace App\Domains\Print\Pdf;

/**
 * Unified pure-PHP PDF-1.4 renderer supporting:
 * - Embedded TrueType Unicode fonts (FreeSans Regular + Bold with ToUnicode CMap — preserves ₹ & Hindi/Unicode)
 * - Embedded PNG/JPEG Company Logo & Authorized Signature image XObjects
 * - Paper sizes (A4 / A5) and Orientations (portrait / landscape)
 * - Multi-copy document sections (Bilty Consignor/Consignee/Driver/Office copies)
 * - Automatic multi-page pagination with repeated table headers and Page X of Y footers
 * - Template layout variants matching Legacy Browser Print chrome (legacy_modern_a, legacy_modern_c, legacy_modern, legacy_compact, legacy_partload, etc.)
 */
final class UnifiedPdfRenderer
{
    private const MARGIN_X = 28.0;

    private const MARGIN_TOP = 26.0;

    private const MARGIN_BOTTOM = 34.0;

    private TrueTypeUnicodeFont $regularFont;

    private TrueTypeUnicodeFont $boldFont;

    /** @var list<string> */
    private array $pages = [];

    private string $currentStream = '';

    private float $pageWidth = 595.28;

    private float $pageHeight = 841.89;

    private float $cursorY = 0.0;

    private float $baseFontSize = 8.5;

    private float $tableFontSize = 7.8;

    private float $lineHeight = 11.5;

    /** @var array{primary: array{float, float, float}, soft: array{float, float, float}, border: array{float, float, float}, solidHeader: bool, compact: bool} */
    private array $theme;

    private ?string $logoAlias = null;

    private float $logoWidthPt = 0.0;

    private float $logoHeightPt = 0.0;

    private ?string $sigAlias = null;

    private float $sigWidthPt = 0.0;

    private float $sigHeightPt = 0.0;

    /** @var array<string, array{width: int, height: int, rgbCompressed: string}> */
    private array $images = [];

    /** @var array<string, mixed> */
    private array $currentDoc = [];

    public function __construct(?string $regularFontPath = null, ?string $boldFontPath = null)
    {
        $regular = $regularFontPath ?? resource_path('fonts/FreeSans.ttf');
        $bold = $boldFontPath ?? resource_path('fonts/FreeSansBold.ttf');
        $this->regularFont = new TrueTypeUnicodeFont($regular, 'FreeSans');
        $this->boldFont = new TrueTypeUnicodeFont($bold, 'FreeSans-Bold');
        $this->theme = $this->resolveTheme(null, null);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function render(array $document): string
    {
        // Reset per-render state cleanly so a shared singleton instance stays isolated across deliveries.
        $this->regularFont = new TrueTypeUnicodeFont(resource_path('fonts/FreeSans.ttf'), 'FreeSans');
        $this->boldFont = new TrueTypeUnicodeFont(resource_path('fonts/FreeSansBold.ttf'), 'FreeSans-Bold');
        $this->pages = [];
        $this->currentStream = '';
        $this->images = [];
        $this->logoAlias = null;
        $this->sigAlias = null;
        $this->currentDoc = $document;

        [$this->pageWidth, $this->pageHeight] = $this->resolvePageDimensions(
            (string) ($document['paper_size'] ?? 'A4'),
            (string) ($document['orientation'] ?? 'portrait'),
        );

        $variant = is_string($document['layout_variant'] ?? null) ? $document['layout_variant'] : null;
        $templateKey = is_string($document['template_key'] ?? null) ? $document['template_key'] : null;
        $this->theme = $this->resolveTheme($variant, $templateKey);
        $this->baseFontSize = $this->theme['compact'] ? 7.8 : 8.5;
        $this->tableFontSize = $this->theme['compact'] ? 7.2 : 7.8;
        $this->lineHeight = $this->theme['compact'] ? 10.2 : 11.4;

        $this->prepareCompanyImages($document['company'] ?? []);

        $sections = is_array($document['pages'] ?? null) && $document['pages'] !== []
            ? $document['pages']
            : [[]];

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            $this->renderSection($document, $section);
        }

        if ($this->currentStream !== '') {
            $this->pages[] = $this->currentStream;
            $this->currentStream = '';
        }

        if ($this->pages === []) {
            $this->startNewPage();
            $this->pages[] = $this->currentStream;
            $this->currentStream = '';
        }

        $this->stampPageFooters($document);

        return $this->assemblePdfBytes();
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $section
     */
    private function renderSection(array $document, array $section): void
    {
        if (($section['layout_style'] ?? null) === 'broker_classic_memo') {
            $this->renderBrokerClassicMemoSection($document, $section);

            return;
        }

        if (($section['layout_style'] ?? null) === 'broker_classic_party_bill') {
            $this->renderBrokerClassicPartyBillSection($document, $section);

            return;
        }

        $this->startNewPage();
        $this->drawWatermark($document);
        $this->drawDocumentHeader($document, $section);

        if (! empty($section['header_banner'])) {
            $this->drawBanner((string) $section['header_banner']);
        }

        $metaPairs = is_array($section['meta_pairs'] ?? null) ? array_values($section['meta_pairs']) : [];
        if ($metaPairs !== []) {
            $this->drawMetaGrid($metaPairs);
        }

        $partyBoxes = is_array($section['party_boxes'] ?? null) ? array_values($section['party_boxes']) : [];
        if ($partyBoxes !== []) {
            $this->drawPartyBoxes($partyBoxes);
        }

        $tables = is_array($section['tables'] ?? null) ? $section['tables'] : [];
        foreach ($tables as $table) {
            if (! is_array($table)) {
                continue;
            }
            $this->drawTable($document, $section, $table);
        }

        $summaryRows = is_array($section['summary_rows'] ?? null) ? array_values($section['summary_rows']) : [];
        $amountInWords = isset($section['amount_in_words']) && is_string($section['amount_in_words'])
            ? $section['amount_in_words']
            : null;
        if ($summaryRows !== [] || $amountInWords !== null) {
            $this->drawSummaryBlock($summaryRows, $amountInWords);
        }

        $bankDetails = array_values(array_map('strval', is_array($section['bank_details'] ?? null) ? $section['bank_details'] : []));
        $notes = array_values(array_map('strval', is_array($section['notes'] ?? null) ? $section['notes'] : []));
        $this->drawFooterAndSignatures(
            bankDetails: $bankDetails,
            notes: $notes,
            company: is_array($document['company'] ?? null) ? $document['company'] : [],
            footerLeft: isset($section['footer_left']) ? (string) $section['footer_left'] : 'E. & O.E. Subject to local jurisdiction.',
            footerRight: isset($section['footer_right']) ? (string) $section['footer_right'] : 'For '.(string) ($document['company']['name'] ?? 'Company'),
        );

        $this->pages[] = $this->currentStream;
        $this->currentStream = '';
    }

    /**
     * Legacy-parity Broker Classic Memo / POD layout (matches Owner Print Config preview).
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $section
     */
    private function renderBrokerClassicMemoSection(array $document, array $section): void
    {
        $this->startNewPage();
        $this->drawWatermark($document);

        $memo = is_array($section['classic_memo'] ?? null) ? $section['classic_memo'] : [];
        $contentWidth = $this->contentWidth();
        $x = self::MARGIN_X;
        $centerX = $x + ($contentWidth / 2.0);

        $companyName = (string) ($memo['company_name'] ?? ($document['company']['name'] ?? 'Company'));
        $companyAddress = (string) ($memo['company_address'] ?? '');
        $phone = (string) ($memo['phone'] ?? '—');

        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.8 w\n";
        $this->currentStream .= sprintf(
            "%.2F %.2F %.2F %.2F re S\n",
            $x,
            self::MARGIN_BOTTOM,
            $contentWidth,
            $this->pageHeight - self::MARGIN_TOP - self::MARGIN_BOTTOM,
        );

        $headerLines = [];
        $headerLines[] = ['text' => $companyName, 'size' => 13.0, 'bold' => true, 'gap' => 16.0];
        if ($companyAddress !== '') {
            foreach ($this->regularFont->wrapText($companyAddress, 9.0, $contentWidth - 16.0) as $line) {
                $headerLines[] = ['text' => $line, 'size' => 9.0, 'bold' => true, 'gap' => 12.0];
            }
        }
        $headerLines[] = ['text' => 'Phone No '.($phone !== '' ? $phone : '—'), 'size' => 9.0, 'bold' => true, 'gap' => 14.0];

        $headerHeight = 10.0;
        foreach ($headerLines as $line) {
            $headerHeight += (float) $line['gap'];
        }
        $this->ensureSpace($headerHeight + 4.0);
        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.5 w\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $x, $this->cursorY - $headerHeight, $contentWidth, $headerHeight);

        $this->setFillColor(0.0, 0.0, 0.0);
        $lineY = $this->cursorY - 14.0;
        foreach ($headerLines as $line) {
            $this->drawCenteredText((string) $line['text'], (float) $line['size'], (bool) $line['bold'], $centerX, $lineY);
            $lineY -= (float) $line['gap'];
        }
        $this->cursorY -= $headerHeight;

        $memoNo = (string) ($memo['memo_number'] ?? ($document['document_number'] ?? '—'));
        $customerLine = (string) ($memo['customer_line'] ?? '—');
        $date = (string) ($memo['date'] ?? ($document['document_date'] ?? ''));
        $identityCols = [
            ['label' => '', 'width' => 0.28, 'align' => 'left'],
            ['label' => '', 'width' => 0.50, 'align' => 'left'],
            ['label' => '', 'width' => 0.22, 'align' => 'right'],
        ];
        $this->drawClassicMemoTableRow([
            'Memo No.: '.$memoNo,
            $customerLine,
            'Dt: '.$date,
        ], $identityCols, $x, $contentWidth, 16.0, 7.4, true);

        $this->ensureSpace(16.0);
        $this->drawCenteredText('Summary', 9.0, true, $centerX, $this->cursorY - 11.0);
        $this->cursorY -= 15.0;

        $summaryCols = [
            ['label' => 'Charge Type', 'width' => 0.50, 'align' => 'left'],
            ['label' => 'QTY (MT)', 'width' => 0.20, 'align' => 'right'],
            ['label' => 'Amount', 'width' => 0.30, 'align' => 'right'],
        ];
        $this->drawClassicMemoTableHeader($summaryCols, $x, $contentWidth, 14.0, 7.2);
        $chargeRows = is_array($memo['charge_summary'] ?? null) ? $memo['charge_summary'] : [];
        if ($chargeRows === []) {
            $this->drawClassicMemoTableRow(['—', '0.00', '0.00'], $summaryCols, $x, $contentWidth, 13.0, 7.0, true);
        } else {
            foreach ($chargeRows as $charge) {
                if (! is_array($charge)) {
                    continue;
                }
                $this->drawClassicMemoTableRow([
                    (string) ($charge['charge_type'] ?? '—'),
                    (string) ($charge['qty_mt'] ?? '0.00'),
                    (string) ($charge['amount'] ?? '0.00'),
                ], $summaryCols, $x, $contentWidth, 13.0, 7.0, true);
            }
        }

        $this->cursorY -= 4.0;

        $detailCols = [
            ['label' => "Truck\nNo", 'width' => 0.09, 'align' => 'left'],
            ['label' => "From\nPlace", 'width' => 0.09, 'align' => 'left'],
            ['label' => "To\nPlace", 'width' => 0.09, 'align' => 'left'],
            ['label' => "Consign.\nNo", 'width' => 0.08, 'align' => 'left'],
            ['label' => 'Date', 'width' => 0.08, 'align' => 'left'],
            ['label' => 'Lane', 'width' => 0.08, 'align' => 'left'],
            ['label' => "Load\nMT", 'width' => 0.07, 'align' => 'right'],
            ['label' => "Unload\nMT", 'width' => 0.07, 'align' => 'right'],
            ['label' => 'Rate', 'width' => 0.07, 'align' => 'right'],
            ['label' => 'Damage', 'width' => 0.06, 'align' => 'right'],
            ['label' => 'Shortage', 'width' => 0.07, 'align' => 'right'],
            ['label' => 'Amt.', 'width' => 0.07, 'align' => 'right'],
            ['label' => 'S.Tax', 'width' => 0.04, 'align' => 'right'],
            ['label' => "S.B.\nCess", 'width' => 0.04, 'align' => 'right'],
        ];
        $this->drawClassicMemoTableHeader($detailCols, $x, $contentWidth, 22.0, 6.0);

        $detailRows = is_array($memo['detail_rows'] ?? null) ? $memo['detail_rows'] : [];
        if ($detailRows === []) {
            $empty = array_fill(0, count($detailCols), '—');
            $this->drawClassicMemoTableRow($empty, $detailCols, $x, $contentWidth, 13.0, 6.0, true);
        } else {
            foreach ($detailRows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $cells = [];
                foreach ($detailCols as $idx => $_) {
                    $cells[] = (string) ($row[$idx] ?? '');
                }
                $this->drawClassicMemoTableRow($cells, $detailCols, $x, $contentWidth, 13.0, 6.0, true);
            }
        }

        $totals = is_array($memo['totals'] ?? null) ? $memo['totals'] : [];
        foreach ($totals as $total) {
            if (! is_array($total)) {
                continue;
            }
            $label = (string) ($total['label'] ?? '');
            $value = (string) ($total['value'] ?? '');
            $bold = (bool) ($total['bold'] ?? false);
            $this->ensureSpace(13.0);
            $this->setStrokeColor(0.0, 0.0, 0.0);
            $this->currentStream .= "0.4 w\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F 13.00 re S\n", $x, $this->cursorY - 13.0, $contentWidth);
            $this->setFillColor(0.0, 0.0, 0.0);
            $this->drawRightAlignedText($label, 7.5, true, $x + ($contentWidth * 0.78), $this->cursorY - 9.5);
            $this->drawRightAlignedText($value, 7.5, $bold, $x + $contentWidth - 4.0, $this->cursorY - 9.5);
            $this->cursorY -= 13.0;
        }

        $words = isset($memo['amount_in_words']) && is_string($memo['amount_in_words']) ? $memo['amount_in_words'] : null;
        if ($words !== null && $words !== '') {
            $this->ensureSpace(14.0);
            $this->setFillColor(0.0, 0.0, 0.0);
            $this->drawText('In Words: '.$words, 7.5, true, $x + 4.0, $this->cursorY - 10.0);
            $this->cursorY -= 14.0;
            $this->drawClassicMemoRule($x, $contentWidth);
        }

        $declaration = (string) ($memo['declaration'] ?? '');
        if ($declaration !== '') {
            $this->ensureSpace(16.0);
            $this->drawCenteredText('DECLARATION', 8.0, true, $centerX, $this->cursorY - 10.0);
            $this->cursorY -= 14.0;
            $this->drawClassicMemoRule($x, $contentWidth);
            foreach ($this->regularFont->wrapText($declaration, 6.8, $contentWidth - 10.0) as $line) {
                $this->ensureSpace(10.0);
                $this->setFillColor(0.15, 0.15, 0.15);
                $this->drawText($line, 6.8, false, $x + 4.0, $this->cursorY - 8.0);
                $this->cursorY -= 10.0;
            }
            $this->drawClassicMemoRule($x, $contentWidth);
        }

        $signatory = (string) ($memo['signatory'] ?? ('For '.(string) ($document['company']['name'] ?? 'Company')));
        $this->ensureSpace(48.0);
        $this->setFillColor(0.0, 0.0, 0.0);
        $this->drawRightAlignedText($signatory, 8.5, true, $x + $contentWidth - 8.0, $this->cursorY - 14.0);
        $this->drawRightAlignedText('Authorised Signatory', 8.0, true, $x + $contentWidth - 8.0, $this->cursorY - 36.0);
        $this->cursorY -= 44.0;

        $this->setFillColor(0.45, 0.45, 0.45);
        $this->drawRightAlignedText('Digitally Managed by TruckBill (www.truckbill.in)', 6.5, false, $x + $contentWidth - 4.0, $this->cursorY - 4.0);

        $this->pages[] = $this->currentStream;
        $this->currentStream = '';
    }

    /**
     * Legacy-parity Broker Classic Party Bill / Transportation Bill layout.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $section
     */
    private function renderBrokerClassicPartyBillSection(array $document, array $section): void
    {
        $this->startNewPage();
        $this->drawWatermark($document);

        $bill = is_array($section['classic_party_bill'] ?? null) ? $section['classic_party_bill'] : [];
        $contentWidth = $this->contentWidth();
        $x = self::MARGIN_X;
        $centerX = $x + ($contentWidth / 2.0);

        $companyName = (string) ($bill['company_name'] ?? ($document['company']['name'] ?? 'Company'));
        $companyAddress = (string) ($bill['company_address'] ?? '');
        $phone = (string) ($bill['phone'] ?? '—');

        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.8 w\n";
        $this->currentStream .= sprintf(
            "%.2F %.2F %.2F %.2F re S\n",
            $x,
            self::MARGIN_BOTTOM,
            $contentWidth,
            $this->pageHeight - self::MARGIN_TOP - self::MARGIN_BOTTOM,
        );

        $headerLines = [
            ['text' => $companyName, 'size' => 13.0, 'bold' => true, 'gap' => 16.0],
        ];
        if ($companyAddress !== '') {
            foreach ($this->regularFont->wrapText($companyAddress, 9.0, $contentWidth - 16.0) as $line) {
                $headerLines[] = ['text' => $line, 'size' => 9.0, 'bold' => true, 'gap' => 12.0];
            }
        }
        $headerLines[] = ['text' => 'Phone No: '.($phone !== '' ? $phone : '—'), 'size' => 9.0, 'bold' => true, 'gap' => 14.0];
        $headerLines[] = ['text' => 'TRANSPORTATION BILL', 'size' => 11.0, 'bold' => true, 'gap' => 16.0];

        $headerHeight = 10.0;
        foreach ($headerLines as $line) {
            $headerHeight += (float) $line['gap'];
        }
        $this->ensureSpace($headerHeight + 4.0);
        $this->setFillColor(0.0, 0.0, 0.0);
        $lineY = $this->cursorY - 14.0;
        foreach ($headerLines as $line) {
            $this->drawCenteredText((string) $line['text'], (float) $line['size'], (bool) $line['bold'], $centerX, $lineY);
            $lineY -= (float) $line['gap'];
        }
        $this->cursorY -= $headerHeight;

        $rightX = $x + ($contentWidth * 0.55);
        $customerBlock = array_values(array_filter([
            'To,',
            (string) ($bill['customer_name'] ?? '—'),
            (string) ($bill['customer_address'] ?? ''),
            'GSTIN: '.(string) ($bill['customer_gstin'] ?? '—'),
            'PAN No.: '.(string) ($bill['customer_pan'] ?? '—'),
            'State: '.(string) ($bill['customer_state'] ?? '—'),
        ], static fn (string $v): bool => trim($v) !== ''));

        $metaBlock = [
            'PAN No.: '.(string) ($bill['company_pan'] ?? '—'),
            'Bill No.: '.(string) ($bill['bill_no'] ?? '—'),
            'Bill Date: '.(string) ($bill['bill_date'] ?? '—'),
            'GSTIN: '.(string) ($bill['company_gstin'] ?? '—'),
            'Reverse Charge: '.(string) ($bill['reverse_charge'] ?? '—'),
            'SAC Code: '.(string) ($bill['sac_code'] ?? '996511'),
        ];

        $blockHeight = max(count($customerBlock), count($metaBlock)) * 12.0 + 6.0;
        $this->ensureSpace($blockHeight + 4.0);
        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.4 w\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $x, $this->cursorY - $blockHeight, $contentWidth * 0.55, $blockHeight);
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $rightX, $this->cursorY - $blockHeight, $contentWidth * 0.45, $blockHeight);

        $ly = $this->cursorY - 12.0;
        $this->setFillColor(0.0, 0.0, 0.0);
        foreach ($customerBlock as $i => $text) {
            $fitted = $this->fitClassicMemoText($text, 7.6, $i <= 1, ($contentWidth * 0.55) - 8.0);
            $this->drawText($fitted, 7.6, $i <= 1, $x + 4.0, $ly);
            $ly -= 12.0;
        }
        $ry = $this->cursorY - 12.0;
        foreach ($metaBlock as $text) {
            $fitted = $this->fitClassicMemoText($text, 7.6, true, ($contentWidth * 0.45) - 8.0);
            $this->drawText($fitted, 7.6, true, $rightX + 4.0, $ry);
            $ry -= 12.0;
        }
        $this->cursorY -= $blockHeight + 4.0;

        $detailCols = [
            ['label' => 'Sr.', 'width' => 0.05, 'align' => 'left'],
            ['label' => 'LR No.', 'width' => 0.10, 'align' => 'left'],
            ['label' => 'Date', 'width' => 0.09, 'align' => 'left'],
            ['label' => 'Truck No.', 'width' => 0.11, 'align' => 'left'],
            ['label' => 'From', 'width' => 0.09, 'align' => 'left'],
            ['label' => 'To', 'width' => 0.09, 'align' => 'left'],
            ['label' => 'Goods', 'width' => 0.14, 'align' => 'left'],
            ['label' => 'Weight', 'width' => 0.08, 'align' => 'right'],
            ['label' => 'Rate', 'width' => 0.08, 'align' => 'right'],
            ['label' => 'Freight', 'width' => 0.09, 'align' => 'right'],
            ['label' => 'Total', 'width' => 0.08, 'align' => 'right'],
        ];
        $this->drawClassicMemoTableHeader($detailCols, $x, $contentWidth, 16.0, 6.4);

        $detailRows = is_array($bill['detail_rows'] ?? null) ? $bill['detail_rows'] : [];
        if ($detailRows === []) {
            $this->drawClassicMemoTableRow(array_fill(0, 11, '—'), $detailCols, $x, $contentWidth, 12.0, 6.2, false);
        } else {
            foreach ($detailRows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $cells = [];
                foreach ($detailCols as $idx => $_) {
                    $cells[] = (string) ($row[$idx] ?? '');
                }
                $this->drawClassicMemoTableRow($cells, $detailCols, $x, $contentWidth, 12.0, 6.2, false);
            }
        }

        $totals = is_array($bill['totals'] ?? null) ? $bill['totals'] : [];
        foreach ($totals as $total) {
            if (! is_array($total)) {
                continue;
            }
            $label = (string) ($total['label'] ?? '');
            $value = (string) ($total['value'] ?? '');
            $bold = (bool) ($total['bold'] ?? false);
            $this->ensureSpace(13.0);
            $this->setStrokeColor(0.0, 0.0, 0.0);
            $this->currentStream .= "0.35 w\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F 13.00 re S\n", $x, $this->cursorY - 13.0, $contentWidth);
            $this->setFillColor(0.0, 0.0, 0.0);
            $this->drawRightAlignedText($label, 7.5, true, $x + ($contentWidth * 0.82), $this->cursorY - 9.5);
            $this->drawRightAlignedText($value, 7.5, $bold, $x + $contentWidth - 4.0, $this->cursorY - 9.5);
            $this->cursorY -= 13.0;
        }

        $words = isset($bill['amount_in_words']) && is_string($bill['amount_in_words']) ? $bill['amount_in_words'] : null;
        if ($words !== null && $words !== '') {
            $this->ensureSpace(14.0);
            $this->setStrokeColor(0.0, 0.0, 0.0);
            $this->currentStream .= sprintf("%.2F %.2F %.2F 14.00 re S\n", $x, $this->cursorY - 14.0, $contentWidth);
            $this->setFillColor(0.0, 0.0, 0.0);
            $this->drawText(
                $this->fitClassicMemoText('Amount in Words: '.$words, 7.4, true, $contentWidth - 8.0),
                7.4,
                true,
                $x + 4.0,
                $this->cursorY - 10.0,
            );
            $this->cursorY -= 14.0;
        }

        $bankDetails = array_values(array_map('strval', is_array($bill['bank_details'] ?? null) ? $bill['bank_details'] : []));
        $rcmNote = (string) ($bill['rcm_note'] ?? '');
        $signatory = (string) ($bill['signatory'] ?? ('For '.(string) ($document['company']['name'] ?? 'Company')));
        $footerHeight = max(52.0, (count($bankDetails) + ($rcmNote !== '' ? 2 : 0)) * 10.0 + 20.0);
        $this->ensureSpace($footerHeight + 6.0);
        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $x, $this->cursorY - $footerHeight, $contentWidth, $footerHeight);
        $this->setFillColor(0.0, 0.0, 0.0);
        $fy = $this->cursorY - 12.0;
        $this->drawText('Bank Details:', 7.6, true, $x + 4.0, $fy);
        $fy -= 11.0;
        foreach ($bankDetails as $bankLine) {
            $this->drawText($this->fitClassicMemoText($bankLine, 7.0, false, ($contentWidth * 0.58) - 8.0), 7.0, false, $x + 4.0, $fy);
            $fy -= 10.0;
        }
        if ($rcmNote !== '') {
            foreach ($this->regularFont->wrapText($rcmNote, 6.8, ($contentWidth * 0.58) - 8.0) as $noteLine) {
                $this->drawText($noteLine, 6.8, false, $x + 4.0, $fy);
                $fy -= 9.5;
            }
        }
        $this->drawRightAlignedText($signatory, 8.2, true, $x + $contentWidth - 8.0, $this->cursorY - 16.0);
        $this->drawRightAlignedText('Authorised Signatory', 7.6, true, $x + $contentWidth - 8.0, $this->cursorY - $footerHeight + 10.0);
        $this->cursorY -= $footerHeight + 4.0;

        $this->setFillColor(0.45, 0.45, 0.45);
        $this->drawRightAlignedText('Digitally Managed by TruckBill (www.truckbill.in)', 6.5, false, $x + $contentWidth - 4.0, $this->cursorY - 4.0);

        $this->pages[] = $this->currentStream;
        $this->currentStream = '';
    }

    private function drawClassicMemoRule(float $x, float $contentWidth): void
    {
        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.5 w\n";
        $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $x, $this->cursorY, $x + $contentWidth, $this->cursorY);
        $this->cursorY -= 2.0;
    }

    /**
     * @param  list<array{label: string, width: float, align: string}>  $columns
     */
    private function drawClassicMemoTableHeader(array $columns, float $x, float $contentWidth, float $height, float $fontSize = 7.2): void
    {
        $this->ensureSpace($height + 2.0);
        $this->setFillColor(0.95, 0.95, 0.95);
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x, $this->cursorY - $height, $contentWidth, $height);
        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.4 w\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $x, $this->cursorY - $height, $contentWidth, $height);

        $cx = $x;
        $this->setFillColor(0.0, 0.0, 0.0);
        foreach ($columns as $col) {
            $w = $contentWidth * (float) $col['width'];
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $cx + $w, $this->cursorY, $cx + $w, $this->cursorY - $height);
            $labelLines = preg_split("/\n/u", (string) $col['label']) ?: [(string) $col['label']];
            $lineCount = max(1, count($labelLines));
            $lineGap = min(8.0, ($height - 4.0) / $lineCount);
            $startY = $this->cursorY - (($height - (($lineCount - 1) * $lineGap)) / 2.0) - 1.5;
            foreach ($labelLines as $lineIdx => $labelLine) {
                $fitted = $this->fitClassicMemoText(trim((string) $labelLine), $fontSize, true, $w - 3.0);
                $textY = $startY - ($lineIdx * $lineGap);
                if (($col['align'] ?? 'left') === 'right') {
                    $this->drawRightAlignedText($fitted, $fontSize, true, $cx + $w - 1.5, $textY);
                } else {
                    $this->drawText($fitted, $fontSize, true, $cx + 1.5, $textY);
                }
            }
            $cx += $w;
        }
        $this->cursorY -= $height;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<array{label: string, width: float, align: string}>  $columns
     */
    private function drawClassicMemoTableRow(
        array $cells,
        array $columns,
        float $x,
        float $contentWidth,
        float $height,
        float $fontSize = 6.8,
        bool $bold = false,
    ): void {
        $this->ensureSpace($height + 2.0);
        $this->setStrokeColor(0.0, 0.0, 0.0);
        $this->currentStream .= "0.35 w\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $x, $this->cursorY - $height, $contentWidth, $height);

        $cx = $x;
        $this->setFillColor(0.0, 0.0, 0.0);
        foreach ($columns as $idx => $col) {
            $w = $contentWidth * (float) $col['width'];
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $cx + $w, $this->cursorY, $cx + $w, $this->cursorY - $height);
            $text = $this->fitClassicMemoText((string) ($cells[$idx] ?? ''), $fontSize, $bold, $w - 3.0);
            $textY = $this->cursorY - ($height * 0.68);
            if (($col['align'] ?? 'left') === 'right') {
                $this->drawRightAlignedText($text, $fontSize, $bold, $cx + $w - 1.5, $textY);
            } else {
                $this->drawText($text, $fontSize, $bold, $cx + 1.5, $textY);
            }
            $cx += $w;
        }
        $this->cursorY -= $height;
    }

    private function fitClassicMemoText(string $text, float $fontSize, bool $bold, float $maxWidth): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '' || $maxWidth <= 2.0) {
            return '';
        }

        $font = $bold ? $this->boldFont : $this->regularFont;
        if ($font->measureWidth($text, $fontSize) <= $maxWidth) {
            return $text;
        }

        $ellipsis = '…';
        $ellipsisWidth = $font->measureWidth($ellipsis, $fontSize);
        if ($ellipsisWidth >= $maxWidth) {
            return '';
        }

        $low = 0;
        $high = mb_strlen($text);
        $best = '';
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $candidate = mb_substr($text, 0, $mid).$ellipsis;
            if ($font->measureWidth($candidate, $fontSize) <= $maxWidth) {
                $best = $candidate;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $best !== '' ? $best : $ellipsis;
    }

    private function startNewPage(): void
    {
        if ($this->currentStream !== '') {
            $this->pages[] = $this->currentStream;
        }
        $this->currentStream = '';
        $this->cursorY = $this->pageHeight - self::MARGIN_TOP;

        $contentWidth = $this->contentWidth();
        if (! $this->theme['compact'] && ($this->currentDoc['layout_variant'] ?? null) === 'legacy_modern_c') {
            $this->setStrokeColor(...$this->theme['border']);
            $this->currentStream .= "1.0 w\n";
            $this->currentStream .= sprintf(
                "%.2F %.2F %.2F %.2F re S\n",
                self::MARGIN_X - 6,
                self::MARGIN_BOTTOM - 6,
                $contentWidth + 12,
                $this->pageHeight - self::MARGIN_TOP - self::MARGIN_BOTTOM + 12,
            );
        }
    }

    private function ensureSpace(float $neededHeight, ?callable $onNewPage = null): void
    {
        if ($this->cursorY - $neededHeight >= self::MARGIN_BOTTOM + 14) {
            return;
        }

        $this->startNewPage();
        $this->drawWatermark($this->currentDoc);
        if ($onNewPage !== null) {
            $onNewPage();
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function drawWatermark(array $document): void
    {
        $watermark = isset($document['watermark']) && is_string($document['watermark']) ? trim($document['watermark']) : '';
        if ($watermark === '') {
            return;
        }

        $this->currentStream .= "q\n";
        $this->setFillColor(0.93, 0.93, 0.94);
        $this->drawCenteredText($watermark, 34.0, true, $this->pageWidth / 2, $this->pageHeight / 2);
        $this->currentStream .= "Q\n";
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $section
     */
    private function drawDocumentHeader(array $document, array $section): void
    {
        $company = is_array($document['company'] ?? null) ? $document['company'] : [];
        $contentWidth = $this->contentWidth();
        $x = self::MARGIN_X;
        $topY = $this->cursorY;

        $companyName = (string) ($company['name'] ?? 'TruckBill Transport');
        $docTitle = (string) ($document['title'] ?? 'OPERATIONAL DOCUMENT');
        $docNumber = (string) ($document['document_number'] ?? '');
        $docDate = isset($document['document_date']) ? (string) $document['document_date'] : '';
        $copyLabel = isset($section['copy_label']) && is_string($section['copy_label']) ? $section['copy_label'] : null;
        $paymentStamp = isset($section['payment_stamp']) && is_string($section['payment_stamp']) ? $section['payment_stamp'] : null;
        $statusBadge = isset($document['status_badge']) && is_string($document['status_badge']) ? $document['status_badge'] : null;

        $logoShift = 0.0;
        $leftLines = [];
        $leftLines[] = ['text' => $companyName, 'size' => $this->theme['compact'] ? 11.0 : 12.5, 'bold' => true];
        if (! empty($company['address'])) {
            foreach ($this->regularFont->wrapText((string) $company['address'], $this->baseFontSize - 0.5, $contentWidth * 0.50) as $addrLine) {
                $leftLines[] = ['text' => $addrLine, 'size' => $this->baseFontSize - 0.6, 'bold' => false];
            }
        }
        if (! empty($company['branch_line'])) {
            $leftLines[] = ['text' => (string) $company['branch_line'], 'size' => $this->baseFontSize - 0.6, 'bold' => false];
        }
        $taxParts = array_filter([
            ! empty($company['gstin']) ? 'GSTIN: '.$company['gstin'] : null,
            ! empty($company['pan']) ? 'PAN: '.$company['pan'] : null,
            ! empty($company['contact']) ? 'Ph: '.$company['contact'] : null,
        ]);
        if ($taxParts !== []) {
            $leftLines[] = ['text' => implode(' | ', $taxParts), 'size' => $this->baseFontSize - 0.6, 'bold' => true];
        }

        if ($this->logoAlias !== null) {
            $logoShift = $this->logoWidthPt + 10.0;
        }

        $rightLines = [
            ['text' => $docTitle, 'size' => $this->theme['compact'] ? 10.5 : 12.0, 'bold' => true],
        ];
        if ($docNumber !== '') {
            $rightLines[] = ['text' => 'No: '.$docNumber, 'size' => $this->baseFontSize + 0.5, 'bold' => true];
        }
        if ($docDate !== '') {
            $rightLines[] = ['text' => 'Date: '.$docDate, 'size' => $this->baseFontSize, 'bold' => false];
        }
        if ($copyLabel !== null) {
            $rightLines[] = ['text' => '['.strtoupper($copyLabel).']', 'size' => $this->baseFontSize, 'bold' => true];
        }
        if ($paymentStamp !== null && $paymentStamp !== '') {
            $rightLines[] = ['text' => 'TERM: '.strtoupper($paymentStamp), 'size' => $this->baseFontSize, 'bold' => true];
        }
        if ($statusBadge !== null && $statusBadge !== '') {
            $rightLines[] = ['text' => strtoupper($statusBadge), 'size' => $this->baseFontSize, 'bold' => true];
        }

        $leftHeight = count($leftLines) * $this->lineHeight + 8.0;
        $rightHeight = count($rightLines) * $this->lineHeight + 8.0;
        $headerHeight = max($leftHeight, $rightHeight, $this->logoAlias !== null ? ($this->logoHeightPt + 12.0) : 42.0);

        if ($this->theme['solidHeader']) {
            $this->setFillColor(...$this->theme['primary']);
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x, $topY - $headerHeight, $contentWidth, $headerHeight);
        } else {
            $this->setFillColor(...$this->theme['soft']);
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x, $topY - $headerHeight, $contentWidth, $headerHeight);
            $this->setStrokeColor(...$this->theme['primary']);
            $this->currentStream .= "1.0 w\n";
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $x, $topY - $headerHeight, $x + $contentWidth, $topY - $headerHeight);
        }

        if ($this->logoAlias !== null) {
            $imgY = $topY - 6.0 - $this->logoHeightPt;
            $this->currentStream .= sprintf(
                "q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n",
                $this->logoWidthPt,
                $this->logoHeightPt,
                $x + 6.0,
                $imgY,
                $this->logoAlias,
            );
        }

        $textY = $topY - 14.0;
        foreach ($leftLines as $idx => $line) {
            if ($this->theme['solidHeader']) {
                $this->setFillColor(1.0, 1.0, 1.0);
            } elseif ($idx === 0) {
                $this->setFillColor(...$this->theme['primary']);
            } else {
                $this->setFillColor(0.15, 0.17, 0.21);
            }
            $this->drawText($line['text'], $line['size'], $line['bold'], $x + 6.0 + $logoShift, $textY);
            $textY -= ($line['size'] > 10 ? 14.0 : $this->lineHeight);
        }

        $rY = $topY - 14.0;
        foreach ($rightLines as $idx => $line) {
            if ($this->theme['solidHeader']) {
                $this->setFillColor(1.0, 1.0, 1.0);
            } elseif ($idx === 0 || str_starts_with($line['text'], '[') || str_starts_with($line['text'], 'TERM:')) {
                $this->setFillColor(...$this->theme['primary']);
            } else {
                $this->setFillColor(0.15, 0.17, 0.21);
            }
            $this->drawRightAlignedText($line['text'], $line['size'], $line['bold'], $x + $contentWidth - 6.0, $rY);
            $rY -= ($line['size'] > 10 ? 14.0 : $this->lineHeight);
        }

        $this->cursorY = $topY - $headerHeight - 8.0;
    }

    private function drawBanner(string $banner): void
    {
        $contentWidth = $this->contentWidth();
        $wrapped = $this->boldFont->wrapText($banner, $this->baseFontSize - 0.5, $contentWidth - 16.0);
        $h = max(18.0, (count($wrapped) * 10.5) + 8.0);
        $this->ensureSpace($h + 4.0);

        $this->setFillColor(1.0, 0.96, 0.86);
        $this->setStrokeColor(0.85, 0.62, 0.16);
        $this->currentStream .= "0.7 w\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re B\n", self::MARGIN_X, $this->cursorY - $h, $contentWidth, $h);

        $y = $this->cursorY - 12.0;
        $this->setFillColor(0.52, 0.30, 0.05);
        foreach ($wrapped as $line) {
            $this->drawText($line, $this->baseFontSize - 0.5, true, self::MARGIN_X + 8.0, $y);
            $y -= 10.5;
        }
        $this->cursorY -= ($h + 6.0);
    }

    /**
     * @param  list<array{label: string, value: string}>  $pairs
     */
    private function drawMetaGrid(array $pairs): void
    {
        $cols = $this->pageWidth > 700 ? 4 : 3;
        $cellWidth = $this->contentWidth() / $cols;
        $rows = array_chunk($pairs, $cols);

        foreach ($rows as $row) {
            $rowLines = [];
            $maxLines = 1;
            foreach ($row as $pair) {
                $val = $pair['value'] !== '' ? $pair['value'] : '—';
                $wrapped = $this->regularFont->wrapText($val, $this->baseFontSize - 0.3, $cellWidth - 10.0);
                $rowLines[] = ['label' => $pair['label'], 'lines' => $wrapped];
                $maxLines = max($maxLines, count($wrapped));
            }
            $rowHeight = 14.0 + ($maxLines * ($this->lineHeight - 1.0));
            $this->ensureSpace($rowHeight + 2.0);

            foreach ($rowLines as $c => $cell) {
                $cx = self::MARGIN_X + ($c * $cellWidth);
                $this->setFillColor(0.98, 0.99, 0.99);
                $this->setStrokeColor(...$this->theme['border']);
                $this->currentStream .= "0.5 w\n";
                $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re B\n", $cx, $this->cursorY - $rowHeight, $cellWidth, $rowHeight);

                $this->setFillColor(0.42, 0.45, 0.50);
                $this->drawText(strtoupper($cell['label']), $this->baseFontSize - 1.5, true, $cx + 5.0, $this->cursorY - 10.0);

                $this->setFillColor(0.10, 0.12, 0.16);
                $ly = $this->cursorY - 20.5;
                foreach ($cell['lines'] as $txt) {
                    $this->drawText($txt, $this->baseFontSize - 0.3, false, $cx + 5.0, $ly);
                    $ly -= ($this->lineHeight - 1.0);
                }
            }

            $this->cursorY -= $rowHeight;
        }

        $this->cursorY -= 6.0;
    }

    /**
     * @param  list<array{heading: string, lines: list<string>}>  $boxes
     */
    private function drawPartyBoxes(array $boxes): void
    {
        $cols = min(3, max(1, count($boxes)));
        $gap = 6.0;
        $boxWidth = ($this->contentWidth() - ($gap * ($cols - 1))) / $cols;
        $chunks = array_chunk($boxes, $cols);

        foreach ($chunks as $chunk) {
            $prepared = [];
            $maxLines = 1;
            foreach ($chunk as $box) {
                $wrappedLines = [];
                foreach ($box['lines'] as $rawLine) {
                    if ($rawLine === '') {
                        continue;
                    }
                    foreach ($this->regularFont->wrapText($rawLine, $this->baseFontSize - 0.3, $boxWidth - 12.0) as $wLine) {
                        $wrappedLines[] = $wLine;
                    }
                }
                if ($wrappedLines === []) {
                    $wrappedLines[] = '—';
                }
                $prepared[] = ['heading' => $box['heading'], 'lines' => $wrappedLines];
                $maxLines = max($maxLines, count($wrappedLines));
            }

            $boxHeight = 18.0 + ($maxLines * ($this->lineHeight - 0.8));
            $this->ensureSpace($boxHeight + 4.0);

            foreach ($prepared as $idx => $box) {
                $bx = self::MARGIN_X + ($idx * ($boxWidth + $gap));
                $this->setFillColor(1.0, 1.0, 1.0);
                $this->setStrokeColor(...$this->theme['border']);
                $this->currentStream .= "0.6 w\n";
                $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re B\n", $bx, $this->cursorY - $boxHeight, $boxWidth, $boxHeight);

                // Box heading strip
                $this->setFillColor(...$this->theme['soft']);
                $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $bx, $this->cursorY - 14.0, $boxWidth, 14.0);
                $this->setFillColor(...$this->theme['primary']);
                $this->drawText(strtoupper($box['heading']), $this->baseFontSize - 1.2, true, $bx + 6.0, $this->cursorY - 10.5);

                $ly = $this->cursorY - 24.5;
                $this->setFillColor(0.12, 0.14, 0.18);
                foreach ($box['lines'] as $i => $textLine) {
                    $this->drawText($textLine, $this->baseFontSize - 0.3, $i === 0, $bx + 6.0, $ly);
                    $ly -= ($this->lineHeight - 0.8);
                }
            }

            $this->cursorY -= ($boxHeight + 6.0);
        }
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $section
     * @param  array<string, mixed>  $table
     */
    private function drawTable(array $document, array $section, array $table): void
    {
        $columns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
        $rows = is_array($table['rows'] ?? null) ? $table['rows'] : [];
        $heading = isset($table['heading']) && is_string($table['heading']) ? $table['heading'] : null;
        if ($columns === []) {
            return;
        }

        $totalWeight = 0.0;
        foreach ($columns as $col) {
            $totalWeight += max(1.0, (float) ($col['width'] ?? 10));
        }
        $contentWidth = $this->contentWidth();
        $colWidths = [];
        foreach ($columns as $col) {
            $colWidths[] = ($contentWidth * max(1.0, (float) ($col['width'] ?? 10))) / $totalWeight;
        }

        $drawHeader = function () use ($columns, $colWidths, $heading, $contentWidth): void {
            if ($heading !== null && $heading !== '') {
                $this->ensureSpace(34.0);
                $this->setFillColor(...$this->theme['primary']);
                $this->drawText(strtoupper($heading), $this->baseFontSize - 0.4, true, self::MARGIN_X, $this->cursorY - 9.0);
                $this->cursorY -= 13.0;
            }

            $hdrHeight = 16.0;
            $this->ensureSpace($hdrHeight + 14.0);
            $this->setFillColor(...$this->theme['primary']);
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", self::MARGIN_X, $this->cursorY - $hdrHeight, $contentWidth, $hdrHeight);

            $cx = self::MARGIN_X;
            $this->setFillColor(1.0, 1.0, 1.0);
            foreach ($columns as $idx => $col) {
                $w = $colWidths[$idx];
                $align = (string) ($col['align'] ?? 'left');
                $label = (string) ($col['label'] ?? '');
                if ($align === 'right') {
                    $this->drawRightAlignedText($label, $this->tableFontSize, true, $cx + $w - 4.0, $this->cursorY - 11.2);
                } else {
                    $this->drawText($label, $this->tableFontSize, true, $cx + 4.0, $this->cursorY - 11.2);
                }
                $cx += $w;
            }

            $this->cursorY -= $hdrHeight;
        };

        $drawHeader();

        if ($rows === []) {
            $this->ensureSpace(16.0);
            $this->setStrokeColor(...$this->theme['border']);
            $this->currentStream .= sprintf("%.2F %.2F %.2F 16.00 re S\n", self::MARGIN_X, $this->cursorY - 16.0, $contentWidth);
            $this->setFillColor(0.45, 0.48, 0.53);
            $this->drawText('No line items recorded.', $this->tableFontSize, false, self::MARGIN_X + 6.0, $this->cursorY - 11.0);
            $this->cursorY -= 22.0;

            return;
        }

        foreach ($rows as $rowIdx => $row) {
            if (! is_array($row)) {
                continue;
            }
            $wrappedCells = [];
            $maxLines = 1;
            foreach ($columns as $cIdx => $col) {
                $rawCell = (string) ($row[$cIdx] ?? '');
                $w = max(16.0, $colWidths[$cIdx] - 8.0);
                $lines = $this->regularFont->wrapText($rawCell, $this->tableFontSize, $w);
                $wrappedCells[] = $lines;
                $maxLines = max($maxLines, count($lines));
            }
            $cellLineStep = $this->theme['compact'] ? 9.0 : 9.8;
            $rowHeight = 6.0 + ($maxLines * $cellLineStep);

            $this->ensureSpace($rowHeight + 2.0, function () use ($document, $section, $drawHeader): void {
                $this->drawContinuationBanner($document, $section);
                $drawHeader();
            });

            if ($rowIdx % 2 === 1) {
                $this->setFillColor(0.98, 0.99, 0.99);
            } else {
                $this->setFillColor(1.0, 1.0, 1.0);
            }
            $this->setStrokeColor(...$this->theme['border']);
            $this->currentStream .= "0.4 w\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re B\n", self::MARGIN_X, $this->cursorY - $rowHeight, $contentWidth, $rowHeight);

            $cx = self::MARGIN_X;
            $this->setFillColor(0.11, 0.13, 0.16);
            foreach ($columns as $cIdx => $col) {
                $w = $colWidths[$cIdx];
                $align = (string) ($col['align'] ?? 'left');
                $ly = $this->cursorY - 10.5;
                foreach ($wrappedCells[$cIdx] as $cellLine) {
                    if ($align === 'right') {
                        $this->drawRightAlignedText($cellLine, $this->tableFontSize, false, $cx + $w - 4.0, $ly);
                    } else {
                        $this->drawText($cellLine, $this->tableFontSize, false, $cx + 4.0, $ly);
                    }
                    $ly -= $cellLineStep;
                }
                if ($cIdx > 0) {
                    $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $cx, $this->cursorY, $cx, $this->cursorY - $rowHeight);
                }
                $cx += $w;
            }

            $this->cursorY -= $rowHeight;
        }

        $this->cursorY -= 8.0;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $section
     */
    private function drawContinuationBanner(array $document, array $section): void
    {
        $title = (string) ($document['title'] ?? 'DOCUMENT');
        $num = (string) ($document['document_number'] ?? '');
        $copy = isset($section['copy_label']) && is_string($section['copy_label']) ? ' ['.$section['copy_label'].']' : '';
        $this->setFillColor(...$this->theme['primary']);
        $this->drawText("{$title} {$num}{$copy} — Continued", $this->baseFontSize, true, self::MARGIN_X, $this->cursorY - 10.0);
        $this->cursorY -= 16.0;
    }

    /**
     * @param  list<array{label: string, value: string, bold?: bool}>  $summaryRows
     */
    private function drawSummaryBlock(array $summaryRows, ?string $amountInWords): void
    {
        $contentWidth = $this->contentWidth();
        $leftW = $amountInWords !== null ? $contentWidth * 0.56 : 0.0;
        $rightW = $amountInWords !== null ? ($contentWidth - $leftW - 8.0) : $contentWidth * 0.44;
        $rightX = self::MARGIN_X + $contentWidth - $rightW;

        $summaryH = max(24.0, count($summaryRows) * 14.0 + 8.0);
        $wordLines = $amountInWords !== null ? $this->regularFont->wrapText($amountInWords, $this->baseFontSize - 0.2, max(80.0, $leftW - 12.0)) : [];
        $wordsH = $amountInWords !== null ? max(28.0, count($wordLines) * $this->lineHeight + 18.0) : 0.0;
        $blockH = max($summaryH, $wordsH);

        $this->ensureSpace($blockH + 8.0);
        $topY = $this->cursorY;

        if ($amountInWords !== null) {
            $this->setFillColor(...$this->theme['soft']);
            $this->setStrokeColor(...$this->theme['border']);
            $this->currentStream .= "0.6 w\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re B\n", self::MARGIN_X, $topY - $blockH, $leftW, $blockH);
            $this->setFillColor(...$this->theme['primary']);
            $this->drawText('AMOUNT IN WORDS', $this->baseFontSize - 1.2, true, self::MARGIN_X + 6.0, $topY - 11.0);
            $wy = $topY - 23.0;
            $this->setFillColor(0.10, 0.12, 0.16);
            foreach ($wordLines as $line) {
                $this->drawText($line, $this->baseFontSize - 0.1, true, self::MARGIN_X + 6.0, $wy);
                $wy -= $this->lineHeight;
            }
        }

        if ($summaryRows !== []) {
            $this->setFillColor(1.0, 1.0, 1.0);
            $this->setStrokeColor(...$this->theme['border']);
            $this->currentStream .= "0.6 w\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re B\n", $rightX, $topY - $blockH, $rightW, $blockH);

            $sy = $topY - 13.0;
            foreach ($summaryRows as $idx => $sRow) {
                $bold = (bool) ($sRow['bold'] ?? false);
                if ($bold) {
                    $this->setFillColor(...$this->theme['soft']);
                    $this->currentStream .= sprintf("%.2F %.2F %.2F 13.50 re f\n", $rightX + 1.0, $sy - 3.5, $rightW - 2.0);
                    $this->setFillColor(...$this->theme['primary']);
                } else {
                    $this->setFillColor(0.15, 0.17, 0.21);
                }
                $this->drawText((string) $sRow['label'], $this->baseFontSize - 0.2, $bold, $rightX + 6.0, $sy);
                $this->drawRightAlignedText((string) $sRow['value'], $this->baseFontSize - 0.2, $bold, $rightX + $rightW - 6.0, $sy);
                if ($idx < count($summaryRows) - 1) {
                    $this->setStrokeColor(0.90, 0.91, 0.93);
                    $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $rightX, $sy - 3.8, $rightX + $rightW, $sy - 3.8);
                }
                $sy -= 14.0;
            }
        }

        $this->cursorY = $topY - $blockH - 8.0;
    }

    /**
     * @param  list<string>  $bankDetails
     * @param  list<string>  $notes
     * @param  array<string, mixed>  $company
     */
    private function drawFooterAndSignatures(
        array $bankDetails,
        array $notes,
        array $company,
        string $footerLeft,
        string $footerRight,
    ): void {
        $contentWidth = $this->contentWidth();
        $leftLines = [];
        if ($bankDetails !== []) {
            $leftLines[] = ['text' => 'BANK DETAILS', 'bold' => true];
            foreach ($bankDetails as $bLine) {
                foreach ($this->regularFont->wrapText($bLine, $this->baseFontSize - 0.6, $contentWidth * 0.56) as $wrapped) {
                    $leftLines[] = ['text' => $wrapped, 'bold' => false];
                }
            }
        }
        if ($notes !== []) {
            $leftLines[] = ['text' => 'TERMS & REMARKS', 'bold' => true];
            foreach ($notes as $nLine) {
                foreach ($this->regularFont->wrapText($nLine, $this->baseFontSize - 0.6, $contentWidth * 0.56) as $wrapped) {
                    $leftLines[] = ['text' => $wrapped, 'bold' => false];
                }
            }
        }
        $leftLines[] = ['text' => $footerLeft, 'bold' => false];

        $leftH = count($leftLines) * 10.5 + 14.0;
        $sigBlockH = $this->sigAlias !== null ? ($this->sigHeightPt + 32.0) : 52.0;
        $needed = max($leftH, $sigBlockH);
        $this->ensureSpace($needed + 6.0);

        $topY = $this->cursorY;
        $this->setStrokeColor(...$this->theme['border']);
        $this->currentStream .= "0.6 w\n";
        $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", self::MARGIN_X, $topY - $needed, $contentWidth, $needed);

        $ly = $topY - 12.0;
        foreach ($leftLines as $line) {
            $this->setFillColor($line['bold'] ? $this->theme['primary'][0] : 0.25, $line['bold'] ? $this->theme['primary'][1] : 0.27, $line['bold'] ? $this->theme['primary'][2] : 0.32);
            $this->drawText($line['text'], $this->baseFontSize - 0.6, $line['bold'], self::MARGIN_X + 6.0, $ly);
            $ly -= 10.5;
        }

        if ($this->sigAlias !== null) {
            $sigX = self::MARGIN_X + $contentWidth - $this->sigWidthPt - 10.0;
            $sigY = $topY - $needed + 18.0;
            $this->currentStream .= sprintf(
                "q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n",
                $this->sigWidthPt,
                $this->sigHeightPt,
                $sigX,
                $sigY,
                $this->sigAlias,
            );
        }

        $this->setFillColor(...$this->theme['primary']);
        $this->drawRightAlignedText($footerRight, $this->baseFontSize - 0.4, true, self::MARGIN_X + $contentWidth - 8.0, $topY - 12.0);
        $this->setFillColor(0.38, 0.42, 0.48);
        $this->drawRightAlignedText('Authorised Signatory', $this->baseFontSize - 0.8, false, self::MARGIN_X + $contentWidth - 8.0, $topY - $needed + 8.0);

        $this->cursorY = $topY - $needed - 6.0;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function stampPageFooters(array $document): void
    {
        $total = count($this->pages);
        $templateName = (string) ($document['template_name'] ?? 'Standard');
        $templateKey = (string) ($document['template_key'] ?? 'standard');
        $resolution = (string) ($document['resolution'] ?? 'system_default');
        $paper = (string) ($document['paper_size'] ?? 'A4');
        $orientation = (string) ($document['orientation'] ?? 'portrait');

        $updatedPages = [];
        foreach ($this->pages as $idx => $stream) {
            $pageNo = $idx + 1;
            $saved = $this->currentStream;
            $this->currentStream = $stream;
            $this->setStrokeColor(0.84, 0.86, 0.89);
            $this->currentStream .= "0.5 w\n";
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", self::MARGIN_X, 24.0, self::MARGIN_X + $this->contentWidth(), 24.0);
            $this->setFillColor(0.45, 0.48, 0.53);
            $this->drawText(
                "Template: {$templateName} [{$templateKey}] ({$resolution}) · {$paper} {$orientation}",
                7.0,
                false,
                self::MARGIN_X,
                14.0,
            );
            $this->drawRightAlignedText(
                "Page {$pageNo} of {$total} · TruckBill Nexus",
                7.0,
                false,
                self::MARGIN_X + $this->contentWidth(),
                14.0,
            );
            $updatedPages[] = $this->currentStream;
            $this->currentStream = $saved;
        }
        $this->pages = $updatedPages;
    }

    private function assemblePdfBytes(): string
    {
        /** @var array<int, string> $objects */
        $objects = [];
        $nextId = 1;

        $alloc = static function () use (&$nextId): int {
            return $nextId++;
        };

        $catalogId = $alloc(); // 1
        $pagesId = $alloc();   // 2

        // Fonts: Regular (/F1) and Bold (/F2)
        $f1Ids = $this->addTrueTypeFontObjects($this->regularFont, $objects, $alloc);
        $f2Ids = $this->addTrueTypeFontObjects($this->boldFont, $objects, $alloc);

        $imageObjIds = [];
        foreach ($this->images as $alias => $img) {
            $imgId = $alloc();
            $objects[$imgId] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /Length %d >>\nstream\n%s\nendstream",
                $img['width'],
                $img['height'],
                strlen($img['rgbCompressed']),
                $img['rgbCompressed'],
            );
            $imageObjIds[$alias] = $imgId;
        }

        $xobjDict = '';
        if ($imageObjIds !== []) {
            $pairs = [];
            foreach ($imageObjIds as $alias => $id) {
                $pairs[] = "/{$alias} {$id} 0 R";
            }
            $xobjDict = ' /XObject << '.implode(' ', $pairs).' >>';
        }

        $resources = "<< /Font << /F1 {$f1Ids['type0']} 0 R /F2 {$f2Ids['type0']} 0 R >>{$xobjDict} >>";
        $pageIds = [];
        foreach ($this->pages as $pageStream) {
            $compressedStream = gzcompress($pageStream, 6);
            if (! is_string($compressedStream)) {
                $compressedStream = $pageStream;
                $filter = '';
            } else {
                $filter = ' /Filter /FlateDecode';
            }

            $contentId = $alloc();
            $objects[$contentId] = '<< /Length '.strlen($compressedStream).$filter." >>\nstream\n{$compressedStream}\nendstream";

            $pageId = $alloc();
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>',
                $pagesId,
                $this->pageWidth,
                $this->pageHeight,
                $resources,
                $contentId,
            );
            $pageIds[] = $pageId;
        }

        $kidsRefs = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageIds));
        $objects[$catalogId] = "<< /Type /Catalog /Pages {$pagesId} 0 R >>";
        $objects[$pagesId] = "<< /Type /Pages /Kids [{$kidsRefs}] /Count ".count($pageIds).' >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root {$catalogId} 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * @param  array<int, string>  $objects
     * @param  callable(): int  $alloc
     * @return array{type0: int}
     */
    private function addTrueTypeFontObjects(TrueTypeUnicodeFont $font, array &$objects, callable $alloc): array
    {
        $type0Id = $alloc();
        $cidFontId = $alloc();
        $descId = $alloc();
        $fontFileId = $alloc();
        $toUnicodeId = $alloc();

        $compressedTtf = $font->compressedBytes();
        $objects[$fontFileId] = sprintf(
            "<< /Length %d /Length1 %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
            strlen($compressedTtf),
            $font->rawLength(),
            $compressedTtf,
        );

        $bbox = $font->bbox();
        $ps = $font->postScriptName();
        $objects[$descId] = sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%d %d %d %d] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 %d 0 R >>',
            $ps,
            $bbox[0],
            $bbox[1],
            $bbox[2],
            $bbox[3],
            $font->ascender(),
            $font->descender(),
            max(600, $font->ascender()),
            $fontFileId,
        );

        $widths = $font->buildPdfWidthsArray();
        $objects[$cidFontId] = sprintf(
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW 500 /W %s /CIDToGIDMap /Identity >>',
            $ps,
            $descId,
            $widths,
        );

        $cmapRaw = $font->buildToUnicodeCmap();
        $cmapCompressed = gzcompress($cmapRaw, 6);
        if (is_string($cmapCompressed)) {
            $objects[$toUnicodeId] = sprintf(
                "<< /Length %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
                strlen($cmapCompressed),
                $cmapCompressed,
            );
        } else {
            $objects[$toUnicodeId] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($cmapRaw), $cmapRaw);
        }

        $objects[$type0Id] = sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $ps,
            $cidFontId,
            $toUnicodeId,
        );

        return ['type0' => $type0Id];
    }

    /**
     * @param  array<string, mixed>  $company
     */
    private function prepareCompanyImages(array $company): void
    {
        if (isset($company['logo_bytes']) && is_string($company['logo_bytes']) && $company['logo_bytes'] !== '') {
            $decoded = $this->decodeRgbImage($company['logo_bytes'], maxWidthPt: 86.0, maxHeightPt: 38.0);
            if ($decoded !== null) {
                $this->logoAlias = 'Im1';
                $this->logoWidthPt = $decoded['widthPt'];
                $this->logoHeightPt = $decoded['heightPt'];
                $this->images['Im1'] = [
                    'width' => $decoded['width'],
                    'height' => $decoded['height'],
                    'rgbCompressed' => $decoded['rgbCompressed'],
                ];
            }
        }

        if (isset($company['signature_bytes']) && is_string($company['signature_bytes']) && $company['signature_bytes'] !== '') {
            $decoded = $this->decodeRgbImage($company['signature_bytes'], maxWidthPt: 95.0, maxHeightPt: 34.0);
            if ($decoded !== null) {
                $this->sigAlias = 'Im2';
                $this->sigWidthPt = $decoded['widthPt'];
                $this->sigHeightPt = $decoded['heightPt'];
                $this->images['Im2'] = [
                    'width' => $decoded['width'],
                    'height' => $decoded['height'],
                    'rgbCompressed' => $decoded['rgbCompressed'],
                ];
            }
        }
    }

    /**
     * @return array{width: int, height: int, widthPt: float, heightPt: float, rgbCompressed: string}|null
     */
    private function decodeRgbImage(string $bytes, float $maxWidthPt, float $maxHeightPt): ?array
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);

        // Composite onto pure white canvas so transparent PNG logos render cleanly without black background.
        $canvas = imagecreatetruecolor($w, $h);
        if ($canvas === false) {
            return null;
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        if ($white !== false) {
            imagefill($canvas, 0, 0, $white);
        }
        imagealphablending($canvas, true);
        imagecopy($canvas, $src, 0, 0, 0, 0, $w, $h);

        $rgb = '';
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $color = imagecolorat($canvas, $x, $y);
                $rgb .= chr(($color >> 16) & 0xFF).chr(($color >> 8) & 0xFF).chr($color & 0xFF);
            }
        }

        $compressed = gzcompress($rgb, 6);
        if (! is_string($compressed)) {
            return null;
        }

        $scale = min($maxWidthPt / $w, $maxHeightPt / $h);
        $widthPt = max(12.0, $w * $scale);
        $heightPt = max(10.0, $h * $scale);

        return [
            'width' => $w,
            'height' => $h,
            'widthPt' => $widthPt,
            'heightPt' => $heightPt,
            'rgbCompressed' => $compressed,
        ];
    }

    private function drawText(string $text, float $size, bool $bold, float $x, float $y): void
    {
        if ($text === '') {
            return;
        }
        $font = $bold ? $this->boldFont : $this->regularFont;
        $fontKey = $bold ? '/F2' : '/F1';
        $hex = $font->encodePdfHex($text);
        $this->currentStream .= sprintf("BT\n%s %.2F Tf\n%.2F %.2F Td\n%s Tj\nET\n", $fontKey, $size, $x, $y, $hex);
    }

    private function drawRightAlignedText(string $text, float $size, bool $bold, float $rightX, float $y): void
    {
        if ($text === '') {
            return;
        }
        $font = $bold ? $this->boldFont : $this->regularFont;
        $width = $font->measureWidth($text, $size);
        $this->drawText($text, $size, $bold, max(self::MARGIN_X, $rightX - $width), $y);
    }

    private function drawCenteredText(string $text, float $size, bool $bold, float $centerX, float $y): void
    {
        if ($text === '') {
            return;
        }
        $font = $bold ? $this->boldFont : $this->regularFont;
        $width = $font->measureWidth($text, $size);
        $this->drawText($text, $size, $bold, max(self::MARGIN_X, $centerX - ($width / 2.0)), $y);
    }

    private function setFillColor(float $r, float $g, float $b): void
    {
        $this->currentStream .= sprintf("%.3F %.3F %.3F rg\n", $r, $g, $b);
    }

    private function setStrokeColor(float $r, float $g, float $b): void
    {
        $this->currentStream .= sprintf("%.3F %.3F %.3F RG\n", $r, $g, $b);
    }

    private function contentWidth(): float
    {
        return $this->pageWidth - (self::MARGIN_X * 2.0);
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function resolvePageDimensions(string $paperSize, string $orientation): array
    {
        [$w, $h] = match (strtoupper($paperSize)) {
            'A5' => [419.53, 595.28],
            default => [595.28, 841.89],
        };

        return strtolower($orientation) === 'landscape' ? [$h, $w] : [$w, $h];
    }

    /**
     * @return array{primary: array{float, float, float}, soft: array{float, float, float}, border: array{float, float, float}, solidHeader: bool, compact: bool}
     */
    private function resolveTheme(?string $variant, ?string $templateKey): array
    {
        $key = $variant ?? $templateKey ?? 'standard';

        return match ($key) {
            'legacy_modern_a', 'legacy_modern' => [
                'primary' => [0.11, 0.55, 0.35],
                'soft' => [0.92, 0.97, 0.94],
                'border' => [0.68, 0.84, 0.76],
                'solidHeader' => true,
                'compact' => false,
            ],
            'legacy_modern_c' => [
                'primary' => [0.06, 0.25, 0.42],
                'soft' => [0.93, 0.96, 0.99],
                'border' => [0.22, 0.32, 0.44],
                'solidHeader' => false,
                'compact' => false,
            ],
            'legacy_partload', 'partload', 'manifest', 'truck' => [
                'primary' => [0.05, 0.38, 0.56],
                'soft' => [0.93, 0.97, 0.99],
                'border' => [0.66, 0.80, 0.88],
                'solidHeader' => true,
                'compact' => false,
            ],
            'ownfleet_bilty', 'ownfleet_modern' => [
                'primary' => [0.12, 0.23, 0.54],
                'soft' => [0.93, 0.95, 0.99],
                'border' => [0.12, 0.23, 0.54],
                'solidHeader' => true,
                'compact' => false,
            ],
            'broker_classic', 'broker_challan_hindi', 'broker_challan_english' => [
                'primary' => [0.10, 0.10, 0.10],
                'soft' => [0.96, 0.96, 0.96],
                'border' => [0.15, 0.15, 0.15],
                'solidHeader' => false,
                'compact' => false,
            ],
            'pod' => [
                'primary' => [0.08, 0.45, 0.55],
                'soft' => [0.92, 0.98, 0.99],
                'border' => [0.14, 0.55, 0.65],
                'solidHeader' => true,
                'compact' => false,
            ],
            'legacy_compact', 'compact', 'print_compact' => [
                'primary' => [0.18, 0.22, 0.28],
                'soft' => [0.95, 0.96, 0.97],
                'border' => [0.76, 0.78, 0.82],
                'solidHeader' => false,
                'compact' => true,
            ],
            default => [
                'primary' => [0.14, 0.42, 0.31],
                'soft' => [0.94, 0.97, 0.95],
                'border' => [0.76, 0.82, 0.79],
                'solidHeader' => false,
                'compact' => false,
            ],
        };
    }
}
