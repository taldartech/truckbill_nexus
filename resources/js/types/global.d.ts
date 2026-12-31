import type { AppFooterShare } from '@/types/app-footer';
import type { Auth } from '@/types/auth';
import type { UlipShare } from '@/types/ulip';
import type { WorkspaceShare } from '@/types/workspace';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            workspace: WorkspaceShare;
            ulip: UlipShare;
            whatsapp: { enabled: boolean };
            appFooter: AppFooterShare;
            [key: string]: unknown;
        };
    }
}
