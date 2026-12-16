import { Head, useForm } from '@inertiajs/react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Props = {
    canExecute: boolean;
    apis: {
        code: string;
        name: string;
        category: string;
        is_enabled: boolean;
    }[];
    probe_url: string;
    last_result: {
        status: string;
        api_code: string;
        message: string | null;
        retrieved_at: string;
    } | null;
};

export default function UlipTest({
    canExecute,
    apis,
    probe_url,
    last_result,
}: Props) {
    const form = useForm({
        api_code: apis[0]?.code ?? 'MCA_03',
        cin: '',
        din: '',
    });

    return (
        <PageShell title="ULIP Probe">
            <Head title="ULIP Probe" />
            <UlipSubnav active="/admin/ulip" />
            <PortalFlashBanner />

            <form
                className="max-w-lg space-y-3 rounded-lg border p-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(probe_url);
                }}
            >
                <div>
                    <Label>API</Label>
                    <select
                        className="h-9 w-full rounded-md border px-2 text-sm"
                        value={form.data.api_code}
                        onChange={(e) =>
                            form.setData('api_code', e.target.value)
                        }
                    >
                        {apis.map((api) => (
                            <option key={api.code} value={api.code}>
                                {api.code} — {api.name}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <Label>CIN</Label>
                    <Input
                        value={form.data.cin}
                        onChange={(e) => form.setData('cin', e.target.value)}
                    />
                </div>
                <div>
                    <Label>DIN</Label>
                    <Input
                        value={form.data.din}
                        onChange={(e) => form.setData('din', e.target.value)}
                    />
                </div>
                <Button type="submit" disabled={!canExecute || form.processing}>
                    Run probe
                </Button>
                {!canExecute && (
                    <p className="text-sm text-muted-foreground">
                        Manage + MCA execute permissions are required.
                    </p>
                )}
            </form>

            {last_result && (
                <section className="mt-4 rounded-lg border p-4 text-sm">
                    <p className="font-medium">{last_result.api_code}</p>
                    <p>Status: {last_result.status}</p>
                    <p>{last_result.message}</p>
                    <p className="text-muted-foreground">
                        {last_result.retrieved_at}
                    </p>
                </section>
            )}
        </PageShell>
    );
}
