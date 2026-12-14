/** Unified FTL (Broker + OwnFleet) customer invoice payloads from `FtlInvoicePresentation`. */

/** Partload invoices display KG; Broker / OwnFleet keep MT presentation. */
export type FtlWeightDisplay = 'kg' | 'mt';

export type FtlCustomer = {
    id: string;
    name: string;
    city: string | null;
    state: string | null;
    gstin: string | null;
    contact_number: string | null;
    address: string | null;
};

export type FtlGoodsRow = {
    name: string;
    charged_weight_kg: string;
    rate_type: string | null;
    /** Null for No-Freight-View users. */
    rate: string | null;
    amount: string | null;
};

export type FtlBilty = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow: 'broker' | 'own_fleet';
    workflow_label: string;
    vehicle_number: string | null;
    from: string | null;
    to: string | null;
    memo_number: string | null;
    pod_number: string | null;
    goods: FtlGoodsRow[];
    charged_weight_kg: string;
    has_multiple_rates: boolean;
    rate_type: string | null;
    rate: string | null;
    bilty_amount: string | null;
    additional_charges: string | null;
    deductions: string | null;
    net_amount: string | null;
};

export type FtlBiltyGroup = {
    key: string;
    memo_number: string | null;
    memo_date: string | null;
    label: string;
    bilty_count: number;
    freight_total: string | null;
    net_total: string | null;
    bilties: FtlBilty[];
};

export type FtlTotals = {
    bilty_count: number;
    charged_weight_kg: string;
    freight_total: string | null;
    charges_total: string | null;
    invoice_charges_total: string | null;
    invoice_deductions_total?: string | null;
    taxable_deductions_total?: string | null;
    deduction_total: string | null;
    taxable_total: string | null;
    invoice_tds_rate_percent: string | null;
    tds_basis_freight: string | null;
    gst_rate_percent: string | null;
    cgst_rate: string | null;
    sgst_rate: string | null;
    igst_rate: string | null;
    cgst_amount: string | null;
    sgst_amount: string | null;
    igst_amount: string | null;
    gst_amount: string | null;
    round_off: string | null;
    invoice_total: string | null;
    supply_type: 'intra_state' | 'inter_state' | null;
    tax_liability: string | null;
    supplier_gstin: string | null;
    supplier_state: string | null;
};

export type FtlPreviousState = {
    invoice_date: string | null;
    due_date: string | null;
    remark: string | null;
    bilties: { id: string; lr_number: string; net_amount: string | null }[];
    totals: {
        bilty_count: number;
        freight_total: string | null;
        charges_total: string | null;
        invoice_charges_total?: string | null;
        invoice_deductions_total?: string | null;
        deduction_total: string | null;
        taxable_total: string | null;
        invoice_tds_rate_percent?: string | null;
        tds_basis_freight?: string | null;
        cgst_amount: string | null;
        sgst_amount: string | null;
        igst_amount: string | null;
        gst_amount: string | null;
        round_off: string | null;
        invoice_total: string | null;
    };
};

export type FtlInvoiceDetails = {
    invoice_date: string;
    due_date: string;
    invoice_number: string;
    remark: string;
    particulars_mode: string;
};

export type FtlCharge = {
    charge_type: string;
    description: string;
    amount: string;
    tax_treatment?: 'taxable';
};

export type FtlDeduction = {
    description: string;
    amount: string;
    tax_treatment: 'taxable';
};
