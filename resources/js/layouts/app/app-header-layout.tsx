import { AppContent } from '@/components/app-content';
import { AppFooter } from '@/components/app-footer/app-footer';
import { AppHeader } from '@/components/app-header';
import { AppShell } from '@/components/app-shell';
import type { AppLayoutProps } from '@/types';

export default function AppHeaderLayout({
    children,
    breadcrumbs,
}: AppLayoutProps) {
    return (
        <AppShell variant="header">
            <AppHeader breadcrumbs={breadcrumbs} />
            <AppContent variant="header" className="min-h-0 pb-0">
                <div className="flex min-h-0 min-w-0 flex-1 flex-col">
                    {children}
                </div>
            </AppContent>
            <AppFooter />
        </AppShell>
    );
}
