import { usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import { readUlipShare } from '@/lib/ulip-availability';
import { buildAdminNavigation } from '@/navigation/admin-nav';
import { buildBranchNavigation } from '@/navigation/branch-nav';
import { buildOwnerNavigation } from '@/navigation/owner-nav';
import type { NavCategory, NavWorkspace } from '@/navigation/types';
import type { WorkspaceCompany, WorkspaceShare } from '@/types/workspace';

type PageProps = {
    auth: {
        user: {
            identity_type?: string | null;
            is_super_admin?: boolean;
        } | null;
        internal_permissions?: string[];
    };
    workspace: WorkspaceShare;
};

export type ResolvedWorkspace = {
    kind: NavWorkspace | 'member-workspace';
    inBranchPanel: boolean;
    inOwnerPanel: boolean;
};

export type AppNavigation = {
    categories: NavCategory[];
    navWorkspace: NavWorkspace;
    scopeId: string | null;
    resolved: ResolvedWorkspace;
    isCustomer: boolean;
    ownsAnyCompany: boolean;
    activeCompany: WorkspaceCompany | null;
    showReturnToOwnerPortal: boolean;
    branchIdentity: string | null;
    inOwnerCompanyDetail: boolean;
};

const OPS_ROOTS = [
    '/operations',
    '/enquiries',
    '/parties',
    '/drivers',
    '/vehicles',
    '/vehicle-drivers',
    '/bank-cash',
    '/stations',
    '/goods-types',
    '/truck-types',
    '/tyre-layouts',
    '/document-types',
    '/expense-categories',
    '/general-expenses',
    '/package-types',
    '/invoices',
    '/documents',
    '/settings/branch',
    '/lorry-receipts',
    '/trips',
    '/trip-invoices',
    '/payments',
    '/broker',
    '/partload',
    '/accounting',
    '/support',
];

function resolveWorkspace(options: {
    isCustomer: boolean;
    pathname: string;
    activeCompanyId: string | null;
    activeBranchId: string | null;
    ownsAnyCompany: boolean;
}): ResolvedWorkspace {
    const inOwnerPanel =
        options.isCustomer &&
        (options.pathname.startsWith('/management') ||
            options.pathname.startsWith('/owner'));

    const inOpsPath =
        OPS_ROOTS.some(
            (root) =>
                options.pathname === root ||
                options.pathname.startsWith(`${root}/`),
        ) || options.pathname.startsWith('/branch');

    const inBranchPanel =
        (Boolean(options.activeCompanyId && options.activeBranchId) &&
            !inOwnerPanel) ||
        inOpsPath;

    if (!options.isCustomer) {
        return { kind: 'admin', inBranchPanel: false, inOwnerPanel: false };
    }

    if (inBranchPanel) {
        return { kind: 'branch', inBranchPanel: true, inOwnerPanel: false };
    }

    if (options.ownsAnyCompany || inOwnerPanel) {
        return { kind: 'owner', inBranchPanel: false, inOwnerPanel: true };
    }

    return {
        kind: 'member-workspace',
        inBranchPanel: false,
        inOwnerPanel: false,
    };
}

/**
 * Same branch, owner, and admin menus the sidebar renders.
 * Items are already limited by entitlement and permission in the builders.
 */
export function useAppNavigation(): AppNavigation {
    const page = usePage<PageProps>();
    const { auth, workspace } = page.props;
    const pathname = (page.url || '').split('?')[0];

    return useMemo(() => {
        const isCustomer = auth.user?.identity_type === 'customer';
        const isSuperAdmin = auth.user?.is_super_admin === true;
        const internalPerms = auth.internal_permissions ?? [];
        const activeCompanyId = workspace?.active_company_id ?? null;
        const activeBranchId = workspace?.active_branch_id ?? null;
        const ownedCompanies =
            workspace?.companies.filter((company) => company.is_owner) ?? [];
        const ownsAnyCompany = ownedCompanies.length > 0;
        const activeCompany =
            workspace?.companies.find(
                (company) => company.id === activeCompanyId,
            ) ?? null;
        const ownerPathCompanyMatch = pathname.match(
            /^\/management\/companies\/([0-9a-f-]{36})(?:\/|$)/i,
        );
        const ownedActiveCompanyId =
            activeCompanyId &&
            ownedCompanies.some((company) => company.id === activeCompanyId)
                ? activeCompanyId
                : null;
        const scopedOwnerCompanyId =
            ownerPathCompanyMatch?.[1] ??
            ownedActiveCompanyId ??
            ownedCompanies[0]?.id ??
            null;
        const inOwnerCompanyDetail =
            isCustomer &&
            ownsAnyCompany &&
            pathname.startsWith('/management/company');

        const resolved = resolveWorkspace({
            isCustomer,
            pathname,
            activeCompanyId,
            activeBranchId,
            ownsAnyCompany,
        });

        let categories: NavCategory[] = [];
        let navWorkspace: NavWorkspace = 'branch';
        let scopeId: string | null = null;

        if (resolved.kind === 'admin') {
            navWorkspace = 'admin';
            scopeId = 'internal';
            const ulip = readUlipShare(page.props);
            categories = buildAdminNavigation({
                isSuperAdmin,
                internalPermissions: internalPerms,
                ulipEnabled: ulip.enabled,
                ulipMcaAvailable: ulip.features.mca,
            });
        } else if (resolved.kind === 'branch') {
            navWorkspace = 'branch';
            scopeId = activeCompanyId;
            categories = buildBranchNavigation(workspace?.navigation ?? null);
        } else if (resolved.kind === 'owner') {
            navWorkspace = 'owner';
            scopeId = scopedOwnerCompanyId;
            categories = buildOwnerNavigation({
                ownsAnyCompany,
                scopedCompanyId: scopedOwnerCompanyId,
            });
        } else {
            navWorkspace = 'owner';
            scopeId = null;
            categories = buildOwnerNavigation({
                ownsAnyCompany: false,
            });
        }

        const showReturnToOwnerPortal =
            isCustomer &&
            resolved.inBranchPanel &&
            ownsAnyCompany &&
            Boolean(activeCompanyId && activeBranchId);

        const branchIdentity =
            resolved.inBranchPanel && activeCompany && activeBranchId
                ? `${workspace?.active_company_name ?? activeCompany.name} · ${workspace?.active_branch_name ?? 'Branch'}`
                : null;

        return {
            categories,
            navWorkspace,
            scopeId,
            resolved,
            isCustomer,
            ownsAnyCompany,
            activeCompany,
            showReturnToOwnerPortal,
            branchIdentity,
            inOwnerCompanyDetail,
        };
    }, [auth.internal_permissions, auth.user, page.props, pathname, workspace]);
}
