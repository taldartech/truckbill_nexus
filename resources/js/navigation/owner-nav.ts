import {
    Building2,
    Coins,
    CreditCard,
    FileSearch,
    FileText,
    GitBranch,
    LayoutDashboard,
    LifeBuoy,
    MessageSquare,
    Package,
    Receipt,
    Settings,
    Users,
} from 'lucide-react';
import type { NavCategory, NavLink } from '@/navigation/types';

function item(
    title: string,
    href: string,
    icon: NavLink['icon'],
    match?: string[],
): NavLink {
    return { title, href, icon, match };
}

function filterItems(
    items: Array<NavLink | null | false | undefined>,
): NavLink[] {
    return items.filter((entry): entry is NavLink => Boolean(entry));
}

/**
 * Authoritative Owner Panel navigation — two levels maximum, global lists and
 * explicit-company URLs. No operational Company session is required.
 */
export function buildOwnerNavigation(options: {
    ownsAnyCompany: boolean;
    scopedCompanyId?: string | null;
}): NavCategory[] {
    if (!options.ownsAnyCompany) {
        return [
            {
                id: 'workspace',
                label: 'Workspace',
                pinned: true,
                items: [
                    item('Workspace', '/workspace', LayoutDashboard, [
                        '/workspace',
                    ]),
                ],
            },
        ];
    }

    const companyId = options.scopedCompanyId ?? null;
    const companyPrefix = companyId
        ? `/management/companies/${companyId}`
        : null;

    const subscriptionItems = filterItems([
        item('Subscriptions', '/management/subscriptions', CreditCard, [
            '/management/subscriptions',
        ]),
        item(
            'Modules & Add-ons',
            companyPrefix
                ? `${companyPrefix}/subscription/purchase`
                : '/management/subscription/purchase',
            Package,
            [
                '/management/subscription/purchase',
                ...(companyPrefix
                    ? [
                          `${companyPrefix}/subscription/purchase`,
                          `${companyPrefix}/subscription/checkout`,
                      ]
                    : []),
            ],
        ),
        companyPrefix !== null
            ? item(
                  'Service Credits',
                  `${companyPrefix}/subscription/credits`,
                  Coins,
                  [
                      `${companyPrefix}/subscription/credits`,
                      '/management/subscription/credits',
                  ],
              )
            : null,
        companyPrefix !== null
            ? item(
                  'Payment History',
                  `${companyPrefix}/subscription/payments`,
                  Receipt,
                  [
                      `${companyPrefix}/subscription/payments`,
                      '/management/subscription/payments',
                  ],
              )
            : null,
        companyPrefix !== null
            ? item(
                  'Subscription Invoices',
                  `${companyPrefix}/subscription/invoices`,
                  FileText,
                  [
                      `${companyPrefix}/subscription/invoices`,
                      '/management/subscription/invoices',
                  ],
              )
            : null,
    ]);

    const configItems = filterItems([
        companyPrefix !== null
            ? item('Company Settings', `${companyPrefix}/settings`, Settings, [
                  `${companyPrefix}/settings`,
                  '/management/company/settings',
              ])
            : null,
        companyPrefix !== null
            ? item(
                  'Document Number Configuration',
                  `${companyPrefix}/document-number-configuration`,
                  FileText,
                  [`${companyPrefix}/document-number-configuration`],
              )
            : null,
        item(
            'Print Configuration',
            '/management/print-configuration',
            FileText,
            [
                '/management/print-configuration',
                ...(companyPrefix ? [`${companyPrefix}/print-templates`] : []),
            ],
        ),
        item('Stationery Layouts', '/management/stationery-layouts', FileText, [
            '/management/stationery-layouts',
            ...(companyPrefix ? [`${companyPrefix}/stationery-layouts`] : []),
        ]),
        companyPrefix !== null
            ? item(
                  'Communication Settings',
                  `${companyPrefix}/communication-settings`,
                  MessageSquare,
                  [`${companyPrefix}/communication-settings`],
              )
            : null,
    ]);

    const categories: NavCategory[] = [
        {
            id: 'overview',
            label: 'Overview',
            pinned: true,
            items: [item('Dashboard', '/management', LayoutDashboard)],
        },
        {
            id: 'organization',
            label: 'Organization',
            icon: Building2,
            items: [
                item('Companies', '/management/companies', Building2, [
                    '/management/companies',
                ]),
                item('Branches', '/management/branches', GitBranch, [
                    '/management/branches',
                    ...(companyPrefix ? [`${companyPrefix}/branches`] : []),
                ]),
                item('Users', '/management/users', Users, [
                    '/management/users',
                    ...(companyPrefix ? [`${companyPrefix}/users`] : []),
                ]),
            ],
        },
        {
            id: 'subscription',
            label: 'Subscription & Billing',
            icon: CreditCard,
            items: subscriptionItems,
        },
    ];

    if (configItems.length > 0) {
        categories.push({
            id: 'configuration',
            label: 'Configuration',
            icon: Settings,
            items: configItems,
        });
    }

    categories.push({
        id: 'reports-audit',
        label: 'Reports & Audit',
        icon: FileSearch,
        items: [
            item('Audit History', '/management/audit', FileSearch, [
                '/management/audit',
                ...(companyPrefix ? [`${companyPrefix}/audit`] : []),
            ]),
        ],
    });

    categories.push({
        id: 'help-support',
        label: 'Help & Support',
        icon: LifeBuoy,
        items: [
            item('My Tickets', '/management/support/tickets', LifeBuoy, [
                '/management/support/tickets',
            ]),
            item(
                'Raise Ticket',
                '/management/support/tickets/create',
                MessageSquare,
                ['/management/support/tickets/create'],
            ),
        ],
    });

    return categories;
}
