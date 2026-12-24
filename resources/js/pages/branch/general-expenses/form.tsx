import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import InputError from '@/components/input-error';
import { SearchableBankCashSelect } from '@/components/searchable-bank-cash-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NumericInput } from '@/components/numeric-input';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import {
    CREATE_FORM_KEYS,
    namedFormText,
    snapshotNamedForm,
    type NamedFormFields,
} from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

const GENERAL_EXPENSE_FORM_ID = 'general-expense-form';

type GeneralExpenseCreateDraft = {
    fields: NamedFormFields;
};

type Option = { id: string; name: string };

type Expense = {
    id: string;
    expense_date: string;
    amount: string;
    paid_to: string | null;
    remarks: string | null;
    payment_mode_id: string;
    paid_from_bank_cash_account_id: string;
};

type Props = {
    mode: 'create' | 'edit';
    expense: Expense | null;
    default_expense_date: string;
    form_options: {
        payment_modes: Option[];
        bank_cash_accounts: Array<Option & { account_kind: string }>;
    };
    links: {
        index: string;
        store?: string;
        update?: string;
    };
};

export default function GeneralExpenseForm({
    mode,
    expense,
    default_expense_date,
    form_options,
    links,
}: Props) {
    const action = mode === 'create' ? links.store! : links.update!;
    const restored = useRestoredCreateFormDraft<GeneralExpenseCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.generalExpenses,
    );
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.generalExpenses,
        formId: GENERAL_EXPENSE_FORM_ID,
        watch: restored,
        getSnapshot: () =>
            ({
                fields: snapshotNamedForm(GENERAL_EXPENSE_FORM_ID),
            }) satisfies GeneralExpenseCreateDraft,
    });
    const bankAccounts = form_options.bank_cash_accounts.map((account) => ({
        id: account.id,
        name: `${account.name} (${account.account_kind})`,
        account_type: account.account_kind,
    }));

    return (
        <>
            <Head
                title={
                    mode === 'create'
                        ? 'Add general expense'
                        : 'Edit general expense'
                }
            />
            <LrfPage
                title={
                    mode === 'create'
                        ? 'Add general expense'
                        : 'Edit general expense'
                }
                subtitle="Business expenses not linked to a trip or truck."
                actions={
                    <Link
                        href={links.index}
                        className="lrf-toolbar-back-btn inline-flex items-center gap-1 rounded-md border border-slate-300 bg-white px-2.5 text-slate-700 hover:bg-slate-50"
                    >
                        <ArrowLeft className="h-3.5 w-3.5" />
                        Back
                    </Link>
                }
            >
                <Form
                    id={GENERAL_EXPENSE_FORM_ID}
                    action={action}
                    method={mode === 'create' ? 'post' : 'patch'}
                    className="space-y-3"
                    onSuccess={() => draft.markSubmittedSuccessfully()}
                >
                    {({ errors, processing }) => (
                        <>
                            <LrfSection
                                step={1}
                                title="General expense"
                                description="Date, amount, payment, payee, and remarks."
                                tone="receipt"
                            >
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div className="space-y-2">
                                        <Label htmlFor="expense_date" required>
                                            Expense date
                                        </Label>
                                        <Input
                                            id="expense_date"
                                            name="expense_date"
                                            type="date"
                                            required
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'expense_date',
                                                expense?.expense_date ??
                                                    default_expense_date,
                                            )}
                                        />
                                        <InputError
                                            message={errors.expense_date}
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="amount" required>
                                            Amount
                                        </Label>
                                        <NumericInput
                                            id="amount"
                                            name="amount"
                                            required
                                            min={0.01}
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'amount',
                                                expense?.amount ?? '',
                                            )}
                                        />
                                        <InputError message={errors.amount} />
                                    </div>
                                    <div className="space-y-2">
                                        <Label
                                            htmlFor="payment_mode_id"
                                            required
                                        >
                                            Payment mode
                                        </Label>
                                        <select
                                            id="payment_mode_id"
                                            name="payment_mode_id"
                                            required
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'payment_mode_id',
                                                expense?.payment_mode_id ?? '',
                                            )}
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                        >
                                            <option value="" disabled>
                                                Select payment mode
                                            </option>
                                            {form_options.payment_modes.map(
                                                (modeOption) => (
                                                    <option
                                                        key={modeOption.id}
                                                        value={modeOption.id}
                                                    >
                                                        {modeOption.name}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                        <InputError
                                            message={errors.payment_mode_id}
                                        />
                                    </div>
                                    <SearchableBankCashSelect
                                        id="paid_from_bank_cash_account_id"
                                        name="paid_from_bank_cash_account_id"
                                        label="Bank / cash account"
                                        className="[&_[data-searchable-combobox-label-row]]:min-h-0"
                                        accounts={bankAccounts}
                                        defaultValue={namedFormText(
                                            restored?.fields,
                                            'paid_from_bank_cash_account_id',
                                            expense?.paid_from_bank_cash_account_id ??
                                                '',
                                        )}
                                        required
                                        error={
                                            errors.paid_from_bank_cash_account_id
                                        }
                                        emptyMessage="No bank or cash accounts available."
                                    />
                                    <div className="space-y-2">
                                        <Label htmlFor="paid_to">Paid to</Label>
                                        <Input
                                            id="paid_to"
                                            name="paid_to"
                                            maxLength={20}
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'paid_to',
                                                expense?.paid_to ?? '',
                                            )}
                                        />
                                        <InputError message={errors.paid_to} />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="remarks">Remarks</Label>
                                        <Input
                                            id="remarks"
                                            name="remarks"
                                            maxLength={2000}
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'remarks',
                                                expense?.remarks ?? '',
                                            )}
                                        />
                                        <InputError message={errors.remarks} />
                                    </div>
                                </div>
                            </LrfSection>

                            <div className="flex flex-wrap justify-end gap-2">
                                <CreateFormDraftClearButton
                                    enabled={mode === 'create'}
                                    disabled={processing}
                                    onClear={draft.clearDraftAndReload}
                                />
                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    {mode === 'create'
                                        ? 'Save expense'
                                        : 'Update expense'}
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </LrfPage>
        </>
    );
}
