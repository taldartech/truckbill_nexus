import { useState } from 'react';
import AlertError from '@/components/alert-error';
import { Button } from '@/components/ui/button';
import { DateInput } from '@/components/ui/date-input';
import { Input } from '@/components/ui/input';
import { ComboboxField, Field } from './field';
import { NativeSelect } from './native-select';
import type {
    ColumnMap,
    FieldKey,
    ImportBatch,
    ImportKind,
    Option,
} from './types';

const FASTAG_RANGE_DAYS = 7;

export type MappingInput = {
    header_row: number;
    column_map: ColumnMap | null;
    date_format: ImportBatch['date_format'];
    vehicle_id: string | null;
    statement_date: string | null;
    statement_date_to: string | null;
};

function addDays(date: string, days: number): string {
    const value = new Date(`${date}T00:00:00`);
    value.setDate(value.getDate() + days);
    const year = value.getFullYear();
    const month = String(value.getMonth() + 1).padStart(2, '0');
    const day = String(value.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

function mappingError(
    map: ColumnMap,
    kind: ImportKind,
    vehicleId: string,
    statementDate: string,
    statementDateTo: string,
): string | null {
    if (statementDate === '') {
        return kind === 'fuel'
            ? 'Choose the fuel date.'
            : 'Choose the start date.';
    }
    if (kind === 'fastag') {
        if (statementDateTo === '') {
            return 'Choose the end date.';
        }
        if (statementDateTo < statementDate) {
            return 'The end date must be on or after the start date.';
        }
        if (statementDateTo > addDays(statementDate, FASTAG_RANGE_DAYS)) {
            return 'The end date cannot be more than 7 days after the start date.';
        }
    }
    if (map.transaction_date === undefined) {
        return 'Map the Date & Time column.';
    }
    if (map.vehicle === undefined && vehicleId === '') {
        return 'Map the Vehicle Number column or choose a vehicle for this file.';
    }
    if (kind === 'fastag' && map.amount === undefined) {
        return 'Map the Amount column.';
    }
    if (
        kind === 'fuel' &&
        map.amount === undefined &&
        (map.litres === undefined || map.rate === undefined)
    ) {
        return 'Map Amount, or both Litres and Rate.';
    }

    return null;
}

type Props = {
    batch: ImportBatch;
    vehicles: Option[];
    today: string;
    busy: boolean;
    onApply: (input: MappingInput) => void;
};

export function ColumnMapping({
    batch,
    vehicles,
    today,
    busy,
    onApply,
}: Props) {
    const [map, setMap] = useState<ColumnMap>(batch.column_map);
    const [headerRow, setHeaderRow] = useState(String(batch.header_row + 1));
    const [dateFormat, setDateFormat] = useState(batch.date_format);
    const [vehicleId, setVehicleId] = useState(batch.vehicle_id ?? '');
    const [statementDate, setStatementDate] = useState(
        batch.statement_date ?? today,
    );
    const [statementDateTo, setStatementDateTo] = useState(
        batch.statement_date_to ?? batch.statement_date ?? today,
    );
    const error = mappingError(
        map,
        batch.kind,
        vehicleId,
        statementDate,
        statementDateTo,
    );

    const dates = {
        statement_date: statementDate || null,
        statement_date_to:
            batch.kind === 'fastag'
                ? statementDateTo || null
                : statementDate || null,
    };

    const assign = (key: FieldKey, value: string) => {
        const next: ColumnMap = { ...map };
        delete next[key];
        if (value !== '') {
            const index = Number(value);
            for (const field of Object.keys(next) as FieldKey[]) {
                if (next[field] === index) {
                    delete next[field];
                }
            }
            next[key] = index;
        }
        setMap(next);
    };

    const changeHeaderRow = () => {
        const index = Number(headerRow) - 1;
        if (
            Number.isInteger(index) &&
            index >= 0 &&
            index !== batch.header_row
        ) {
            onApply({
                header_row: index,
                column_map: null,
                date_format: 'auto',
                vehicle_id: vehicleId || null,
                ...dates,
            });
        }
    };

    return (
        <section
            aria-labelledby="column-mapping-title"
            className="flex flex-col gap-3 rounded-lg border bg-card p-3"
        >
            <h2 id="column-mapping-title" className="text-sm font-semibold">
                Match columns
            </h2>

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {batch.kind === 'fuel' ? (
                    <Field id="fuel-date" label="Fuel date" required>
                        <DateInput
                            id="fuel-date"
                            value={statementDate}
                            disabled={busy}
                            onChange={(event) =>
                                setStatementDate(event.target.value)
                            }
                        />
                    </Field>
                ) : (
                    <>
                        <Field id="statement-date" label="Date from" required>
                            <DateInput
                                id="statement-date"
                                value={statementDate}
                                disabled={busy}
                                onChange={(event) => {
                                    const next = event.target.value;
                                    setStatementDate(next);
                                    if (
                                        statementDateTo !== '' &&
                                        next !== '' &&
                                        (statementDateTo < next ||
                                            statementDateTo >
                                                addDays(
                                                    next,
                                                    FASTAG_RANGE_DAYS,
                                                ))
                                    ) {
                                        setStatementDateTo(next);
                                    }
                                }}
                            />
                        </Field>
                        <Field id="statement-date-to" label="Date to" required>
                            <DateInput
                                id="statement-date-to"
                                value={statementDateTo}
                                min={statementDate || undefined}
                                max={
                                    statementDate
                                        ? addDays(
                                              statementDate,
                                              FASTAG_RANGE_DAYS,
                                          )
                                        : undefined
                                }
                                disabled={busy}
                                onChange={(event) =>
                                    setStatementDateTo(event.target.value)
                                }
                            />
                        </Field>
                    </>
                )}
                <Field id="header-row" label="Header row">
                    <Input
                        id="header-row"
                        type="number"
                        min={1}
                        value={headerRow}
                        disabled={busy}
                        onChange={(event) => setHeaderRow(event.target.value)}
                        onBlur={changeHeaderRow}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                changeHeaderRow();
                            }
                        }}
                    />
                </Field>
                <Field id="date-format" label="Date format">
                    <NativeSelect
                        id="date-format"
                        value={dateFormat}
                        disabled={busy}
                        onChange={(event) =>
                            setDateFormat(
                                event.target
                                    .value as ImportBatch['date_format'],
                            )
                        }
                    >
                        <option value="auto">Detect automatically</option>
                        <option value="dmy">DD/MM/YYYY</option>
                        <option value="mdy">MM/DD/YYYY</option>
                    </NativeSelect>
                </Field>
                {map.vehicle === undefined ? (
                    <ComboboxField
                        id="file-vehicle"
                        name="file_vehicle"
                        label="Vehicle for this file"
                        options={vehicles}
                        value={vehicleId}
                        disabled={busy}
                        placeholder="Choose vehicle"
                        onValueChange={setVehicleId}
                    />
                ) : null}
                {batch.fields.map((field) => (
                    <Field
                        key={field.key}
                        id={`map-${field.key}`}
                        label={field.label}
                        required={field.required}
                    >
                        <NativeSelect
                            id={`map-${field.key}`}
                            value={map[field.key] ?? ''}
                            disabled={busy}
                            onChange={(event) =>
                                assign(field.key, event.target.value)
                            }
                        >
                            <option value="">Not in file</option>
                            {batch.headers.map((header, index) => (
                                <option key={index} value={index}>
                                    {header || `Column ${index + 1}`}
                                </option>
                            ))}
                        </NativeSelect>
                    </Field>
                ))}
            </div>

            {error ? (
                <AlertError title="Mapping incomplete" errors={[error]} />
            ) : null}

            <div className="flex flex-wrap gap-2">
                <Button
                    type="button"
                    disabled={busy || error !== null}
                    onClick={() =>
                        onApply({
                            header_row: batch.header_row,
                            column_map: map,
                            date_format: dateFormat,
                            vehicle_id:
                                map.vehicle === undefined
                                    ? vehicleId || null
                                    : null,
                            ...dates,
                        })
                    }
                >
                    Preview rows
                </Button>
            </div>
        </section>
    );
}
