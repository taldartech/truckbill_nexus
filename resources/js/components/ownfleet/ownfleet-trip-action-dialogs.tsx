import {
    Calendar,
    CheckCircle2,
    Clock,
    FileUp,
    MapPin,
    Route,
    Scale,
    Trash2,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { ChangeComparisonTable } from '@/components/form-confirmation/change-comparison-table';
import { ConfirmationBadge } from '@/components/form-confirmation/confirmation-badges';
import { ConfirmationDataTable } from '@/components/form-confirmation/confirmation-data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    ConfirmationSummaryCards,
    FinancialValue,
    type ConfirmationSummaryItem,
} from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
    ConfirmationStatusChange,
    type ConfirmationInfoItem,
} from '@/components/form-confirmation/confirmation-layout';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import {
    errorMessages,
    useConfirmationVisit,
} from '@/components/form-confirmation/use-confirmation-visit';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatKgAsMt,
    formatRate,
    formatWeightMt,
} from '@/lib/display-format';
import { KG_PER_MT, parseNumeric } from '@/lib/operational-weight';
import {
    formatDateTimeInput,
    formatKm,
    formValues,
    optionName,
    OwnFleetTripSubjectSection,
    type OwnFleetTripSubject,
} from './ownfleet-trip-confirmation-shared';

function closeHandler(onClose: () => void) {
    return (open: boolean) => {
        if (!open) {
            onClose();
        }
    };
}

function FieldError({ message }: { message?: string }) {
    return message ? (
        <p className="text-sm text-destructive">{message}</p>
    ) : null;
}

/* ------------------------------------------------------------------ */
/* Dispatch (Mark In Progress) and Delivery Completion                 */
/* ------------------------------------------------------------------ */

export type OwnFleetTripMovementKind = 'dispatch' | 'complete';

/**
 * `trip` posts to the Trip dispatch / complete endpoints; `bilty` changes the Bilty operational
 * status, which moves the Trip with it (Manage Expenses workspace).
 */
export type OwnFleetTripMovementEndpoint = {
    type: 'trip' | 'bilty';
    url: string;
    returnTo?: 'index' | 'expenses' | 'show' | 'trip';
};

export type OwnFleetTripPlan = {
    plannedStartingOdometer?: string | null;
    expectedDistance?: string | null;
    startAt?: string | null;
    startAtInput?: string | null;
    departureAtInput?: string | null;
    expectedEndAt?: string | null;
    expectedEndAtInput?: string | null;
    /** Null when the viewer may not see freight. */
    dieselBudget?: string | null;
    driverAdvance?: string | null;
    hasPod?: boolean;
    podCount?: number;
};

const MOVEMENT_FIELDS = {
    dispatch: {
        odometer: 'starting_odometer',
        odometerLabel: 'Start Meter Reading (KM)',
        dateTime: 'departure_at',
        dateTimeLabel: 'Start / Departure Date & Time',
        biltyStatus: 'in_progress',
    },
    complete: {
        odometer: 'ending_odometer',
        odometerLabel: 'End Meter Reading (KM)',
        dateTime: 'actual_arrival_at',
        dateTimeLabel: 'Actual Arrival / Delivery Date & Time',
        biltyStatus: 'delivered',
    },
} as const;

function currentLocalDateTimeInput(): string {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    const hh = String(now.getHours()).padStart(2, '0');
    const mm = String(now.getMinutes()).padStart(2, '0');

    return `${y}-${m}-${d}T${hh}:${mm}`;
}

function arrivalTimingStatus(
    arrivalInput: string,
    expectedEndInput: string,
): 'on-time' | 'early' | 'late' | null {
    if (!arrivalInput || !expectedEndInput) {
        return null;
    }

    const arrivalDate = arrivalInput.slice(0, 10);
    const expectedDate = expectedEndInput.slice(0, 10);

    if (arrivalDate < expectedDate) {
        return 'early';
    }
    if (arrivalDate > expectedDate) {
        return 'late';
    }

    return 'on-time';
}

function movementConsequences({
    kind,
    endpoint,
    odometer,
    dateTime,
    expectedEndDate,
    actualDistance,
    podFile,
    podNumber,
}: {
    kind: OwnFleetTripMovementKind;
    endpoint: OwnFleetTripMovementEndpoint;
    odometer: string;
    dateTime: string;
    expectedEndDate: string;
    actualDistance: number | null;
    podFile: File | null;
    podNumber: string;
}): string[] {
    const withBilty = endpoint.type === 'bilty';
    const meterVal = odometer.trim();
    const formattedDate = formatDateTimeInput(dateTime);

    if (kind === 'dispatch') {
        return [
            withBilty
                ? 'Bilty & Trip status will change from Pending to In Progress.'
                : 'Trip status will change from Pending to In Progress.',
            formattedDate
                ? `Start / departure date will be saved as ${formattedDate}.`
                : 'Departure will be recorded as confirmation time if left blank.',
            meterVal !== ''
                ? `Start meter reading will be saved as ${formatKm(meterVal)}.`
                : 'Start meter reading becomes the base for Trip distance & mileage.',
        ];
    }

    const formattedExpectedEnd = formatDateTimeInput(expectedEndDate);
    const timing = arrivalTimingStatus(dateTime, expectedEndDate);
    const items = [
        withBilty
            ? 'Bilty status will change from In Progress to Delivered and Trip to Completed.'
            : 'Trip status will change from In Progress to Completed.',
        formattedDate
            ? `Actual arrival / delivery date will be saved as ${formattedDate}${timing ? ` (${timing === 'on-time' ? 'On Time' : timing === 'early' ? 'Early' : 'Late'})` : ''}.`
            : 'Arrival defaults to the confirmation time and is classified Early, On Time or Late.',
        ...(formattedExpectedEnd
            ? [
                  `End / planned date will be recorded as ${formattedExpectedEnd}.`,
              ]
            : []),
        meterVal !== ''
            ? `End meter reading will be saved as ${formatKm(meterVal)}${actualDistance !== null && actualDistance > 0 ? ` (Distance: ${formatKm(actualDistance)})` : ''}.`
            : 'Trip distance is calculated as Ending minus Starting odometer.',
    ];

    if (podFile !== null) {
        const refLabel = podNumber.trim() ? ` (Ref: ${podNumber.trim()})` : '';
        items.push(
            `Proof of Delivery (POD) "${podFile.name}"${refLabel} will be uploaded and linked to the Bilty.`,
        );
    }

    items.push('Completed delivery becomes ready for Customer Invoicing.');

    return items;
}

/** Dispatch (Mark In Progress) or Delivery Completion (+ POD upload) matching legacy OwnFleet flow (Rules §49). Mounted only while open. */
export function OwnFleetTripMovementDialog({
    kind,
    endpoint,
    subject,
    currentStatusLabel,
    plan,
    reconciliationReady = true,
    onClose,
}: {
    kind: OwnFleetTripMovementKind;
    endpoint: OwnFleetTripMovementEndpoint;
    subject: OwnFleetTripSubject;
    currentStatusLabel: string;
    plan: OwnFleetTripPlan;
    reconciliationReady?: boolean;
    onClose: () => void;
}) {
    const fields = MOVEMENT_FIELDS[kind];
    const isDispatch = kind === 'dispatch';
    const { processing, errors, submit, clearErrors } = useConfirmationVisit();
    const [odometer, setOdometer] = useState(
        isDispatch ? (plan.plannedStartingOdometer ?? '') : '',
    );
    const [dateTime, setDateTime] = useState(() =>
        isDispatch ? (plan.startAtInput ?? '') : currentLocalDateTimeInput(),
    );
    const [expectedEndDate, setExpectedEndDate] = useState(
        () => plan.expectedEndAtInput ?? '',
    );
    const [podNumber, setPodNumber] = useState('');
    const [podFile, setPodFile] = useState<File | null>(null);
    const [remark, setRemark] = useState('');
    const withRemark = endpoint.type === 'bilty';

    const starting = parseNumeric(subject.startingOdometer);
    const ending = parseNumeric(odometer);
    const actualDistance =
        !isDispatch && starting !== null && ending !== null
            ? ending - starting
            : null;
    const timing = useMemo(
        () =>
            isDispatch ? null : arrivalTimingStatus(dateTime, expectedEndDate),
        [isDispatch, dateTime, expectedEndDate],
    );

    const failures = errorMessages(errors, [
        fields.odometer,
        fields.dateTime,
        'expected_end_at',
        'pod_document',
        'pod_number',
        'remark',
    ]);

    const confirm = () => {
        const payload: Record<string, string | File> = {
            [fields.odometer]: odometer.trim(),
        };
        if (dateTime !== '') {
            payload[fields.dateTime] = dateTime;
        }
        if (!isDispatch && expectedEndDate !== '') {
            payload.expected_end_at = expectedEndDate;
        }
        if (!isDispatch && podNumber.trim() !== '') {
            payload.pod_number = podNumber.trim();
        }
        if (!isDispatch && podFile !== null) {
            payload.pod_document = podFile;
        }
        if (withRemark) {
            payload.status = fields.biltyStatus;
            payload.remark = remark.trim();
            payload.return_to = endpoint.returnTo ?? 'expenses';
        }
        submit('post', endpoint.url, payload, {
            forceFormData: !isDispatch && podFile !== null,
            onSuccess: onClose,
        });
    };

    const nextLabel = isDispatch
        ? 'In Progress'
        : withRemark
          ? 'Delivered · Trip Completed'
          : 'Completed';
    const planItems: ConfirmationInfoItem[] = [
        {
            label: 'Planned Starting Odometer',
            value: formatKm(plan.plannedStartingOdometer),
        },
        { label: 'Planned Distance', value: formatKm(plan.expectedDistance) },
        { label: 'Expected End', value: plan.expectedEndAt },
        {
            label: 'Actual Distance (on confirm)',
            value:
                actualDistance === null
                    ? null
                    : actualDistance > 0
                      ? formatKm(actualDistance)
                      : 'Ending odometer must exceed starting',
        },
        {
            label: 'Planned Diesel Budget',
            value: plan.dieselBudget ? formatAmount(plan.dieselBudget) : null,
        },
        {
            label: 'Planned Driver Advance',
            value: plan.driverAdvance ? formatAmount(plan.driverAdvance) : null,
        },
    ];
    const hasPlan = planItems.some((item) => item.value != null);

    return (
        <ConfirmationDialog
            open
            onOpenChange={closeHandler(onClose)}
            tone={isDispatch ? 'status' : 'delivery'}
            size="large"
            title={
                isDispatch
                    ? 'Mark In Progress — Dispatch Trip'
                    : 'Mark Delivered & Complete Trip'
            }
            description={
                isDispatch
                    ? 'Confirm start date and starting meter reading to move the Bilty & Trip to In Progress.'
                    : 'Record ending meter reading, arrival timing and optional Proof of Delivery (POD) to mark Delivered.'
            }
            confirmLabel={isDispatch ? 'Confirm Dispatch' : 'Confirm Delivery'}
            processing={processing}
            confirmDisabled={odometer.trim() === ''}
            error={
                failures.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Trip"
                        outcome={isDispatch ? 'dispatched' : 'completed'}
                        errors={failures}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={confirm}
        >
            {/* Legacy-aligned colored status banner strip */}
            <div
                className={
                    isDispatch
                        ? 'flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-gradient-to-r from-amber-50 to-orange-50/60 px-3.5 py-2 text-xs text-amber-950'
                        : 'flex flex-wrap items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-gradient-to-r from-emerald-50 to-teal-50/60 px-3.5 py-2 text-xs text-emerald-950'
                }
            >
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <span className="inline-flex items-center gap-1.5 font-semibold">
                        {isDispatch ? (
                            <Clock className="size-3.5 text-amber-600" />
                        ) : (
                            <CheckCircle2 className="size-3.5 text-emerald-600" />
                        )}
                        Bilty #{subject.biltyNumbers[0] ?? '—'}
                    </span>
                    {subject.vehicle ? (
                        <span>
                            Truck: <strong>{subject.vehicle}</strong>
                        </span>
                    ) : null}
                    {plan.startAt ? (
                        <span>
                            Start: <strong>{plan.startAt}</strong>
                        </span>
                    ) : null}
                    {subject.startingOdometer ? (
                        <span>
                            Start Meter:{' '}
                            <strong>
                                {formatKm(subject.startingOdometer)}
                            </strong>
                        </span>
                    ) : null}
                </div>
                {!isDispatch && plan.hasPod ? (
                    <span className="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-white px-2 py-0.5 text-[11px] font-semibold text-emerald-800">
                        POD Already Attached ({plan.podCount ?? 1})
                    </span>
                ) : null}
            </div>

            <div data-testid={`ownfleet-trip-${kind}-confirmation`}>
                <OwnFleetTripSubjectSection subject={subject} columns={4} />
            </div>
            <ConfirmationStatusChange
                current={
                    <ConfirmationBadge tone="neutral">
                        {currentStatusLabel}
                    </ConfirmationBadge>
                }
                next={
                    <ConfirmationBadge tone={isDispatch ? 'info' : 'success'}>
                        {nextLabel}
                    </ConfirmationBadge>
                }
                effectiveDate={
                    formatDateTimeInput(dateTime) ?? 'On confirmation'
                }
            />
            <div className={hasPlan ? 'grid gap-3 md:grid-cols-2' : undefined}>
                <ConfirmationSection
                    title={
                        isDispatch
                            ? 'Start & Odometer Details'
                            : 'Delivery, Timing & Proof of Delivery (POD)'
                    }
                    icon={Route}
                >
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="space-y-1">
                            <Label htmlFor="trip-movement-odometer" required>
                                {fields.odometerLabel}
                            </Label>
                            <NumericInput
                                decimals={1}
                                min={0}
                                id="trip-movement-odometer"
                                value={odometer}
                                onChange={(value) => {
                                    setOdometer(value);
                                    clearErrors();
                                }}
                                disabled={processing}
                                aria-invalid={
                                    Boolean(errors[fields.odometer]) ||
                                    undefined
                                }
                            />
                            {!isDispatch &&
                            actualDistance !== null &&
                            actualDistance > 0 ? (
                                <p className="text-xs font-medium text-emerald-700">
                                    Distance covered: {formatKm(actualDistance)}
                                </p>
                            ) : null}
                            <FieldError message={errors[fields.odometer]} />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="trip-movement-datetime">
                                {fields.dateTimeLabel}
                            </Label>
                            <Input
                                id="trip-movement-datetime"
                                type="datetime-local"
                                value={dateTime}
                                onChange={(event) => {
                                    setDateTime(event.target.value);
                                    clearErrors();
                                }}
                                disabled={processing}
                            />
                            <FieldError message={errors[fields.dateTime]} />
                        </div>

                        {!isDispatch ? (
                            <>
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <Label htmlFor="trip-movement-expected-end">
                                            End / Expected Date
                                        </Label>
                                        {timing === 'on-time' ? (
                                            <ConfirmationBadge tone="info">
                                                On Time
                                            </ConfirmationBadge>
                                        ) : timing === 'early' ? (
                                            <ConfirmationBadge tone="success">
                                                Early
                                            </ConfirmationBadge>
                                        ) : timing === 'late' ? (
                                            <ConfirmationBadge tone="danger">
                                                Late
                                            </ConfirmationBadge>
                                        ) : null}
                                    </div>
                                    <Input
                                        id="trip-movement-expected-end"
                                        type="datetime-local"
                                        value={expectedEndDate}
                                        onChange={(event) => {
                                            setExpectedEndDate(
                                                event.target.value,
                                            );
                                            clearErrors();
                                        }}
                                        disabled={processing}
                                    />
                                    <FieldError
                                        message={errors.expected_end_at}
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="trip-movement-pod-number">
                                        POD Reference / No. (optional)
                                    </Label>
                                    <Input
                                        id="trip-movement-pod-number"
                                        value={podNumber}
                                        onChange={(event) =>
                                            setPodNumber(event.target.value)
                                        }
                                        placeholder="e.g. POD-1042"
                                        maxLength={64}
                                        disabled={processing}
                                    />
                                    <FieldError message={errors.pod_number} />
                                </div>
                                <div className="space-y-1.5 rounded-lg border border-emerald-200/80 bg-emerald-50/40 p-2.5 sm:col-span-2">
                                    <Label
                                        htmlFor="trip-movement-pod-file"
                                        className="flex items-center gap-1.5 text-emerald-950"
                                    >
                                        <Calendar
                                            className="hidden"
                                            aria-hidden
                                        />
                                        <FileUp
                                            className="size-3.5 text-emerald-700"
                                            aria-hidden
                                        />
                                        Proof of Delivery (POD) Attachment
                                        (optional)
                                    </Label>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Input
                                            id="trip-movement-pod-file"
                                            type="file"
                                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                                            disabled={processing}
                                            className="h-auto flex-1 bg-white py-1.5 text-xs file:mr-2.5 file:rounded file:border-0 file:bg-emerald-100 file:px-2.5 file:py-1 file:text-xs file:font-semibold file:text-emerald-800 hover:file:bg-emerald-200"
                                            onChange={(event) => {
                                                const picked =
                                                    event.target.files?.[0] ??
                                                    null;
                                                setPodFile(picked);
                                                clearErrors();
                                            }}
                                        />
                                        {podFile ? (
                                            <button
                                                type="button"
                                                disabled={processing}
                                                onClick={() => setPodFile(null)}
                                                className="inline-flex h-8 items-center gap-1 rounded border border-slate-200 bg-white px-2 text-xs text-slate-600 hover:bg-slate-50"
                                            >
                                                <Trash2
                                                    className="size-3"
                                                    aria-hidden
                                                />
                                                Clear
                                            </button>
                                        ) : null}
                                    </div>
                                    <p className="text-[11px] text-slate-500">
                                        {podFile
                                            ? `Selected: ${podFile.name} (${Math.max(1, Math.round(podFile.size / 1024))} KB)`
                                            : 'Attach signed LR / POD scan (PDF, JPG, PNG, WEBP up to 2 MB). You can also upload or replace POD later from Documents.'}
                                    </p>
                                    <FieldError message={errors.pod_document} />
                                </div>
                            </>
                        ) : null}

                        {withRemark ? (
                            <div className="space-y-1 sm:col-span-2">
                                <Label htmlFor="trip-movement-remark">
                                    Remark
                                </Label>
                                <Input
                                    id="trip-movement-remark"
                                    value={remark}
                                    onChange={(event) =>
                                        setRemark(event.target.value)
                                    }
                                    placeholder={
                                        isDispatch
                                            ? 'Optional dispatch note'
                                            : 'Optional delivery / POD remark'
                                    }
                                    maxLength={500}
                                    disabled={processing}
                                />
                                <FieldError message={errors.remark} />
                            </div>
                        ) : null}
                    </div>
                </ConfirmationSection>
                {hasPlan ? (
                    <ConfirmationSection
                        title="Planned vs Actual"
                        icon={Scale}
                        tone="warning"
                        aside={
                            <ConfirmationBadge tone="warning">
                                Planned — not posted
                            </ConfirmationBadge>
                        }
                    >
                        <ConfirmationInfoGrid columns={2} items={planItems} />
                    </ConfirmationSection>
                ) : null}
            </div>
            {!isDispatch && !reconciliationReady ? (
                <ConfirmationNotice
                    tone="warning"
                    title="Allocations incomplete"
                    items={[
                        'Multi-point pickups are not yet fully allocated with positive freight. Completion is rejected until the route is reconciled.',
                    ]}
                />
            ) : null}
            <ConfirmationNotice
                tone="info"
                title="What will be updated"
                testId="ownfleet-trip-movement-consequences"
                items={movementConsequences({
                    kind,
                    endpoint,
                    odometer,
                    dateTime,
                    expectedEndDate,
                    actualDistance,
                    podFile,
                    podNumber,
                })}
            />
        </ConfirmationDialog>
    );
}

/* ------------------------------------------------------------------ */
/* Cancel and delete                                                   */
/* ------------------------------------------------------------------ */

function tripFinancialImpact(
    subject: OwnFleetTripSubject,
    totalExpenses: string | null,
): ConfirmationSummaryItem[] {
    if (subject.freightTotal == null || totalExpenses === null) {
        return [];
    }

    return [
        {
            label: 'Customer Freight',
            value: subject.freightTotal,
            role: 'customerFreight',
        },
        {
            label: 'Recorded Expenses',
            value: totalExpenses,
            role: 'deduction',
            hint: 'Stay on the Trip — not reversed',
        },
    ];
}

/** Cancel a Pending / In Progress Trip with a mandatory reason (Rules §49). Mounted only while open. */
export function OwnFleetTripCancelDialog({
    subject,
    url,
    totalExpenses,
    onClose,
}: {
    subject: OwnFleetTripSubject;
    url: string;
    /** Null when the viewer may not see freight. */
    totalExpenses: string | null;
    onClose: () => void;
}) {
    const { processing, errors, submit } = useConfirmationVisit();
    const failures = errorMessages(errors, ['cancellation_remark']);
    const impact = tripFinancialImpact(subject, totalExpenses);

    return (
        <ConfirmationDialog
            open
            onOpenChange={closeHandler(onClose)}
            tone="cancel"
            size="medium"
            title={`Cancel Trip for Bilty ${subject.biltyNumbers[0] ?? ''}?`}
            description="Review the Trip and enter the cancellation reason."
            confirmLabel="Cancel Trip"
            processing={processing}
            error={
                failures.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Trip"
                        outcome="cancelled"
                        errors={failures}
                        hint={null}
                    />
                ) : undefined
            }
            reason={{
                label: 'Cancellation Reason',
                placeholder: 'Reason for cancelling this Trip',
                error: errors.cancellation_remark ?? null,
            }}
            onConfirm={(remark) =>
                submit(
                    'post',
                    url,
                    { cancellation_remark: remark ?? '' },
                    { onSuccess: onClose },
                )
            }
        >
            <OwnFleetTripSubjectSection
                subject={{ ...subject, freightTotal: null }}
                tone="destructive"
            />
            <ConfirmationSummaryCards
                items={impact}
                testId="ownfleet-trip-cancel-impact"
            />
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                testId="ownfleet-trip-cancel-consequences"
                items={[
                    'The Trip is marked Cancelled and the reason is saved in the audit history.',
                    'Expenses, pickups, drops, allocations and dispatch or completion can no longer be recorded on this Trip.',
                    'Recorded expenses and driver entries stay on the cancelled Trip and are not reversed.',
                    'The Bilty status is not changed by this action.',
                ]}
            />
        </ConfirmationDialog>
    );
}

/** Soft-delete a Pending Trip (Rules §49). Mounted only while open. */
export function OwnFleetTripDeleteDialog({
    subject,
    url,
    totalExpenses,
    onClose,
}: {
    subject: OwnFleetTripSubject;
    url: string;
    totalExpenses: string | null;
    onClose: () => void;
}) {
    const { processing, errors, submit } = useConfirmationVisit();
    const failures = errorMessages(errors);

    return (
        <ConfirmationDialog
            open
            onOpenChange={closeHandler(onClose)}
            tone="delete"
            size="medium"
            title={`Delete Pending Trip for Bilty ${subject.biltyNumbers[0] ?? ''}?`}
            description="Only Pending Trips can be deleted."
            confirmLabel="Delete Trip"
            processing={processing}
            error={
                failures.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The Trip"
                        outcome="deleted"
                        errors={failures}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={() => submit('delete', url, {}, { onSuccess: onClose })}
        >
            <OwnFleetTripSubjectSection
                subject={{ ...subject, freightTotal: null }}
                tone="destructive"
            />
            <ConfirmationSummaryCards
                items={tripFinancialImpact(subject, totalExpenses)}
                testId="ownfleet-trip-delete-impact"
            />
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                testId="ownfleet-trip-delete-consequences"
                items={[
                    'The pending Trip is removed from the Trip workspace and you return to the Bilty Register.',
                    'Recorded expenses and history stay attached to the deleted Trip in the audit history.',
                    'The Bilty itself is not deleted.',
                ]}
            />
        </ConfirmationDialog>
    );
}

/* ------------------------------------------------------------------ */
/* Multi-point pickups, drops and allocations                          */
/* ------------------------------------------------------------------ */

export type TripMovementRows = {
    pickups: Array<{
        id: string;
        position: number;
        station_name: string | null;
        consignor_name: string | null;
        goods_description: string | null;
        /** KG */
        weight: string;
        /** DD-MM-YYYY */
        pickup_date: string | null;
    }>;
    drops: Array<{
        id: string;
        position: number;
        station_name: string | null;
        consignee_name: string | null;
    }>;
    allocations: Array<{
        id: string;
        trip_pickup_id: string;
        trip_drop_id: string;
        /** KG */
        allocation_weight: string;
        /** Null when the viewer may not see freight. */
        rate: string | null;
        freight: string | null;
        distance?: string | null;
    }>;
};

export type TripReconciliationRows = {
    pickups: Array<{
        id: string;
        weight: string;
        allocated: string;
        remaining: string;
    }>;
    /** Null when the viewer may not see freight. */
    total_freight: string | null;
};

type Allocation = TripMovementRows['allocations'][number];

function pickupLabel(movements: TripMovementRows, pickupId: string): string {
    const pickup = movements.pickups.find((row) => row.id === pickupId);

    return pickup ? `#${pickup.position} ${pickup.station_name ?? '—'}` : '—';
}

function dropLabel(movements: TripMovementRows, dropId: string): string {
    const drop = movements.drops.find((row) => row.id === dropId);

    return drop ? `#${drop.position} ${drop.station_name ?? '—'}` : '—';
}

function sumField(rows: Allocation[], field: 'allocation_weight' | 'freight') {
    return rows.reduce((sum, row) => sum + (parseNumeric(row[field]) ?? 0), 0);
}

function AllocationsTable({
    rows,
    movements,
    canViewFreight,
    testId,
}: {
    rows: Allocation[];
    movements: TripMovementRows;
    canViewFreight: boolean;
    testId: string;
}) {
    return (
        <ConfirmationDataTable
            caption="Affected allocations"
            testId={testId}
            rows={rows}
            rowKey={(row) => row.id}
            pageSize={5}
            columns={[
                {
                    key: 'pickup',
                    header: 'Pickup',
                    render: (row) => pickupLabel(movements, row.trip_pickup_id),
                },
                {
                    key: 'drop',
                    header: 'Drop',
                    render: (row) => dropLabel(movements, row.trip_drop_id),
                },
                {
                    key: 'weight',
                    header: 'Weight',
                    align: 'right',
                    render: (row) => formatKgAsMt(row.allocation_weight),
                },
                ...(canViewFreight
                    ? [
                          {
                              key: 'freight',
                              header: 'Freight',
                              align: 'right' as const,
                              render: (row: Allocation) => (
                                  <FinancialValue
                                      value={row.freight}
                                      role="customerFreight"
                                  />
                              ),
                          },
                      ]
                    : []),
            ]}
        />
    );
}

export type TripPointRemoval =
    | { kind: 'pickup'; id: string; url: string }
    | { kind: 'drop'; id: string; url: string }
    | { kind: 'allocation'; id: string; url: string };

const REMOVAL_TITLE: Record<TripPointRemoval['kind'], string> = {
    pickup: 'Remove Pickup',
    drop: 'Remove Drop',
    allocation: 'Remove Allocation',
};

/** Remove a pickup, drop or allocation and show the allocations and freight it takes with it. Mounted only while open. */
export function OwnFleetTripPointRemovalDialog({
    removal,
    subject,
    movements,
    totalFreight,
    canViewFreight,
    onClose,
}: {
    removal: TripPointRemoval;
    subject: OwnFleetTripSubject;
    movements: TripMovementRows;
    totalFreight: string | null;
    canViewFreight: boolean;
    onClose: () => void;
}) {
    const { processing, errors, submit } = useConfirmationVisit();
    const failures = errorMessages(errors);
    const affected = movements.allocations.filter((row) =>
        removal.kind === 'pickup'
            ? row.trip_pickup_id === removal.id
            : removal.kind === 'drop'
              ? row.trip_drop_id === removal.id
              : row.id === removal.id,
    );
    const pickup = movements.pickups.find((row) => row.id === removal.id);
    const drop = movements.drops.find((row) => row.id === removal.id);
    const removedFreight = sumField(affected, 'freight');
    const currentFreight = parseNumeric(totalFreight);

    const pointItems =
        removal.kind === 'pickup' && pickup
            ? [
                  {
                      label: 'Pickup',
                      value: `#${pickup.position} ${pickup.station_name ?? '—'}`,
                  },
                  { label: 'Consignor', value: pickup.consignor_name },
                  { label: 'Goods', value: pickup.goods_description },
                  { label: 'Weight', value: formatKgAsMt(pickup.weight) },
                  { label: 'Pickup Date', value: pickup.pickup_date },
              ]
            : removal.kind === 'drop' && drop
              ? [
                    {
                        label: 'Drop',
                        value: `#${drop.position} ${drop.station_name ?? '—'}`,
                    },
                    { label: 'Consignee', value: drop.consignee_name },
                ]
              : [];

    const consequences = [
        removal.kind === 'allocation'
            ? 'The allocation is removed and its weight returns to the pickup as unallocated.'
            : `The ${removal.kind} and its ${affected.length} allocation${affected.length === 1 ? '' : 's'} are removed.`,
        'Pickups must be fully allocated with positive freight again before the Trip can be completed.',
        ...(canViewFreight && currentFreight !== null && removedFreight > 0
            ? [
                  `Trip allocation freight decreases by ${formatAmount(removedFreight)} (${formatAmount(currentFreight)} → ${formatAmount(currentFreight - removedFreight)}).`,
              ]
            : []),
    ];

    return (
        <ConfirmationDialog
            open
            onOpenChange={closeHandler(onClose)}
            tone="delete"
            size="medium"
            title={`${REMOVAL_TITLE[removal.kind]}?`}
            description="Review the route point and the allocations removed with it."
            confirmLabel={REMOVAL_TITLE[removal.kind]}
            processing={processing}
            error={
                failures.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject={`The ${removal.kind}`}
                        outcome="removed"
                        errors={failures}
                        hint={null}
                    />
                ) : undefined
            }
            onConfirm={() =>
                submit('delete', removal.url, {}, { onSuccess: onClose })
            }
        >
            <div data-testid={`ownfleet-remove-${removal.kind}-confirmation`}>
                <OwnFleetTripSubjectSection
                    subject={subject}
                    tone="destructive"
                    columns={4}
                />
            </div>
            {pointItems.length > 0 ? (
                <ConfirmationSection title="Route Point" icon={MapPin}>
                    <ConfirmationInfoGrid columns={3} items={pointItems} />
                </ConfirmationSection>
            ) : null}
            {affected.length > 0 ? (
                <AllocationsTable
                    rows={affected}
                    movements={movements}
                    canViewFreight={canViewFreight}
                    testId="ownfleet-removed-allocations"
                />
            ) : (
                <p className="text-sm text-muted-foreground">
                    No allocations are linked to this {removal.kind}.
                </p>
            )}
            <ConfirmationNotice
                tone="danger"
                title="Consequences"
                testId="ownfleet-remove-point-consequences"
                items={consequences}
            />
        </ConfirmationDialog>
    );
}

export type TripPointEntry = {
    kind: 'pickup' | 'drop' | 'allocation';
    form: HTMLFormElement;
};

type PointOptions = {
    stations: Array<{ id: string; name: string }>;
    consignors: Array<{ id: string; name: string }>;
    consignees: Array<{ id: string; name: string }>;
};

function mtToKg(value: string | undefined): number | null {
    const mt = parseNumeric(value);

    return mt === null ? null : mt * KG_PER_MT;
}

function kgToMt(value: string | number | null): number | null {
    const kg = parseNumeric(value);

    return kg === null ? null : kg / KG_PER_MT;
}

/** Add a pickup or drop, or save (create / update) an allocation, from the captured form values. Mounted only while open. */
export function OwnFleetTripPointEntryDialog({
    entry,
    subject,
    movements,
    reconciliation,
    options,
    canViewFreight,
    onClose,
}: {
    entry: TripPointEntry;
    subject: OwnFleetTripSubject;
    movements: TripMovementRows;
    reconciliation: TripReconciliationRows;
    options: PointOptions;
    canViewFreight: boolean;
    onClose: () => void;
}) {
    const [values] = useState(() => formValues(entry.form));
    const { processing, errors, submit } = useConfirmationVisit();
    const failures = errorMessages(errors);
    const existing =
        entry.kind === 'allocation'
            ? movements.allocations.find(
                  (row) =>
                      row.trip_pickup_id === values.trip_pickup_id &&
                      row.trip_drop_id === values.trip_drop_id,
              )
            : undefined;
    const isUpdate = existing !== undefined;
    const pickupBalance = reconciliation.pickups.find(
        (row) => row.id === values.trip_pickup_id,
    );
    const newWeightKg = mtToKg(values.allocation_weight) ?? 0;
    const remainingAfterKg = pickupBalance
        ? (parseNumeric(pickupBalance.remaining) ?? 0) +
          (parseNumeric(existing?.allocation_weight) ?? 0) -
          newWeightKg
        : null;
    const overAllocated = remainingAfterKg !== null && remainingAfterKg < 0;

    const confirmLabel =
        entry.kind === 'pickup'
            ? 'Add Pickup'
            : entry.kind === 'drop'
              ? 'Add Drop'
              : isUpdate
                ? 'Update Allocation'
                : 'Save Allocation';

    return (
        <ConfirmationDialog
            open
            onOpenChange={closeHandler(onClose)}
            tone={isUpdate ? 'update' : 'create'}
            size="medium"
            title={`${confirmLabel}?`}
            confirmLabel={confirmLabel}
            description={
                entry.kind === 'allocation'
                    ? 'Review the weight and freight allocated from the pickup to the drop.'
                    : `Review the ${entry.kind} before adding it to the multi-point route.`
            }
            processing={processing}
            confirmDisabled={overAllocated}
            error={
                failures.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject={`The ${entry.kind}`}
                        errors={failures}
                    />
                ) : undefined
            }
            onConfirm={() =>
                submit(
                    'post',
                    entry.form.getAttribute('action') ?? '',
                    values,
                    {
                        onSuccess: () => {
                            entry.form.reset();
                            onClose();
                        },
                    },
                )
            }
        >
            <div data-testid={`ownfleet-${entry.kind}-confirmation`}>
                <OwnFleetTripSubjectSection subject={subject} columns={4} />
            </div>
            {entry.kind === 'pickup' ? (
                <ConfirmationSection title="Pickup" icon={MapPin} tone="route">
                    <ConfirmationInfoGrid
                        columns={3}
                        items={[
                            {
                                label: 'Pickup Station',
                                value: optionName(
                                    options.stations,
                                    values.station_id,
                                ),
                            },
                            {
                                label: 'Consignor',
                                value:
                                    optionName(
                                        options.consignors,
                                        values.consignor_party_id,
                                    ) ?? '—',
                            },
                            {
                                label: 'Weight',
                                value: formatWeightMt(values.weight),
                            },
                            {
                                label: 'Pickup Date',
                                value: formatDisplayDate(values.pickup_date),
                            },
                            {
                                label: 'Goods',
                                value: values.goods_description || '—',
                                span: 'full',
                            },
                        ]}
                    />
                </ConfirmationSection>
            ) : null}
            {entry.kind === 'drop' ? (
                <ConfirmationSection title="Drop" icon={MapPin} tone="route">
                    <ConfirmationInfoGrid
                        columns={2}
                        items={[
                            {
                                label: 'Drop Station',
                                value: optionName(
                                    options.stations,
                                    values.station_id,
                                ),
                            },
                            {
                                label: 'Consignee',
                                value:
                                    optionName(
                                        options.consignees,
                                        values.consignee_party_id,
                                    ) ?? '—',
                            },
                        ]}
                    />
                </ConfirmationSection>
            ) : null}
            {entry.kind === 'allocation' ? (
                <AllocationReview
                    values={values}
                    existing={existing}
                    movements={movements}
                    reconciliation={reconciliation}
                    pickupWeightKg={pickupBalance?.weight ?? null}
                    remainingAfterKg={remainingAfterKg}
                    canViewFreight={canViewFreight}
                />
            ) : null}
            {overAllocated ? (
                <ConfirmationNotice
                    tone="danger"
                    title="Allocation exceeds the pickup's remaining weight"
                    items={[
                        'Reduce the allocation weight so the pickup is not over-allocated.',
                    ]}
                />
            ) : entry.kind === 'pickup' ? (
                <ConfirmationNotice
                    tone="info"
                    items={[
                        "Allocate this pickup's full weight to drops before completing the Trip.",
                    ]}
                />
            ) : null}
        </ConfirmationDialog>
    );
}

function AllocationReview({
    values,
    existing,
    movements,
    reconciliation,
    pickupWeightKg,
    remainingAfterKg,
    canViewFreight,
}: {
    values: Record<string, string>;
    existing: Allocation | undefined;
    movements: TripMovementRows;
    reconciliation: TripReconciliationRows;
    pickupWeightKg: string | null;
    remainingAfterKg: number | null;
    canViewFreight: boolean;
}) {
    const freight = parseNumeric(values.freight) ?? 0;
    const currentTotal = parseNumeric(reconciliation.total_freight);
    const totalAfter =
        currentTotal === null
            ? null
            : currentTotal - (parseNumeric(existing?.freight) ?? 0) + freight;
    const changes = existing
        ? diffScalarFields(
              {
                  weight: formatKgAsMt(existing.allocation_weight),
                  rate: canViewFreight ? formatRate(existing.rate ?? 0) : '',
                  freight: canViewFreight
                      ? formatAmount(existing.freight ?? 0)
                      : '',
                  distance: formatKm(existing.distance) ?? '',
              },
              {
                  weight: formatWeightMt(values.allocation_weight),
                  rate: canViewFreight ? formatRate(values.rate || 0) : '',
                  freight: canViewFreight ? formatAmount(freight) : '',
                  distance: formatKm(values.distance) ?? '',
              },
              [
                  { key: 'weight', label: 'Allocation Weight' },
                  { key: 'rate', label: 'Rate' },
                  { key: 'freight', label: 'Freight' },
                  { key: 'distance', label: 'Distance' },
              ],
          )
        : [];

    return (
        <>
            <ConfirmationSection title="Allocation" icon={Route} tone="route">
                <ConfirmationInfoGrid
                    columns={4}
                    items={[
                        {
                            label: 'Pickup',
                            value: pickupLabel(
                                movements,
                                values.trip_pickup_id,
                            ),
                        },
                        {
                            label: 'Drop',
                            value: dropLabel(movements, values.trip_drop_id),
                        },
                        {
                            label: 'Weight',
                            value: formatWeightMt(values.allocation_weight),
                        },
                        {
                            label: 'Distance',
                            value: formatKm(values.distance) ?? '—',
                        },
                        ...(canViewFreight
                            ? [
                                  {
                                      label: 'Rate',
                                      value: (
                                          <FinancialValue
                                              value={values.rate || 0}
                                              role="rate"
                                              format="rate"
                                          />
                                      ),
                                  },
                                  {
                                      label: 'Freight',
                                      value: (
                                          <FinancialValue
                                              value={freight}
                                              role="customerFreight"
                                          />
                                      ),
                                  },
                              ]
                            : []),
                    ]}
                />
            </ConfirmationSection>
            {existing ? (
                changes.length > 0 ? (
                    <ChangeComparisonTable changes={changes} />
                ) : (
                    <p className="text-sm text-muted-foreground">
                        No changes to the existing allocation.
                    </p>
                )
            ) : null}
            <ConfirmationSummaryCards
                testId="ownfleet-allocation-summary"
                items={[
                    {
                        label: 'Pickup Weight',
                        value: kgToMt(pickupWeightKg),
                        format: 'weightMt',
                    },
                    {
                        label: 'Remaining After',
                        value: kgToMt(remainingAfterKg),
                        format: 'weightMt',
                        role:
                            remainingAfterKg === 0 ? 'neutral' : 'outstanding',
                    },
                    ...(canViewFreight && totalAfter !== null
                        ? [
                              {
                                  label: 'Trip Allocation Freight After',
                                  value: totalAfter,
                                  role: 'total' as const,
                              },
                          ]
                        : []),
                ]}
            />
        </>
    );
}
