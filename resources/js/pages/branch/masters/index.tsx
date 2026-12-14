import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';

type Category = {
    key: string;
    title: string;
    description: string;
    href: string;
};

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    categories: Category[];
    links: { dashboard: string };
};

type Flash = { flash?: { success?: string | null } };

export default function MastersHub({ branch, categories }: Props) {
    const { flash } = usePage<Flash>().props;
    return (
        <>
            <Head title={`Masters · ${branch.name}`} />
            <AppIndexPage>
                <AppIndexListCard title="Masters">
                    {flash?.success ? (
                        <p
                            role="status"
                            className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-[#334155]"
                        >
                            {flash.success}
                        </p>
                    ) : null}
                    <div className="space-y-3 p-3 md:p-4">
                        <p className="text-sm text-slate-600">
                            Parties, fleet, stations, and supporting reference
                            data ({categories.length} areas).
                        </p>
                        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            {categories.map((category) => (
                                <section
                                    key={category.key}
                                    className="flex flex-col gap-2 rounded-lg border border-[#e5e7eb] bg-white p-3"
                                >
                                    <h2 className="text-sm font-semibold tracking-tight text-slate-800">
                                        {category.title}
                                    </h2>
                                    <p className="flex-1 text-xs text-slate-500">
                                        {category.description}
                                    </p>
                                    <Button
                                        asChild
                                        size="sm"
                                        variant="outline"
                                        className="gap-1.5 self-start"
                                    >
                                        <Link href={category.href}>
                                            Open
                                            <ArrowUpRight className="size-3.5" />
                                        </Link>
                                    </Button>
                                </section>
                            ))}
                        </div>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
