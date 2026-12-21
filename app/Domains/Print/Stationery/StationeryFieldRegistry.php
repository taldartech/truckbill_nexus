<?php

declare(strict_types=1);

namespace App\Domains\Print\Stationery;

use App\Domains\Print\Enums\PrintDocumentType;
use InvalidArgumentException;

/**
 * Allow-listed printable fields for stationery layouts.
 * Templates may only reference keys returned here — never raw DB columns.
 */
final class StationeryFieldRegistry
{
    /**
     * @return array<string, array{label: string, group: string, value_type: string, unit?: string}>
     */
    public function fieldsFor(string $documentType): array
    {
        return match ($documentType) {
            PrintDocumentType::PartloadBilty->value,
            PrintDocumentType::Bilty->value => $this->partloadBiltyFields(),
            default => throw new InvalidArgumentException("Stationery layouts are not certified for [{$documentType}] yet."),
        };
    }

    /**
     * @return list<string>
     */
    public function allowedKeys(string $documentType): array
    {
        return array_keys($this->fieldsFor($documentType));
    }

    public function isAllowed(string $documentType, string $fieldKey): bool
    {
        return array_key_exists($fieldKey, $this->fieldsFor($documentType));
    }

    /**
     * @return array<string, array{label: string, group: string, value_type: string, unit?: string}>
     */
    private function partloadBiltyFields(): array
    {
        return [
            'gr_number' => ['label' => 'Bilty / GR Number', 'group' => 'document', 'value_type' => 'string'],
            'bilty_date' => ['label' => 'Bilty Date', 'group' => 'document', 'value_type' => 'date'],
            'payment_type' => ['label' => 'Payment Type', 'group' => 'document', 'value_type' => 'string'],
            'from_station' => ['label' => 'From Station', 'group' => 'route', 'value_type' => 'string'],
            'to_station' => ['label' => 'To Station', 'group' => 'route', 'value_type' => 'string'],
            'delivery_at' => ['label' => 'Delivery At', 'group' => 'route', 'value_type' => 'string'],
            'consignor_name' => ['label' => 'Consignor Name', 'group' => 'party', 'value_type' => 'string'],
            'consignor_address' => ['label' => 'Consignor Address', 'group' => 'party', 'value_type' => 'string'],
            'consignor_gstin' => ['label' => 'Consignor GSTIN', 'group' => 'party', 'value_type' => 'string'],
            'consignee_name' => ['label' => 'Consignee Name', 'group' => 'party', 'value_type' => 'string'],
            'consignee_address' => ['label' => 'Consignee Address', 'group' => 'party', 'value_type' => 'string'],
            'consignee_gstin' => ['label' => 'Consignee GSTIN', 'group' => 'party', 'value_type' => 'string'],
            'goods_name' => ['label' => 'Goods Name', 'group' => 'goods', 'value_type' => 'string'],
            'packing' => ['label' => 'Packing', 'group' => 'goods', 'value_type' => 'string'],
            'packages' => ['label' => 'Number of Packages / Nags', 'group' => 'goods', 'value_type' => 'number'],
            'actual_weight_kg' => ['label' => 'Actual Weight (KG)', 'group' => 'goods', 'value_type' => 'number', 'unit' => 'kg'],
            'charged_weight_kg' => ['label' => 'Charged Weight (KG)', 'group' => 'goods', 'value_type' => 'number', 'unit' => 'kg'],
            'freight_type' => ['label' => 'Freight Type', 'group' => 'goods', 'value_type' => 'string'],
            'freight_rate' => ['label' => 'Freight Rate', 'group' => 'goods', 'value_type' => 'money'],
            'line_freight' => ['label' => 'Goods Freight', 'group' => 'goods', 'value_type' => 'money'],
            'goods_description' => ['label' => 'Description of Goods', 'group' => 'goods', 'value_type' => 'string'],
            'hsn_code' => ['label' => 'HSN Code', 'group' => 'goods', 'value_type' => 'string'],
            'total_freight' => ['label' => 'Total Freight', 'group' => 'charges', 'value_type' => 'money'],
            'bilty_charge' => ['label' => 'Bilty Charge', 'group' => 'charges', 'value_type' => 'money'],
            'surcharge' => ['label' => 'Surcharge', 'group' => 'charges', 'value_type' => 'money'],
            'handling_charge' => ['label' => 'Handling Charge', 'group' => 'charges', 'value_type' => 'money'],
            'cartage' => ['label' => 'Cartage', 'group' => 'charges', 'value_type' => 'money'],
            'door_delivery' => ['label' => 'Risk / Door Delivery', 'group' => 'charges', 'value_type' => 'money'],
            'addon_charges' => ['label' => 'Addon Charges', 'group' => 'charges', 'value_type' => 'money'],
            'gst_amount' => ['label' => 'GST Amount', 'group' => 'charges', 'value_type' => 'money'],
            'gst_payable_by' => ['label' => 'GST Liability By', 'group' => 'charges', 'value_type' => 'string'],
            'gst_payable_by_declaration' => ['label' => 'GST Payable By', 'group' => 'charges', 'value_type' => 'string'],
            'sub_total' => ['label' => 'Sub Total', 'group' => 'charges', 'value_type' => 'money'],
            'advance_received' => ['label' => 'Advance Received', 'group' => 'charges', 'value_type' => 'money'],
            'total_amount' => ['label' => 'Total Amount', 'group' => 'charges', 'value_type' => 'money'],
            'charge_particular' => ['label' => 'Charge Particular', 'group' => 'charges', 'value_type' => 'string'],
            'charge_amount' => ['label' => 'Charge Amount', 'group' => 'charges', 'value_type' => 'money'],
            'private_marka' => ['label' => 'Private Marka', 'group' => 'additional', 'value_type' => 'string'],
            'declared_value' => ['label' => 'Declared Value', 'group' => 'additional', 'value_type' => 'money'],
            'invoice_number' => ['label' => 'Invoice Number', 'group' => 'additional', 'value_type' => 'string'],
            'seal_number' => ['label' => 'Seal Number', 'group' => 'additional', 'value_type' => 'string'],
            'eway_bill_numbers' => ['label' => 'E-Way Bill Numbers', 'group' => 'additional', 'value_type' => 'string'],
            'total_packages' => ['label' => 'Total Packages', 'group' => 'additional', 'value_type' => 'number'],
            'total_actual_weight_kg' => ['label' => 'Total Actual Weight (KG)', 'group' => 'additional', 'value_type' => 'number', 'unit' => 'kg'],
            'total_charged_weight_kg' => ['label' => 'Total Charged Weight (KG)', 'group' => 'additional', 'value_type' => 'number', 'unit' => 'kg'],
            'amount_in_words' => ['label' => 'Amount in Words', 'group' => 'additional', 'value_type' => 'string'],
        ];
    }
}
