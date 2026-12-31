<?php

declare(strict_types=1);

/**
 * Authoritative named-route → capability map for Branch Panel operations.
 * Keep in sync with routes/web.php middleware groups (source of truth for HTTP).
 * Sample is representative of each capability group, not every CRUD verb.
 *
 * @return array{exempt: list<string>, routes: array<string, string>}
 */
return [
    'exempt' => [
        'branch.dashboard',
        'branch.settings',
        'branch.company.logo',
        'branch.company.signature',
        'branch.masters.index',
        'branch.communications.consent',
    ],
    'routes' => [
        // Shared operational
        'branch.enquiries.index' => 'enquiries',
        'branch.lorry-receipts.index' => 'lr.unified',
        'branch.lorry-receipts.print' => 'lr.unified',
        'branch.invoices.index' => 'customer_invoices',
        'branch.ftl-invoices.create' => 'customer_invoices',
        'branch.payments.index' => 'customer_payments',

        // Broker
        'branch.broker.lorry-hires.index' => 'broker.lorry_hire',
        'branch.broker.lorry-hires.print' => 'broker.lorry_hire',
        'branch.broker.vouchers.index' => 'broker.vouchers',
        'branch.broker.vouchers.print' => 'broker.vouchers',
        'branch.broker.deliveries.index' => 'broker.deliveries',
        'branch.broker.deliveries.memo' => 'broker.deliveries',
        'branch.broker.reports.index' => 'broker.lr',
        'branch.broker.reports.export' => 'broker.lr',
        'branch.broker.invoices.index' => 'broker.invoices',
        'branch.broker.invoices.print' => 'broker.invoices',
        'branch.broker.daily-payments.index' => 'broker.daily_payments',
        'branch.broker.transporter-balances.index' => 'broker.book_balance',
        'branch.broker.linked-bilties.index' => 'broker.linked_bilties',

        // OwnFleet
        'branch.trips.index' => 'ownfleet.trips',
        'branch.trips.driver-settlement.print' => 'ownfleet.trips',
        'branch.vehicle-drivers.index' => 'ownfleet.vehicle_drivers',
        'branch.trips.expenses' => 'ownfleet.trip_expenses',
        'branch.expense-imports.index' => 'ownfleet.trip_expenses',
        'branch.general-expenses.index' => 'ownfleet.general_expenses',
        'branch.general-expenses.report' => 'ownfleet.general_expenses',
        'branch.general-expenses.report.export' => 'ownfleet.general_expenses',
        'branch.fleet.documents.index' => 'ownfleet.vehicle_documents',
        'branch.fleet.tyres.index' => 'ownfleet.tyres',
        'branch.fleet.batteries.index' => 'ownfleet.batteries',
        'branch.fleet.maintenance.index' => 'ownfleet.maintenance',
        'branch.fleet.service-schedules.index' => 'ownfleet.maintenance',
        'branch.fleet.workshops.index' => 'ownfleet.workshop_job_cards',
        'branch.fleet.job-cards.index' => 'ownfleet.workshop_job_cards',
        'branch.fleet.job-cards.show' => 'ownfleet.workshop_job_cards',
        'branch.fleet.job-cards.print' => 'ownfleet.workshop_job_cards',
        'branch.fleet.asset-history.index' => 'ownfleet.lr',
        'branch.fleet.reports.index' => 'ownfleet.lr',
        'branch.fleet.reports.export' => 'ownfleet.lr',
        'branch.fleet.stores.index' => 'ownfleet.inventory',
        'branch.fleet.spare-parts.index' => 'ownfleet.inventory',
        'branch.fleet.stock-register.index' => 'ownfleet.inventory',
        'branch.fleet.stock-transfers.index' => 'ownfleet.inventory',
        'branch.fleet.stock-adjustments.index' => 'ownfleet.inventory',
        'branch.fleet.purchases.index' => 'ownfleet.inventory',

        // Partload
        'branch.partload.bilties.index' => 'partload.lr',
        'branch.partload.bilties.print' => 'partload.lr',
        'branch.partload.challans.index' => 'partload.challans',
        'branch.partload.challans.print' => 'partload.challans',
        'branch.partload.main-challans.index' => 'partload.main_challans',
        'branch.partload.inwards.index' => 'partload.inwards',
        'branch.partload.delivery-receipts.index' => 'partload.delivery_receipts',
        'branch.partload.delivery-receipts.print' => 'partload.delivery_receipts',
        'branch.partload.loading-reports.print' => 'partload.pending_loading',

        // Accounting
        'branch.accounting.workspace' => 'accounting',
        'branch.accounting.vouchers.index' => 'accounting',
        'branch.accounting.reports.trial-balance' => 'accounting',
        'branch.accounting.tally.index' => 'accounting',
        'branch.accounting.tally.export' => 'accounting',

        // Masters
        'branch.parties.index' => 'masters.parties',
        'branch.vehicles.index' => 'masters.vehicles',
        'branch.bank-cash.index' => 'masters.bank_cash',
        'branch.stations.index' => 'masters.stations',
        'branch.documents.index' => 'documents',

        'branch.support.tickets.index' => 'platform.support',
        'branch.support.tickets.create' => 'platform.support',
        'branch.support.tickets.store' => 'platform.support',
        'branch.support.tickets.show' => 'platform.support',
        'branch.support.tickets.reply' => 'platform.support',
    ],
];
