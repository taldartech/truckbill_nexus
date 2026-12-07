import { Form, Head, Link } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Props = {
    categories: { id: string; name: string }[];
    priorities: string[];
    prefill: {
        company_id: string | null;
        crm_lead_id: string | null;
    };
    urls: {
        index: string;
        store: string;
    };
};

const fieldClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

const textareaClass =
    'min-h-28 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';

export default function AdminSupportTicketCreate({
    categories,
    priorities,
    prefill,
    urls,
}: Props) {
    return (
        <>
            <Head title="Create Support Ticket" />
            <PageShell
                title="Create Support Ticket"
                description="Raise a ticket on behalf of a customer. Source attribution remains Internal."
            >
                <Form
                    action={urls.store}
                    method="post"
                    className="mx-auto max-w-2xl space-y-4"
                >
                    <div className="space-y-2">
                        <Label htmlFor="company_id">Company ID</Label>
                        <input
                            id="company_id"
                            name="company_id"
                            className={fieldClass}
                            required
                            defaultValue={prefill.company_id ?? ''}
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="branch_id">Branch ID (optional)</Label>
                        <input
                            id="branch_id"
                            name="branch_id"
                            className={fieldClass}
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="category_id">Category</Label>
                        <select
                            id="category_id"
                            name="category_id"
                            className={fieldClass}
                            required
                        >
                            {categories.map((category) => (
                                <option key={category.id} value={category.id}>
                                    {category.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="priority">Priority</Label>
                        <select
                            id="priority"
                            name="priority"
                            className={fieldClass}
                            defaultValue="normal"
                        >
                            {priorities.map((priority) => (
                                <option key={priority} value={priority}>
                                    {priority}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="subject">Subject</Label>
                        <input
                            id="subject"
                            name="subject"
                            className={fieldClass}
                            required
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="description">Description</Label>
                        <textarea
                            id="description"
                            name="description"
                            className={textareaClass}
                            required
                        />
                    </div>
                    <div className="flex gap-2">
                        <Button type="submit">Create ticket</Button>
                        <Button variant="outline" asChild>
                            <Link href={urls.index}>Cancel</Link>
                        </Button>
                    </div>
                </Form>
            </PageShell>
        </>
    );
}
