import {
    Archive,
    BatteryCharging,
    BookOpen,
    CalendarClock,
    ClipboardList,
    CreditCard,
    Disc,
    FileSearch,
    FileText,
    Fuel,
    History,
    Landmark,
    LifeBuoy,
    LayoutDashboard,
    MapPin,
    Package,
    Percent,
    Receipt,
    Settings,
    Sheet,
    Ticket,
    Truck,
    UserCog,
    Users,
    Wallet,
    Wrench,
} from 'lucide-react';
import type { NavCategory, NavLink } from '@/navigation/types';
import type { WorkspaceNavigation } from '@/types/workspace';

function item(
    title: string,
    href: string,
    icon: NavLink['icon'],
    options?: Pick<NavLink, 'match' | 'matchQuery'>,
): NavLink {
    return {
        title,
        href,
        icon,
        match: options?.match,
        matchQuery: options?.matchQuery,
    };
}

function filterItems(
    items: Array<NavLink | null | false | undefined>,
): NavLink[] {
    return items.filter((entry): entry is NavLink => Boolean(entry));
}

function accountingRegister(
    title: string,
    voucherType: string,
    icon: NavLink['icon'],
): NavLink {
    return item(
        title,
        `/accounting/vouchers?voucher_type=${voucherType}`,
        icon,
        { matchQuery: { voucher_type: voucherType } },
    );
}

/**
 * Authoritative Branch Panel navigation (strict maximum two-level hierarchy).
 * Only implemented + entitled items are included; empty groups are omitted.
 */
export function buildBranchNavigation(
    nav: WorkspaceNavigation | null | undefined,
): NavCategory[] {
    if (!nav) {
        return [
            {
                id: 'dashboard',
                label: 'Dashboard',
                pinned: true,
                items: [
                    item('Dashboard', '/operations', LayoutDashboard, {
                        match: ['/operations', '/branch'],
                    }),
                ],
            },
        ];
    }

    const ftlOps = filterItems([
        nav.enquiries &&
            item('Enquiry', '/enquiries', Ticket, { match: ['/enquiries'] }),
        nav.bilty_register &&
            item('Bilty', '/lorry-receipts', Receipt, {
                match: ['/lorry-receipts', '/trips'],
            }),
        nav.broker_lorry_hires &&
            item('Lorry Hire', '/broker/lorry-hires', Truck, {
                match: ['/broker/lorry-hires', '/broker/deliveries'],
            }),
        nav.broker_vouchers &&
            item('Voucher Payments', '/broker/vouchers', CreditCard, {
                match: ['/broker/vouchers'],
            }),
        nav.broker_reports &&
            item(
                'Memo / POD',
                '/broker/reports?report=pending_memo',
                ClipboardList,
                { matchQuery: { report: 'pending_memo' } },
            ),
        (nav.archived_trips ?? nav.ownfleet_trips) &&
            item('Archived Bilties', '/trips/archived', Archive, {
                match: [
                    '/trips/archived',
                    '/lorry-receipts/archived',
                    '/partload/bilties/archived',
                ],
            }),
    ]);

    // Legacy Partload OPERATIONS grouping (Sidebar.vue): Bilty, Loading Report, Challans, Main Challans.
    const partloadOps = filterItems([
        nav.partload_bilties &&
            item('Bilty', '/partload/bilties', Receipt, {
                match: ['/partload/bilties', '/partload/bilties/create'],
            }),
        nav.partload_loading_reports &&
            item(
                'Loading Report',
                '/partload/loading-reports/create',
                FileSearch,
                { match: ['/partload/loading-reports'] },
            ),
        nav.partload_challans &&
            item('Challan', '/partload/challans', Truck, {
                match: ['/partload/challans', '/partload/challans/create'],
            }),
        nav.partload_main_challans &&
            item('Main Challan', '/partload/main-challans', Truck, {
                match: [
                    '/partload/main-challans',
                    '/partload/main-challans/create',
                ],
            }),
        nav.partload_pending_loading &&
            item(
                'Pending Loading',
                '/partload/pending-loading',
                ClipboardList,
                {
                    match: ['/partload/pending-loading'],
                },
            ),
        nav.partload_in_transit &&
            item('In Transit', '/partload/in-transit', Truck, {
                match: ['/partload/in-transit'],
            }),
        (nav.archived_trips ?? nav.partload_bilties) &&
            nav.partload_bilties &&
            item(
                'Archived Bilties',
                '/trips/archived?workflow=partload',
                Archive,
                {
                    match: ['/partload/bilties/archived'],
                    matchQuery: { workflow: 'partload' },
                },
            ),
    ]);

    // Legacy Partload TRANSACTIONS grouping: Inward, Delivery Receipts, Invoices (+ Nexus pools).
    const partloadTransactions = filterItems([
        nav.partload_inwards &&
            item('Inward Registers', '/partload/inwards', ClipboardList, {
                match: ['/partload/inwards', '/partload/inwards/create'],
            }),
        nav.partload_pending_delivery &&
            item(
                'Pending Delivery',
                '/partload/pending-delivery',
                ClipboardList,
                {
                    match: ['/partload/pending-delivery'],
                },
            ),
        nav.partload_delivery_receipts &&
            item('Delivery Receipts', '/partload/delivery-receipts', Receipt, {
                match: [
                    '/partload/delivery-receipts',
                    '/partload/delivery-receipts/create',
                    '/partload/delivery-receipts/gr-lookup',
                ],
            }),
        nav.customer_invoices &&
            nav.partload_bilties &&
            item('Invoices', '/invoices', FileText, {
                match: ['/invoices', '/invoices/ftl'],
            }),
    ]);

    const billing = filterItems([
        nav.customer_invoices &&
            item('Customer Invoice', '/invoices', FileText, {
                match: ['/invoices', '/invoices/ftl', '/broker/invoices'],
            }),
        nav.customer_invoices &&
            item('Archived Invoices', '/invoices/archived', Archive, {
                match: ['/invoices/archived', '/broker/invoices/archived'],
            }),
        nav.customer_payments &&
            item('Customer Receipts', '/payments', Wallet, {
                match: ['/payments'],
            }),
        nav.broker_transporter_balances &&
            item(
                'Transporter Book Balance',
                '/broker/transporter-balances',
                Landmark,
                { match: ['/broker/transporter-balances'] },
            ),
        nav.broker_daily_payments &&
            item('Daily Payments', '/broker/daily-payments', CreditCard, {
                match: ['/broker/daily-payments'],
            }),
        nav.general_expenses &&
            item('General Expenses', '/general-expenses', Wallet, {
                match: ['/general-expenses', '/general-expenses/create'],
            }),
    ]);

    const fleet = filterItems([
        (nav.ownfleet_vehicle_drivers || nav.masters_vehicle_drivers) &&
            item('Driver Assignment', '/vehicle-drivers', Users, {
                match: ['/vehicle-drivers'],
            }),
    ]);

    const fleetAssets = filterItems([
        nav.fleet_documents &&
            item('Vehicle Documents', '/fleet/documents', FileText, {
                match: ['/fleet/documents'],
            }),
        nav.fleet_tyres &&
            item('Tyres', '/fleet/tyres', Disc, {
                match: ['/fleet/tyres'],
            }),
        nav.fleet_batteries &&
            item('Batteries', '/fleet/batteries', BatteryCharging, {
                match: ['/fleet/batteries'],
            }),
        nav.fleet_asset_history &&
            item('Asset History', '/fleet/asset-history', History, {
                match: ['/fleet/asset-history'],
            }),
    ]);

    const maintenanceItems = filterItems([
        nav.fleet_maintenance &&
            item('Maintenance Register', '/fleet/maintenance', Wrench, {
                match: ['/fleet/maintenance'],
            }),
        nav.fleet_service_schedules &&
            item(
                'Service Schedules',
                '/fleet/service-schedules',
                CalendarClock,
                {
                    match: ['/fleet/service-schedules'],
                },
            ),
        nav.fleet_job_cards &&
            item('Job Cards', '/fleet/job-cards', ClipboardList, {
                match: ['/fleet/job-cards'],
            }),
        nav.fleet_workshops &&
            item('Workshops', '/fleet/workshops', Landmark, {
                match: ['/fleet/workshops'],
            }),
    ]);

    const storesInventory = filterItems([
        nav.fleet_spare_parts &&
            item('Spare Parts', '/fleet/spare-parts', Package, {
                match: ['/fleet/spare-parts'],
            }),
        nav.fleet_stores &&
            item('Stores', '/fleet/stores', Landmark, {
                match: ['/fleet/stores'],
            }),
        nav.fleet_purchases &&
            item('Purchase Register', '/fleet/purchases', Receipt, {
                match: ['/fleet/purchases'],
            }),
        nav.fleet_stock_register &&
            item('Stock Register', '/fleet/stock-register', ClipboardList, {
                match: ['/fleet/stock-register'],
            }),
        nav.fleet_stock_transfers &&
            item('Stock Transfers', '/fleet/stock-transfers', Truck, {
                match: ['/fleet/stock-transfers'],
            }),
        nav.fleet_stock_adjustments &&
            item('Stock Adjustments', '/fleet/stock-adjustments', Sheet, {
                match: ['/fleet/stock-adjustments'],
            }),
    ]);

    const accountingItems = nav.accounting
        ? filterItems([
              item('Accounting Dashboard', '/accounting', LayoutDashboard),
              item('Account Groups', '/accounting/account-groups', BookOpen, {
                  match: ['/accounting/account-groups'],
              }),
              item('Ledger Master', '/accounting/ledgers', BookOpen, {
                  match: ['/accounting/ledgers'],
              }),
              item('Cost Centres', '/accounting/cost-centres', BookOpen, {
                  match: ['/accounting/cost-centres'],
              }),
              item('New Voucher', '/accounting/vouchers/create', FileText, {
                  match: ['/accounting/vouchers/create'],
              }),
              item(
                  'Bank Reconciliation',
                  '/accounting/reports/bank-reconciliation',
                  Landmark,
                  { match: ['/accounting/reports/bank-reconciliation'] },
              ),
              item(
                  'Cash & Bank Book',
                  '/accounting/reports/cash-book',
                  Wallet,
                  {
                      match: [
                          '/accounting/reports/cash-book',
                          '/accounting/reports/bank-book',
                      ],
                  },
              ),
              item('Financial Years', '/accounting/periods', BookOpen, {
                  match: ['/accounting/periods'],
              }),
              item('TDS Periods', '/accounting/tds-periods', Percent, {
                  match: ['/accounting/tds-periods'],
              }),
              nav.accounting_tally_export &&
                  item('Tally Export', '/accounting/tally', Sheet, {
                      match: ['/accounting/tally'],
                  }),
          ])
        : [];

    const accountingRegisters = nav.accounting
        ? filterItems([
              item('Day Book', '/accounting/vouchers', BookOpen, {
                  match: ['/accounting/vouchers'],
              }),
              accountingRegister('Sales Register', 'sales', Receipt),
              accountingRegister('Purchase Register', 'purchase', Package),
              accountingRegister('Payment Register', 'payment', CreditCard),
              accountingRegister('Receipt Register', 'receipt', Wallet),
              accountingRegister('Journal Register', 'journal', FileText),
              accountingRegister('Contra Register', 'contra', Landmark),
              accountingRegister('Debit Note Register', 'debit_note', FileText),
              accountingRegister(
                  'Credit Note Register',
                  'credit_note',
                  FileText,
              ),
          ])
        : [];

    const financialStatements = nav.accounting
        ? filterItems([
              item(
                  'Trial Balance',
                  '/accounting/reports/trial-balance',
                  FileSearch,
                  { match: ['/accounting/reports/trial-balance'] },
              ),
              nav.accounting_financial &&
                  item(
                      'Profit & Loss',
                      '/accounting/reports/profit-and-loss',
                      FileSearch,
                      { match: ['/accounting/reports/profit-and-loss'] },
                  ),
              nav.accounting_financial &&
                  item(
                      'Balance Sheet',
                      '/accounting/reports/balance-sheet',
                      FileSearch,
                      { match: ['/accounting/reports/balance-sheet'] },
                  ),
              nav.accounting_financial &&
                  item(
                      'Cash Flow',
                      '/accounting/reports/cash-flow',
                      FileSearch,
                      { match: ['/accounting/reports/cash-flow'] },
                  ),
              nav.accounting_financial &&
                  item(
                      'Funds Flow',
                      '/accounting/reports/funds-flow',
                      FileSearch,
                      { match: ['/accounting/reports/funds-flow'] },
                  ),
              item(
                  'Outstanding Report',
                  '/accounting/reports/outstanding',
                  FileSearch,
                  { match: ['/accounting/reports/outstanding'] },
              ),
              item('Tax Summary', '/accounting/reports/tax-summary', Percent, {
                  match: ['/accounting/reports/tax-summary'],
              }),
          ])
        : [];

    const masterItems = filterItems([
        nav.masters_parties &&
            item('Party Master', '/parties', Users, { match: ['/parties'] }),
        nav.masters_drivers &&
            item('Driver Master', '/drivers', UserCog, { match: ['/drivers'] }),
        nav.masters_vehicles &&
            item('Truck Master', '/vehicles', Truck, { match: ['/vehicles'] }),
        nav.masters_vehicles &&
            item('Archived Trucks', '/vehicles/archived', Archive, {
                match: ['/vehicles/archived'],
            }),
        nav.masters_truck_types &&
            item('Truck Type', '/truck-types', Truck, {
                match: ['/truck-types'],
            }),
        nav.masters_tyre_layouts &&
            item('Tyre Layout', '/tyre-layouts', Fuel, {
                match: ['/tyre-layouts'],
            }),
        nav.masters_stations &&
            item('Station Master', '/stations', MapPin, {
                match: ['/stations'],
            }),
        nav.masters_goods_types &&
            item('Goods Type', '/goods-types', Package, {
                match: ['/goods-types'],
            }),
        nav.masters_package_types &&
            item('Package Type', '/package-types', Package, {
                match: ['/package-types'],
            }),
        nav.masters_bank_cash &&
            item('Bank / Cash Account', '/bank-cash', Landmark, {
                match: ['/bank-cash'],
            }),
        nav.masters_expense_categories &&
            item('Expense Category', '/expense-categories', Percent, {
                match: ['/expense-categories'],
            }),
        nav.masters_document_types &&
            item('Document Type', '/document-types', FileSearch, {
                match: ['/document-types'],
            }),
    ]);

    const fleetReports = filterItems([
        (nav.fleet_report_documents ||
            nav.fleet_report_tyres ||
            nav.fleet_report_batteries ||
            nav.fleet_report_maintenance ||
            nav.fleet_report_inventory ||
            nav.fleet_report_vehicle_costs) &&
            item('Fleet Reports', '/fleet/reports', FileSearch, {
                match: ['/fleet/reports'],
            }),
    ]);

    const reportItems = filterItems([
        nav.ownfleet_reports &&
            item(
                'Operations',
                '/ownfleet/reports?report=trip_profitability',
                FileSearch,
                {
                    match: ['/ownfleet/reports'],
                    matchQuery: {
                        report: [
                            'trip_profitability',
                            'route_profitability',
                            'truck_wise_trips',
                            'driver_wise_trips',
                        ],
                    },
                },
            ),
        nav.ownfleet_reports &&
            item(
                'Finance',
                '/ownfleet/reports?report=trip_expense_summary',
                Wallet,
                {
                    match: ['/ownfleet/reports'],
                    matchQuery: {
                        report: ['trip_expense_summary', 'fuel_performance'],
                    },
                },
            ),
        nav.ownfleet_reports &&
            item('Fleet', '/ownfleet/reports?report=fleet_monthly', Truck, {
                match: ['/ownfleet/reports'],
                matchQuery: {
                    report: ['fleet_monthly'],
                },
            }),
        nav.ownfleet_reports &&
            item(
                'Utilization',
                '/ownfleet/reports?report=vehicle_utilization',
                CalendarClock,
                {
                    match: ['/ownfleet/reports'],
                    matchQuery: {
                        report: ['vehicle_utilization'],
                    },
                },
            ),
        nav.general_expenses &&
            item('General Expense', '/general-expenses/report', FileSearch, {
                match: ['/general-expenses/report'],
            }),
        nav.broker_reports &&
            item('FTL Reports', '/broker/reports', FileSearch, {
                match: ['/broker/reports'],
            }),
        nav.partload_reports &&
            item('Partload Reports', '/partload/reports', FileSearch, {
                match: ['/partload/reports'],
            }),
    ]);

    const categories: NavCategory[] = [
        {
            id: 'dashboard',
            label: 'Dashboard',
            pinned: true,
            items: filterItems([
                item('Dashboard', '/operations', LayoutDashboard, {
                    match: ['/operations', '/branch'],
                }),
                nav.quick_bilty_search &&
                    item(
                        'Quick Bilty Search',
                        '/quick-bilty-search',
                        FileSearch,
                        {
                            match: ['/quick-bilty-search'],
                        },
                    ),
            ]),
        },
    ];

    if (ftlOps.length > 0) {
        categories.push({
            id: 'ops-ftl',
            label: 'Operations — FTL',
            icon: Truck,
            items: ftlOps,
        });
    }

    if (partloadOps.length > 0) {
        categories.push({
            id: 'ops-partload',
            label: 'Operations — Partload',
            icon: Package,
            items: partloadOps,
        });
    }

    if (partloadTransactions.length > 0) {
        categories.push({
            id: 'transactions-partload',
            label: 'Transactions — Partload',
            icon: Receipt,
            items: partloadTransactions,
        });
    }

    if (billing.length > 0) {
        categories.push({
            id: 'billing',
            label: 'Billing & Payments',
            icon: CreditCard,
            items: billing,
        });
    }

    if (fleet.length > 0) {
        categories.push({
            id: 'fleet',
            label: 'Fleet Management',
            icon: Truck,
            items: fleet,
        });
    }

    if (fleetAssets.length > 0) {
        categories.push({
            id: 'fleet-assets',
            label: 'Fleet Assets',
            icon: FileText,
            items: fleetAssets,
        });
    }

    if (maintenanceItems.length > 0) {
        categories.push({
            id: 'fleet-maintenance',
            label: 'Maintenance',
            icon: Wrench,
            items: maintenanceItems,
        });
    }

    if (storesInventory.length > 0) {
        categories.push({
            id: 'stores-inventory',
            label: 'Stores & Inventory',
            icon: Package,
            items: storesInventory,
        });
    }

    if (fleetReports.length > 0) {
        categories.push({
            id: 'fleet-reports',
            label: 'Fleet Reports',
            icon: FileSearch,
            items: fleetReports,
        });
    }

    if (accountingItems.length > 0) {
        categories.push({
            id: 'accounting',
            label: 'Accounting',
            icon: Landmark,
            items: accountingItems,
        });
    }

    if (accountingRegisters.length > 0) {
        categories.push({
            id: 'accounting-registers',
            label: 'Accounting Registers',
            icon: BookOpen,
            items: accountingRegisters,
        });
    }

    if (financialStatements.length > 0) {
        categories.push({
            id: 'financial-statements',
            label: 'Financial Statements',
            icon: Sheet,
            items: financialStatements,
        });
    }

    if (masterItems.length > 0) {
        categories.push({
            id: 'masters',
            label: 'Masters',
            icon: Users,
            items: masterItems,
        });
    }

    if (reportItems.length > 0) {
        categories.push({
            id: 'reports',
            label: 'Reports',
            icon: FileSearch,
            items: reportItems,
        });
    }

    const helpSupport = filterItems([
        nav.support &&
            item('My Tickets', '/support/tickets', LifeBuoy, {
                match: ['/support/tickets'],
            }),
        nav.support &&
            item('Raise Ticket', '/support/tickets/create', Ticket, {
                match: ['/support/tickets/create'],
            }),
    ]);

    if (helpSupport.length > 0) {
        categories.push({
            id: 'help-support',
            label: 'Help & Support',
            icon: LifeBuoy,
            items: helpSupport,
        });
    }

    categories.push({
        id: 'settings',
        label: 'Settings',
        icon: Settings,
        items: [
            item('Branch Profile', '/settings/branch', Settings, {
                match: ['/settings/branch'],
            }),
        ],
    });

    return categories;
}
