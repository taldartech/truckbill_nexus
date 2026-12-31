import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { remove, save } from '@/routes/admin/whatsapp/mappings';
import { sync } from '@/routes/admin/whatsapp/templates';

type Template = {
    id: string;
    name: string;
    language: string;
    category: string;
    status: string;
    has_document: boolean;
    body: string;
    rejection_reason: string | null;
};

type Purpose = {
    value: string;
    label: string;
    for_company_contacts: boolean;
    requires_document: boolean;
    variables: string[];
    eligible_template_ids: string[];
    mappings: Array<{
        id: string;
        language: string;
        template_name: string;
        problem: string | null;
    }>;
};

type Props = {
    templates: Template[];
    lastSyncedAt: string | null;
    purposes: Purpose[];
};

export default function WhatsAppTemplates({
    templates,
    lastSyncedAt,
    purposes,
}: Props) {
    const [editing, setEditing] = useState<Purpose | null>(null);
    const groups = [
        {
            title: 'From TruckBill to its customers',
            purposes: purposes.filter((p) => !p.for_company_contacts),
        },
        {
            title: "To a transport company's own contacts",
            purposes: purposes.filter((p) => p.for_company_contacts),
        },
    ];

    return (
        <PageShell
            title="WhatsApp Templates"
            description={
                lastSyncedAt
                    ? `Last synchronized ${formatDisplayDateSmart(lastSyncedAt)}`
                    : 'Not synchronized yet'
            }
            actions={
                <Form {...sync.form()} options={{ preserveScroll: true }}>
                    {({ processing }) => (
                        <Button type="submit" size="sm" disabled={processing}>
                            {processing
                                ? 'Synchronizing…'
                                : 'Synchronize from Meta'}
                        </Button>
                    )}
                </Form>
            }
        >
            <Head title="WhatsApp Templates" />

            {groups.map((group) => (
                <section
                    key={group.title}
                    className="overflow-x-auto rounded-xl border bg-card"
                >
                    <h2 className="px-4 pt-4 text-sm font-semibold">
                        {group.title}
                    </h2>
                    <table className="mt-2 w-full min-w-[640px] text-left text-sm">
                        <thead className="border-b text-xs text-muted-foreground">
                            <tr>
                                <th className="px-4 py-2 font-medium">
                                    Message
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Template
                                </th>
                                <th className="px-4 py-2">
                                    <span className="sr-only">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {group.purposes.map((purpose) => (
                                <tr key={purpose.value}>
                                    <td className="px-4 py-2.5 align-top font-medium">
                                        {purpose.label}
                                    </td>
                                    <td className="px-4 py-2.5 align-top">
                                        {purpose.mappings.length === 0 ? (
                                            <span className="text-muted-foreground">
                                                Not set
                                            </span>
                                        ) : (
                                            purpose.mappings.map((mapping) => (
                                                <div
                                                    key={mapping.id}
                                                    className="flex flex-wrap items-center gap-x-2"
                                                >
                                                    <span>
                                                        {mapping.template_name}{' '}
                                                        <span className="text-muted-foreground">
                                                            ({mapping.language})
                                                        </span>
                                                    </span>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        aria-label={`Remove ${mapping.template_name} from ${purpose.label}`}
                                                        onClick={() =>
                                                            router.delete(
                                                                remove.url(
                                                                    mapping.id,
                                                                ),
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        Remove
                                                    </Button>
                                                    {mapping.problem && (
                                                        <p className="w-full text-xs text-destructive">
                                                            {mapping.problem}
                                                        </p>
                                                    )}
                                                </div>
                                            ))
                                        )}
                                    </td>
                                    <td className="px-4 py-2.5 text-right align-top">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            aria-label={`Choose a template for ${purpose.label}`}
                                            onClick={() => setEditing(purpose)}
                                        >
                                            Choose
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            ))}

            <section className="overflow-x-auto rounded-xl border bg-card">
                <h2 className="px-4 pt-4 text-sm font-semibold">
                    Templates in Meta
                </h2>
                {templates.length === 0 ? (
                    <p className="p-4 text-sm text-muted-foreground">
                        No templates yet. Create them in WhatsApp Manager, then
                        synchronize.
                    </p>
                ) : (
                    <table className="mt-2 w-full min-w-[640px] text-left text-sm">
                        <thead className="border-b text-xs text-muted-foreground">
                            <tr>
                                <th className="px-4 py-2 font-medium">Name</th>
                                <th className="px-4 py-2 font-medium">
                                    Category
                                </th>
                                <th className="px-4 py-2 font-medium">
                                    Status
                                </th>
                                <th className="px-4 py-2 font-medium">Text</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {templates.map((template) => (
                                <tr key={template.id}>
                                    <td className="px-4 py-2.5 align-top">
                                        <p className="font-medium">
                                            {template.name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {template.language}
                                            {template.has_document &&
                                                ' · Document'}
                                        </p>
                                    </td>
                                    <td className="px-4 py-2.5 align-top">
                                        {sentenceCase(template.category)}
                                    </td>
                                    <td className="px-4 py-2.5 align-top">
                                        <WorkspaceStatusBadge
                                            status={sentenceCase(
                                                template.status,
                                            )}
                                        />
                                        {template.rejection_reason && (
                                            <p className="mt-1 text-xs text-destructive">
                                                {template.rejection_reason}
                                            </p>
                                        )}
                                    </td>
                                    <td className="max-w-md px-4 py-2.5 align-top whitespace-pre-line text-muted-foreground">
                                        {template.body}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>

            <Dialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
            >
                {editing && (
                    <MappingDialog
                        purpose={editing}
                        templates={templates.filter((template) =>
                            editing.eligible_template_ids.includes(template.id),
                        )}
                        onDone={() => setEditing(null)}
                    />
                )}
            </Dialog>
        </PageShell>
    );
}

function MappingDialog({
    purpose,
    templates,
    onDone,
}: {
    purpose: Purpose;
    templates: Template[];
    onDone: () => void;
}) {
    const [selectedId, setSelectedId] = useState(
        (
            templates.find((template) => template.name === purpose.value) ??
            templates[0]
        )?.id ?? '',
    );
    const selected = templates.find((template) => template.id === selectedId);

    return (
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{purpose.label}</DialogTitle>
                <DialogDescription>
                    Variables: {purpose.variables.join(', ')}
                    {purpose.requires_document && '. Needs a document header.'}
                </DialogDescription>
            </DialogHeader>
            {templates.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No approved Utility template fits this message.
                </p>
            ) : (
                <Form
                    {...save.form()}
                    options={{ preserveScroll: true }}
                    onSuccess={onDone}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <input
                                type="hidden"
                                name="purpose"
                                value={purpose.value}
                            />
                            <div className="grid gap-1.5">
                                <Label htmlFor="whatsapp-template">
                                    Template
                                </Label>
                                <select
                                    id="whatsapp-template"
                                    name="template_id"
                                    className="h-9 rounded-md border bg-background px-2 text-sm"
                                    value={selectedId}
                                    onChange={(event) =>
                                        setSelectedId(event.target.value)
                                    }
                                >
                                    {templates.map((template) => (
                                        <option
                                            key={template.id}
                                            value={template.id}
                                        >
                                            {template.name} ({template.language}
                                            )
                                        </option>
                                    ))}
                                </select>
                                {errors.template_id && (
                                    <p
                                        role="alert"
                                        className="text-xs text-destructive"
                                    >
                                        {errors.template_id}
                                    </p>
                                )}
                            </div>
                            {selected && (
                                <p className="rounded-md border bg-muted/40 p-3 text-sm whitespace-pre-line">
                                    {selected.body}
                                </p>
                            )}
                            <DialogFooter>
                                <Button type="submit" disabled={processing}>
                                    {processing ? 'Saving…' : 'Use template'}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            )}
        </DialogContent>
    );
}

function sentenceCase(value: string): string {
    const text = value.replace(/_/g, ' ').toLowerCase();

    return text.charAt(0).toUpperCase() + text.slice(1);
}
