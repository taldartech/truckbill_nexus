import { Head, useForm, useHttp } from '@inertiajs/react';
import { Eye, Plus, Pencil } from 'lucide-react';
import { useMemo, useState } from 'react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type TemplateRow = {
    id: string;
    event_code: string;
    channel: string;
    name: string;
    language: string;
    subject: string | null;
    body: string;
    variables: string[];
    provider_template_ref: string | null;
    approval_status: string;
    version: number;
    is_active: boolean;
    update_url: string | null;
};

type EventRow = {
    code: string;
    name: string;
    category: string;
    is_active: boolean;
    approved_variables: string[];
};

type LanguageOption = { code: string; label: string };

type PreviewResponse = {
    subject: string | null;
    body: string;
    tokens: string[];
    unknown_tokens: string[];
};

type Props = {
    canManage: boolean;
    templates: TemplateRow[];
    events: EventRow[];
    channels: string[];
    languages: LanguageOption[];
    approvalStatuses: string[];
    urls: {
        store: string | null;
        preview: string;
    };
};

export default function CommunicationTemplatesIndex({
    canManage,
    templates,
    events,
    channels,
    languages,
    approvalStatuses,
    urls,
}: Props) {
    const [filterEvent, setFilterEvent] = useState('');
    const [filterChannel, setFilterChannel] = useState('');
    const [filterLang, setFilterLang] = useState('');

    const [editorOpen, setEditorOpen] = useState(false);
    const [editingTemplate, setEditingTemplate] = useState<TemplateRow | null>(
        null,
    );
    const [previewResult, setPreviewResult] = useState<PreviewResponse | null>(
        null,
    );
    const [previewError, setPreviewError] = useState<string | null>(null);

    const form = useForm({
        event_code: events[0]?.code ?? '',
        channel: channels[0] ?? 'email',
        language: languages[0]?.code ?? 'en',
        name: '',
        subject: '',
        body: '',
        provider_template_ref: '',
        approval_status: 'approved',
        is_active: true,
    });

    const previewReq = useHttp<
        {
            event_code: string;
            subject: string | null;
            body: string;
            variables: string[];
        },
        PreviewResponse
    >({
        event_code: '',
        subject: null,
        body: '',
        variables: [],
    });

    const selectedEventMeta = useMemo(
        () => events.find((e) => e.code === form.data.event_code),
        [events, form.data.event_code],
    );

    const filteredTemplates = useMemo(
        () =>
            templates.filter((row) => {
                if (filterEvent && row.event_code !== filterEvent) {
                    return false;
                }
                if (filterChannel && row.channel !== filterChannel) {
                    return false;
                }
                if (filterLang && row.language !== filterLang) {
                    return false;
                }
                return true;
            }),
        [templates, filterEvent, filterChannel, filterLang],
    );

    const openCreate = () => {
        setEditingTemplate(null);
        setPreviewResult(null);
        setPreviewError(null);
        form.clearErrors();
        form.setData({
            event_code: events[0]?.code ?? '',
            channel: 'email',
            language: 'en',
            name: '',
            subject: '',
            body: '',
            provider_template_ref: '',
            approval_status: 'approved',
            is_active: true,
        });
        setEditorOpen(true);
    };

    const openEdit = (row: TemplateRow) => {
        setEditingTemplate(row);
        setPreviewResult(null);
        setPreviewError(null);
        form.clearErrors();
        form.setData({
            event_code: row.event_code,
            channel: row.channel,
            language: row.language,
            name: row.name,
            subject: row.subject ?? '',
            body: row.body,
            provider_template_ref: row.provider_template_ref ?? '',
            approval_status: row.approval_status,
            is_active: row.is_active,
        });
        setEditorOpen(true);
    };

    const handlePreview = () => {
        setPreviewError(null);
        previewReq.transform(() => ({
            event_code: form.data.event_code,
            subject: form.data.subject || null,
            body: form.data.body,
            variables: selectedEventMeta?.approved_variables ?? [],
        }));
        void previewReq.post(urls.preview, {
            onSuccess: (res) => setPreviewResult(res),
            onError: () =>
                setPreviewError(
                    'Preview rejected: check template placeholders and disallow executable tags.',
                ),
        });
    };

    const insertVariable = (variableName: string) => {
        form.setData('body', `${form.data.body}{{${variableName}}}`);
    };

    return (
        <PageShell
            title="Communication Templates"
            description="Internal Administration · versioned multilingual templates, approved tokens, provider approval status, and safe live preview"
            actions={
                canManage && urls.store ? (
                    <Button type="button" size="sm" onClick={openCreate}>
                        <Plus className="mr-1.5 size-4" aria-hidden />
                        New template
                    </Button>
                ) : null
            }
        >
            <Head title="Communication templates" />
            <PortalFlashBanner />

            <div className="grid gap-3 rounded-xl border bg-card p-4 md:grid-cols-4">
                <div className="grid gap-1.5">
                    <Label htmlFor="tpl-filter-event">Event</Label>
                    <select
                        id="tpl-filter-event"
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                        value={filterEvent}
                        onChange={(e) => setFilterEvent(e.target.value)}
                    >
                        <option value="">All events ({events.length})</option>
                        {events.map((ev) => (
                            <option key={ev.code} value={ev.code}>
                                {ev.code}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="tpl-filter-channel">Channel</Label>
                    <select
                        id="tpl-filter-channel"
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                        value={filterChannel}
                        onChange={(e) => setFilterChannel(e.target.value)}
                    >
                        <option value="">All channels</option>
                        {channels.map((ch) => (
                            <option key={ch} value={ch}>
                                {ch}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="tpl-filter-lang">Language</Label>
                    <select
                        id="tpl-filter-lang"
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                        value={filterLang}
                        onChange={(e) => setFilterLang(e.target.value)}
                    >
                        <option value="">All languages</option>
                        {languages.map((lang) => (
                            <option key={lang.code} value={lang.code}>
                                {lang.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="flex items-end text-xs text-muted-foreground">
                    Showing {filteredTemplates.length} of {templates.length}{' '}
                    templates
                </div>
            </div>

            <div className="overflow-x-auto rounded-xl border bg-card">
                <table className="w-full text-left text-sm">
                    <thead className="bg-muted/40 text-xs text-muted-foreground">
                        <tr>
                            <th className="px-4 py-2.5">Name</th>
                            <th className="px-4 py-2.5">Event</th>
                            <th className="px-4 py-2.5">Channel / Lang</th>
                            <th className="px-4 py-2.5">Provider Ref</th>
                            <th className="px-4 py-2.5">Version</th>
                            <th className="px-4 py-2.5">Approval</th>
                            <th className="px-4 py-2.5">State</th>
                            <th className="px-4 py-2.5 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {filteredTemplates.map((row) => (
                            <tr key={row.id} className="align-top">
                                <td className="px-4 py-3">
                                    <p className="font-medium">{row.name}</p>
                                    <p className="line-clamp-2 max-w-md text-xs text-muted-foreground">
                                        {row.body}
                                    </p>
                                </td>
                                <td className="px-4 py-3 font-mono text-xs">
                                    {row.event_code}
                                </td>
                                <td className="px-4 py-3 text-xs">
                                    <span className="uppercase">
                                        {row.channel}
                                    </span>{' '}
                                    · {row.language.toUpperCase()}
                                </td>
                                <td className="px-4 py-3 font-mono text-xs">
                                    {row.provider_template_ref ?? '—'}
                                </td>
                                <td className="px-4 py-3 text-xs">
                                    v{row.version}
                                </td>
                                <td className="px-4 py-3">
                                    <WorkspaceStatusBadge
                                        status={row.approval_status}
                                    />
                                </td>
                                <td className="px-4 py-3">
                                    <WorkspaceStatusBadge
                                        status={
                                            row.is_active
                                                ? 'Active'
                                                : 'Inactive'
                                        }
                                    />
                                </td>
                                <td className="px-4 py-3 text-right">
                                    {canManage && row.update_url ? (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => openEdit(row)}
                                        >
                                            <Pencil
                                                className="mr-1 size-3.5"
                                                aria-hidden
                                            />
                                            Edit
                                        </Button>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <Dialog open={editorOpen} onOpenChange={setEditorOpen}>
                <DialogContent className="max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {editingTemplate
                                ? `Edit template (${editingTemplate.event_code} · v${editingTemplate.version})`
                                : 'Create communication template'}
                        </DialogTitle>
                        <DialogDescription>
                            Only approved tokens from the event schema are
                            allowed. Executable template tags are blocked.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3">
                        <div className="grid gap-3 md:grid-cols-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-event">Event</Label>
                                <select
                                    id="ed-event"
                                    disabled={editingTemplate !== null}
                                    className="h-9 rounded-md border bg-background px-2 text-sm"
                                    value={form.data.event_code}
                                    onChange={(e) =>
                                        form.setData(
                                            'event_code',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {events.map((ev) => (
                                        <option key={ev.code} value={ev.code}>
                                            {ev.code}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-channel">Channel</Label>
                                <select
                                    id="ed-channel"
                                    disabled={editingTemplate !== null}
                                    className="h-9 rounded-md border bg-background px-2 text-sm"
                                    value={form.data.channel}
                                    onChange={(e) =>
                                        form.setData('channel', e.target.value)
                                    }
                                >
                                    {channels.map((ch) => (
                                        <option key={ch} value={ch}>
                                            {ch}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-language">Language</Label>
                                <select
                                    id="ed-language"
                                    className="h-9 rounded-md border bg-background px-2 text-sm"
                                    value={form.data.language}
                                    onChange={(e) =>
                                        form.setData('language', e.target.value)
                                    }
                                >
                                    {languages.map((lang) => (
                                        <option
                                            key={lang.code}
                                            value={lang.code}
                                        >
                                            {lang.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="grid gap-3 md:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-name">Template name</Label>
                                <Input
                                    id="ed-name"
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                />
                                {form.errors.name ? (
                                    <p className="text-xs text-destructive">
                                        {form.errors.name}
                                    </p>
                                ) : null}
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-subject">
                                    Email / notification subject
                                </Label>
                                <Input
                                    id="ed-subject"
                                    value={form.data.subject}
                                    onChange={(e) =>
                                        form.setData('subject', e.target.value)
                                    }
                                />
                            </div>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="ed-body">Message body</Label>
                            <textarea
                                id="ed-body"
                                className="min-h-28 rounded-md border bg-background p-2 text-sm"
                                value={form.data.body}
                                onChange={(e) =>
                                    form.setData('body', e.target.value)
                                }
                            />
                            {form.errors.body ? (
                                <p className="text-xs text-destructive">
                                    {form.errors.body}
                                </p>
                            ) : null}
                            {selectedEventMeta &&
                            selectedEventMeta.approved_variables.length > 0 ? (
                                <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                    <span className="text-xs text-muted-foreground">
                                        Approved tokens:
                                    </span>
                                    {selectedEventMeta.approved_variables.map(
                                        (variable) => (
                                            <Badge
                                                key={variable}
                                                variant="outline"
                                                className="cursor-pointer font-mono text-[11px]"
                                                onClick={() =>
                                                    insertVariable(variable)
                                                }
                                            >
                                                {`{{${variable}}}`}
                                            </Badge>
                                        ),
                                    )}
                                </div>
                            ) : null}
                        </div>

                        <div className="grid gap-3 md:grid-cols-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-provider-ref">
                                    Provider template ref
                                </Label>
                                <Input
                                    id="ed-provider-ref"
                                    value={form.data.provider_template_ref}
                                    onChange={(e) =>
                                        form.setData(
                                            'provider_template_ref',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="ed-approval">
                                    Approval status
                                </Label>
                                <select
                                    id="ed-approval"
                                    className="h-9 rounded-md border bg-background px-2 text-sm"
                                    value={form.data.approval_status}
                                    onChange={(e) =>
                                        form.setData(
                                            'approval_status',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {approvalStatuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex items-end pb-2">
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={form.data.is_active}
                                        onChange={(e) =>
                                            form.setData(
                                                'is_active',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Active
                                </label>
                            </div>
                        </div>

                        {previewError ? (
                            <p className="rounded-md border border-destructive/40 bg-destructive/10 p-2 text-xs text-destructive">
                                {previewError}
                            </p>
                        ) : null}

                        {previewResult ? (
                            <div className="rounded-md border bg-muted/30 p-3 text-xs">
                                <p className="font-semibold">
                                    Rendered preview
                                </p>
                                {previewResult.subject ? (
                                    <p className="mt-1">
                                        <strong>Subject:</strong>{' '}
                                        {previewResult.subject}
                                    </p>
                                ) : null}
                                <p className="mt-1 whitespace-pre-wrap">
                                    {previewResult.body}
                                </p>
                            </div>
                        ) : null}
                    </div>

                    <DialogFooter className="gap-2 sm:justify-between">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={handlePreview}
                            disabled={previewReq.processing}
                        >
                            <Eye className="mr-1.5 size-3.5" aria-hidden />
                            Preview rendered text
                        </Button>
                        <Button
                            type="button"
                            disabled={form.processing}
                            onClick={() => {
                                if (editingTemplate?.update_url) {
                                    form.put(editingTemplate.update_url, {
                                        onSuccess: () => setEditorOpen(false),
                                    });
                                } else if (urls.store) {
                                    form.post(urls.store, {
                                        onSuccess: () => setEditorOpen(false),
                                    });
                                }
                            }}
                        >
                            {editingTemplate
                                ? 'Save new version'
                                : 'Create template'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </PageShell>
    );
}
