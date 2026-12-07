import { Link, router, usePage } from '@inertiajs/react';
import { ArrowLeftFromLine } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { buildAdminNavigation } from '@/navigation/admin-nav';
import { buildBranchNavigation } from '@/navigation/branch-nav';
import { buildOwnerNavigation } from '@/navigation/owner-nav';
import type { NavCategory, NavWorkspace } from '@/navigation/types';
import { dashboard } from '@/routes';
import { leaveBranch as leaveBranchContext } from '@/routes/workspace/context';
import type { WorkspaceShare } from '@/types/workspace';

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

function resolveWorkspace(options: {
    isCustomer: boolean;
    pathname: string;
    activeCompanyId: string | null;
    activeBranchId: string | null;
    ownsAnyCompany: boolean;
}): {
    kind: NavWorkspace | 'member-workspace';
    inBranchPanel: boolean;
    inOwnerPanel: boolean;
} {
    const inOwnerPanel =
        options.isCustomer &&
        (options.pathname.startsWith('/management') ||
            options.pathname.startsWith('/owner'));

    const opsRoots = [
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

    const inOpsPath =
        opsRoots.some(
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

export function AppSidebar() {
    const page = usePage<PageProps>();
    const { auth, workspace } = page.props;
    const pathname = (page.url || '').split('?')[0];
    const isCustomer = auth.user?.identity_type === 'customer';
    const isSuperAdmin = auth.user?.is_super_admin === true;
    const internalPerms = auth.internal_permissions ?? [];
    const activeCompanyId = workspace?.active_company_id ?? null;
    const activeBranchId = workspace?.active_branch_id ?? null;
    const ownedCompanies =
        workspace?.companies.filter((company) => company.is_owner) ?? [];
    const ownsAnyCompany = ownedCompanies.length > 0;
    const activeCompany =
        workspace?.companies.find((c) => c.id === activeCompanyId) ?? null;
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
        categories = buildAdminNavigation({
            isSuperAdmin,
            internalPermissions: internalPerms,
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

    return (
        <Sidebar collapsible="icon" variant="inset" className="print:hidden">
            <SidebarHeader className="border-b border-sidebar-border/80 bg-gradient-to-r from-[#2FB36F]/10 to-[#2D8CFF]/10">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link
                                key={
                                    !resolved.inBranchPanel || !ownsAnyCompany
                                        ? 'brand-prefetch'
                                        : 'brand-no-prefetch'
                                }
                                href={
                                    isCustomer
                                        ? resolved.inBranchPanel
                                            ? '/operations'
                                            : ownsAnyCompany
                                              ? '/management'
                                              : '/workspace'
                                        : dashboard()
                                }
                                // Never prefetch Owner routes from Branch Panel —
                                // owner.* GETs previously cleared session branch.
                                prefetch={
                                    !resolved.inBranchPanel || !ownsAnyCompany
                                }
                            >
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                {resolved.inOwnerPanel ? (
                    <div className="px-3 pt-2 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden">
                        {inOwnerCompanyDetail && activeCompany
                            ? activeCompany.name
                            : 'All owned companies'}
                    </div>
                ) : null}
                {branchIdentity ? (
                    <div className="px-3 pt-2 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden">
                        {branchIdentity}
                    </div>
                ) : null}
            </SidebarHeader>

            <SidebarContent>
                <NavMain
                    categories={categories}
                    workspace={navWorkspace}
                    scopeId={scopeId}
                />
            </SidebarContent>

            <SidebarFooter>
                {showReturnToOwnerPortal ? (
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                tooltip="Return to Owner Portal"
                                onClick={() => {
                                    router.post(leaveBranchContext.url());
                                }}
                            >
                                <ArrowLeftFromLine />
                                <span>Return to Owner Portal</span>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                ) : null}
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
