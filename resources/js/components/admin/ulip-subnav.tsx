import { Link } from '@inertiajs/react';

const links = [
    { title: 'Dashboard', href: '/admin/ulip' },
    { title: 'MCA Search', href: '/admin/ulip/mca' },
    { title: 'Catalogue', href: '/admin/ulip/catalogue' },
    { title: 'Access', href: '/admin/ulip/access' },
    { title: 'Usage', href: '/admin/ulip/usage' },
    { title: 'Logs', href: '/admin/ulip/logs' },
    { title: 'Settings', href: '/admin/ulip/settings' },
];

export function UlipSubnav({ active }: { active: string }) {
    return (
        <nav className="mb-4 flex flex-wrap gap-2 text-sm">
            {links.map((link) => (
                <Link
                    key={link.href}
                    href={link.href}
                    className={
                        active === link.href
                            ? 'rounded-md bg-primary px-2.5 py-1 font-medium text-primary-foreground'
                            : 'rounded-md border px-2.5 py-1 text-muted-foreground hover:bg-muted'
                    }
                >
                    {link.title}
                </Link>
            ))}
        </nav>
    );
}
