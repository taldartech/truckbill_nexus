import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowRightLeft,
    CheckCircle2,
    Download,
    FileText,
    Fuel,
    Package,
    Receipt,
    Route,
    SlidersHorizontal,
    TrendingUp,
    UserRound,
    Wallet,
    Wrench,
} from 'lucide-react';
import { useMemo, useState, type ComponentType } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { NumericInput } from '@/components/numeric-input';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    QuickCreateBankCashSheet,
    type QuickCreatedBankCashAccount,
} from '@/components/masters/quick-create-bank-cash-sheet';
import {
    QuickCreateCatalogueSheet,
    type QuickCreatedCatalogueItem,
} from '@/components/masters/quick-create-catalogue-sheet';
import {
    DocumentDrawer,
    type DocumentDrawerProps,
} from '@/components/masters/document-drawer';
import { OwnFleetTripMovementDialog } from '@/components/ownfleet/ownfleet-trip-action-dialogs';
import {
    confirmOnSubmit,
    tripStatusLabel,
    tripTypeLabel,
    type OwnFleetTripSubject,
} from '@/components/ownfleet/ownfleet-trip-confirmation-shared';
import {
    OwnFleetDriverEntryDialog,
    OwnFleetExpenseConfirmDialog,
    OwnFleetExpenseRemoveDialog,
    OwnFleetVendorPaymentDialog,
} from '@/components/ownfleet/ownfleet-trip-finance-dialogs';
import {
    TripDieselCard,
    TripExpensesTable,
    type TripProfitProps,
} from '@/components/trip-detail';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { LrfPage } from '@/pages/branch/lorry-receipts/lr-form-sections';
import { formatAmount, formatPercent, formatRate } from '@/lib/display-format';
import {
    expenseCategoryIsFuel,
    expenseCategorySystemKey,
} from '@/lib/expense-category';
import { cn } from '@/lib/utils';

type ExpenseRow = {
    id: string;
    expense_date: string | null;
    expense_date_iso?: string | null;
    expense_category_id?: string | null;
    category_name: string | null;
    category_system_key?: string | null;
    amount: string;
    is_diesel: boolean;
    diesel_litres: string | null;
    diesel_rate_per_litre?: string | null;
    diesel_odometer?: string | null;
    planned_diesel_quantity?: string | null;
    planned_diesel_rate?: string | null;
    planned_diesel_amount?: string | null;
    remarks: string | null;
    payment_mode_id?: string | null;
    paid_from_bank_cash_account_id?: string | null;
    payment_mode?: string | null;
    vendor_party_id?: string | null;
    vendor_name?: string | null;
    is_credit_payable?: boolean;
    settled_at?: string | null;
};

type PodAttachmentRow = {
    id: string;
    label: string | null;
    document_number: string | null;
    file_name: string | null;
    download_url: string | null;
};

type TripSummary = {
    id: string;
    status: string;
    trip_type?: string;
    lorry_receipt_id: string;
    lr_number: string | null;
    lr_date?: string | null;
    bilties?: Array<{
        id: string;
        lr_number: string;
        status_label: string;
        trip_pickup_code: string | null;
        trip_drop_code: string | null;
        route?: string;
        from_station_name?: string | null;
        to_station_name?: string | null;
        freight_total: string | null;
        show_url: string;
    }>;
    route_legs?: Array<{
        id: string;
        sequence_no: number;
        from_station_name: string | null;
        to_station_name: string | null;
        is_return_leg: boolean;
        is_empty_leg: boolean;
        actual_weight?: string | null;
        charged_weight: string | null;
        freight_amount: string | null;
    }>;
    lr_status?: string | null;
    lr_status_label?: string | null;
    next_lr_status?: string | null;
    has_pod?: boolean;
    pod_count?: number;
    customer_name: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    vehicle_registration: string | null;
    driver_party_id?: string | null;
    driver_name: string | null;
    is_substitute_driver?: boolean;
    starting_odometer: string | null;
    ending_odometer: string | null;
    trip_distance: string | null;
    planned_starting_odometer?: string | null;
    expected_distance?: string | null;
    planned_diesel_liters?: string | null;
    diesel_rate_per_liter?: string | null;
    diesel_budget?: string | null;
    planned_mileage_km_per_liter?: string | null;
    planned_driver_advance?: string | null;
    start_at?: string | null;
    start_at_input?: string | null;
    departure_at?: string | null;
    departure_at_input?: string | null;
    actual_arrival_at?: string | null;
    actual_arrival_at_input?: string | null;
    expected_end_at?: string | null;
    expected_end_at_input?: string | null;
    timing_performance?: string | null;
    pickup_count?: number;
    drop_count?: number;
    allocation_count?: number;
    reconciliation_ready?: boolean;
    lr_freight_total: string | null;
    active_invoice?: {
        id: string;
        invoice_number: string;
        show_url: string;
    } | null;
    can_create_invoice?: boolean;
    driver_trip_balance?: {
        planned_advance: string | null;
        advances: string | null;
        settlements: string | null;
        recoveries: string | null;
        net_balance: string | null;
    };
};

type FormOptions = {
    expense_categories: Array<{
        id: string;
        name: string;
        system_key?: string | null;
    }>;
    vendors?: Array<{ id: string; name: string }>;
    drivers?: Array<{ id: string; name: string }>;
    payment_modes: Array<{ id: string; name: string }>;
    bank_cash_accounts: Array<{ id: string; name: string }>;
};

type DriverAdvanceSummary = {
    entries: Array<{
        id: string;
        entry_date: string;
        driver_party_id: string;
        driver_name: string | null;
        entry_type: string;
        amount: string | null;
        payment_mode: string;
        reference: string | null;
        remark: string | null;
    }>;
    driver_balances: Array<{
        driver_party_id: string;
        driver_name: string;
        advances: string | null;
        settlements: string | null;
        recoveries: string | null;
        net_balance: string | null;
    }>;
    total_outstanding: string | null;
};

type VendorPayablesSummary = {
    unpaid_expenses: Array<{
        id: string;
        trip_id: string;
        trip_number: string | null;
        vendor_party_id: string;
        vendor_name: string | null;
        category_name: string | null;
        expense_date: string;
        amount: string | null;
        paid_amount: string | null;
        remaining_amount: string | null;
    }>;
    vendor_balances: Array<{
        vendor_party_id: string;
        vendor_name: string;
        billed: string | null;
        paid: string | null;
        balance_due: string | null;
    }>;
    total_balance_due: string | null;
};

type Props = {
    trip: TripSummary;
    expenses: ExpenseRow[];
    profit: TripProfitProps;
    driverAdvances?: DriverAdvanceSummary;
    vendorPayables?: VendorPayablesSummary;
    formOptions: FormOptions;
    permissions: {
        can_edit: boolean;
        can_dispatch?: boolean;
        can_complete?: boolean;
        can_create_invoice?: boolean;
        can_view_freight: boolean;
        can_quick_create_catalogues?: boolean;
        can_create_bank_cash?: boolean;
    };
    urls: {
        show: string;
        multi_point?: string;
        lr_show: string;
        index: string;
        change_status?: string | null;
        dispatch?: string;
        complete?: string;
        invoice_create?: string | null;
        invoice_show?: string | null;
        add_expense: string;
        update_expense?: string;
        remove_expense: string;
        driver_advance_store?: string;
        driver_settlement_print?: string;
        vendor_payment_store?: string;
        expense_categories_store?: string;
        bank_cash_store?: string;
        documents: string;
    };
    documentDrawer?: Omit<DocumentDrawerProps, 'open' | 'onOpenChange'> | null;
    lrDocumentDrawer?: Omit<
        DocumentDrawerProps,
        'open' | 'onOpenChange'
    > | null;
    podAttachments?: PodAttachmentRow[];
};

function todayIsoLocal(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');

    return `${y}-${m}-${d}`;
}

function expenseTableHeaders(mutable: boolean): string[] {
    const headers = [
        'Date',
        'Category',
        'Odometer',
        'Litres',
        'Rate',
        'Amount',
        'Notes',
    ];
    if (mutable) {
        headers.push('');
    }

    return headers;
}

export default function TripExpensesWorkspace({
    trip,
    expenses,
    profit,
    driverAdvances,
    vendorPayables,
    formOptions,
    permissions,
    urls,
    documentDrawer = null,
    lrDocumentDrawer = null,
    podAttachments = [],
}: Props) {
    const page = usePage<{
        flash?: { success?: string; info?: string };
        errors?: Record<string, string>;
    }>();
    const flash = page.props.flash;
    const errors = page.props.errors;
    const [docsOpen, setDocsOpen] = useState(false);
    const [lrDocsOpen, setLrDocsOpen] = useState(false);
    const [isDiesel, setIsDiesel] = useState(false);
    const [isCreditPayable, setIsCreditPayable] = useState(false);
    const [vendorPartyId, setVendorPartyId] = useState('');
    const [expenseCategories, setExpenseCategories] = useState(
        () => formOptions.expense_categories,
    );
    const [bankCashAccounts, setBankCashAccounts] = useState(
        () => formOptions.bank_cash_accounts,
    );
    const [paidFromBankCashAccountId, setPaidFromBankCashAccountId] =
        useState('');
    const [expenseCategoryId, setExpenseCategoryId] = useState('');
    const [dieselLitresInput, setDieselLitresInput] = useState('');
    const [dieselRateInput, setDieselRateInput] = useState('');
    const [advEntryType, setAdvEntryType] = useState('advance');
    const [advPaymentMode, setAdvPaymentMode] = useState('cash');
    const [statusDialogOpen, setStatusDialogOpen] = useState(false);
    const [expenseForm, setExpenseForm] = useState<HTMLFormElement | null>(
        null,
    );
    const [expenseToRemove, setExpenseToRemove] = useState<ExpenseRow | null>(
        null,
    );
    const [expenseToEdit, setExpenseToEdit] = useState<ExpenseRow | null>(null);
    const [editExpenseState, setEditExpenseState] = useState<{
        expense_category_id: string;
        expense_date: string;
        amount: string;
        diesel_litres: string;
        diesel_rate_per_litre: string;
        diesel_odometer: string;
        payment_mode_id: string;
        paid_from_bank_cash_account_id: string;
        vendor_party_id: string;
        is_credit_payable: boolean;
        remarks: string;
    } | null>(null);
    const [editSaving, setEditSaving] = useState(false);
    const [editError, setEditError] = useState<string | null>(null);

    const openEditExpense = (expense: ExpenseRow) => {
        setExpenseToEdit(expense);
        setEditError(null);
        setEditExpenseState({
            expense_category_id: expense.expense_category_id ?? '',
            expense_date: expense.expense_date_iso ?? '',
            amount: expense.amount ?? '',
            diesel_litres: expense.diesel_litres ?? '',
            diesel_rate_per_litre: expense.diesel_rate_per_litre ?? '',
            diesel_odometer: expense.diesel_odometer ?? '',
            payment_mode_id: expense.payment_mode_id ?? '',
            paid_from_bank_cash_account_id:
                expense.paid_from_bank_cash_account_id ?? '',
            vendor_party_id: expense.vendor_party_id ?? '',
            is_credit_payable: Boolean(expense.is_credit_payable),
            remarks: expense.remarks ?? '',
        });
    };

    const submitEditExpense = () => {
        if (!expenseToEdit || !editExpenseState || !urls.update_expense) {
            return;
        }
        setEditSaving(true);
        setEditError(null);
        router.patch(
            urls.update_expense.replace('EXPENSE_ID', expenseToEdit.id),
            {
                ...editExpenseState,
                is_diesel: editIsDiesel,
                payment_mode_id: editExpenseState.payment_mode_id || null,
                paid_from_bank_cash_account_id:
                    editExpenseState.paid_from_bank_cash_account_id || null,
                vendor_party_id: editExpenseState.vendor_party_id || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setExpenseToEdit(null);
                    setEditExpenseState(null);
                },
                onError: (errs: Record<string, string>) => {
                    setEditError(
                        Object.values(errs)[0] ?? 'Unable to update expense.',
                    );
                },
                onFinish: () => setEditSaving(false),
            },
        );
    };
    const [driverEntryForm, setDriverEntryForm] =
        useState<HTMLFormElement | null>(null);
    const [vendorPaymentForm, setVendorPaymentForm] =
        useState<HTMLFormElement | null>(null);
    const [expenseCategoryQuickCreateOpen, setExpenseCategoryQuickCreateOpen] =
        useState(false);
    const [bankCashQuickCreateOpen, setBankCashQuickCreateOpen] =
        useState(false);
    const canQuickCreateCatalogues =
        permissions.can_quick_create_catalogues === true;
    const canQuickCreateBankCash =
        permissions.can_create_bank_cash === true &&
        Boolean(urls.bank_cash_store);

    const mutable = permissions.can_edit && trip.status !== 'cancelled';
    const dieselLitres = useMemo(
        () =>
            expenses
                .filter((row) => row.is_diesel && row.diesel_litres)
                .reduce((sum, row) => sum + Number(row.diesel_litres), 0)
                .toFixed(3),
        [expenses],
    );
    const liveDieselAmountPreview = useMemo(() => {
        const litres = Number(dieselLitresInput);
        const rate = Number(dieselRateInput);
        if (
            !Number.isFinite(litres) ||
            !Number.isFinite(rate) ||
            litres <= 0 ||
            rate <= 0
        ) {
            return null;
        }

        return (litres * rate).toFixed(2);
    }, [dieselLitresInput, dieselRateInput]);

    const sortedExpenseCategories = useMemo(() => {
        const rank = (category: (typeof expenseCategories)[number]): number => {
            if (expenseCategoryIsFuel(category)) {
                return 0;
            }
            if (category.name.trim().toLowerCase() === 'other') {
                return 2;
            }

            return 1;
        };

        return [...expenseCategories].sort((a, b) => rank(a) - rank(b));
    }, [expenseCategories]);

    const editCategoryChoices = useMemo(() => {
        if (
            expenseToEdit?.expense_category_id &&
            !expenseCategories.some(
                (category) => category.id === expenseToEdit.expense_category_id,
            )
        ) {
            return [
                {
                    id: expenseToEdit.expense_category_id,
                    name: expenseToEdit.category_name ?? 'Previous category',
                    system_key: expenseToEdit.category_system_key ?? null,
                },
                ...expenseCategories,
            ];
        }

        return expenseCategories;
    }, [expenseCategories, expenseToEdit]);

    const editIsDiesel = useMemo(() => {
        if (!editExpenseState) {
            return false;
        }
        const selected = editCategoryChoices.find(
            (category) => category.id === editExpenseState.expense_category_id,
        );

        return selected
            ? expenseCategoryIsFuel(selected)
            : Boolean(expenseToEdit?.is_diesel);
    }, [editCategoryChoices, editExpenseState, expenseToEdit]);

    const handleSelectExpenseCategory = (categoryId: string): void => {
        setExpenseCategoryId(categoryId);
        const matched = expenseCategories.find((c) => c.id === categoryId);
        const nextIsDiesel =
            matched !== undefined && expenseCategoryIsFuel(matched);
        setIsDiesel(nextIsDiesel);
        if (!nextIsDiesel) {
            setDieselLitresInput('');
            setDieselRateInput('');
        }
    };

    const categoryCapsuleIcon = (category: {
        name: string;
        system_key?: string | null;
    }): ComponentType<{ className?: string }> => {
        const key = expenseCategorySystemKey(category);
        const lower = category.name.trim().toLowerCase();
        if (key === 'fuel') {
            return Fuel;
        }
        if (key === 'rto') {
            return FileText;
        }
        if (lower.includes('toll') || lower.includes('fastag')) {
            return Route;
        }
        if (lower.includes('driver') || lower.includes('allowance')) {
            return UserRound;
        }
        if (lower.includes('loading') || lower.includes('unloading')) {
            return Package;
        }
        if (lower.includes('repair') || lower.includes('maintenance')) {
            return Wrench;
        }
        if (lower === 'other') {
            return Receipt;
        }
        return Wallet;
    };

    const categoryCapsuleClass = (
        category: { name: string; system_key?: string | null },
        index: number,
    ): string => {
        const key = expenseCategorySystemKey(category);
        const lower = category.name.trim().toLowerCase();
        if (key === 'fuel') {
            return 'border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100';
        }
        if (key === 'rto') {
            return 'border-rose-300 bg-rose-50 text-rose-800 hover:bg-rose-100';
        }
        if (lower.includes('toll') || lower.includes('fastag')) {
            return 'border-sky-300 bg-sky-50 text-sky-800 hover:bg-sky-100';
        }
        if (lower.includes('driver') || lower.includes('allowance')) {
            return 'border-emerald-300 bg-emerald-50 text-emerald-800 hover:bg-emerald-100';
        }
        if (lower.includes('loading') || lower.includes('unloading')) {
            return 'border-violet-300 bg-violet-50 text-violet-800 hover:bg-violet-100';
        }
        if (lower.includes('repair') || lower.includes('maintenance')) {
            return 'border-orange-300 bg-orange-50 text-orange-800 hover:bg-orange-100';
        }
        if (lower === 'other') {
            return 'border-slate-300 bg-slate-50 text-slate-700 hover:bg-slate-100';
        }
        const palette = [
            'border-indigo-300 bg-indigo-50 text-indigo-800 hover:bg-indigo-100',
            'border-teal-300 bg-teal-50 text-teal-800 hover:bg-teal-100',
            'border-fuchsia-300 bg-fuchsia-50 text-fuchsia-800 hover:bg-fuchsia-100',
            'border-cyan-300 bg-cyan-50 text-cyan-800 hover:bg-cyan-100',
        ];
        return palette[index % palette.length];
    };

    const routeLabel = useMemo(() => {
        if (trip.route_legs && trip.route_legs.length > 0) {
            const cities: string[] = [];
            trip.route_legs.forEach((leg, index) => {
                if (index === 0 && leg.from_station_name) {
                    cities.push(leg.from_station_name);
                }
                if (leg.to_station_name) {
                    cities.push(leg.to_station_name);
                }
            });
            if (cities.length > 0) {
                return cities.join(' → ');
            }
        }

        return (
            [trip.from_station_name, trip.to_station_name]
                .filter(Boolean)
                .join(' → ') || '—'
        );
    }, [trip]);

    const loadMixCounts = useMemo(() => {
        const legs = trip.route_legs ?? [];
        const loaded = legs.filter((leg) => !leg.is_empty_leg).length;
        const empty = legs.filter((leg) => leg.is_empty_leg).length;

        return { loaded, empty, total: legs.length };
    }, [trip.route_legs]);

    const tripSubject: OwnFleetTripSubject = {
        biltyNumbers:
            trip.bilties && trip.bilties.length > 0
                ? trip.bilties.map((bilty) => bilty.lr_number)
                : [trip.lr_number ?? '—'],
        tripTypeLabel: tripTypeLabel(trip.trip_type),
        statusLabel: tripStatusLabel(trip.status),
        customer: trip.customer_name,
        vehicle: trip.vehicle_registration,
        driver: trip.driver_name
            ? `${trip.driver_name}${trip.is_substitute_driver ? ' (Substitute)' : ''}`
            : null,
        from: trip.from_station_name,
        to: trip.to_station_name,
        departureAt: trip.departure_at,
        startingOdometer: trip.starting_odometer,
        freightTotal: permissions.can_view_freight
            ? trip.lr_freight_total
            : null,
    };
    const expenseTotals = {
        total_expenses: profit.total_expenses,
        trip_profit: profit.trip_profit,
        planned_diesel_amount: profit.planned_diesel_amount,
    };

    const totalRevenue =
        Number(profit.agreed_freight ?? 0) +
        Number(profit.additional_charges ?? 0);
    const totalExpenseNum = Number(profit.total_expenses ?? 0);
    const netProfitNum = Number(profit.trip_profit ?? 0);
    const isProfit = netProfitNum >= 0;
    const profitBarScale = Math.max(totalRevenue, totalExpenseNum, 1);
    const profitBarFreightPct = Math.min(
        100,
        (totalRevenue / profitBarScale) * 100,
    );
    const profitBarExpensePct = Math.min(
        100,
        (totalExpenseNum / profitBarScale) * 100,
    );
    const profitMarginLabel =
        totalRevenue > 0
            ? formatPercent((netProfitNum / totalRevenue) * 100)
            : '—';

    return (
        <>
            <Head title={`Manage Expenses — ${trip.lr_number ?? 'Trip'}`} />
            <LrfPage
                title="Manage Expenses"
                subtitle={
                    trip.lr_number
                        ? `Bilty ${trip.lr_number} · Expenses, status, POD delivery and profitability`
                        : 'Expenses, status, POD delivery and profitability'
                }
                backHref={urls.lr_show}
                backLabel="Back to Bilty"
                className="lrf-page--ownfleet ownfleet-legacy-root"
                actions={
                    <>
                        <AppIconAction
                            icon={Wallet}
                            label="Bilty Register"
                            href={urls.index}
                            variant="outline"
                        />
                        <AppIconAction
                            icon={SlidersHorizontal}
                            label="Trip workspace"
                            href={urls.show}
                            variant="outline"
                        />
                        {urls.multi_point ? (
                            <AppIconAction
                                icon={Route}
                                label="Multi-point route"
                                href={urls.multi_point}
                                variant="outline"
                            />
                        ) : null}
                        {urls.invoice_create ? (
                            <AppIconAction
                                icon={Receipt}
                                label="Create Invoice"
                                href={urls.invoice_create}
                                variant="primary"
                            />
                        ) : null}
                        {urls.invoice_show ? (
                            <AppIconAction
                                icon={Receipt}
                                label={
                                    trip.active_invoice
                                        ? `View Invoice ${trip.active_invoice.invoice_number}`
                                        : 'View Invoice'
                                }
                                href={urls.invoice_show}
                                variant="primary"
                            />
                        ) : null}
                        {lrDocumentDrawer ? (
                            <AppIconAction
                                icon={FileText}
                                label={
                                    trip.has_pod
                                        ? `POD & Docs (${trip.pod_count ?? 1})`
                                        : 'Upload POD / Docs'
                                }
                                variant={trip.has_pod ? 'info' : 'outline'}
                                onClick={() => setLrDocsOpen(true)}
                            />
                        ) : documentDrawer ? (
                            <AppIconAction
                                icon={FileText}
                                label="Documents"
                                variant="outline"
                                onClick={() => setDocsOpen(true)}
                            />
                        ) : null}
                    </>
                }
            >
                {flash?.success ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2 text-sm text-emerald-950"
                    >
                        {flash.success}
                    </p>
                ) : null}
                {flash?.info ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                    >
                        {flash.info}
                    </p>
                ) : null}

                <div className="space-y-3">
                    {/* Legacy Trip Overview Section (.trf-section.trf-section--summary) */}
                    <section className="lrf-section trf-section--summary">
                        <div className="lrf-section__head trf-section__head--compact">
                            <div className="lrf-section__head-left">
                                <div>
                                    <h2 className="lrf-section__title">
                                        Trip Overview
                                    </h2>
                                    <p className="lrf-section__desc">
                                        Customer, Diesel, Meters &amp; Delivery
                                        Status
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center justify-end gap-2">
                                {trip.trip_type ? (
                                    <WorkspaceStatusBadge
                                        status={
                                            trip.trip_type === 'round_trip'
                                                ? 'Round Trip'
                                                : trip.trip_type ===
                                                    'multi_point'
                                                  ? 'Multi-Point'
                                                  : 'One Way'
                                        }
                                    />
                                ) : null}
                                <WorkspaceStatusBadge
                                    status={tripStatusLabel(trip.status)}
                                />
                                {trip.timing_performance &&
                                trip.timing_performance !== 'not_applicable' ? (
                                    <WorkspaceStatusBadge
                                        status={trip.timing_performance.replaceAll(
                                            '_',
                                            ' ',
                                        )}
                                    />
                                ) : null}
                                {trip.lr_status === 'delivered' ||
                                trip.lr_status === 'invoiced' ? (
                                    <span
                                        className={cn(
                                            'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold',
                                            trip.has_pod
                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                                : 'border-amber-200 bg-amber-50 text-amber-800',
                                        )}
                                    >
                                        <CheckCircle2
                                            className="size-3"
                                            aria-hidden
                                        />
                                        {trip.has_pod
                                            ? `POD Attached (${trip.pod_count ?? 1})`
                                            : 'POD Pending'}
                                    </span>
                                ) : null}
                                <span className="rounded-md bg-slate-100 px-2 py-0.5 text-xs font-bold text-slate-800">
                                    {trip.lr_number ?? '—'}
                                </span>
                                {urls.change_status && trip.next_lr_status ? (
                                    <Button
                                        type="button"
                                        variant={
                                            trip.next_lr_status === 'delivered'
                                                ? 'default'
                                                : 'primary'
                                        }
                                        size="sm"
                                        className={
                                            trip.next_lr_status === 'delivered'
                                                ? 'h-8 bg-[#198754] text-white hover:bg-[#146c43]'
                                                : 'h-8 bg-[#d97706] text-white hover:bg-[#b45309]'
                                        }
                                        onClick={() =>
                                            setStatusDialogOpen(true)
                                        }
                                    >
                                        <ArrowRightLeft className="mr-1.5 h-3.5 w-3.5" />
                                        {trip.next_lr_status === 'in_progress'
                                            ? 'Mark In Progress'
                                            : 'Mark Delivered'}
                                    </Button>
                                ) : null}
                            </div>
                        </div>

                        <div className="trf-section__body--summary">
                            <div className="trf-overview-meta">
                                <span className="trf-overview-meta__item trf-overview-meta__item--route">
                                    <span className="trf-overview-meta__label">
                                        Route
                                    </span>
                                    <span className="trf-overview-meta__value">
                                        {routeLabel}
                                    </span>
                                </span>
                                <span
                                    className="trf-overview-meta__divider"
                                    aria-hidden
                                />
                                <span className="trf-overview-meta__item">
                                    <span className="trf-overview-meta__label">
                                        Dates
                                    </span>
                                    <span className="trf-overview-meta__value">
                                        {trip.departure_at ??
                                            trip.start_at ??
                                            trip.lr_date ??
                                            '—'}{' '}
                                        →{' '}
                                        {trip.actual_arrival_at ??
                                            trip.expected_end_at ??
                                            'Open'}
                                    </span>
                                </span>
                                <span
                                    className="trf-overview-meta__divider"
                                    aria-hidden
                                />
                                <span className="trf-overview-meta__item">
                                    <span className="trf-overview-meta__label">
                                        Truck
                                    </span>
                                    <span className="trf-overview-meta__value">
                                        {trip.vehicle_registration ?? '—'}
                                    </span>
                                </span>
                                <span
                                    className="trf-overview-meta__divider"
                                    aria-hidden
                                />
                                <span className="trf-overview-meta__item">
                                    <span className="trf-overview-meta__label">
                                        Driver
                                    </span>
                                    <span className="trf-overview-meta__value">
                                        {trip.driver_name ?? '—'}
                                        {trip.is_substitute_driver
                                            ? ' (Substitute)'
                                            : ''}
                                    </span>
                                </span>
                            </div>

                            <div className="trf-summary-grid--compact">
                                <div className="trf-summary-tile trf-summary-tile--accent">
                                    <span className="trf-summary-tile__label">
                                        Customer
                                    </span>
                                    <span className="trf-summary-tile__value">
                                        {trip.customer_name ?? '—'}
                                    </span>
                                    <span className="trf-summary-tile__sub">
                                        Bilty{' '}
                                        <Link
                                            href={urls.lr_show}
                                            className="text-[#2D8CFF] underline"
                                        >
                                            {trip.lr_number ?? '—'}
                                        </Link>{' '}
                                        ({trip.lr_status_label ?? '—'})
                                    </span>
                                </div>

                                <div className="trf-summary-tile trf-summary-tile--diesel">
                                    <span className="trf-summary-tile__label">
                                        Expected Diesel
                                    </span>
                                    <span className="trf-summary-tile__value">
                                        {trip.planned_diesel_liters
                                            ? `${Number(trip.planned_diesel_liters).toLocaleString('en-IN', { maximumFractionDigits: 2 })} LTR`
                                            : '—'}
                                    </span>
                                    <span className="trf-summary-tile__sub">
                                        {permissions.can_view_freight &&
                                        trip.diesel_rate_per_liter
                                            ? `${formatRate(trip.diesel_rate_per_liter)}/LTR`
                                            : ''}
                                        {permissions.can_view_freight &&
                                        trip.diesel_rate_per_liter &&
                                        trip.planned_mileage_km_per_liter
                                            ? ' · '
                                            : ''}
                                        {trip.planned_mileage_km_per_liter
                                            ? `${trip.planned_mileage_km_per_liter} KM/LTR`
                                            : !trip.diesel_rate_per_liter
                                              ? 'Planned mileage —'
                                              : ''}
                                    </span>
                                </div>

                                <div className="trf-summary-tile">
                                    <span className="trf-summary-tile__label">
                                        Freight
                                    </span>
                                    <span className="trf-summary-tile__value">
                                        {permissions.can_view_freight &&
                                        trip.lr_freight_total
                                            ? formatAmount(
                                                  trip.lr_freight_total,
                                              )
                                            : '—'}
                                    </span>
                                </div>

                                <div className="trf-summary-tile trf-summary-tile--loadmix">
                                    <span className="trf-summary-tile__label">
                                        {loadMixCounts.total > 0
                                            ? 'Load Mix'
                                            : 'Operations'}
                                    </span>
                                    {loadMixCounts.total > 0 ? (
                                        <div className="trf-meters-pair">
                                            <div className="trf-meters-pair__row">
                                                <span className="trf-meters-pair__key">
                                                    Loaded
                                                </span>
                                                <span className="trf-meters-pair__val">
                                                    {loadMixCounts.loaded}
                                                </span>
                                            </div>
                                            <div className="trf-meters-pair__row">
                                                <span className="trf-meters-pair__key">
                                                    Empty
                                                </span>
                                                <span className="trf-meters-pair__val">
                                                    {loadMixCounts.empty}
                                                </span>
                                            </div>
                                        </div>
                                    ) : (
                                        <span className="trf-summary-tile__value">
                                            {tripTypeLabel(trip.trip_type)} ·{' '}
                                            {trip.bilties?.length ?? 1} Bilty
                                        </span>
                                    )}
                                </div>

                                <div className="trf-summary-tile trf-summary-tile--meters">
                                    <span className="trf-summary-tile__label">
                                        Meter Readings
                                    </span>
                                    <div className="trf-meters-pair">
                                        <div className="trf-meters-pair__row">
                                            <span className="trf-meters-pair__key">
                                                Start
                                            </span>
                                            <span className="trf-meters-pair__val">
                                                {trip.starting_odometer
                                                    ? `${trip.starting_odometer} km`
                                                    : trip.planned_starting_odometer
                                                      ? `${trip.planned_starting_odometer} (Plan)`
                                                      : '—'}
                                            </span>
                                        </div>
                                        <div className="trf-meters-pair__row">
                                            <span className="trf-meters-pair__key">
                                                End
                                            </span>
                                            <span className="trf-meters-pair__val">
                                                {trip.ending_odometer
                                                    ? `${trip.ending_odometer} km`
                                                    : '—'}
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div className="trf-summary-tile trf-summary-tile--distance">
                                    <span className="trf-summary-tile__label">
                                        Distance
                                    </span>
                                    <span className="trf-summary-tile__value">
                                        {trip.trip_distance
                                            ? `${trip.trip_distance} km`
                                            : trip.expected_distance
                                              ? `${trip.expected_distance} km`
                                              : '—'}
                                    </span>
                                    <span className="trf-summary-tile__sub">
                                        {trip.trip_distance
                                            ? 'End − Start'
                                            : trip.expected_distance
                                              ? 'Planned KM'
                                              : 'Pending completion'}
                                    </span>
                                </div>
                            </div>

                            {podAttachments.length > 0 ||
                            trip.lr_status === 'delivered' ||
                            trip.lr_status === 'invoiced' ? (
                                <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-white px-3 py-2 text-xs">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <strong className="text-slate-700">
                                            Proof of Delivery (POD):
                                        </strong>
                                        {podAttachments.length > 0 ? (
                                            podAttachments.map((pod) => (
                                                <span
                                                    key={pod.id}
                                                    className="inline-flex items-center gap-1.5 rounded-md border border-emerald-200 bg-emerald-50/70 px-2 py-0.5 text-emerald-900"
                                                >
                                                    <span>
                                                        {pod.label ??
                                                            pod.file_name ??
                                                            'POD'}
                                                    </span>
                                                    {pod.download_url ? (
                                                        <a
                                                            href={
                                                                pod.download_url
                                                            }
                                                            className="inline-flex items-center text-emerald-700 hover:underline"
                                                            title="Download POD"
                                                        >
                                                            <Download className="size-3" />
                                                        </a>
                                                    ) : null}
                                                </span>
                                            ))
                                        ) : (
                                            <span className="text-amber-700">
                                                No POD uploaded yet.
                                            </span>
                                        )}
                                    </div>
                                    {lrDocumentDrawer ? (
                                        <button
                                            type="button"
                                            onClick={() => setLrDocsOpen(true)}
                                            className="font-semibold text-[#2D8CFF] hover:underline"
                                        >
                                            {podAttachments.length > 0
                                                ? 'Manage POD / Docs'
                                                : '+ Upload POD'}
                                        </button>
                                    ) : null}
                                </div>
                            ) : null}

                            {trip.route_legs && trip.route_legs.length > 0 ? (
                                <div className="mt-2.5 overflow-x-auto rounded-lg border border-slate-200 bg-white">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-slate-200 bg-slate-50 text-slate-500">
                                            <tr>
                                                <th className="px-2.5 py-1.5">
                                                    Leg
                                                </th>
                                                <th className="px-2.5 py-1.5">
                                                    Route
                                                </th>
                                                <th className="px-2.5 py-1.5">
                                                    Load
                                                </th>
                                                {permissions.can_view_freight ? (
                                                    <th className="px-2.5 py-1.5 text-right">
                                                        Freight
                                                    </th>
                                                ) : null}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {trip.route_legs.map((leg) => (
                                                <tr
                                                    key={leg.id}
                                                    className="border-t border-slate-100"
                                                >
                                                    <td className="px-2.5 py-1.5 font-semibold">
                                                        #{leg.sequence_no}{' '}
                                                        {leg.is_empty_leg
                                                            ? 'Empty'
                                                            : leg.is_return_leg
                                                              ? 'Return'
                                                              : 'Outward'}
                                                    </td>
                                                    <td className="px-2.5 py-1.5">
                                                        {leg.from_station_name ??
                                                            '—'}{' '}
                                                        →{' '}
                                                        {leg.to_station_name ??
                                                            '—'}
                                                    </td>
                                                    <td className="px-2.5 py-1.5">
                                                        {leg.is_empty_leg
                                                            ? 'Empty deadhead'
                                                            : 'Loaded'}
                                                    </td>
                                                    {permissions.can_view_freight ? (
                                                        <td className="px-2.5 py-1.5 text-right tabular-nums">
                                                            {formatAmount(
                                                                leg.freight_amount,
                                                            )}
                                                        </td>
                                                    ) : null}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ) : null}

                            {trip.bilties && trip.bilties.length > 1 ? (
                                <div className="mt-2.5 overflow-x-auto rounded-lg border border-slate-200 bg-white">
                                    <table className="w-full text-left text-xs">
                                        <thead className="border-b border-slate-200 bg-slate-50 text-slate-500">
                                            <tr>
                                                <th className="px-2.5 py-1.5">
                                                    Bilty No.
                                                </th>
                                                <th className="px-2.5 py-1.5">
                                                    Allocation
                                                </th>
                                                <th className="px-2.5 py-1.5">
                                                    Route
                                                </th>
                                                {permissions.can_view_freight ? (
                                                    <th className="px-2.5 py-1.5 text-right">
                                                        Freight
                                                    </th>
                                                ) : null}
                                                <th className="px-2.5 py-1.5">
                                                    Status
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {trip.bilties.map((b) => (
                                                <tr
                                                    key={b.id}
                                                    className="border-t border-slate-100"
                                                >
                                                    <td className="px-2.5 py-1.5 font-semibold">
                                                        <Link
                                                            href={b.show_url}
                                                            className="text-[#2D8CFF] hover:underline"
                                                        >
                                                            {b.lr_number}
                                                        </Link>
                                                    </td>
                                                    <td className="px-2.5 py-1.5">
                                                        {b.trip_pickup_code &&
                                                        b.trip_drop_code
                                                            ? `${b.trip_pickup_code} → ${b.trip_drop_code}`
                                                            : '—'}
                                                    </td>
                                                    <td className="px-2.5 py-1.5">
                                                        {b.route ??
                                                            `${b.from_station_name ?? '—'} → ${b.to_station_name ?? '—'}`}
                                                    </td>
                                                    {permissions.can_view_freight ? (
                                                        <td className="px-2.5 py-1.5 text-right tabular-nums">
                                                            {formatAmount(
                                                                b.freight_total,
                                                            )}
                                                        </td>
                                                    ) : null}
                                                    <td className="px-2.5 py-1.5">
                                                        {b.status_label}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ) : null}
                        </div>
                    </section>

                    {/* Legacy Step 1: Trip Expenses (.trf-section with amber header & QuickExpensePills) */}
                    <section className="lrf-section">
                        <div className="lrf-section__head trf-section__head--expense">
                            <div className="lrf-section__head-left">
                                <span className="lrf-step-num trf-step-num--expense">
                                    1
                                </span>
                                <div>
                                    <h2 className="lrf-section__title">
                                        Trip Expenses
                                    </h2>
                                    <p className="lrf-section__desc">
                                        Tap a quick preset or record diesel,
                                        toll, loading &amp; vendor expenses
                                    </p>
                                </div>
                            </div>
                            {permissions.can_view_freight ? (
                                <div className="trf-live-total">
                                    Live total:{' '}
                                    {formatAmount(profit.total_expenses)}
                                </div>
                            ) : null}
                        </div>

                        <div className="lrf-section__body trf-section__body--expenses space-y-3">
                            {mutable ? (
                                <div className="rounded-xl border border-slate-200 bg-white p-3">
                                    <div
                                        className="mb-3"
                                        role="group"
                                        aria-label="Expense categories"
                                    >
                                        <div className="flex [scrollbar-width:thin] items-center gap-1.5 overflow-x-auto pb-1.5">
                                            {sortedExpenseCategories.map(
                                                (category, index) => {
                                                    const isSelected =
                                                        expenseCategoryId ===
                                                        category.id;
                                                    const Icon =
                                                        categoryCapsuleIcon(
                                                            category,
                                                        );

                                                    return (
                                                        <button
                                                            key={category.id}
                                                            type="button"
                                                            className={cn(
                                                                'inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium whitespace-nowrap transition-all',
                                                                categoryCapsuleClass(
                                                                    category,
                                                                    index,
                                                                ),
                                                                isSelected &&
                                                                    'ring-2 ring-slate-900 ring-offset-1',
                                                            )}
                                                            onClick={() =>
                                                                handleSelectExpenseCategory(
                                                                    category.id,
                                                                )
                                                            }
                                                        >
                                                            <Icon
                                                                className="size-3.5 shrink-0"
                                                                aria-hidden
                                                            />
                                                            <span>
                                                                {category.name}
                                                            </span>
                                                        </button>
                                                    );
                                                },
                                            )}
                                        </div>
                                    </div>

                                    <form
                                        action={urls.add_expense}
                                        method="post"
                                        onSubmit={confirmOnSubmit(
                                            setExpenseForm,
                                        )}
                                        onReset={() => {
                                            setDieselLitresInput('');
                                            setDieselRateInput('');
                                        }}
                                        className="grid gap-3 md:grid-cols-4"
                                    >
                                        <div className="space-y-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <Label htmlFor="expense_category_id">
                                                    Expense category
                                                </Label>
                                                {canQuickCreateCatalogues &&
                                                urls.expense_categories_store ? (
                                                    <button
                                                        type="button"
                                                        className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                                        onClick={() =>
                                                            setExpenseCategoryQuickCreateOpen(
                                                                true,
                                                            )
                                                        }
                                                    >
                                                        + Add
                                                    </button>
                                                ) : null}
                                            </div>
                                            <select
                                                id="expense_category_id"
                                                name="expense_category_id"
                                                required
                                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                                value={expenseCategoryId}
                                                onChange={(event) =>
                                                    handleSelectExpenseCategory(
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="" disabled>
                                                    Select category
                                                </option>
                                                {sortedExpenseCategories.map(
                                                    (category) => (
                                                        <option
                                                            key={category.id}
                                                            value={category.id}
                                                        >
                                                            {category.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </div>

                                        <div className="space-y-1">
                                            <Label htmlFor="expense_date">
                                                Expense date
                                            </Label>
                                            <Input
                                                id="expense_date"
                                                name="expense_date"
                                                type="date"
                                                defaultValue={todayIsoLocal()}
                                                required
                                            />
                                        </div>

                                        <div className="space-y-1">
                                            <Label htmlFor="payment_mode_id">
                                                Payment mode
                                            </Label>
                                            <select
                                                id="payment_mode_id"
                                                name="payment_mode_id"
                                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                                defaultValue=""
                                            >
                                                <option value="">
                                                    Optional
                                                </option>
                                                {formOptions.payment_modes.map(
                                                    (mode) => (
                                                        <option
                                                            key={mode.id}
                                                            value={mode.id}
                                                        >
                                                            {mode.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </div>

                                        <div className="space-y-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <Label htmlFor="paid_from_bank_cash_account_id">
                                                    Bank / cash account
                                                </Label>
                                                {canQuickCreateBankCash ? (
                                                    <button
                                                        type="button"
                                                        className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                                        onClick={() =>
                                                            setBankCashQuickCreateOpen(
                                                                true,
                                                            )
                                                        }
                                                    >
                                                        + Add
                                                    </button>
                                                ) : null}
                                            </div>
                                            <select
                                                id="paid_from_bank_cash_account_id"
                                                name="paid_from_bank_cash_account_id"
                                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                                value={
                                                    paidFromBankCashAccountId
                                                }
                                                onChange={(event) =>
                                                    setPaidFromBankCashAccountId(
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Optional
                                                </option>
                                                {bankCashAccounts.map(
                                                    (account) => (
                                                        <option
                                                            key={account.id}
                                                            value={account.id}
                                                        >
                                                            {account.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </div>

                                        <div className="space-y-1">
                                            <Label
                                                htmlFor="vendor_party_id"
                                                required={isCreditPayable}
                                            >
                                                Vendor / Fuel Pump
                                            </Label>
                                            <select
                                                id="vendor_party_id"
                                                name="vendor_party_id"
                                                required={isCreditPayable}
                                                className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                                value={vendorPartyId}
                                                onChange={(event) =>
                                                    setVendorPartyId(
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Optional
                                                </option>
                                                {(
                                                    formOptions.vendors ?? []
                                                ).map((vendor) => (
                                                    <option
                                                        key={vendor.id}
                                                        value={vendor.id}
                                                    >
                                                        {vendor.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>

                                        {isDiesel ? (
                                            <>
                                                <div className="space-y-1">
                                                    <Label htmlFor="diesel_litres">
                                                        Fuel quantity (L)
                                                    </Label>
                                                    <NumericInput
                                                        id="diesel_litres"
                                                        name="diesel_litres"
                                                        decimals={3}
                                                        value={
                                                            dieselLitresInput
                                                        }
                                                        onChange={
                                                            setDieselLitresInput
                                                        }
                                                        aria-required
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="diesel_rate_per_litre">
                                                        Rate / litre
                                                    </Label>
                                                    <NumericInput
                                                        id="diesel_rate_per_litre"
                                                        name="diesel_rate_per_litre"
                                                        decimals={2}
                                                        value={dieselRateInput}
                                                        onChange={
                                                            setDieselRateInput
                                                        }
                                                        aria-required
                                                    />
                                                    {liveDieselAmountPreview ? (
                                                        <p className="text-xs font-semibold text-emerald-700">
                                                            Amount:{' '}
                                                            {formatAmount(
                                                                liveDieselAmountPreview,
                                                            )}
                                                        </p>
                                                    ) : null}
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="diesel_odometer">
                                                        Odometer (KM)
                                                    </Label>
                                                    <NumericInput
                                                        decimals={1}
                                                        min={0}
                                                        id="diesel_odometer"
                                                        name="diesel_odometer"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="planned_diesel_quantity">
                                                        Expected quantity (L)
                                                    </Label>
                                                    <NumericInput
                                                        decimals={3}
                                                        min={0}
                                                        id="planned_diesel_quantity"
                                                        name="planned_diesel_quantity"
                                                        placeholder="Optional"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label htmlFor="planned_diesel_rate">
                                                        Expected rate / litre
                                                    </Label>
                                                    <NumericInput
                                                        decimals={2}
                                                        min={0}
                                                        id="planned_diesel_rate"
                                                        name="planned_diesel_rate"
                                                        placeholder="Optional"
                                                    />
                                                </div>
                                            </>
                                        ) : (
                                            <div className="space-y-1">
                                                <Label htmlFor="amount">
                                                    Amount
                                                </Label>
                                                <NumericInput
                                                    decimals={2}
                                                    min={0.01}
                                                    id="amount"
                                                    name="amount"
                                                    required
                                                />
                                            </div>
                                        )}

                                        <div className="space-y-1 md:col-span-2">
                                            <Label htmlFor="remarks">
                                                Remarks / Note
                                            </Label>
                                            <Input
                                                id="remarks"
                                                name="remarks"
                                                placeholder="Optional notes"
                                            />
                                        </div>

                                        <div className="flex flex-wrap items-center gap-4 pt-1 md:col-span-3">
                                            <label className="flex items-center gap-2 text-xs font-medium text-slate-700">
                                                <input
                                                    type="checkbox"
                                                    name="is_credit_payable"
                                                    value="1"
                                                    checked={isCreditPayable}
                                                    onChange={(event) =>
                                                        setIsCreditPayable(
                                                            event.target
                                                                .checked,
                                                        )
                                                    }
                                                />
                                                Credit Payable (vendor due)
                                            </label>
                                            <label className="flex items-center gap-2 text-xs font-medium text-slate-700">
                                                <input
                                                    type="checkbox"
                                                    name="is_diesel"
                                                    value="1"
                                                    checked={isDiesel}
                                                    onChange={(event) =>
                                                        setIsDiesel(
                                                            event.target
                                                                .checked,
                                                        )
                                                    }
                                                />
                                                Diesel expense (litres × rate)
                                            </label>
                                        </div>

                                        <div className="flex items-center justify-end">
                                            <Button
                                                type="submit"
                                                className="w-full bg-[#2FB36F] text-white hover:bg-[#279960]"
                                            >
                                                Save expense
                                            </Button>
                                        </div>

                                        {errors?.amount ? (
                                            <p className="text-sm text-destructive md:col-span-4">
                                                {errors.amount}
                                            </p>
                                        ) : null}
                                        {errors?.diesel_litres ? (
                                            <p className="text-sm text-destructive md:col-span-4">
                                                {errors.diesel_litres}
                                            </p>
                                        ) : null}
                                    </form>
                                </div>
                            ) : null}

                            <div className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                                <TripExpensesTable
                                    headers={expenseTableHeaders(mutable)}
                                    empty="No expenses recorded yet. Tap a preset pill above to add one."
                                >
                                    {expenses.map((expense) => (
                                        <tr key={expense.id}>
                                            <td>
                                                {expense.expense_date ?? '—'}
                                            </td>
                                            <td>
                                                {expense.category_name ?? '—'}
                                                {expense.is_diesel
                                                    ? ' · Diesel'
                                                    : ''}
                                                {expense.vendor_name
                                                    ? ` · ${expense.vendor_name}`
                                                    : ''}
                                                {expense.is_credit_payable
                                                    ? expense.settled_at
                                                        ? ' · Credit (Settled)'
                                                        : ' · Credit Payable'
                                                    : ''}
                                                {expense.payment_mode
                                                    ? ` · ${expense.payment_mode}`
                                                    : ''}
                                            </td>
                                            <td>
                                                {expense.diesel_odometer ?? '—'}
                                            </td>
                                            <td>
                                                {expense.is_diesel &&
                                                expense.diesel_litres
                                                    ? expense.diesel_litres
                                                    : '—'}
                                            </td>
                                            <td>
                                                {formatRate(
                                                    expense.diesel_rate_per_litre,
                                                )}
                                            </td>
                                            <td className="font-semibold tabular-nums">
                                                {formatAmount(expense.amount)}
                                            </td>
                                            <td className="text-muted-foreground">
                                                {expense.remarks ?? '—'}
                                            </td>
                                            {mutable ? (
                                                <td className="text-right">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        {!expense.settled_at &&
                                                        urls.update_expense ? (
                                                            <Button
                                                                type="button"
                                                                variant="outline"
                                                                size="sm"
                                                                onClick={() =>
                                                                    openEditExpense(
                                                                        expense,
                                                                    )
                                                                }
                                                            >
                                                                Edit
                                                            </Button>
                                                        ) : null}
                                                        <Button
                                                            type="button"
                                                            variant="destructive"
                                                            size="sm"
                                                            onClick={() =>
                                                                setExpenseToRemove(
                                                                    expense,
                                                                )
                                                            }
                                                        >
                                                            Remove
                                                        </Button>
                                                    </div>
                                                </td>
                                            ) : null}
                                        </tr>
                                    ))}
                                </TripExpensesTable>
                            </div>
                        </div>
                    </section>

                    {/* Legacy Profitability + Diesel Variance Row */}
                    <div className="grid gap-3 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                        {permissions.can_view_freight ? (
                            <section className="lrf-section">
                                <div className="lrf-section__head trf-section__head--profit">
                                    <div className="lrf-section__head-left">
                                        <span className="lrf-step-num trf-step-num--profit">
                                            <TrendingUp
                                                className="size-4"
                                                aria-hidden
                                            />
                                        </span>
                                        <div>
                                            <h2 className="lrf-section__title">
                                                Trip Profitability
                                            </h2>
                                            <p className="lrf-section__desc">
                                                Freight vs recorded expenses
                                            </p>
                                        </div>
                                    </div>
                                    <span
                                        className={cn(
                                            'trf-profit-badge',
                                            isProfit ? 'is-profit' : 'is-loss',
                                        )}
                                    >
                                        {isProfit ? 'Profit' : 'Loss'}{' '}
                                        {formatAmount(Math.abs(netProfitNum))}
                                    </span>
                                </div>
                                <div className="trf-section__body--profit">
                                    <div className="trf-profit-grid">
                                        <div className="trf-profit-stat">
                                            <span className="trf-profit-stat__label">
                                                Freight &amp; Charges
                                            </span>
                                            <span className="trf-profit-stat__value">
                                                {formatAmount(totalRevenue)}
                                            </span>
                                        </div>
                                        <div className="trf-profit-stat">
                                            <span className="trf-profit-stat__label">
                                                Total Expenses
                                            </span>
                                            <span className="trf-profit-stat__value trf-profit-stat__value--expense">
                                                {formatAmount(
                                                    profit.total_expenses,
                                                )}
                                            </span>
                                        </div>
                                        <div className="trf-profit-stat trf-profit-stat--result">
                                            <span className="trf-profit-stat__label">
                                                {isProfit
                                                    ? 'Net Profit'
                                                    : 'Net Loss'}
                                            </span>
                                            <span
                                                className={cn(
                                                    'trf-profit-stat__value',
                                                    isProfit
                                                        ? 'is-profit'
                                                        : 'is-loss',
                                                )}
                                            >
                                                {formatAmount(
                                                    profit.trip_profit,
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="trf-profit-bar" aria-hidden>
                                        <span
                                            className="trf-profit-bar__freight"
                                            style={{
                                                width: `${profitBarFreightPct}%`,
                                            }}
                                        />
                                        <span
                                            className="trf-profit-bar__expense"
                                            style={{
                                                width: `${profitBarExpensePct}%`,
                                            }}
                                        />
                                    </div>
                                    <div className="trf-profit-legend">
                                        <span>
                                            <i className="trf-dot trf-dot--freight" />
                                            Freight (
                                            {formatAmount(
                                                profit.agreed_freight,
                                            )}
                                            )
                                        </span>
                                        <span>
                                            <i className="trf-dot trf-dot--expense" />
                                            Diesel (
                                            {formatAmount(profit.diesel_cost)})
                                            + Other (
                                            {formatAmount(
                                                profit.other_expenses,
                                            )}
                                            )
                                        </span>
                                        <span className="trf-profit-legend__margin">
                                            Margin {profitMarginLabel}
                                        </span>
                                    </div>
                                </div>
                            </section>
                        ) : null}

                        <TripDieselCard
                            profit={profit}
                            dieselLitres={
                                profit.diesel_litres_total ?? dieselLitres
                            }
                            distanceKm={
                                profit.trip_distance ?? trip.trip_distance
                            }
                        />
                    </div>

                    {/* Step 2: Driver Advances & Settlement */}
                    {mutable &&
                    permissions.can_view_freight &&
                    urls.driver_advance_store ? (
                        <section className="lrf-section">
                            <div className="lrf-section__head">
                                <div className="lrf-section__head-left">
                                    <span className="lrf-step-num">2</span>
                                    <div>
                                        <h2 className="lrf-section__title">
                                            Driver Advances &amp; Settlement
                                        </h2>
                                        <p className="lrf-section__desc">
                                            Issue trip advance, record expense
                                            settlement, or capture cash recovery
                                        </p>
                                    </div>
                                </div>
                                {urls.driver_settlement_print ? (
                                    <Button asChild variant="outline" size="sm">
                                        <Link
                                            href={urls.driver_settlement_print}
                                        >
                                            Print Settlement
                                        </Link>
                                    </Button>
                                ) : null}
                            </div>
                            <div className="lrf-section__body space-y-3">
                                {trip.driver_trip_balance ? (
                                    <div className="grid gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs sm:grid-cols-5">
                                        <div>
                                            <span className="block text-slate-500">
                                                Planned Advance
                                            </span>
                                            <strong className="text-slate-900 tabular-nums">
                                                {trip.driver_trip_balance
                                                    .planned_advance
                                                    ? formatAmount(
                                                          trip
                                                              .driver_trip_balance
                                                              .planned_advance,
                                                      )
                                                    : '—'}
                                            </strong>
                                        </div>
                                        <div>
                                            <span className="block text-slate-500">
                                                Advances Paid
                                            </span>
                                            <strong className="text-slate-900 tabular-nums">
                                                {formatAmount(
                                                    trip.driver_trip_balance
                                                        .advances,
                                                )}
                                            </strong>
                                        </div>
                                        <div>
                                            <span className="block text-slate-500">
                                                Expenses Settled
                                            </span>
                                            <strong className="text-slate-900 tabular-nums">
                                                {formatAmount(
                                                    trip.driver_trip_balance
                                                        .settlements,
                                                )}
                                            </strong>
                                        </div>
                                        <div>
                                            <span className="block text-slate-500">
                                                Cash Recovered
                                            </span>
                                            <strong className="text-slate-900 tabular-nums">
                                                {formatAmount(
                                                    trip.driver_trip_balance
                                                        .recoveries,
                                                )}
                                            </strong>
                                        </div>
                                        <div>
                                            <span className="block text-slate-500">
                                                Net Driver Balance
                                            </span>
                                            <strong className="text-slate-900 tabular-nums">
                                                {formatAmount(
                                                    trip.driver_trip_balance
                                                        .net_balance,
                                                )}
                                            </strong>
                                        </div>
                                    </div>
                                ) : null}

                                <form
                                    action={urls.driver_advance_store}
                                    method="post"
                                    onSubmit={confirmOnSubmit(
                                        setDriverEntryForm,
                                    )}
                                    className="grid gap-3 md:grid-cols-3"
                                >
                                    <input
                                        type="hidden"
                                        name="trip_id"
                                        value={trip.id}
                                    />
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="adv_driver_party_id"
                                            required
                                        >
                                            Driver
                                        </Label>
                                        <select
                                            id="adv_driver_party_id"
                                            name="driver_party_id"
                                            defaultValue={
                                                trip.driver_party_id ?? ''
                                            }
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="">
                                                Select driver
                                            </option>
                                            {(formOptions.drivers ?? []).map(
                                                (driver) => (
                                                    <option
                                                        key={driver.id}
                                                        value={driver.id}
                                                    >
                                                        {driver.name}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="adv_entry_type"
                                            required
                                        >
                                            Entry Type
                                        </Label>
                                        <select
                                            id="adv_entry_type"
                                            name="entry_type"
                                            required
                                            value={advEntryType}
                                            onChange={(e) => {
                                                const nextType = e.target.value;
                                                setAdvEntryType(nextType);
                                                setAdvPaymentMode(
                                                    nextType === 'settlement'
                                                        ? 'adjustment'
                                                        : 'cash',
                                                );
                                            }}
                                            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="advance">
                                                Advance Paid
                                            </option>
                                            <option value="settlement">
                                                Expense Settlement
                                            </option>
                                            <option value="recovery">
                                                Cash Recovery
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="adv_amount" required>
                                            Amount
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0.01}
                                            id="adv_amount"
                                            name="amount"
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="adv_entry_date">
                                            Entry Date
                                        </Label>
                                        <Input
                                            id="adv_entry_date"
                                            name="entry_date"
                                            type="date"
                                            defaultValue={todayIsoLocal()}
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="adv_payment_mode">
                                            Payment Mode
                                        </Label>
                                        <select
                                            id="adv_payment_mode"
                                            name="payment_mode"
                                            value={advPaymentMode}
                                            onChange={(e) =>
                                                setAdvPaymentMode(
                                                    e.target.value,
                                                )
                                            }
                                            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="cash">Cash</option>
                                            <option value="bank">Bank</option>
                                            <option value="adjustment">
                                                Adjustment
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="adv_bank_cash_account_id">
                                            Bank / Cash Account
                                        </Label>
                                        <select
                                            id="adv_bank_cash_account_id"
                                            name="bank_cash_account_id"
                                            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                            defaultValue=""
                                        >
                                            <option value="">
                                                Adjustment / None
                                            </option>
                                            {bankCashAccounts.map((account) => (
                                                <option
                                                    key={account.id}
                                                    value={account.id}
                                                >
                                                    {account.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1 md:col-span-2">
                                        <Label htmlFor="adv_remark">
                                            Remark
                                        </Label>
                                        <Input
                                            id="adv_remark"
                                            name="remark"
                                            placeholder="Optional advance/settlement note"
                                        />
                                    </div>
                                    <div className="flex items-end">
                                        <Button
                                            type="submit"
                                            variant="secondary"
                                            className="w-full"
                                        >
                                            Record Driver Entry
                                        </Button>
                                    </div>
                                    {errors?.bank_cash_account_id ? (
                                        <p className="text-sm text-destructive md:col-span-3">
                                            {errors.bank_cash_account_id}
                                        </p>
                                    ) : null}
                                    {errors?.driver_party_id ? (
                                        <p className="text-sm text-destructive md:col-span-3">
                                            {errors.driver_party_id}
                                        </p>
                                    ) : null}
                                </form>

                                {driverAdvances &&
                                driverAdvances.entries.length > 0 ? (
                                    <ul className="divide-y rounded-md border text-xs">
                                        {driverAdvances.entries.map((entry) => (
                                            <li
                                                key={entry.id}
                                                className="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                                            >
                                                <span>
                                                    {entry.entry_date} ·{' '}
                                                    {entry.driver_name ??
                                                        'Driver'}{' '}
                                                    ({entry.entry_type})
                                                </span>
                                                <span className="font-medium">
                                                    {formatAmount(entry.amount)}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                ) : null}
                            </div>
                        </section>
                    ) : null}

                    {/* Step 3: Credit Vendor Payables */}
                    {mutable &&
                    permissions.can_view_freight &&
                    urls.vendor_payment_store &&
                    vendorPayables &&
                    vendorPayables.unpaid_expenses.length > 0 ? (
                        <section className="lrf-section">
                            <div className="lrf-section__head">
                                <div className="lrf-section__head-left">
                                    <span className="lrf-step-num">3</span>
                                    <div>
                                        <h2 className="lrf-section__title">
                                            Credit Vendor Payables
                                        </h2>
                                        <p className="lrf-section__desc">
                                            Settle unpaid fuel pump or vendor
                                            credit expenses
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div className="lrf-section__body">
                                <form
                                    action={urls.vendor_payment_store}
                                    method="post"
                                    onSubmit={confirmOnSubmit(
                                        setVendorPaymentForm,
                                    )}
                                    className="grid gap-3 md:grid-cols-3"
                                >
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="vp_vendor_party_id"
                                            required
                                        >
                                            Vendor
                                        </Label>
                                        <select
                                            id="vp_vendor_party_id"
                                            name="vendor_party_id"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        >
                                            <option value="">
                                                Select vendor
                                            </option>
                                            {vendorPayables.vendor_balances
                                                .filter(
                                                    (v) =>
                                                        Number(
                                                            v.balance_due ?? 0,
                                                        ) > 0,
                                                )
                                                .map((v) => (
                                                    <option
                                                        key={v.vendor_party_id}
                                                        value={
                                                            v.vendor_party_id
                                                        }
                                                    >
                                                        {v.vendor_name} (Due{' '}
                                                        {formatAmount(
                                                            v.balance_due,
                                                        )}
                                                        )
                                                    </option>
                                                ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="vp_amount" required>
                                            Payment Amount
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0.01}
                                            id="vp_amount"
                                            name="amount"
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="vp_bank_cash_account_id"
                                            required
                                        >
                                            Bank / Cash Account
                                        </Label>
                                        <select
                                            id="vp_bank_cash_account_id"
                                            name="bank_cash_account_id"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                            defaultValue={
                                                bankCashAccounts[0]?.id ?? ''
                                            }
                                        >
                                            {bankCashAccounts.map((account) => (
                                                <option
                                                    key={account.id}
                                                    value={account.id}
                                                >
                                                    {account.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="md:col-span-3">
                                        <Button
                                            type="submit"
                                            variant="secondary"
                                        >
                                            Pay Vendor Balance
                                        </Button>
                                    </div>
                                </form>
                            </div>
                        </section>
                    ) : null}
                </div>
            </LrfPage>

            {statusDialogOpen &&
            urls.change_status &&
            (trip.next_lr_status === 'in_progress' ||
                trip.next_lr_status === 'delivered') ? (
                <OwnFleetTripMovementDialog
                    kind={
                        trip.next_lr_status === 'in_progress'
                            ? 'dispatch'
                            : 'complete'
                    }
                    endpoint={{
                        type: 'bilty',
                        url: urls.change_status,
                        returnTo: 'expenses',
                    }}
                    subject={tripSubject}
                    currentStatusLabel={
                        trip.lr_status_label ?? tripStatusLabel(trip.status)
                    }
                    plan={{
                        plannedStartingOdometer: trip.planned_starting_odometer,
                        expectedDistance: trip.expected_distance,
                        startAt: trip.start_at ?? trip.lr_date,
                        startAtInput: trip.start_at_input,
                        expectedEndAt: trip.expected_end_at,
                        expectedEndAtInput: trip.expected_end_at_input,
                        dieselBudget: permissions.can_view_freight
                            ? trip.diesel_budget
                            : null,
                        driverAdvance: permissions.can_view_freight
                            ? trip.planned_driver_advance
                            : null,
                        hasPod: trip.has_pod,
                        podCount: trip.pod_count,
                    }}
                    reconciliationReady={trip.reconciliation_ready !== false}
                    onClose={() => setStatusDialogOpen(false)}
                />
            ) : null}

            {expenseForm ? (
                <OwnFleetExpenseConfirmDialog
                    form={expenseForm}
                    subject={tripSubject}
                    options={formOptions}
                    totals={expenseTotals}
                    canViewFreight={permissions.can_view_freight}
                    onSuccess={() => expenseForm.reset()}
                    onClose={() => setExpenseForm(null)}
                />
            ) : null}

            {expenseToRemove ? (
                <OwnFleetExpenseRemoveDialog
                    expense={expenseToRemove}
                    subject={tripSubject}
                    url={urls.remove_expense.replace(
                        'EXPENSE_ID',
                        expenseToRemove.id,
                    )}
                    totals={expenseTotals}
                    canViewFreight={permissions.can_view_freight}
                    onClose={() => setExpenseToRemove(null)}
                />
            ) : null}

            {expenseToEdit && editExpenseState ? (
                <ConfirmationDialog
                    open={true}
                    tone="payment"
                    onOpenChange={(open: boolean) => {
                        if (!open && !editSaving) {
                            setExpenseToEdit(null);
                        }
                    }}
                    title={`Edit ${expenseToEdit.category_name ?? 'Trip'} Expense`}
                    description="Update expense details. Accounting entries will be adjusted automatically."
                    confirmLabel="Save Changes"
                    processing={editSaving}
                    onConfirm={submitEditExpense}
                >
                    <div className="grid gap-3 text-sm sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="edit_expense_category_id">
                                Category
                            </Label>
                            <select
                                id="edit_expense_category_id"
                                value={editExpenseState.expense_category_id}
                                onChange={(e) =>
                                    setEditExpenseState((s) =>
                                        s
                                            ? {
                                                  ...s,
                                                  expense_category_id:
                                                      e.target.value,
                                              }
                                            : s,
                                    )
                                }
                                className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                            >
                                {editCategoryChoices.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="edit_expense_date">Date</Label>
                            <input
                                id="edit_expense_date"
                                type="date"
                                value={editExpenseState.expense_date}
                                onChange={(e) =>
                                    setEditExpenseState((s) =>
                                        s
                                            ? {
                                                  ...s,
                                                  expense_date: e.target.value,
                                              }
                                            : s,
                                    )
                                }
                                className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                            />
                        </div>
                        {editIsDiesel ? (
                            <>
                                <div className="space-y-1">
                                    <Label htmlFor="edit_diesel_litres">
                                        Fuel quantity (L)
                                    </Label>
                                    <NumericInput
                                        id="edit_diesel_litres"
                                        decimals={3}
                                        className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                        value={editExpenseState.diesel_litres}
                                        onChange={(value) =>
                                            setEditExpenseState((s) =>
                                                s
                                                    ? {
                                                          ...s,
                                                          diesel_litres: value,
                                                      }
                                                    : s,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="edit_diesel_rate">
                                        Rate / litre
                                    </Label>
                                    <NumericInput
                                        id="edit_diesel_rate"
                                        decimals={2}
                                        className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                        value={
                                            editExpenseState.diesel_rate_per_litre
                                        }
                                        onChange={(value) =>
                                            setEditExpenseState((s) =>
                                                s
                                                    ? {
                                                          ...s,
                                                          diesel_rate_per_litre:
                                                              value,
                                                      }
                                                    : s,
                                            )
                                        }
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="edit_diesel_odometer">
                                        Odometer (KM)
                                    </Label>
                                    <NumericInput
                                        id="edit_diesel_odometer"
                                        decimals={1}
                                        className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                        value={editExpenseState.diesel_odometer}
                                        onChange={(value) =>
                                            setEditExpenseState((s) =>
                                                s
                                                    ? {
                                                          ...s,
                                                          diesel_odometer:
                                                              value,
                                                      }
                                                    : s,
                                            )
                                        }
                                    />
                                </div>
                            </>
                        ) : (
                            <div className="space-y-1">
                                <Label htmlFor="edit_expense_amount">
                                    Amount
                                </Label>
                                <NumericInput
                                    id="edit_expense_amount"
                                    decimals={2}
                                    className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                                    value={editExpenseState.amount}
                                    onChange={(value) =>
                                        setEditExpenseState((s) =>
                                            s
                                                ? {
                                                      ...s,
                                                      amount: value,
                                                  }
                                                : s,
                                        )
                                    }
                                />
                            </div>
                        )}
                        <div className="space-y-1 sm:col-span-2">
                            <Label htmlFor="edit_expense_remarks">
                                Remarks
                            </Label>
                            <input
                                id="edit_expense_remarks"
                                type="text"
                                value={editExpenseState.remarks}
                                onChange={(e) =>
                                    setEditExpenseState((s) =>
                                        s
                                            ? { ...s, remarks: e.target.value }
                                            : s,
                                    )
                                }
                                className="w-full rounded-md border border-border px-2 py-1.5 text-sm"
                            />
                        </div>
                        {editError ? (
                            <p className="text-xs font-medium text-red-600 sm:col-span-2">
                                {editError}
                            </p>
                        ) : null}
                    </div>
                </ConfirmationDialog>
            ) : null}

            {driverEntryForm ? (
                <OwnFleetDriverEntryDialog
                    form={driverEntryForm}
                    subject={tripSubject}
                    drivers={formOptions.drivers ?? []}
                    bankCashAccounts={formOptions.bank_cash_accounts}
                    balance={trip.driver_trip_balance ?? null}
                    onSuccess={() => {
                        driverEntryForm.reset();
                        setAdvEntryType('advance');
                        setAdvPaymentMode('cash');
                    }}
                    onClose={() => setDriverEntryForm(null)}
                />
            ) : null}

            {vendorPaymentForm && vendorPayables ? (
                <OwnFleetVendorPaymentDialog
                    form={vendorPaymentForm}
                    payables={vendorPayables}
                    bankCashAccounts={formOptions.bank_cash_accounts}
                    onSuccess={() => vendorPaymentForm.reset()}
                    onClose={() => setVendorPaymentForm(null)}
                />
            ) : null}

            {documentDrawer ? (
                <DocumentDrawer
                    {...documentDrawer}
                    open={docsOpen}
                    onOpenChange={setDocsOpen}
                />
            ) : null}

            {lrDocumentDrawer ? (
                <DocumentDrawer
                    {...lrDocumentDrawer}
                    open={lrDocsOpen}
                    onOpenChange={setLrDocsOpen}
                />
            ) : null}

            {expenseCategoryQuickCreateOpen && urls.expense_categories_store ? (
                <QuickCreateCatalogueSheet
                    open={expenseCategoryQuickCreateOpen}
                    onOpenChange={setExpenseCategoryQuickCreateOpen}
                    title="Expense Category"
                    storeUrl={urls.expense_categories_store}
                    onCreated={(item: QuickCreatedCatalogueItem) => {
                        const created = {
                            id: item.id,
                            name: item.name,
                            system_key: item.system_key ?? null,
                        };
                        setExpenseCategories((current) => {
                            if (
                                current.some((entry) => entry.id === created.id)
                            ) {
                                return current;
                            }

                            return [...current, created];
                        });
                        setExpenseCategoryId(created.id);
                        const nextIsDiesel = expenseCategoryIsFuel(created);
                        setIsDiesel(nextIsDiesel);
                        if (!nextIsDiesel) {
                            setDieselLitresInput('');
                            setDieselRateInput('');
                        }
                        setExpenseCategoryQuickCreateOpen(false);
                    }}
                />
            ) : null}

            {bankCashQuickCreateOpen && urls.bank_cash_store ? (
                <QuickCreateBankCashSheet
                    open={bankCashQuickCreateOpen}
                    onOpenChange={setBankCashQuickCreateOpen}
                    storeUrl={urls.bank_cash_store}
                    onCreated={(account: QuickCreatedBankCashAccount) => {
                        setBankCashAccounts((current) => {
                            if (
                                current.some((entry) => entry.id === account.id)
                            ) {
                                return current;
                            }

                            return [
                                ...current,
                                { id: account.id, name: account.name },
                            ];
                        });
                        setPaidFromBankCashAccountId(account.id);
                        setBankCashQuickCreateOpen(false);
                    }}
                />
            ) : null}
        </>
    );
}
