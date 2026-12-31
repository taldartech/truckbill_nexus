import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { FormSection } from '@/components/form-section';
import { PageShell } from '@/components/page-shell';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';

type Props = {
    settings: {
        auto_assign_enabled: boolean;
        assign_to_user_id: number | null;
        warning: string | null;
    };
    assignable_users: { id: string; label: string }[];
    update_url: string;
};

export default function CrmSettings({
    settings,
    assignable_users,
    update_url,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;
    const [enabled, setEnabled] = useState(settings.auto_assign_enabled);
    const [assigneeId, setAssigneeId] = useState(
        settings.assign_to_user_id !== null
            ? String(settings.assign_to_user_id)
            : '',
    );

    return (
        <>
            <Head title="CRM Settings" />
            <PageShell
                title="CRM Settings"
                description="Configure automatic assignment for newly created leads."
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList
                    errors={errors}
                    keys={['auto_assign_enabled', 'assign_to_user_id']}
                />

                {settings.warning ? (
                    <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        {settings.warning}
                    </p>
                ) : null}

                <Form action={update_url} method="put">
                    {({ processing }) => (
                        <FormSection
                            title="Automatic Lead Assignment"
                            columns={2}
                        >
                            <div className="space-y-2">
                                <Label htmlFor="auto_assign_enabled" required>
                                    Automatic Lead Assignment
                                </Label>
                                <select
                                    id="auto_assign_enabled"
                                    name="auto_assign_enabled"
                                    className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                    value={enabled ? '1' : '0'}
                                    onChange={(event) =>
                                        setEnabled(event.target.value === '1')
                                    }
                                >
                                    <option value="0">Disable</option>
                                    <option value="1">Enable</option>
                                </select>
                            </div>
                            <div className="space-y-2">
                                <SearchableCombobox
                                    id="assign_to_user_id"
                                    name="assign_to_user_id"
                                    label="Assign Leads To"
                                    options={assignable_users}
                                    value={assigneeId}
                                    onValueChange={(id) => setAssigneeId(id)}
                                    required={enabled}
                                    clearable={!enabled}
                                    placeholder="Search internal users"
                                    error={errors?.assign_to_user_id}
                                />
                            </div>
                            <div className="md:col-span-2">
                                <Button type="submit" disabled={processing}>
                                    Save settings
                                </Button>
                            </div>
                        </FormSection>
                    )}
                </Form>
            </PageShell>
        </>
    );
}
