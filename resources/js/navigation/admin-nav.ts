import {
    Building2,
    Calculator,
    CreditCard,
    FileSearch,
    Globe2,
    Landmark,
    LayoutDashboard,
    LifeBuoy,
    MapPin,
    MessageCircle,
    MessageSquare,
    Package,
    Percent,
    Receipt,
    Settings,
    Tag,
    Ticket,
    UserCog,
} from 'lucide-react';
import { dashboard } from '@/routes';
import admin, {
    gstRates,
    subscriptionCalculator,
    subscriptionCatalogue,
    subscriptionInvoices,
    tdsRules,
} from '@/routes/admin';
import whatsapp from '@/routes/admin/whatsapp';
import type { NavCategory, NavLink } from '@/navigation/types';

function item(
    title: string,
    href: NonNullable<NavLink['href']>,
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
 * Authoritative Internal Admin navigation (maximum two levels).
 * Permission-gated; empty categories are never added.
 */
export function buildAdminNavigation(options: {
    isSuperAdmin: boolean;
    internalPermissions: string[];
    ulipEnabled?: boolean;
    ulipMcaAvailable?: boolean;
    whatsAppEnabled?: boolean;
}): NavCategory[] {
    const has = (...codes: string[]): boolean =>
        options.isSuperAdmin ||
        codes.some((code) => options.internalPermissions.includes(code));
    const ulipEnabled = options.ulipEnabled === true;
    const ulipMcaAvailable = options.ulipMcaAvailable === true;

    const categories: NavCategory[] = [
        {
            id: 'overview',
            label: 'Overview',
            pinned: true,
            items: [item('Dashboard', dashboard(), LayoutDashboard)],
        },
    ];

    const crm = filterItems([
        has('internal.crm.view', 'internal.crm.manage') &&
            item('CRM Overview', '/admin/crm', LayoutDashboard, ['/admin/crm']),
        has('internal.crm.view', 'internal.crm.manage') &&
            item('Leads', '/admin/crm/leads', LifeBuoy, ['/admin/crm/leads']),
        has('internal.crm.configure', 'internal.crm.manage') &&
            item('Settings', '/admin/crm/settings', Settings, [
                '/admin/crm/settings',
            ]),
        // CRM ticket UI remains at /admin/crm/tickets (crm_compat) for bookmarks;
        // navigation consolidates into the platform Support workspace below.
    ]);

    if (crm.length > 0) {
        categories.push({
            id: 'crm',
            label: 'CRM',
            icon: LifeBuoy,
            items: crm,
        });
    }

    if (ulipEnabled) {
        const ulip = filterItems([
            ulipMcaAvailable &&
                has(
                    'internal.ulip.mca.search',
                    'internal.ulip.view',
                    'internal.ulip.manage',
                ) &&
                item('MCA Search', '/admin/ulip/mca', Globe2, [
                    '/admin/ulip/mca',
                ]),
            has('internal.ulip.view', 'internal.ulip.manage') &&
                item('API Catalogue', '/admin/ulip/catalogue', FileSearch, [
                    '/admin/ulip/catalogue',
                ]),
            has('internal.ulip.logs', 'internal.ulip.manage') &&
                item('Request Logs', '/admin/ulip/logs', FileSearch, [
                    '/admin/ulip/logs',
                ]),
        ]);

        if (ulip.length > 0) {
            categories.push({
                id: 'ulip',
                label: 'ULIP',
                icon: Globe2,
                items: ulip,
            });
        }
    }

    const platformSupport = filterItems([
        has('internal.support.view', 'internal.support.manage') &&
            item('All Tickets', '/admin/support/tickets', Ticket, [
                '/admin/support/tickets',
            ]),
        has('internal.support.view', 'internal.support.manage') &&
            item('Assigned to Me', '/admin/support/tickets/assigned', UserCog, [
                '/admin/support/tickets/assigned',
            ]),
        has('internal.support.configure', 'internal.support.manage') &&
            item('Categories', '/admin/support/categories', Tag, [
                '/admin/support/categories',
            ]),
        has('internal.support.configure', 'internal.support.manage') &&
            item('Configuration', '/admin/support/configuration', Settings, [
                '/admin/support/configuration',
            ]),
        has(
            'internal.support.reports',
            'internal.support.view',
            'internal.support.manage',
        ) &&
            item('Reports', '/admin/support/reports', Percent, [
                '/admin/support/reports',
            ]),
    ]);

    if (platformSupport.length > 0) {
        categories.push({
            id: 'platform-support',
            label: 'Support',
            icon: LifeBuoy,
            items: platformSupport,
        });
    }

    const customers = filterItems([
        has('internal.onboarding.view', 'internal.onboarding.manage') &&
            item('Companies', admin.companies.index.url(), Building2, [
                '/admin/companies',
            ]),
        has('internal.onboarding.view', 'internal.onboarding.manage') &&
            item(
                'Operational Summary',
                '/admin/summary-dashboard',
                LayoutDashboard,
                ['/admin/summary-dashboard'],
            ),
    ]);

    if (customers.length > 0) {
        categories.push({
            id: 'customers',
            label: 'Customer Management',
            icon: Building2,
            items: customers,
        });
    }

    const productCatalogue = filterItems([
        has(
            'internal.subscription_billing.view',
            'internal.subscription_billing.manage',
            'internal.crm.view',
        ) &&
            item('Catalogue & Plans', subscriptionCatalogue.url(), Package, [
                '/admin/subscription-catalogue',
            ]),
        has(
            'internal.subscription_billing.view',
            'internal.subscription_billing.manage',
            'internal.crm.view',
        ) &&
            item(
                'Pricing Simulator',
                subscriptionCalculator.url(),
                Calculator,
                ['/admin/subscription-calculator'],
            ),
        has(
            'internal.subscription_promos.view',
            'internal.subscription_promos.manage',
        ) &&
            item('Discounts & Promos', '/admin/subscription-promo-codes', Tag, [
                '/admin/subscription-promo-codes',
            ]),
    ]);

    if (productCatalogue.length > 0) {
        categories.push({
            id: 'product-catalogue',
            label: 'Product Catalogue',
            icon: Package,
            items: productCatalogue,
        });
    }

    const finance = filterItems([
        has(
            'internal.subscription_billing.view',
            'internal.subscription_billing.manage',
            'internal.subscription_direct_payment.view',
            'internal.subscription_direct_payment.record',
            'internal.subscription_direct_payment.verify',
        ) &&
            item(
                'Subscription Invoices',
                subscriptionInvoices.url(),
                CreditCard,
                ['/admin/subscription-invoices'],
            ),
        has(
            'internal.subscription_direct_payment.view',
            'internal.subscription_direct_payment.record',
            'internal.subscription_direct_payment.verify',
            'internal.subscription_billing.view',
            'internal.subscription_billing.manage',
        ) &&
            item('Direct Payments', '/admin/direct-payments', Receipt, [
                '/admin/direct-payments',
            ]),
        has(
            'internal.subscription_billing.view',
            'internal.subscription_billing.manage',
        ) &&
            item('Billing Profiles', '/admin/billing-profiles', Landmark, [
                '/admin/billing-profiles',
                '/admin/billing-profile',
            ]),
        has(
            'internal.settings.view',
            'internal.settings.manage',
            'internal.subscription_billing.view',
            'internal.subscription_billing.manage',
        ) &&
            item('Razorpay', '/admin/payment-gateway/razorpay', CreditCard, [
                '/admin/payment-gateway/razorpay',
            ]),
    ]);

    if (finance.length > 0) {
        categories.push({
            id: 'finance',
            label: 'Finance',
            icon: CreditCard,
            items: finance,
        });
    }

    const communications = filterItems([
        has('internal.settings.view', 'internal.settings.manage') &&
            item('Templates', '/admin/communication-templates', MessageSquare, [
                '/admin/communication-templates',
            ]),
        has('internal.settings.view', 'internal.settings.manage') &&
            item('Providers', '/admin/communication-providers', MessageSquare, [
                '/admin/communication-providers',
            ]),
        has('internal.settings.view', 'internal.settings.manage') &&
            item(
                'Deliveries & Usage',
                '/admin/communication-deliveries',
                MessageSquare,
                ['/admin/communication-deliveries'],
            ),
        options.whatsAppEnabled &&
            has('internal.whatsapp.manage') &&
            item('WhatsApp Settings', whatsapp.settings.url(), MessageCircle, [
                whatsapp.settings.url(),
            ]),
        options.whatsAppEnabled &&
            has('internal.whatsapp.manage') &&
            item(
                'WhatsApp Templates',
                whatsapp.templates.url(),
                MessageCircle,
                [whatsapp.templates.url()],
            ),
        options.whatsAppEnabled &&
            has('internal.whatsapp.history', 'internal.whatsapp.manage') &&
            item('WhatsApp History', whatsapp.history.url(), MessageCircle, [
                whatsapp.history.url(),
            ]),
        options.whatsAppEnabled &&
            has('internal.whatsapp.usage', 'internal.whatsapp.manage') &&
            item('WhatsApp Usage', whatsapp.usage.url(), MessageCircle, [
                whatsapp.usage.url(),
            ]),
    ]);

    if (communications.length > 0) {
        categories.push({
            id: 'communications',
            label: 'Communications',
            icon: MessageSquare,
            items: communications,
        });
    }

    const systemAdmin = filterItems([
        has('internal.users.view', 'internal.users.manage') &&
            item('Internal Users', admin.internalUsers.index.url(), UserCog, [
                '/admin/internal-users',
            ]),
        has('internal.audit.view', 'internal.audit.export') &&
            item('Platform Audit', '/admin/audit', FileSearch, [
                '/admin/audit',
            ]),
        has('internal.settings.view', 'internal.settings.manage') &&
            item('Roles & Permissions', '/admin/roles', Settings, [
                '/admin/roles',
            ]),
        item('Tax — GST Rules', gstRates.url(), Percent, ['/admin/gst-rates']),
        item('Tax — TDS Rules', tdsRules.url(), Receipt, ['/admin/tds-rules']),
        item('State Master', '/admin/states', MapPin, ['/admin/states']),
        item('City Master', '/admin/cities', MapPin, [
            '/admin/cities',
            '/admin/locations',
        ]),
    ]);

    if (systemAdmin.length > 0) {
        categories.push({
            id: 'system',
            label: 'System Administration',
            icon: Settings,
            items: systemAdmin,
        });
    }

    return categories;
}
