import { useState, type FormEvent } from 'react';
import AlertError from '@/components/alert-error';
import { NumericInput } from '@/components/numeric-input';
import { Button } from '@/components/ui/button';
import { DateInput } from '@/components/ui/date-input';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ComboboxField, Field } from './field';
import { NativeSelect } from './native-select';
import type { ImportKind, ImportRow, Option, RowChanges } from './types';

type Props = {
    row: ImportRow;
    kind: ImportKind;
    vehicles: Option[];
    vendors: Option[];
    busy: boolean;
    errors: string[];
    onSave: (changes: RowChanges) => void;
    onClose: () => void;
};

function numberDraft(parsed: string | null, raw: string | undefined): string {
    return parsed ?? (raw && /^\d*\.?\d+$/.test(raw) ? raw : '');
}

export function RowEditDialog({
    row,
    kind,
    vehicles,
    vendors,
    busy,
    errors,
    onSave,
    onClose,
}: Props) {
    const rawDue = (row.source.vendor_due ?? '').trim().toLowerCase();
    const initial = {
        date: row.transacted_at?.slice(0, 10) ?? '',
        time: row.transacted_at?.slice(11, 19) ?? '',
        vehicle_id: row.vehicle_id ?? '',
        trip_id: row.source.trip_id ?? '',
        litres: numberDraft(row.litres, row.source.litres),
        rate: numberDraft(row.rate, row.source.rate),
        amount: numberDraft(row.amount, row.source.amount),
        reference: row.reference,
        location: row.location,
        vendor_party_id: row.vendor_party_id ?? '',
        vendor_due: row.vendor_due
            ? 'Yes'
            : ['', 'no'].includes(rawDue)
              ? 'No'
              : '',
    };
    const [draft, setDraft] = useState(initial);
    const set = (key: keyof typeof initial) => (value: string) =>
        setDraft((current) => ({ ...current, [key]: value }));

    const tripScopeChanged =
        draft.vehicle_id !== initial.vehicle_id || draft.date !== initial.date;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const changes: RowChanges = {};

        if (draft.date !== initial.date || draft.time !== initial.time) {
            changes.transaction_date =
                draft.date === ''
                    ? ''
                    : `${draft.date}${draft.time ? ` ${draft.time}` : ''}`;
        }
        if (draft.vehicle_id !== initial.vehicle_id) {
            changes.vehicle_id = draft.vehicle_id || null;
        }
        if (tripScopeChanged) {
            changes.trip_id = null;
        } else if (draft.trip_id !== initial.trip_id) {
            changes.trip_id = draft.trip_id || null;
        }

        const fuelChanged =
            kind === 'fuel' &&
            (draft.litres !== initial.litres ||
                draft.rate !== initial.rate ||
                draft.amount !== initial.amount);
        if (fuelChanged) {
            changes.litres = draft.litres;
            changes.rate = draft.rate;
            changes.amount =
                draft.amount === initial.amount &&
                draft.litres !== '' &&
                draft.rate !== ''
                    ? ''
                    : draft.amount;
        } else if (draft.amount !== initial.amount) {
            changes.amount = draft.amount;
        }

        if (draft.reference !== initial.reference) {
            changes.reference = draft.reference;
        }
        if (draft.location !== initial.location) {
            changes.location = draft.location;
        }
        if (draft.vendor_party_id !== initial.vendor_party_id) {
            changes.vendor_party_id = draft.vendor_party_id || null;
        }
        if (draft.vendor_due !== initial.vendor_due) {
            changes.vendor_due = draft.vendor_due;
        }

        if (Object.keys(changes).length === 0) {
            onClose();
            return;
        }
        onSave(changes);
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !busy) {
                    onClose();
                }
            }}
        >
            <DialogContent
                className="max-h-[90vh] overflow-y-auto sm:max-w-lg"
                aria-describedby={undefined}
            >
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>Correct row {row.row_number}</DialogTitle>
                    </DialogHeader>

                    {errors.length > 0 ? (
                        <AlertError title="Could not save" errors={errors} />
                    ) : row.errors.length > 0 ? (
                        <AlertError
                            title="Needs attention"
                            errors={row.errors}
                        />
                    ) : null}

                    <div className="grid grid-cols-2 gap-3">
                        <Field id="edit-date" label="Date">
                            <DateInput
                                id="edit-date"
                                required
                                value={draft.date}
                                onChange={(event) =>
                                    set('date')(event.target.value)
                                }
                            />
                        </Field>
                        <Field id="edit-time" label="Time">
                            <Input
                                id="edit-time"
                                type="time"
                                step={1}
                                value={draft.time}
                                onChange={(event) =>
                                    set('time')(event.target.value)
                                }
                            />
                        </Field>

                        <ComboboxField
                            id="edit-vehicle"
                            name="vehicle_id"
                            label="Vehicle"
                            className="col-span-2"
                            options={vehicles}
                            value={draft.vehicle_id}
                            clearable={false}
                            placeholder={row.vehicle_number || 'Choose vehicle'}
                            onValueChange={set('vehicle_id')}
                        />

                        {!tripScopeChanged && row.trip_options.length > 0 ? (
                            <Field
                                id="edit-trip"
                                label="Trip"
                                className="col-span-2"
                            >
                                <NativeSelect
                                    id="edit-trip"
                                    value={draft.trip_id}
                                    onChange={(event) =>
                                        set('trip_id')(event.target.value)
                                    }
                                >
                                    <option value="">
                                        {row.trip_label && !row.source.trip_id
                                            ? `Automatic: ${row.trip_label}`
                                            : 'Match automatically'}
                                    </option>
                                    {row.trip_options.map((trip) => (
                                        <option key={trip.id} value={trip.id}>
                                            {trip.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </Field>
                        ) : null}

                        {kind === 'fuel' ? (
                            <div className="col-span-2 grid grid-cols-3 gap-3">
                                <Field id="edit-litres" label="Litres">
                                    <NumericInput
                                        id="edit-litres"
                                        decimals={3}
                                        value={draft.litres}
                                        onChange={set('litres')}
                                    />
                                </Field>
                                <Field id="edit-rate" label="Rate">
                                    <NumericInput
                                        id="edit-rate"
                                        decimals={4}
                                        value={draft.rate}
                                        onChange={set('rate')}
                                    />
                                </Field>
                                <Field id="edit-amount" label="Amount">
                                    <NumericInput
                                        id="edit-amount"
                                        decimals={2}
                                        value={draft.amount}
                                        onChange={set('amount')}
                                    />
                                </Field>
                                <p className="col-span-3 -mt-1.5 text-xs text-muted-foreground">
                                    Changing litres or rate recalculates the
                                    amount. Leave any one blank to calculate it.
                                </p>
                            </div>
                        ) : (
                            <Field
                                id="edit-amount"
                                label="Amount"
                                className="col-span-2"
                            >
                                <NumericInput
                                    id="edit-amount"
                                    decimals={2}
                                    value={draft.amount}
                                    onChange={set('amount')}
                                />
                            </Field>
                        )}

                        {kind === 'fuel' ? (
                            <ComboboxField
                                id="edit-vendor"
                                name="vendor_party_id"
                                label="Fuel Station / Vendor"
                                className="col-span-2"
                                options={vendors}
                                value={draft.vendor_party_id}
                                placeholder={
                                    row.location && !row.vendor_party_id
                                        ? row.location
                                        : 'Choose fuel pump or vendor'
                                }
                                onValueChange={set('vendor_party_id')}
                            />
                        ) : null}

                        <Field id="edit-reference" label="Transaction ID">
                            <Input
                                id="edit-reference"
                                maxLength={120}
                                value={draft.reference}
                                onChange={(event) =>
                                    set('reference')(event.target.value)
                                }
                            />
                        </Field>
                        {kind === 'fuel' ? (
                            <Field id="edit-vendor-due" label="Vendor due">
                                <NativeSelect
                                    id="edit-vendor-due"
                                    value={draft.vendor_due}
                                    onChange={(event) =>
                                        set('vendor_due')(event.target.value)
                                    }
                                >
                                    {initial.vendor_due === '' ? (
                                        <option value="" disabled>
                                            Choose Yes or No
                                        </option>
                                    ) : null}
                                    <option value="No">No</option>
                                    <option value="Yes">Yes</option>
                                </NativeSelect>
                            </Field>
                        ) : (
                            <Field id="edit-location" label="Toll Plaza">
                                <Input
                                    id="edit-location"
                                    maxLength={255}
                                    value={draft.location}
                                    onChange={(event) =>
                                        set('location')(event.target.value)
                                    }
                                />
                            </Field>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={busy}>
                            {busy ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
