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
        showReturnToOwnerPortal,
    } = useAppNavigation();

    return (
        <Sidebar collapsible="icon" variant="inset" className="print:hidden">
            <SidebarHeader className="border-b border-sidebar-border bg-sidebar">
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
                {/* Company/branch context lives in AppTopbar — do not repeat it here. */}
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
