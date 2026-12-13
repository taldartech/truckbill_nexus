export type HighFrequencyScreen = {
    id: string;
    module: string;
    title: string;
    /**
     * Static path or async resolver (e.g. first invoice from index).
     */
    path: string | ((helpers: HighFrequencyPathHelpers) => Promise<string>);
    heading: RegExp;
    primaryAction?: RegExp;
    quickAddFieldIds?: string[];
    inputOverlapSelector?: string;
    /** Skip document overflow on print-like surfaces. */
    skipDocumentOverflow?: boolean;
};

export type HighFrequencyPathHelpers = {
    gotoFirstTableRowLink: (
        indexPath: string,
        filterText?: RegExp,
    ) => Promise<string>;
};

export const HIGH_FREQUENCY_SCREENS: HighFrequencyScreen[] = [
    {
        id: 'operations-dashboard',
        module: 'dashboard',
        title: 'Branch operations dashboard',
        path: '/operations',
        heading: /^dashboard$/i,
        primaryAction: /create bilty/i,
    },
    {
        id: 'broker-bilty-create',
        module: 'broker',
        title: 'Broker bilty create',
        path: '/lorry-receipts/create',
        heading: /good receipt|bilty/i,
        primaryAction: /add customer|add truck|review|save/i,
        quickAddFieldIds: [
            'consignor_party_id',
            'consignee_party_id',
            'from_station_id',
            'vehicle_id',
        ],
        inputOverlapSelector:
            'input:visible, select:visible, [id$="-trigger"]:visible',
    },
    {
        id: 'partload-challan-create',
        module: 'partload',
        title: 'Partload challan create',
        path: '/partload/challans/create',
        heading: /challan/i,
        primaryAction: /review|save|create/i,
        quickAddFieldIds: ['vehicle_id'],
    },
    {
        id: 'invoice-show',
        module: 'billing',
        title: 'Invoice show (first listed)',
        path: async ({ gotoFirstTableRowLink }) =>
            gotoFirstTableRowLink('/invoices'),
        heading: /invoice/i,
        primaryAction: /print|payment|record|download/i,
        skipDocumentOverflow: false,
    },
    {
        id: 'masters-parties-index',
        module: 'masters',
        title: 'Parties master index (/masters redirects here)',
        path: '/parties',
        heading: /parties/i,
        primaryAction: /create party/i,
    },
    {
        id: 'masters-vehicles-index',
        module: 'masters',
        title: 'Vehicles master index',
        path: '/vehicles',
        heading: /vehicles/i,
        primaryAction: /create|add/i,
    },
];
