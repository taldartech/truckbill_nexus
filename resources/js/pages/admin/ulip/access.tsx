import { Head, useForm } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Row = {
    id: string;
    code: string;
    name: string;
    is_allowed: boolean;
    daily_limit: number | null;
    monthly_limit: number | null;
};

type Props = {
    apis: Row[];
    save_url: string;
};

export default function UlipAccess({ apis, save_url }: Props) {
    const form = useForm({
        rows: apis.map((api) => ({
            api_id: api.id,
            is_allowed: api.is_allowed,
            allowed_purposes: [] as string[],
            daily_limit: api.daily_limit,
            monthly_limit: api.monthly_limit,
        })),
    });

    return (
        <PageShell title="ULIP Access">
            <Head title="ULIP Access" />
            <UlipSubnav active="/admin/ulip/access" />
            <PortalFlashBanner />

            <form
                className="space-y-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(save_url);
                }}
            >
                {form.data.rows.map((row, index) => {
                    const api = apis[index];
                    return (
                        <div
                            key={row.api_id}
                            className="grid gap-3 rounded-lg border p-3 md:grid-cols-5"
                        >
                            <div className="md:col-span-2">
                                <Label>{api.code}</Label>
                                <p className="text-sm text-muted-foreground">
                                    {api.name}
                                </p>
                            </div>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={row.is_allowed}
                                    onChange={(e) => {
                                        const rows = [...form.data.rows];
                                        rows[index] = {
                                            ...rows[index],
                                            is_allowed: e.target.checked,
                                        };
                                        form.setData('rows', rows);
                                    }}
                                />
                                Allowed
                            </label>
                            <div>
                                <Label>Daily limit</Label>
                                <Input
                                    type="number"
                                    value={row.daily_limit ?? ''}
                                    onChange={(e) => {
                                        const rows = [...form.data.rows];
                                        rows[index] = {
                                            ...rows[index],
                                            daily_limit:
                                                e.target.value === ''
                                                    ? null
                                                    : Number(e.target.value),
                                        };
                                        form.setData('rows', rows);
                                    }}
                                />
                            </div>
                            <div>
                                <Label>Monthly limit</Label>
                                <Input
                                    type="number"
                                    value={row.monthly_limit ?? ''}
                                    onChange={(e) => {
                                        const rows = [...form.data.rows];
                                        rows[index] = {
                                            ...rows[index],
                                            monthly_limit:
                                                e.target.value === ''
                                                    ? null
                                                    : Number(e.target.value),
                                        };
                                        form.setData('rows', rows);
                                    }}
                                />
                            </div>
                        </div>
                    );
                })}
                <Button type="submit" disabled={form.processing}>
                    Save access & limits
                </Button>
            </form>
        </PageShell>
    );
}
