import { AppContent } from '@/components/app-content';
import { AppFooter } from '@/components/app-footer/app-footer';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { FormErrorSummary } from '@/components/form-error-summary';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent
                variant="sidebar"
                className="min-w-0 overflow-x-clip md:min-h-[calc(100svh-0.5rem)] md:peer-data-[variant=inset]:mb-0 md:peer-data-[variant=inset]:min-h-[calc(100svh-0.5rem)] md:peer-data-[variant=inset]:rounded-b-none"
            >
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <FormErrorSummary />
                <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                    {children}
                </div>
                <AppFooter />
            </AppContent>
        </AppShell>
    );
}
