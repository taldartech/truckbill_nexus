import { Form, Head, usePage } from '@inertiajs/react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Category = {
    id: string;
    name: string;
    slug: string;
    is_active: boolean;
    sort_order: number;
};

type Props = {
    categories: Category[];
    store_url: string;
};

const fieldClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

export default function AdminSupportCategoriesIndex({
    categories,
    store_url,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    return (
        <>
            <Head title="Support Categories" />
            <PageShell
                title="Support Categories"
                description="Manage customer-visible ticket categories."
            >
                <PortalFlashBanner message={flash?.success} />
                <div className="mb-8 overflow-hidden rounded-lg border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/40 text-left">
                            <tr>
                                <th className="px-4 py-3">Name</th>
                                <th className="px-4 py-3">Slug</th>
                                <th className="px-4 py-3">Active</th>
                            </tr>
                        </thead>
                        <tbody>
                            {categories.map((category) => (
                                <tr key={category.id} className="border-t">
                                    <td className="px-4 py-3">
                                        {category.name}
                                    </td>
                                    <td className="px-4 py-3">
                                        {category.slug}
                                    </td>
                                    <td className="px-4 py-3">
                                        {category.is_active ? 'Yes' : 'No'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Form
                    action={store_url}
                    method="post"
                    className="max-w-md space-y-3"
                >
                    <h3 className="font-medium">Add category</h3>
                    <Label htmlFor="name">Name</Label>
                    <input
                        id="name"
                        name="name"
                        className={fieldClass}
                        required
                    />
                    <Button type="submit">Create</Button>
                </Form>
            </PageShell>
        </>
    );
}
