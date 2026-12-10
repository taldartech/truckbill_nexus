import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head } from '@inertiajs/react';
import { useRef, useState } from 'react';
import {
    AccountingPostingConfirmationDialog,
    formTextReader,
    type AccountingPostingReview,
} from '@/components/accounting/accounting-confirmation-dialogs';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';

type Props = {
    urls: { store: string };
};

const FORM_ID = 'accounting-fund-transfer-form';

const LEDGER_LABEL: Record<string, string> = { cash: 'Cash', bank: 'Bank' };

export default function AccountingFundTransferCreate({ urls }: Props) {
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
        const from = LEDGER_LABEL[field('from_ledger')] ?? field('from_ledger');
        const to = LEDGER_LABEL[field('to_ledger')] ?? field('to_ledger');
        const amount = Number(field('amount') || 0);
        const narration = field('narration');
        setConfirmErrors([]);
        setReview({
            title: 'Confirm Cash / Bank Transfer',
            voucherType: 'contra',
            voucherTypeLabel: 'Contra Voucher',
            dateLabel: 'Accounting Date',
            date: field('voucher_date') || null,
            narration,
            details: [{ label: 'Transfer', value: `${from} → ${to}` }],
            entries: [
                {
                    ledger: to,
                    narration: narration || null,
                    debit: amount,
                    credit: 0,
                },
                {
                    ledger: from,
                    narration: narration || null,
                    debit: 0,
                    credit: amount,
                },
            ],
            hasCircularLedger: from === to,
            consequences: [
                `${to} is debited and ${from} is credited by the transfer amount.`,
                'Corrections after posting require a controlled reversal.',
            ],
        });
        setConfirmOpen(true);
    };

    return (
        <>
            <Head title="Fund Transfer" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Cash / Bank Transfer"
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
                                <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                                    <div className="space-y-1">
                                        <Label htmlFor="from_ledger" required>
                                            From
                                        </Label>
                                        <select
                                            id="from_ledger"
                                            name="from_ledger"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            defaultValue="cash"
                                        >
                                            <option value="cash">Cash</option>
                                            <option value="bank">Bank</option>
                                        </select>
                                        {errors.from_ledger ? (
                                            <p className="text-sm text-destructive">
                                                {errors.from_ledger}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="to_ledger" required>
                                            To
                                        </Label>
                                        <select
                                            id="to_ledger"
                                            name="to_ledger"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            defaultValue="bank"
                                        >
                                            <option value="cash">Cash</option>
                                            <option value="bank">Bank</option>
                                        </select>
                                        {errors.to_ledger ? (
                                            <p className="text-sm text-destructive">
                                                {errors.to_ledger}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="amount" required>
                                            Amount
                                        </Label>
                                        <NumericInput
                                            decimals={2}
                                            min={0.01}
                                            id="amount"
                                            name="amount"
                                            required
                                        />
                                        {errors.amount ? (
                                            <p className="text-sm text-destructive">
                                                {errors.amount}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="voucher_date">
                                            Date
                                        </Label>
                                        <Input
                                            id="voucher_date"
                                            name="voucher_date"
                                            type="date"
                                        />
                                    </div>
                                </div>
                                <div className="space-y-1">
                                    <Label htmlFor="narration">Narration</Label>
                                    <Input id="narration" name="narration" />
                                </div>
                                <Button
                                    type="button"
                                    disabled={processing}
                                    onClick={openReview}
                                >
                                    Review Transfer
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
