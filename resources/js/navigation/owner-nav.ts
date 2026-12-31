import {
    Building2,
    CreditCard,
    FileSearch,
    FileText,
    GitBranch,
    LayoutDashboard,
    LifeBuoy,
    MessageCircle,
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
    whatsAppEnabled?: boolean;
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
    const companyPrefix = companyId ? `/companies/${companyId}` : null;

    const subscriptionItems = filterItems([
        item('Subscriptions', '/subscriptions', CreditCard, ['/subscriptions']),
        item(
            'Modules & Add-ons',
            companyPrefix
                ? `${companyPrefix}/subscription/purchase`
                : '/subscriptions/purchase',
            Package,
            [
                '/subscriptions/purchase',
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
                  CreditCard,
                  [
                      `${companyPrefix}/subscription/credits`,
                      '/subscriptions/credits',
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
                      '/subscriptions/payments',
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
                      '/subscriptions/invoices',
                  ],
              )
            : null,
    ]);

    const configItems = filterItems([
        companyPrefix !== null
            ? item('Company Settings', `${companyPrefix}/settings`, Settings, [
                  `${companyPrefix}/settings`,
                  '/companies',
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
        item('Print Configuration', '/print-configuration', FileText, [
            '/print-configuration',
            ...(companyPrefix ? [`${companyPrefix}/print-templates`] : []),
        ]),
        item('Stationery Layouts', '/stationery-layouts', FileText, [
            '/stationery-layouts',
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
        companyPrefix !== null && options.whatsAppEnabled
            ? item('WhatsApp', `${companyPrefix}/whatsapp`, MessageCircle, [
                  `${companyPrefix}/whatsapp`,
              ])
            : null,
    ]);

    const categories: NavCategory[] = [
        {
            id: 'overview',
            label: 'Overview',
            pinned: true,
            items: [item('Dashboard', '/dashboard', LayoutDashboard)],
        },
        {
            id: 'organization',
            label: 'Organization',
            icon: Building2,
            items: [
                item('Companies', '/companies', Building2, ['/companies']),
                item('Branches', '/branches', GitBranch, [
                    '/branches',
                    ...(companyPrefix ? [`${companyPrefix}/branches`] : []),
                ]),
                item('Users', '/users', Users, [
                    '/users',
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
            item('Audit History', '/audit-logs', FileSearch, [
                '/audit-logs',
                ...(companyPrefix ? [`${companyPrefix}/audit`] : []),
            ]),
        ],
    });

    categories.push({
        id: 'help-support',
        label: 'Help & Support',
        icon: LifeBuoy,
        items: [
            item('My Tickets', '/help/tickets', LifeBuoy, ['/help/tickets']),
            item('Raise Ticket', '/help/tickets/create', MessageSquare, [
                '/help/tickets/create',
            ]),
        ],
    });

    return categories;
}
