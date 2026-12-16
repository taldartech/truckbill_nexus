import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { UlipSubnav } from '@/components/admin/ulip-subnav';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';

type McaResult = {
    status: string;
    message: string | null;
    retrieved_at: string;
    data: {
        company?: {
            cin?: string | null;
            company_name?: string | null;
            company_status?: string | null;
            state?: string | null;
            city?: string | null;
        } | null;
        directors?: {
            din?: string | null;
            first_name?: string | null;
            last_name?: string | null;
            designation?: string | null;
        }[];
        director?: {
            din?: string | null;
            first_name?: string | null;
            last_name?: string | null;
            designation?: string | null;
        } | null;
    } | null;
};

type Props = {
    canExecute: boolean;
    canAddToLead: boolean;
    production_crm_blocked: boolean;
    settings: { environment: string; mca_crm_purpose_enabled: boolean };
    urls: Record<string, string>;
    happy_path_hint: { cin: string; din: string };
    submitted_cin?: string;
    submitted_din?: string;
    company_result?: McaResult | null;
    directors_result?: McaResult | null;
    director_result?: McaResult | null;
};

function ResultPanel({
    title,
    result,
}: {
    title: string;
    result?: McaResult | null;
}) {
    if (!result) {
        return null;
    }

    const noData = result.status === 'no_data';

    return (
        <section className="rounded-lg border p-4">
            <div className="mb-2 flex flex-wrap items-center gap-2">
                <h3 className="font-semibold">{title}</h3>
                <WorkspaceStatusBadge status={result.status} />
                <span className="text-xs text-muted-foreground">
                    Retrieved {formatDisplayDateSmart(result.retrieved_at)}
                </span>
            </div>
            {noData ? (
                <p className="text-sm text-muted-foreground">
                    No MCA data returned for this identifier.
                </p>
            ) : result.data?.company ? (
                <dl className="grid gap-1 text-sm sm:grid-cols-2">
                    {Object.entries(result.data.company).map(([key, value]) => (
                        <div key={key}>
                            <dt className="text-muted-foreground">{key}</dt>
                            <dd>{value ?? '—'}</dd>
                        </div>
                    ))}
                </dl>
            ) : result.data?.directors ? (
                <ul className="space-y-2 text-sm">
                    {result.data.directors.map((d, index) => (
                        <li
                            key={`${d.din}-${index}`}
                            className="rounded border p-2"
                        >
                            {[d.first_name, d.last_name]
                                .filter(Boolean)
                                .join(' ')}{' '}
                            ({d.din}) — {d.designation}
                        </li>
                    ))}
                </ul>
            ) : result.data?.director ? (
                <p className="text-sm">
                    {result.data.director.first_name}{' '}
                    {result.data.director.last_name} —{' '}
                    {result.data.director.designation}
                </p>
            ) : (
                <p className="text-sm text-muted-foreground">
                    {result.message}
                </p>
            )}
        </section>
    );
}

export default function UlipMcaSearch(props: Props) {
    const [cin, setCin] = useState(props.submitted_cin ?? '');
    const [din, setDin] = useState(props.submitted_din ?? '');
    const [busy, setBusy] = useState<string | null>(null);

    const addLeadForm = useForm({
        confirm: true,
        cin: props.company_result?.data?.company?.cin ?? cin,
        company_name: props.company_result?.data?.company?.company_name ?? '',
    });

    const post = (url: string, data: Record<string, string>, key: string) => {
        setBusy(key);
        router.post(url, data, {
            preserveScroll: true,
            onFinish: () => setBusy(null),
        });
    };

    const company = props.company_result?.data?.company;

    return (
        <PageShell title="MCA Search">
            <Head title="ULIP MCA Search" />
            <UlipSubnav active="/admin/ulip/mca" />
            <PortalFlashBanner />

            {props.production_crm_blocked && (
                <p className="mb-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                    Production CRM actions (Add to Lead) are blocked until MCA
                    CRM purpose is enabled.
                </p>
            )}

            <p className="mb-4 text-sm text-muted-foreground">
                Mock hint CIN: <code>{props.happy_path_hint.cin}</code> · DIN:{' '}
                <code>{props.happy_path_hint.din}</code>
            </p>

            <div className="mb-4 grid gap-4 lg:grid-cols-2">
                <section className="rounded-lg border p-4">
                    <h2 className="mb-3 font-semibold">Company (MCA_03)</h2>
                    <div className="space-y-2">
                        <div>
                            <Label htmlFor="cin">CIN</Label>
                            <Input
                                id="cin"
                                value={cin}
                                onChange={(e) =>
                                    setCin(e.target.value.toUpperCase())
                                }
                                maxLength={21}
                            />
                        </div>
                        <Button
                            disabled={!props.canExecute || busy === 'company'}
                            onClick={() =>
                                post(props.urls.company, { cin }, 'company')
                            }
                        >
                            {busy === 'company'
                                ? 'Searching…'
                                : 'Search company'}
                        </Button>
                    </div>
                </section>

                <section className="rounded-lg border p-4">
                    <h2 className="mb-3 font-semibold">
                        Directors (MCA_04 / MCA_05)
                    </h2>
                    <div className="space-y-3">
                        <div>
                            <Label>Company CIN (directors)</Label>
                            <Input
                                value={cin}
                                onChange={(e) =>
                                    setCin(e.target.value.toUpperCase())
                                }
                            />
                            <Button
                                className="mt-2"
                                variant="outline"
                                disabled={
                                    !props.canExecute || busy === 'directors'
                                }
                                onClick={() =>
                                    post(
                                        props.urls.directors,
                                        { cin },
                                        'directors',
                                    )
                                }
                            >
                                Fetch directors
                            </Button>
                        </div>
                        <div>
                            <Label>DIN</Label>
                            <Input
                                value={din}
                                onChange={(e) => setDin(e.target.value)}
                            />
                            <Button
                                className="mt-2"
                                variant="outline"
                                disabled={
                                    !props.canExecute || busy === 'director'
                                }
                                onClick={() =>
                                    post(
                                        props.urls.director,
                                        { din },
                                        'director',
                                    )
                                }
                            >
                                Search director
                            </Button>
                        </div>
                    </div>
                </section>
            </div>

            <div className="space-y-4">
                <ResultPanel
                    title="Company result"
                    result={props.company_result}
                />
                <ResultPanel
                    title="Directors result"
                    result={props.directors_result}
                />
                <ResultPanel
                    title="Director result"
                    result={props.director_result}
                />
            </div>

            {props.canAddToLead &&
                company &&
                props.company_result?.status === 'success' &&
                !props.production_crm_blocked && (
                    <section className="mt-4 rounded-lg border p-4">
                        <h3 className="mb-2 font-semibold">Add to CRM lead</h3>
                        <p className="mb-3 text-sm text-muted-foreground">
                            Opens an existing lead when CIN matches; otherwise
                            creates a new lead from MCA company name.
                        </p>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                addLeadForm
                                    .transform(() => ({
                                        confirm: true,
                                        cin: company.cin ?? cin,
                                        company_name:
                                            company.company_name ?? '',
                                    }))
                                    .post(props.urls.add_to_lead);
                            }}
                        >
                            <Button
                                type="submit"
                                disabled={addLeadForm.processing}
                            >
                                Confirm add / open lead
                            </Button>
                        </form>
                    </section>
                )}

            {!props.canExecute && (
                <p className="mt-4 text-sm text-muted-foreground">
                    You can view this page but need MCA execute permission to
                    dispatch searches.
                </p>
            )}

            {props.canExecute && (
                <p className="mt-4 text-sm">
                    <Link href="/admin/ulip/test" className="text-primary">
                        Open staging probe
                    </Link>
                </p>
            )}
        </PageShell>
    );
}
