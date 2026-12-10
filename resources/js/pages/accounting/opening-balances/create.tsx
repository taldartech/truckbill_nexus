import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import {
    AccountingPostingConfirmationDialog,
    formTextReader,
    type AccountingPostingReview,
} from '@/components/accounting/accounting-confirmation-dialogs';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type LedgerOption = { id: string; name: string };

type LineDraft = {
    gl_ledger_id: string;
    debit_amount: string;
    credit_amount: string;
    narration: string;
};

type Props = {
    ledgers: LedgerOption[];
    urls: { store: string };
};

const FORM_ID = 'accounting-opening-balance-form';

function emptyLine(): LineDraft {
    return {
        gl_ledger_id: '',
        debit_amount: '',
        credit_amount: '',
        narration: '',
    };
}

export default function AccountingOpeningBalanceCreate({
    ledgers,
    urls,
}: Props) {
    const [lines, setLines] = useState<LineDraft[]>([emptyLine(), emptyLine()]);

    const totals = useMemo(() => {
        let debit = 0;
        let credit = 0;
        for (const line of lines) {
            debit += Number(line.debit_amount || 0);
            credit += Number(line.credit_amount || 0);
        }
        return {
            debit,
            credit,
            difference: Math.abs(debit - credit),
        };
    }, [lines]);

    const updateLine = (index: number, patch: Partial<LineDraft>) => {
        setLines((current) =>
            current.map((line, rowIndex) =>
                rowIndex === index ? { ...line, ...patch } : line,
            ),
        );
    };

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<AccountingPostingReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const openReview = () => {
        const formElement = document.getElementById(
            FORM_ID,
        ) as HTMLFormElement | null;
        if (!formElement || !formElement.reportValidity()) {
            return;
        }
        const field = formTextReader(formElement);
        setConfirmErrors([]);
        setReview({
            title: 'Confirm Opening Balances',
            voucherType: 'opening',
            voucherTypeLabel: 'Opening Balance Voucher',
            dateLabel: 'As of Date',
            date: field('as_of_date') || null,
            narration: null,
            details: [
                {
                    label: 'Cutover Key',
                    value: field('cutover_key') || 'default',
                },
            ],
            entries: lines.map((line) => ({
                ledger:
                    ledgers.find((ledger) => ledger.id === line.gl_ledger_id)
                        ?.name ?? '—',
                narration: line.narration || 'Opening balance',
                debit: Number(line.debit_amount || 0),
                credit: Number(line.credit_amount || 0),
            })),
            consequences: [
                'An Opening Balance voucher is posted as of the date above.',
                'Posting again with the same cutover key does not duplicate the balances.',
            ],
        });
        setConfirmOpen(true);
    };

    return (
        <>
            <Head title="Opening Balances" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Opening Balances"
                    toolbar={<AccountingBackAction />}
                >
                    <Form
                        ref={formRef}
                        id={FORM_ID}
                        action={urls.store}
                        method="post"
                        className="space-y-4 p-4"
                        options={{ preserveScroll: true }}
                        onBefore={() => {
                            if (submitAllowed.current) {
                                return true;
                            }
                            openReview();

                            return false;
                        }}
                        onStart={() => setSubmitting(true)}
                        onFinish={() => {
                            submitAllowed.current = false;
                            setSubmitting(false);
                        }}
                        onSuccess={() => setConfirmOpen(false)}
                        onError={(errors) =>
                            setConfirmErrors([
                                ...new Set(Object.values(errors)),
                            ])
                        }
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div className="space-y-1">
                                        <Label htmlFor="as_of_date">
                                            As of date
                                        </Label>
                                        <Input
                                            id="as_of_date"
                                            name="as_of_date"
                                            type="date"
                                        />
                                        {errors.as_of_date ? (
                                            <p className="text-sm text-destructive">
                                                {errors.as_of_date}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cutover_key">
                                            Cutover key
                                        </Label>
                                        <Input
                                            id="cutover_key"
                                            name="cutover_key"
                                            placeholder="default"
                                        />
                                        <p className="text-xs text-muted-foreground">
                                            Same key posts idempotently; change
                                            only for a new cutover batch.
                                        </p>
                                    </div>
                                </div>

                                <div className="space-y-3">
                                    {lines.map((line, index) => (
                                        <div
                                            key={index}
                                            className="grid gap-3 rounded-md border border-border/70 p-3 md:grid-cols-4"
                                        >
                                            <div className="space-y-1 md:col-span-2">
                                                <Label
                                                    htmlFor={`opening-line-ledger-${index}`}
                                                    required
                                                >
                                                    Ledger
                                                </Label>
                                                <select
                                                    id={`opening-line-ledger-${index}`}
                                                    name={`lines[${index}][gl_ledger_id]`}
                                                    required
                                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                                    value={line.gl_ledger_id}
                                                    onChange={(event) =>
                                                        updateLine(index, {
                                                            gl_ledger_id:
                                                                event.target
                                                                    .value,
                                                        })
                                                    }
                                                >
                                                    <option value="">
                                                        Select ledger
                                                    </option>
                                                    {ledgers.map((ledger) => (
                                                        <option
                                                            key={ledger.id}
                                                            value={ledger.id}
                                                        >
                                                            {ledger.name}
                                                        </option>
                                                    ))}
                                                </select>
                                                <InputError
                                                    message={
                                                        errors[
                                                            `lines.${index}.gl_ledger_id`
                                                        ]
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label>Debit</Label>
                                                <NumericInput
                                                    decimals={2}
                                                    min={0}
                                                    name={`lines[${index}][debit_amount]`}
                                                    value={line.debit_amount}
                                                    onChange={(value) =>
                                                        updateLine(index, {
                                                            debit_amount: value,
                                                            credit_amount: '',
                                                        })
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        errors[
                                                            `lines.${index}.debit_amount`
                                                        ]
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label>Credit</Label>
                                                <NumericInput
                                                    decimals={2}
                                                    min={0}
                                                    name={`lines[${index}][credit_amount]`}
                                                    value={line.credit_amount}
                                                    onChange={(value) =>
                                                        updateLine(index, {
                                                            credit_amount:
                                                                value,
                                                            debit_amount: '',
                                                        })
                                                    }
                                                />
                                                <InputError
                                                    message={
                                                        errors[
                                                            `lines.${index}.credit_amount`
                                                        ]
                                                    }
                                                />
                                            </div>
                                            <input
                                                type="hidden"
                                                name={`lines[${index}][narration]`}
                                                value={
                                                    line.narration ||
                                                    'Opening balance'
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `lines.${index}.narration`
                                                    ]
                                                }
                                            />
                                        </div>
                                    ))}
                                </div>

                                <div className="flex flex-wrap items-center gap-3">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() =>
                                            setLines((current) => [
                                                ...current,
                                                emptyLine(),
                                            ])
                                        }
                                    >
                                        Add line
                                    </Button>
                                    {lines.length > 2 ? (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setLines((current) =>
                                                    current.slice(0, -1),
                                                )
                                            }
                                        >
                                            Remove last
                                        </Button>
                                    ) : null}
                                </div>

                                <div className="flex flex-wrap gap-4 text-sm text-muted-foreground">
                                    <span>
                                        Debit:{' '}
                                        <strong>
                                            {formatAmount(totals.debit)}
                                        </strong>
                                    </span>
                                    <span>
                                        Credit:{' '}
                                        <strong>
                                            {formatAmount(totals.credit)}
                                        </strong>
                                    </span>
                                    <span>
                                        Difference:{' '}
                                        <strong>
                                            {formatAmount(totals.difference)}
                                        </strong>
                                    </span>
                                </div>

                                {errors.lines ? (
                                    <p className="text-sm text-destructive">
                                        {errors.lines}
                                    </p>
                                ) : null}

                                <Button
                                    type="button"
                                    disabled={
                                        processing ||
                                        totals.debit + totals.credit === 0
                                    }
                                    onClick={openReview}
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    Review Opening Balances
                                </Button>
                            </>
                        )}
                    </Form>
                </AppIndexListCard>
            </AppIndexPage>

            <AccountingPostingConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={review}
                processing={submitting}
                errors={confirmErrors}
                onConfirm={() => {
                    submitAllowed.current = true;
                    setConfirmErrors([]);
                    formRef.current?.submit();
                }}
            />
        </>
    );
}
