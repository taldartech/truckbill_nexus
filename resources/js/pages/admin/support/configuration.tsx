import { Form, Head, usePage } from '@inertiajs/react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type SlaRule = {
    id: string;
    name: string;
    priority: string;
    first_response_minutes: number | null;
    resolution_minutes: number | null;
    is_active: boolean;
};

type Props = {
    settings: {
        sla_enabled: boolean;
        default_sla_rule_id: string | null;
        next_ticket_sequence: number;
    };
    sla_rules: SlaRule[];
    update_url: string;
};

const fieldClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

export default function AdminSupportConfiguration({
    settings,
    sla_rules,
    update_url,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    return (
        <>
            <Head title="Support Configuration" />
            <PageShell
                title="Support Configuration"
                description="Platform support SLA toggle and ticket numbering (next sequence is read-only here)."
            >
                <PortalFlashBanner flash={flash} />
                <p className="mb-4 text-sm text-muted-foreground">
                    Next ticket sequence: {settings.next_ticket_sequence}
                </p>
                <Form action={update_url} method="post" className="max-w-md space-y-4">
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            name="sla_enabled"
                            value="1"
                            defaultChecked={settings.sla_enabled}
                        />
                        Enable SLA due dates on new tickets
                    </label>
                    <motion className="space-y-2">
                        <Label htmlFor="default_sla_rule_id">
                            Default SLA rule
                        </Label>
                        <select
                            id="default_sla_rule_id"
                            name="default_sla_rule_id"
                            className={fieldClass}
                            defaultValue={settings.default_sla_rule_id ?? ''}
                        >
                            <option value="">None</option>
                            {sla_rules.map((rule) => (
                                <option key={rule.id} value={rule.id}>
                                    {rule.name} ({rule.priority})
                                </option>
                            ))}
                        </select>
                    </motion>
                    <Button type="submit">Save configuration</Button>
                </Form>
            </PageShell>
        </>
    );
}

function motion({
    children,
    className,
}: {
    children: React.ReactNode;
    className?: string;
}) {
    return <div className={className}>{children}</div>;
}