import { Link, router } from '@inertiajs/react';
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
import { useAppNavigation } from '@/navigation/use-app-navigation';
import { dashboard } from '@/routes';
import { leaveBranch as leaveBranchContext } from '@/routes/workspace/context';

export function AppSidebar() {
    const {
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
    } = useAppNavigation();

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
