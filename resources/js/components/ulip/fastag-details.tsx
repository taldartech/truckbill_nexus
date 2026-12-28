import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { FbDetailCard } from '@/components/fb-detail';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useUlipFeature } from '@/lib/ulip-availability';
import {
    fetch as fetchFastag,
    select as selectFastag,
    tollCategory as saveTollCategory,
} from '@/routes/branch/vehicles/fastag';

type FastagTag = {
    id: string;
    registration_number: string;
    masked_tag_id: string;
    vehicle_class: string | null;
    status: 'active' | 'inactive' | 'unknown';
    status_code: string | null;
    bank_id: string | null;
    issued_on: string | null;
    is_commercial: boolean | null;
    is_selected: boolean;
    last_updated: string;
};

export type TollCategoryOption = { value: string; label: string };

export type FastagDetailsPayload = {
    tags: FastagTag[];
    last_updated: string | null;
    toll_category: string | null;
    toll_category_label: string | null;
    toll_categories: TollCategoryOption[];
    can_manage: boolean;
};

const STATUS_LABELS: Record<FastagTag['status'], string> = {
    active: 'Active',
    inactive: 'Inactive',
    unknown: 'Unverified',
};

export const TOLL_SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm';

function commercialLabel(value: boolean | null): string {
    if (value === null) {
        return '—';
    }

    return value ? 'Yes' : 'No';
}

export function FastagDetails({
    vehicleId,
    details,
}: {
    vehicleId: string;
    details: FastagDetailsPayload | null | undefined;
}) {
    const available = useUlipFeature('fastag_details');
    const { errors } = usePage<{ errors?: Record<string, string> }>().props;
    const [busy, setBusy] = useState(false);

    if (!available || !details) {
        return null;
    }

    const submit = (url: string, data: Record<string, string> = {}) => {
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    };

    const activeTags = details.tags.filter((tag) => tag.status === 'active');
    const otherTags = details.tags.filter((tag) => tag.status !== 'active');
    const selected = details.tags.find((tag) => tag.is_selected);

    const renderTags = (title: string, tags: FastagTag[]) =>
        tags.length === 0 ? null : (
            <div className="overflow-hidden rounded-md border border-border">
                <p className="border-b border-border bg-muted/40 px-3 py-2 text-sm font-medium">
                    {title} ({tags.length})
                </p>
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[48rem] text-left text-sm">
                        <thead className="bg-muted/20 text-xs text-muted-foreground">
                            <tr>
                                {[
                                    'Vehicle',
                                    'FASTag ID',
                                    'Vehicle Class',
                                    'Tag Status',
                                    'Issuing Bank',
                                    'Issued Date',
                                    'Commercial',
                                    'Last Updated',
                                    '',
                                ].map((heading) => (
                                    <th
                                        key={heading}
                                        className="px-3 py-2 font-medium"
                                    >
                                        {heading}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {tags.map((tag) => (
                                <tr
                                    key={tag.id}
                                    className="border-t border-border"
                                >
                                    <td className="px-3 py-2">
                                        {tag.registration_number}
                                    </td>
                                    <td className="px-3 py-2 font-mono text-xs">
                                        {tag.masked_tag_id}
                                    </td>
                                    <td className="px-3 py-2">
                                        {tag.vehicle_class ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {STATUS_LABELS[tag.status]}
                                        {tag.status_code
                                            ? ` (${tag.status_code})`
                                            : ''}
                                    </td>
                                    <td className="px-3 py-2">
                                        {tag.bank_id ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {tag.issued_on ?? '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        {commercialLabel(tag.is_commercial)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {tag.last_updated}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {tag.is_selected ? (
                                            <Badge variant="secondary">
                                                In use
                                            </Badge>
                                        ) : details.can_manage &&
                                          tag.status === 'active' ? (
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                disabled={busy}
                                                onClick={() =>
                                                    submit(
                                                        selectFastag.url(
                                                            vehicleId,
                                                        ),
                                                        { fastag_id: tag.id },
                                                    )
                                                }
                                            >
                                                Use this tag
                                            </Button>
                                        ) : null}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        );

    return (
        <div className="mt-4">
            <FbDetailCard
                title="FASTag Details"
                meta={
                    details.last_updated
                        ? `Last updated ${details.last_updated}`
                        : undefined
                }
                actions={
                    details.can_manage ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => submit(fetchFastag.url(vehicleId))}
                        >
                            {busy ? 'Please wait…' : 'Fetch FASTag Details'}
                        </Button>
                    ) : null
                }
            >
                <div className="space-y-3 px-4 py-3">
                    <InputError
                        message={errors?.fastag ?? errors?.toll_category}
                    />
                    {details.tags.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No FASTag details saved for this truck yet.
                        </p>
                    ) : null}
                    {activeTags.length > 1 && !selected ? (
                        <p role="status" className="text-sm text-amber-700">
                            Multiple active FASTags were found. Review and
                            select the tag in use.
                        </p>
                    ) : null}
                    {renderTags('Active FASTags', activeTags)}
                    {renderTags('Inactive or unverified FASTags', otherTags)}
                    {details.toll_categories.length > 0 ? (
                        <div className="grid gap-1 sm:max-w-sm">
                            <Label htmlFor="vehicle_toll_category">
                                Toll category
                                {selected?.vehicle_class
                                    ? ` (FASTag class ${selected.vehicle_class})`
                                    : ''}
                            </Label>
                            {details.can_manage ? (
                                <select
                                    id="vehicle_toll_category"
                                    className={TOLL_SELECT_CLASS}
                                    value={details.toll_category ?? ''}
                                    disabled={busy}
                                    onChange={(event) =>
                                        submit(
                                            saveTollCategory.url(vehicleId),
                                            {
                                                toll_category:
                                                    event.target.value,
                                            },
                                        )
                                    }
                                >
                                    <option value="">Not selected</option>
                                    {details.toll_categories.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <p className="text-sm">
                                    {details.toll_category_label ??
                                        'Not selected'}
                                </p>
                            )}
                        </div>
                    ) : null}
                </div>
            </FbDetailCard>
        </div>
    );
}
