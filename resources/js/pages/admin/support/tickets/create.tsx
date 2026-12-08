import { Form, Head, Link } from '@inertiajs/react';
import {
    SupportAttachmentField,
    type SupportAttachmentLimits,
} from '@/components/support/support-attachment-field';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Props = {
    categories: { id: string; name: string }[];
    priorities: string[];
    attachment_limits: SupportAttachmentLimits;
    prefill: {
        customer_company: string | null;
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
    attachment_limits,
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
                    encType="multipart/form-data"
                    className="mx-auto max-w-2xl space-y-4"
                >
                    {({ errors }) => (
                        <>
                            <div className="space-y-2">
                                <Label htmlFor="customer_company">
                                    Company ID
                                </Label>
                                <input
                                    id="customer_company"
                                    name="customer_company"
                                    className={fieldClass}
                                    required
                                    defaultValue={
                                        prefill.customer_company ?? ''
                                    }
                                />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="customer_branch">
                                    Branch ID (optional)
                                </Label>
                                <input
                                    id="customer_branch"
                                    name="customer_branch"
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
                                        <option
                                            key={category.id}
                                            value={category.id}
                                        >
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
                            <SupportAttachmentField
                                limits={attachment_limits}
                                error={
                                    typeof errors.attachments === 'string'
                                        ? errors.attachments
                                        : undefined
                                }
                            />
                            <div className="flex gap-2">
                                <Button type="submit">Create ticket</Button>
                                <Button variant="outline" asChild>
                                    <Link href={urls.index}>Cancel</Link>
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </PageShell>
        </>
    );
}
