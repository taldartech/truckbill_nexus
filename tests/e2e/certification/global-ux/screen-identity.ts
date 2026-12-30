export type ScreenIdentityFailure = {
    code:
        | 'login-redirect'
        | 'access-denied'
        | 'workspace-gate'
        | 'path-mismatch';
    message: string;
};

const LOGIN_PATH_PREFIXES = [
    '/login',
    '/register',
    '/forgot-password',
] as const;

const ACCESS_DENIED_PATHS = new Set([
    '/workspace/no-access',
    '/access-denied',
    '/forbidden',
]);

const WORKSPACE_GATE_PREFIXES = [
    '/workspace/companies/select',
    '/workspace/branches/select',
] as const;

const UNEXPECTED_FALLBACK_PATHS = new Set(['/dashboard', '/workspace']);

const APPROVED_LANDING_REDIRECTS: Record<string, string> = {
    '/workspace': '/dashboard',
    '/operations': '/dashboard',
};

function normalizePath(pathname: string): string {
    if (pathname.length > 1 && pathname.endsWith('/')) {
        return pathname.slice(0, -1);
    }

    return pathname;
}

function pathsMatch(
    expectedRoutePath: string,
    actualPathname: string,
): boolean {
    const expected = normalizePath(expectedRoutePath);
    const actual = normalizePath(actualPathname);

    if (expected === actual) {
        return true;
    }

    if (actual.startsWith(`${expected}/`)) {
        return true;
    }

    return false;
}

export function evaluateScreenIdentity(
    expectedRoutePath: string,
    actualUrl: string,
): ScreenIdentityFailure | null {
    let pathname: string;
    try {
        pathname = new URL(actualUrl).pathname;
    } catch {
        return {
            code: 'path-mismatch',
            message: `Invalid document URL after navigation: ${actualUrl}`,
        };
    }

    for (const prefix of LOGIN_PATH_PREFIXES) {
        if (pathname === prefix || pathname.startsWith(`${prefix}/`)) {
            return {
                code: 'login-redirect',
                message: `Unexpected login redirect (${pathname})`,
            };
        }
    }

    if (ACCESS_DENIED_PATHS.has(normalizePath(pathname))) {
        return {
            code: 'access-denied',
            message: `Unexpected access-denied surface (${pathname})`,
        };
    }

    for (const gate of WORKSPACE_GATE_PREFIXES) {
        if (pathname === gate || pathname.startsWith(`${gate}/`)) {
            return {
                code: 'workspace-gate',
                message: `Unexpected workspace gate redirect (${pathname})`,
            };
        }
    }

    if (
        APPROVED_LANDING_REDIRECTS[normalizePath(expectedRoutePath)] ===
        normalizePath(pathname)
    ) {
        return null;
    }

    if (
        UNEXPECTED_FALLBACK_PATHS.has(normalizePath(pathname)) &&
        !pathsMatch(expectedRoutePath, pathname)
    ) {
        return {
            code: 'path-mismatch',
            message: `Unexpected fallback redirect to ${pathname} (expected ${expectedRoutePath})`,
        };
    }

    return null;
}

export function hasInertiaShellMarkers(
    hasBranchTopbar: boolean,
    headingCount: number,
): boolean {
    return hasBranchTopbar || headingCount > 0;
}
