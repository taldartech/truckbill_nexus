import { Link } from '@inertiajs/react';
import { useUlipAvailability } from '@/lib/ulip-availability';

export function UlipSubnav({ active }: { active: string }) {
    const ulip = useUlipAvailability();
    if (!ulip.enabled) {
        return null;
    }

    const links = [
        ulip.features.mca
            ? { title: 'MCA Search', href: '/admin/ulip/mca' }
            : null,
        { title: 'API Catalogue', href: '/admin/ulip/catalogue' },
        { title: 'Request Logs', href: '/admin/ulip/logs' },
    ].filter((link): link is { title: string; href: string } => link !== null);

    if (links.length === 0) {
        return null;
    }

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
