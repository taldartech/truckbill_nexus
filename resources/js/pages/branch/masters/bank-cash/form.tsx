import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    formText,
    useFormConfirmation,
} from '@/components/form-confirmation/use-form-confirmation';
import InputError from '@/components/input-error';
import {
    BankCashConfirmationDialog,
    type BankCashReview,
} from '@/components/masters/bank-cash-confirmation-dialog';
import {
    LrfPage,
    LrfSection,
} from '@/pages/branch/lorry-receipts/lr-form-sections';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { maskAccountNumber } from '@/lib/account-number-mask';
import {
    CREATE_FORM_KEYS,
    namedFormChecked,
    namedFormText,
    snapshotNamedForm,
    type NamedFormFields,
} from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';

const BANK_CASH_FORM_ID = 'bank-cash-account-form';

type Account = {
    id: string;
    name: string;
    account_kind: string;
    bank_name: string | null;
    account_number_masked: string | null;
    ifsc: string | null;
    account_holder_name: string | null;
    is_active: boolean;
};

type Props = {
    company: { id: string; name: string; status: string };
    branch: { id: string; name: string; status: string };
    mode: 'create' | 'edit';
    account: Account | null;
    links: {
        hub: string;
        dashboard: string;
        index: string;
        store?: string;
        update?: string;
        show?: string;
    };
};

type BankCashCreateDraft = {
    fields: NamedFormFields;
    kind: string;
};

export default function BankCashForm({ mode, account, links }: Props) {
    const restored = useRestoredCreateFormDraft<BankCashCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.bankCash,
    );
    const [kind, setKind] = useState(
        restored?.kind ?? account?.account_kind ?? 'bank',
    );
    const action = mode === 'create' ? links.store! : links.update!;
    const [review, setReview] = useState<BankCashReview & { remark: string }>({
        kind: 'bank',
        name: '',
        bankName: '',
        accountHolder: '',
        accountNumber: '',
        ifsc: '',
        isActive: true,
        remark: '',
    });
    const confirmation = useFormConfirmation(BANK_CASH_FORM_ID, (data) =>
        setReview({
            kind: (account?.account_kind ?? kind) === 'cash' ? 'cash' : 'bank',
            name: formText(data, 'name'),
            bankName: formText(data, 'bank_name'),
            accountHolder: formText(data, 'account_holder_name'),
            accountNumber: formText(data, 'account_number'),
            ifsc: formText(data, 'ifsc'),
            isActive: data.get('is_active') === '1',
            remark: formText(data, 'remark'),
        }),
    );
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.bankCash,
        formId: BANK_CASH_FORM_ID,
        watch: { kind },
        getSnapshot: () =>
            ({
                fields: snapshotNamedForm(BANK_CASH_FORM_ID),
                kind,
            }) satisfies BankCashCreateDraft,
    });

    const changes: ChangeReview[] =
        mode === 'edit' && account
            ? diffScalarFields(
                  {
                      name: account.name,
                      bank_name: account.bank_name ?? '',
                      account_number: account.account_number_masked ?? '',
                      ifsc: account.ifsc ?? '',
                      account_holder_name: account.account_holder_name ?? '',
                      is_active: account.is_active,
                  },
                  {
                      name: review.name,
                      bank_name: review.kind === 'bank' ? review.bankName : '',
                      account_number:
                          review.accountNumber === ''
                              ? (account.account_number_masked ?? '')
                              : maskAccountNumber(review.accountNumber),
                      ifsc: review.ifsc.toUpperCase(),
                      account_holder_name: review.accountHolder,
                      is_active: review.isActive ?? true,
                  },
                  [
                      { key: 'name', label: 'Account Name' },
                      { key: 'bank_name', label: 'Bank Name' },
                      { key: 'account_number', label: 'Account Number' },
                      {
                          key: 'ifsc',
                          label: 'IFSC',
                          format: (value) =>
                              typeof value === 'string'
                                  ? value.trim().toUpperCase()
                                  : '',
                      },
                      { key: 'account_holder_name', label: 'Account Holder' },
                      {
                          key: 'is_active',
                          label: 'Status',
                          format: (value) => (value ? 'Active' : 'Inactive'),
                      },
                  ],
              )
            : [];

    return (
        <>
            <Head
                title={
                    mode === 'create'
                        ? 'Create account'
                        : `Edit ${account?.name}`
                }
            />
            <LrfPage
                title={
                    mode === 'create'
                        ? 'Create account'
                        : `Edit ${account?.name}`
                }
                subtitle="Branch bank and cash accounts for settlements."
                backHref={links.index}
                backLabel="Bank / cash"
            >
                <Form
                    {...confirmation.formProps}
                    action={action}
                    method={mode === 'create' ? 'post' : 'patch'}
                    className="space-y-3"
                    onSuccess={() => {
                        draft.markSubmittedSuccessfully();
                        confirmation.formProps.onSuccess();
                    }}
                >
                    {({ errors, processing }) => (
                        <>
                            <LrfSection
                                step={1}
                                title="Account details"
                                description="Kind, name, and banking fields."
                                tone="receipt"
                            >
                                <div className="grid gap-3 md:grid-cols-2">
                                    {mode === 'create' ? (
                                        <div className="space-y-2">
                                            <Label
                                                htmlFor="account_kind"
                                                required
                                            >
                                                Kind
                                            </Label>
                                            <select
                                                id="account_kind"
                                                name="account_kind"
                                                required
                                                value={kind}
                                                onChange={(e) =>
                                                    setKind(e.target.value)
                                                }
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                            >
                                                <option value="bank">
                                                    Bank
                                                </option>
                                                <option value="cash">
                                                    Cash
                                                </option>
                                            </select>
                                        </div>
                                    ) : null}
                                    <div className="space-y-2">
                                        <Label htmlFor="name" required>
                                            Name
                                        </Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            required
                                            defaultValue={namedFormText(
                                                restored?.fields,
                                                'name',
                                                account?.name ?? '',
                                            )}
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    {kind === 'bank' ||
                                    account?.account_kind === 'bank' ? (
                                        <>
                                            <div className="space-y-2">
                                                <Label htmlFor="bank_name">
                                                    Bank name
                                                </Label>
                                                <Input
                                                    id="bank_name"
                                                    name="bank_name"
                                                    defaultValue={namedFormText(
                                                        restored?.fields,
                                                        'bank_name',
                                                        account?.bank_name ??
                                                            '',
                                                    )}
                                                />
                                            </div>
                                            <div className="space-y-2">
                                                <Label
                                                    htmlFor="account_number"
                                                    required={
                                                        mode === 'create' &&
                                                        kind === 'bank'
                                                    }
                                                >
                                                    {mode === 'edit'
                                                        ? 'Account number (leave blank to keep)'
                                                        : 'Account number'}
                                                </Label>
                                                <Input
                                                    id="account_number"
                                                    name="account_number"
                                                    required={
                                                        mode === 'create' &&
                                                        kind === 'bank'
                                                    }
                                                    placeholder={
                                                        account?.account_number_masked ??
                                                        ''
                                                    }
                                                    autoComplete="off"
                                                    defaultValue={namedFormText(
                                                        restored?.fields,
                                                        'account_number',
                                                    )}
                                                />
                                                <InputError
                                                    message={
                                                        errors.account_number
                                                    }
                                                />
                                                {mode === 'edit' &&
                                                account?.account_number_masked ? (
                                                    <p className="text-xs text-muted-foreground">
                                                        Current masked:{' '}
                                                        {
                                                            account.account_number_masked
                                                        }
                                                    </p>
                                                ) : null}
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="ifsc">
                                                    IFSC
                                                </Label>
                                                <Input
                                                    id="ifsc"
                                                    name="ifsc"
                                                    defaultValue={namedFormText(
                                                        restored?.fields,
                                                        'ifsc',
                                                        account?.ifsc ?? '',
                                                    )}
                                                />
                                            </div>
                                            <div className="space-y-2">
                                                <Label htmlFor="account_holder_name">
                                                    Account holder
                                                </Label>
                                                <Input
                                                    id="account_holder_name"
                                                    name="account_holder_name"
                                                    defaultValue={namedFormText(
                                                        restored?.fields,
                                                        'account_holder_name',
                                                        account?.account_holder_name ??
                                                            '',
                                                    )}
                                                />
                                            </div>
                                        </>
                                    ) : null}
                                    <label className="flex items-center gap-2 text-sm md:col-span-2">
                                        <input
                                            type="checkbox"
                                            name="is_active"
                                            value="1"
                                            defaultChecked={namedFormChecked(
                                                restored?.fields,
                                                'is_active',
                                                account?.is_active ?? true,
                                            )}
                                        />{' '}
                                        Active
                                    </label>
                                </div>
                            </LrfSection>
                            <LrfSection
                                step={2}
                                title={mode === 'edit' ? 'Remark' : 'Save'}
                                description={
                                    mode === 'edit'
                                        ? 'Audit remark required when editing this account.'
                                        : undefined
                                }
                                tone="optional"
                            >
                                <div className="space-y-3">
                                    {mode === 'edit' ? (
                                        <div className="space-y-2">
                                            <Label htmlFor="remark" required>
                                                Remark
                                            </Label>
                                            <Input
                                                id="remark"
                                                name="remark"
                                                required
                                            />
                                            <InputError
                                                message={errors.remark}
                                            />
                                        </div>
                                    ) : null}
                                    <div className="flex gap-3">
                                        <CreateFormDraftClearButton
                                            enabled={mode === 'create'}
                                            disabled={processing}
                                            onClear={draft.clearDraftAndReload}
                                        />
                                        <Button
                                            type="submit"
                                            variant="primary"
                                            disabled={processing}
                                        >
                                            {processing ? 'Saving…' : 'Save'}
                                        </Button>
                                        <Button asChild variant="outline">
                                            <Link
                                                href={links.show ?? links.index}
                                            >
                                                Cancel
                                            </Link>
                                        </Button>
                                    </div>
                                </div>
                            </LrfSection>
                            <BankCashConfirmationDialog
                                open={confirmation.open}
                                onOpenChange={confirmation.setOpen}
                                account={review}
                                edit={
                                    mode === 'edit'
                                        ? { changes, remark: review.remark }
                                        : undefined
                                }
                                description={
                                    mode === 'edit'
                                        ? 'Review the changed fields before updating this account.'
                                        : 'Review the account before saving. Back to Edit keeps every entered value.'
                                }
                                processing={processing}
                                errors={confirmation.errors}
                                onConfirm={confirmation.confirm}
                            />
                        </>
                    )}
                </Form>
            </LrfPage>
        </>
    );
}
