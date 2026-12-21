export type QuickBiltyHit = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow_context: string;
    business_model: string;
    status_label: string;
    match_hint?: string | null;
    company: { name: string };
    branch: { name: string };
    overview_url: string;
};

export type LifecycleStage = {
    key: string;
    label: string;
    status: string;
    status_label: string;
    detail: string | null;
};

export type ConnectedRecord = {
    label: string;
    status?: string | null;
    date?: string | null;
    mode?: string | null;
    amount?: string | null;
    total?: string | null;
    paid?: string | null;
    balance?: string | null;
    show_url?: string | null;
    print_url?: string | null;
    children?: ConnectedRecord[];
};

export type ConnectedSection = {
    key: string;
    title: string;
    records: ConnectedRecord[];
    empty_text?: string | null;
};

export type DashboardField = {
    label: string;
    value: string | null;
    sub?: string | null;
    lines?: string[] | null;
    address?: string | null;
    city?: string | null;
    state?: string | null;
    tone?: string | null;
    format?: string | null;
    href?: string | null;
};

export type DashboardColumn = {
    key: string;
    label: string;
    align?: 'left' | 'right' | 'center';
    format?: 'status' | 'action' | 'money' | null;
    nowrap?: boolean;
};

export type StopCardMeta = {
    label: string;
    value: string | null;
};

export type StopCard = {
    key: string;
    code: string;
    route: string;
    highlighted?: boolean;
    load_label?: string | null;
    load_tone?: string | null;
    freight?: string | null;
    flags?: string[];
    fields: DashboardField[];
    meta?: StopCardMeta[];
    children?: StopCard[];
};

export type DashboardSectionAction = {
    label: string;
    href: string;
    print_href?: string | null;
};

export type LinkedBiltyMember = {
    id: string;
    lr_number: string;
    status: string | null;
    customer: string | null;
    route: string | null;
    hire_number: string | null;
    hire_url: string | null;
    show_url: string | null;
};

export type LinkedBiltyPanel = {
    title: string;
    group_number: string;
    status: string;
    members: LinkedBiltyMember[];
};

export type DashboardSection = {
    key: string;
    title: string;
    type: 'info_grid' | 'table' | 'stop_cards';
    fields?: DashboardField[];
    columns?: DashboardColumn[];
    rows?: Array<Record<string, string | null>>;
    footer?: { label: string; value: string | null } | null;
    empty_text?: string | null;
    badge?: string | null;
    badge_tone?: string | null;
    link_badge?: { label: string; count: number } | null;
    link_href?: string | null;
    linked_panel?: LinkedBiltyPanel | null;
    action?: DashboardSectionAction | null;
    route_preview?: string | null;
    stops?: StopCard[];
};

export type SummaryStripSub = {
    label: string;
    amount: string | null;
    tone: string;
};

export type SummaryStripItem = {
    key: string;
    label: string;
    amount: string | null;
    tone: string;
    hint: string | null;
    /** Lifecycle step still required before this metric has a value. */
    pending?: string | null;
    subs?: SummaryStripSub[];
};

export type QuickBiltyDashboard = {
    sections: DashboardSection[];
    summary_strip: {
        items: SummaryStripItem[];
    };
};

export type QuickBiltyOverview = {
    identity: {
        id: string;
        lr_number: string;
        workflow_context: string;
    };
    lifecycle: {
        stages: LifecycleStage[];
        path: string | null;
    };
    dashboard: QuickBiltyDashboard;
    connected: ConnectedSection[];
};
