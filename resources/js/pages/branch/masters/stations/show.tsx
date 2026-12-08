import { Form, Head, usePage } from '@inertiajs/react';
import InputError from '@/components/input-error';
import {
    FbDetailCard,
    FbDetailPage,
    FbInfoGrid,
    FbInfoItem,
} from '@/components/fb-detail';
import { MasterRecordActions } from '@/components/masters/master-record-actions';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type TransporterOption = {
    id: string;
    name: string;
};

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    canManageOwnerStations: boolean;
    permissions: { can_edit: boolean; can_delete: boolean };
    transporterOptions?: TransporterOption[];
    station: {
        id: string;
        name: string;
        state: string | null;
        city: string | null;
        is_active: boolean;
        default_transporter_party_id: string | null;
        default_transporter_party_name?: string | null;
    };
    links: {
        hub: string;
        index: string;
        edit: string;
        destroy: string;
        set_default_transporter: string;
    };
};
export default function StationShow({
    permissions,
    transporterOptions = [],
    station,
    links,
}: Props) {
    const { flash } = usePage<{ flash?: { success?: string | null } }>().props;
    const hasCurrentInOptions =
        !station.default_transporter_party_id ||
        transporterOptions.some(
            (option) => option.id === station.default_transporter_party_id,
        );
    return (
        <>
            <Head title={station.name} />
            <FbDetailPage>
                {flash?.success ? (
                    <p
                        role="status"
                        className="mb-3 rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm"
                    >
                        {flash.success}
                    </p>
                ) : null}

                <FbDetailCard
                    title={station.name}
                    badges={
                        <WorkspaceStatusBadge
                            status={station.is_active ? 'Active' : 'Inactive'}
                        />
                    }
                    actions={
                        <MasterRecordActions
                            noun="station"
                            editHref={permissions.can_edit ? links.edit : null}
                            destroy={
                                permissions.can_delete
                                    ? {
                                          url: links.destroy,
                                          description:
                                              'Soft-delete this station from the shared directory. Deletion affects availability across companies under this owner.',
                                      }
                                    : null
                            }
                        />
                    }
                >
                    <FbInfoGrid>
                        <FbInfoItem
                            label="State"
                            value={station.state}
                            accent
                        />
                        <FbInfoItem label="City" value={station.city} />
                        <FbInfoItem
                            label="Default transporter"
                            value={
                                station.default_transporter_party_name ??
                                station.default_transporter_party_id
                            }
                        />
                    </FbInfoGrid>
                </FbDetailCard>

                {permissions.can_edit ? (
                    <FbDetailCard title="Default transporter">
                        <Form
                            action={links.set_default_transporter}
                            method="post"
                            className="grid max-w-xl gap-3 px-4 py-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="space-y-2">
                                        <Label htmlFor="transporter_party_id">
                                            Transporter
                                        </Label>
                                        <select
                                            id="transporter_party_id"
                                            name="transporter_party_id"
                                            defaultValue={
                                                station.default_transporter_party_id ??
                                                ''
                                            }
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            <option value="">None</option>
                                            {!hasCurrentInOptions &&
                                            station.default_transporter_party_id ? (
                                                <option
                                                    value={
                                                        station.default_transporter_party_id
                                                    }
                                                >
                                                    {station.default_transporter_party_name ??
                                                        station.default_transporter_party_id}
                                                </option>
                                            ) : null}
                                            {transporterOptions.map(
                                                (option) => (
                                                    <option
                                                        key={option.id}
                                                        value={option.id}
                                                    >
                                                        {option.name}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                        <InputError
                                            message={
                                                errors.transporter_party_id
                                            }
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="scope">Scope</Label>
                                        <select
                                            id="scope"
                                            name="scope"
                                            defaultValue="branch"
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            <option value="branch">
                                                This branch
                                            </option>
                                            <option value="company">
                                                Company default
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="remark">Remark</Label>
                                        <Input
                                            id="remark"
                                            name="remark"
                                            required
                                            defaultValue="Set default transporter"
                                        />
                                        <InputError message={errors.remark} />
                                    </div>
                                    <Button type="submit" disabled={processing}>
                                        Save default transporter
                                    </Button>
                                </>
                            )}
                        </Form>
                    </FbDetailCard>
                ) : null}
            </FbDetailPage>
        </>
    );
}
