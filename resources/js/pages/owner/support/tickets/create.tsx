import { Form, Head, Link } from '@inertiajs/react';
import {
    SupportAttachmentField,
    type SupportAttachmentLimits,
} from '@/components/support/support-attachment-field';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Props = {
    companies: { id: string; name: string }[];
    categories: { id: string; name: string }[];
    priorities: string[];
    attachment_limits: SupportAttachmentLimits;
    store_url: string;
    index_url: string;
};

const fieldClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

const textareaClass =
    'min-h-28 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';

export default function OwnerSupportTicketCreate({
    companies,
    categories,
    priorities,
    attachment_limits,
    store_url,
    index_url,
}: Props) {
    return (
        <>
            <Head title="Raise Support Ticket" />
            <PageShell
                title="Raise Support Ticket"
                description="Contact TruckBill Support about billing, access, or workflow issues."
            >
                <Form
                    action={store_url}
                    method="post"
                    encType="multipart/form-data"
                    className="mx-auto max-w-2xl space-y-4"
                >
                    {({ errors }) => (
                        <>
                            <div className="space-y-2">
                                <Label htmlFor="customer_company">
                                    Company
                                </Label>
                                <select
                                    id="customer_company"
                                    name="customer_company"
                                    className={fieldClass}
                                    required
                                >
                                    {companies.map((company) => (
                                        <option
                                            key={company.id}
                                            value={company.id}
                                        >
                                            {company.name}
                                        </option>
                                    ))}
                                </select>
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
                            <div className="flex gap-3">
                                <Button type="submit">Submit Ticket</Button>
                                <Button type="button" variant="outline" asChild>
                                    <Link href={index_url}>Cancel</Link>
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </PageShell>
        </>
    );
}
