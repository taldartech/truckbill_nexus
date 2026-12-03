export type ModuleOption = {
    value: string;
    label: string;
    capacity_label: string;
};

export type PlanRow = {
    id: string;
    module: string;
    name: string;
    annual_price: string;
    period_prices: Record<string, string>;
    capacity_units: number;
    is_active: boolean;
    update_url: string | null;
    period_prices_url: string | null;
};

export type AddonRow = {
    id: string;
    code: string;
    addon_type: string;
    parent_mode: string;
    required_parent_modules: string[];
    required_parent_addon_codes: string[];
    charge_type: string;
    name: string;
    description: string | null;
    annual_price: string;
    period_prices: Record<string, string>;
    unit_label: string | null;
    is_quantifiable: boolean;
    min_quantity: number;
    max_quantity: number | null;
    quantity_increment: number;
    available_on_new_purchase: boolean;
    available_on_renewal: boolean;
    credit_units_per_unit: number | null;
    storage_gb_per_unit: number | null;
    is_active: boolean;
    update_url: string | null;
    period_prices_url: string | null;
};

export type BillingPeriodRow = {
    id: string;
    code: string;
    name: string;
    duration_value: number;
    duration_unit: string;
    billing_months: number;
    duration_days: number | null;
    instalment_count: number;
    discount_percent: string;
    is_active: boolean;
    allow_new_purchase: boolean;
    allow_renewal: boolean;
    sort_order: number;
    update_url: string | null;
};

export type CapacityRuleRow = {
    id: string;
    code: string;
    name: string;
    resource_type: string;
    scope_type: string;
    module: string | null;
    aggregation_strategy: string;
    is_enabled: boolean;
    is_unlimited: boolean;
    included_quantity: number;
    effective_from: string | null;
    effective_until: string | null;
    is_active: boolean;
    update_url: string | null;
};

export type DiscountRuleRow = {
    id: string;
    code: string;
    name: string;
    rule_type: string;
    discount_method: string;
    discount_value: string;
    extra_months: number;
    stacking_policy: string;
    priority: number;
    is_enabled: boolean;
    allow_initial: boolean;
    allow_upgrade: boolean;
    allow_renewal: boolean;
    min_modules: number | null;
    max_modules: number | null;
    billing_period_code: string | null;
    min_capacity_units: number | null;
    target_scope: string;
    target_modules: string[];
    effective_from: string | null;
    effective_until: string | null;
    update_url: string | null;
};

export type CatalogueVersionSummary = {
    id: string;
    code: string;
    name: string;
    status: string;
    is_active: boolean;
    is_live?: boolean;
    is_scheduled?: boolean;
    effective_from: string | null;
    published_at: string | null;
    publish_remark: string | null;
    plans_count: number;
    addons_count: number;
    discount_rules_count: number;
    inspect_url: string;
    impact_url: string;
    publish_url: string | null;
};

export type PricingPolicyState = {
    bundle_discount_enabled: boolean;
    period_discount_enabled: boolean;
    renewal_discount_enabled: boolean;
    mid_term_discount_enabled: boolean;
    promo_codes_enabled: boolean;
    proration_enabled: boolean;
    monetary_cap_enabled: boolean;
    monetary_cap_percent: string;
    stacking_mode: string;
    quote_expiry_minutes: number;
    update_url: string | null;
};

export type LifecyclePolicyState = {
    trial_days: number;
    trial_enabled: boolean;
    trial_include_accounting: boolean;
    paid_grace_days: number;
    owner_is_billable_seat: boolean;
    storage_alert_percent: number;
    storage_block_percent: number;
    quota_alert_percent: number;
    quota_block_percent: number;
    update_url: string | null;
};

export type SubscriptionCatalogueProps = {
    canManage: boolean;
    catalogue: {
        id: string;
        code: string;
        name: string;
        status: string;
        is_active: boolean;
        effective_from: string | null;
        published_at: string | null;
        publish_remark: string | null;
    } | null;
    catalogueVersions: CatalogueVersionSummary[];
    activeDraft: {
        id: string;
        code: string;
        name: string;
        effective_from: string | null;
        inspect_url: string;
        impact_url: string;
        publish_url: string | null;
    } | null;
    modules: ModuleOption[];
    plans: PlanRow[];
    addons: AddonRow[];
    billingPeriods: BillingPeriodRow[];
    capacityRules: CapacityRuleRow[];
    capacityOptions: {
        resource_types: string[];
        aggregation_strategies: string[];
    };
    discountRules: DiscountRuleRow[];
    discountOptions: {
        rule_types: string[];
        discount_methods: string[];
        stacking_policies: string[];
        stacking_modes: string[];
    };
    pricingPolicy: PricingPolicyState;
    lifecyclePolicy: LifecyclePolicyState;
    pricingRules: {
        included_branches: number;
        seats_per_included_branch: number;
        included_storage_gb: number;
        bundle_discounts: { label: string; percent: string }[];
        tenures: { value: string; label: string; discount_percent: string }[];
    };
    gst: {
        gst_rate_id: string | null;
        gst_rate_percent: string | null;
        updated_at: string | null;
        options: { id: string; label: string }[];
        update_url: string | null;
    };
    links: {
        calculator: string;
        live_catalogue: string;
        store_plan: string | null;
        store_addon: string | null;
        store_billing_period: string | null;
        store_capacity_rule: string | null;
        store_discount_rule: string | null;
        create_draft_version: string | null;
        promo_codes?: string | null;
    };
};
