import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type VerifyProps = {
    cin: string | null;
    can_verify: boolean;
    production_blocked: boolean;
    last_result: {
        status: string;
        retrieved_at: string;
        data?: {
            company?: Record<string, string | null | undefined> | null;
        } | null;
    } | null;
    verify_url: string;
    apply_url: string;
};

const fields = ['company_name', 'city', 'state', 'cin'] as const;

export function LeadUlipVerifySection({
    cin,
    can_verify,
    production_blocked,
    last_result,
    verify_url,
    apply_url,
}: VerifyProps) {
    const [overrideCin, setOverrideCin] = useState(cin ?? '');
    const [selected, setSelected] = useState<string[]>([]);
    const verifyForm = useForm({ cin: overrideCin });
    const applyForm = useForm({ confirm: true, fields: selected });

    if (!can_verify) {
        return null;
    }

    const company = last_result?.data?.company ?? null;

    return (
        <section className="rounded-lg border p-4">
            <h3 className="mb-2 text-sm font-semibold">Verify CIN (MCA)</h3>
            {production_blocked ? (
                <p className="text-sm text-muted-foreground">
                    MCA CRM verification is disabled in production until
                    configuration enables the MCA CRM purpose.
                </p>
            ) : (
                <>
                    <div className="mb-3 max-w-md space-y-2">
                        <Label>CIN</Label>
                        <Input
                            value={overrideCin}
                            onChange={(e) =>
                                setOverrideCin(e.target.value.toUpperCase())
                            }
                        />
                        <Button
                            size="sm"
                            type="button"
                            disabled={verifyForm.processing}
                            onClick={() => {
                                verifyForm.setData('cin', overrideCin);
                                verifyForm.post(verify_url);
                            }}
                        >
                            Verify with MCA_03
                        </Button>
                    </div>

                    {last_result && (
                        <div className="mb-3 text-sm">
                            <p>
                                Last status:{' '}
                                <strong>{last_result.status}</strong> at{' '}
                                {last_result.retrieved_at}
                            </p>
                            {company && (
                                <dl className="mt-2 grid gap-1 sm:grid-cols-2">
                                    {fields.map((field) => (
                                        <div key={field}>
                                            <dt className="text-muted-foreground">
                                                {field}
                                            </dt>
                                            <dd>{company[field] ?? '—'}</dd>
                                        </div>
                                    ))}
                                </dl>
                            )}
                        </div>
                    )}

                    {last_result?.status === 'success' && company && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                applyForm.setData({
                                    confirm: true,
                                    fields: selected,
                                });
                                applyForm.post(apply_url);
                            }}
                        >
                            <p className="mb-2 text-sm font-medium">
                                Apply selected fields
                            </p>
                            <div className="mb-3 space-y-1">
                                {fields.map((field) => (
                                    <label
                                        key={field}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={selected.includes(field)}
                                            onChange={(e) => {
                                                setSelected((prev) =>
                                                    e.target.checked
                                                        ? [...prev, field]
                                                        : prev.filter(
                                                              (f) =>
                                                                  f !== field,
                                                          ),
                                                );
                                            }}
                                        />
                                        {field}
                                    </label>
                                ))}
                            </div>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={
                                    applyForm.processing ||
                                    selected.length === 0
                                }
                            >
                                Confirm apply to lead
                            </Button>
                        </form>
                    )}
                </>
            )}
        </section>
    );
}
