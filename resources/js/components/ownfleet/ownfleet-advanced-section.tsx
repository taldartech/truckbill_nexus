import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import {
    normalizeEditableDecimal,
    sanitizeDecimalDraft,
} from '@/lib/operational-weight';
import type { OwnFleetTripPlanningState } from '@/lib/ownfleet-trip';
import { cn } from '@/lib/utils';

type Props = {
    planning: OwnFleetTripPlanningState;
    onChangePlanning: (patch: Partial<OwnFleetTripPlanningState>) => void;
    clientInvoiceNumber: string;
    onClientInvoiceNumberChange: (value: string) => void;
    clientReferenceNumber: string;
    onClientReferenceNumberChange: (value: string) => void;
    lcNumber: string;
    onLcNumberChange: (value: string) => void;
    lcDate: string;
    onLcDateChange: (value: string) => void;
    sealNumber: string;
    onSealNumberChange: (value: string) => void;
    referenceByPartyId: string;
    referenceByPartyName?: string | null;
    referenceByText: string;
    onReferencePartyChange: (nextId: string, nextText?: string) => void;
    partiesOptionsUrl?: string | null;
    partyOptions?: PartyOption[];
    partiesStoreUrl?: string | null;
    partiesCreateUrl?: string | null;
    errors: Record<string, string | undefined>;
};

export function OwnFleetAdvancedSection({
    planning,
    onChangePlanning,
    clientInvoiceNumber,
    onClientInvoiceNumberChange,
    clientReferenceNumber,
    onClientReferenceNumberChange,
    lcNumber,
    onLcNumberChange,
    lcDate,
    onLcDateChange,
    sealNumber,
    onSealNumberChange,
    referenceByPartyId,
    referenceByPartyName,
    referenceByText,
    onReferencePartyChange,
    partiesOptionsUrl,
    partyOptions = [],
    partiesStoreUrl,
    partiesCreateUrl,
    errors,
}: Props) {
    const [open, setOpen] = useState(
        Boolean(
            planning.ending_odometer ||
            clientInvoiceNumber ||
            clientReferenceNumber ||
            lcNumber ||
            lcDate ||
            sealNumber ||
            referenceByPartyId ||
            planning.planning_notes,
        ),
    );

    return (
        <section
            className={cn(
                'lrf-section lrf-section--collapsible ownfleet-legacy-root',
                open && 'lrf-section--open',
            )}
            data-testid="ownfleet-advanced-section"
        >
            <button
                type="button"
                className="lrf-section__head lrf-section__head--plain lrf-section__head--toggle w-full"
                aria-expanded={open}
                onClick={() => setOpen((v) => !v)}
            >
                <div className="lrf-section__head-left">
                    <div
                        className="lrf-step-num lrf-step-num--gray"
                        aria-hidden
                    >
                        4
                    </div>
                    <div>
                        <h2 className="lrf-section__title">
                            Reference, End Meter &amp; Notes
                        </h2>
                        <p className="lrf-section__desc">
                            End meter reading, optional invoice number,
                            reference party and trip notes
                        </p>
                    </div>
                </div>
                <ChevronDown
                    className={cn(
                        'size-4 text-slate-500 transition-transform duration-200',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </button>

            <div className={cn('lrf-section__body', !open && 'hidden')}>
                <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                    {/* End Meter Reading */}
                    <div className="trf-lf">
                        <label
                            htmlFor="ending_odometer"
                            className="trf-lf__lbl text-xs"
                        >
                            End Meter Reading
                        </label>
                        <input
                            id="ending_odometer"
                            name="ending_odometer"
                            type="text"
                            inputMode="decimal"
                            placeholder="0"
                            value={planning.ending_odometer}
                            onChange={(e) =>
                                onChangePlanning({
                                    ending_odometer: sanitizeDecimalDraft(
                                        e.target.value,
                                    ),
                                })
                            }
                            onBlur={(e) =>
                                onChangePlanning({
                                    ending_odometer: normalizeEditableDecimal(
                                        e.target.value,
                                        1,
                                    ),
                                })
                            }
                            className="trf-input h-9"
                        />
                        <InputError message={errors.ending_odometer} />
                    </div>

                    {/* Invoice Number */}
                    <div className="trf-lf">
                        <label
                            htmlFor="client_invoice_number"
                            className="trf-lf__lbl text-xs"
                        >
                            Invoice Number
                        </label>
                        <input
                            id="client_invoice_number"
                            name="client_invoice_number"
                            type="text"
                            maxLength={100}
                            value={clientInvoiceNumber}
                            onChange={(e) =>
                                onClientInvoiceNumberChange(e.target.value)
                            }
                            placeholder="Client material / E-Way invoice"
                            className="trf-input h-9"
                        />
                        <InputError message={errors.client_invoice_number} />
                    </div>

                    <div className="trf-lf">
                        <label
                            htmlFor="client_reference_number"
                            className="trf-lf__lbl text-xs"
                        >
                            Client Reference Number
                        </label>
                        <input
                            id="client_reference_number"
                            name="client_reference_number"
                            type="text"
                            maxLength={100}
                            value={clientReferenceNumber}
                            onChange={(e) =>
                                onClientReferenceNumberChange(e.target.value)
                            }
                            placeholder="Optional"
                            className="trf-input h-9"
                        />
                        <InputError message={errors.client_reference_number} />
                    </div>

                    <div className="trf-lf">
                        <label
                            htmlFor="lc_number"
                            className="trf-lf__lbl text-xs"
                        >
                            LC Number
                        </label>
                        <input
                            id="lc_number"
                            name="lc_number"
                            type="text"
                            maxLength={100}
                            value={lcNumber}
                            onChange={(e) => onLcNumberChange(e.target.value)}
                            placeholder="Optional"
                            className="trf-input h-9"
                        />
                        <InputError message={errors.lc_number} />
                    </div>

                    <div className="trf-lf">
                        <label
                            htmlFor="lc_date"
                            className="trf-lf__lbl text-xs"
                        >
                            LC Date
                        </label>
                        <input
                            id="lc_date"
                            name="lc_date"
                            type="date"
                            value={lcDate}
                            onChange={(e) => onLcDateChange(e.target.value)}
                            className="trf-input h-9"
                        />
                        <InputError message={errors.lc_date} />
                    </div>

                    <div className="trf-lf">
                        <label
                            htmlFor="seal_number"
                            className="trf-lf__lbl text-xs"
                        >
                            Seal Number
                        </label>
                        <input
                            id="seal_number"
                            name="seal_number"
                            type="text"
                            maxLength={100}
                            value={sealNumber}
                            onChange={(e) => onSealNumberChange(e.target.value)}
                            placeholder="Optional"
                            className="trf-input h-9"
                        />
                        <InputError message={errors.seal_number} />
                    </div>

                    {/* Reference */}
                    <div className="trf-lf">
                        <SearchablePartySelect
                            id="reference_by_party_id"
                            name="reference_by_party_id"
                            label="Reference"
                            options={
                                referenceByPartyId &&
                                !partyOptions.some(
                                    (party) => party.id === referenceByPartyId,
                                )
                                    ? [
                                          {
                                              id: referenceByPartyId,
                                              name:
                                                  referenceByPartyName ??
                                                  referenceByPartyId,
                                          },
                                          ...partyOptions,
                                      ]
                                    : partyOptions
                            }
                            value={referenceByPartyId}
                            onValueChange={(next) => {
                                onReferencePartyChange(
                                    next,
                                    next === '' ? '' : undefined,
                                );
                            }}
                            onPartyChange={(party) => {
                                if (party) {
                                    onReferencePartyChange(
                                        party.id,
                                        party.name,
                                    );
                                }
                            }}
                            searchUrl={partiesOptionsUrl}
                            role="general_vendor"
                            roles={[
                                'general_vendor',
                                'customer',
                                'transporter',
                            ]}
                            createStoreUrl={partiesStoreUrl}
                            createHref={partiesCreateUrl}
                            createLabel="Add"
                            createRole="customer"
                            emptyMessage="Select reference"
                        />
                        {referenceByText && !referenceByPartyId ? (
                            <p className="text-[11px] text-slate-500">
                                Historical: {referenceByText}
                            </p>
                        ) : null}
                        <input
                            type="hidden"
                            name="reference_by"
                            value={referenceByText}
                        />
                    </div>

                    {/* Trip Notes */}
                    <div className="trf-lf">
                        <label
                            htmlFor="planning_notes"
                            className="trf-lf__lbl text-xs"
                        >
                            Trip Notes
                        </label>
                        <input
                            id="planning_notes"
                            name="planning_notes"
                            type="text"
                            value={planning.planning_notes}
                            onChange={(e) =>
                                onChangePlanning({
                                    planning_notes: e.target.value,
                                })
                            }
                            placeholder="Optional notes, instructions, or remarks for this trip..."
                            className="trf-input h-9"
                        />
                        <InputError message={errors.planning_notes} />
                    </div>
                </div>
            </div>
        </section>
    );
}
