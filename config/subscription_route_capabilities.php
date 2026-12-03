<?php

declare(strict_types=1);

/**
 * Authoritative named-route → capability map for Branch Panel operations.
 * Keep in sync with routes/web.php middleware groups (source of truth for HTTP).
 *
 * @return array<string, string>
 */
return [
    'exempt' => [
        'branch.dashboard',
        'branch.settings',
        'branch.company.logo',
        'branch.company.signature',
        'branch.masters.index',
    ],
    'routes' => [
        'branch.enquiries.index' => 'enquiries',
        'branch.lorry-receipts.index' => 'lr.unified',
        'branch.broker.lorry-hires.index' => 'broker.lorry_hire',
        'branch.broker.vouchers.index' => 'broker.vouchers',
        'branch.broker.reports.index' => 'broker.lr',
        'branch.broker.invoices.index' => 'broker.invoices',
        'branch.partload.bilties.index' => 'partload.lr',
        'branch.partload.challans.index' => 'partload.challans',
        'branch.partload.invoices.index' => 'partload.invoices',
        'branch.trips.index' => 'ownfleet.trips',
        'branch.trip-invoices.index' => 'ownfleet.invoices',
        'branch.invoices.index' => 'customer_invoices',
        'branch.payments.index' => 'customer_payments',
        'branch.accounting.workspace' => 'accounting',
        'branch.parties.index' => 'masters.parties',
        'branch.vehicles.index' => 'masters.vehicles',
        'branch.vehicle-drivers.index' => 'ownfleet.vehicle_drivers',
    ],
];
