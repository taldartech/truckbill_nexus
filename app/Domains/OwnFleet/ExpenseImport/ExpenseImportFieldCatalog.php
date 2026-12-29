<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;

final class ExpenseImportFieldCatalog
{
    /**
     * Fields a statement can supply. `template` is false for columns only read from provider statements.
     *
     * @return list<array{key: string, label: string, required: bool, template: bool}>
     */
    public function fields(ExpenseImportKind $kind): array
    {
        $common = [
            ['key' => 'transaction_date', 'label' => 'Date & Time', 'required' => true, 'template' => true],
            ['key' => 'transaction_time', 'label' => 'Time', 'required' => false, 'template' => false],
            ['key' => 'vehicle', 'label' => 'Vehicle Number', 'required' => true, 'template' => true],
        ];

        if ($kind === ExpenseImportKind::Fuel) {
            return [
                ...$common,
                ['key' => 'litres', 'label' => 'Litres', 'required' => false, 'template' => true],
                ['key' => 'rate', 'label' => 'Rate', 'required' => false, 'template' => true],
                ['key' => 'amount', 'label' => 'Amount', 'required' => false, 'template' => true],
                ['key' => 'reference', 'label' => 'Transaction ID', 'required' => false, 'template' => true],
                ['key' => 'location', 'label' => 'Fuel Station', 'required' => false, 'template' => true],
                ['key' => 'vendor_due', 'label' => 'Vendor Due', 'required' => false, 'template' => true],
            ];
        }

        return [
            ...$common,
            ['key' => 'amount', 'label' => 'Amount', 'required' => true, 'template' => true],
            ['key' => 'reference', 'label' => 'Transaction ID', 'required' => false, 'template' => true],
            ['key' => 'location', 'label' => 'Toll Plaza', 'required' => false, 'template' => true],
        ];
    }

    /**
     * Normalized header aliases in priority order.
     *
     * @return array<string, list<string>>
     */
    public function aliases(ExpenseImportKind $kind): array
    {
        $aliases = [
            'transaction_date' => [
                'transactiondatetime', 'txndatetime', 'transactiondateandtime', 'txndateandtime',
                'datetime', 'dateandtime', 'transactiondate', 'txndate', 'transdate', 'trndate',
                'date', 'timestamp', 'transactiontimestamp', 'txndt', 'trandate', 'saledate',
                'expensedate', 'billdate', 'transactiondt', 'valuedate', 'postingdate',
            ],
            'transaction_time' => ['transactiontime', 'txntime', 'transtime', 'trntime', 'time'],
            'vehicle' => [
                'vehiclenumber', 'vehicleno', 'vehicleregistrationnumber', 'vehicleregistrationno',
                'vehicleregno', 'vehicleregnumber', 'vrn', 'registrationnumber', 'registrationno',
                'regno', 'regnumber', 'trucknumber', 'truckno', 'licenceplateno', 'licenseplateno',
                'licenseplate', 'licenceplate', 'vehiclenum', 'vehicle', 'truck', 'cardname', 'nameoncard',
            ],
            'reference' => [
                'uniquetransactionid', 'transactionid', 'txnid', 'transactionreferenceid',
                'transactionreference', 'transactionrefno', 'transactionref', 'transactionno',
                'transactionnumber', 'txnno', 'txnnumber', 'txnrefno', 'transid', 'trnid',
                'referenceid', 'referenceno', 'referencenumber', 'refno', 'refid', 'reference',
                'rrn', 'utr', 'billno', 'billnumber', 'slipno', 'receiptno',
            ],
        ];

        if ($kind === ExpenseImportKind::Fuel) {
            return [
                ...$aliases,
                'litres' => [
                    'litres', 'liters', 'litre', 'liter', 'ltrs', 'ltr', 'quantity', 'qty',
                    'volume', 'fuelqty', 'fuelquantity', 'productqty', 'productquantity', 'dieselqty',
                ],
                'rate' => [
                    'rateperlitre', 'rateperliter', 'priceperlitre', 'priceperliter', 'priceperunit',
                    'unitprice', 'rate', 'rsp', 'ppu', 'price', 'unitrate', 'fuelrate', 'dieselrate',
                ],
                'amount' => [
                    'transactionamount', 'txnamount', 'transamount', 'totalamount', 'netamount',
                    'saleamount', 'salesamount', 'amount', 'amt', 'txnamt', 'debitamount', 'debit',
                    'value', 'total',
                ],
                'location' => [
                    'fuelstation', 'fuelstationname', 'retailoutletname', 'retailoutlet', 'roname',
                    'merchantname', 'merchant', 'outletname', 'outlet', 'pumpname', 'pump',
                    'dealername', 'dealer', 'stationname', 'station', 'vendorname', 'vendor',
                    'location', 'remarks',
                ],
                'vendor_due' => ['vendordue', 'pumpdue', 'duetovendor', 'creditpayable', 'oncredit'],
            ];
        }

        return [
            ...$aliases,
            'amount' => [
                'debitamount', 'debit', 'amountdr', 'dramount', 'tollamount', 'tollfare', 'tollfee',
                'tollcharges', 'transactionamount', 'txnamount', 'transamount', 'amount', 'amt',
                'txnamt', 'fare', 'withdrawal', 'withdrawalamount', 'deduction',
            ],
            'location' => [
                'tollplazaname', 'plazaname', 'tollplaza', 'plaza', 'tollname', 'toll',
                'transactiondescription', 'txndescription', 'description', 'narration',
                'particulars', 'location', 'remarks',
            ],
        ];
    }

    /**
     * Provider columns used only to skip recharges, refunds and failed transactions.
     *
     * @return array<string, list<string>>
     */
    public function filterAliases(): array
    {
        return [
            'credit' => ['creditamount', 'credit', 'amountcr', 'cramount', 'deposit', 'depositamount'],
            'direction' => ['drcr', 'crdr', 'debitcredit', 'creditdebit', 'transactiontype', 'txntype', 'transtype', 'type', 'activity'],
            'status' => ['transactionstatus', 'txnstatus', 'status'],
        ];
    }
}
