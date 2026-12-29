import { router } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { NumericInput } from '@/components/numeric-input';
import { SearchableBankCashSelect } from '@/components/searchable-bank-cash-select';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { TOLL_SELECT_CLASS } from '@/components/ulip/fastag-details';
import { formatAmount } from '@/lib/display-format';
import { expenses as recordExpenses } from '@/routes/branch/trips/tolls';

type Option = { id: string; name: string };

export type TollPaymentOptions = {
    payment_modes: Option[];
    bank_cash_accounts: Option[];
    vendors?: Option[];
};

export type LinkableTollExpense = {
    id: string;
    amount: string;
    label: string;
};

export type TollExpenseCrossing = {
    id: string;
    crossed_at: string;
    toll_plaza_name: string;
    estimated_charge: string | null;
};

export function TollExpenseDialog({
    tripId,
    crossings,
    category,
    linkable,
    options,
    onClose,
}: {
    tripId: string;
    crossings: TollExpenseCrossing[];
    category: string | null;
    linkable: LinkableTollExpense[];
    options: TollPaymentOptions;
    onClose: () => void;
}) {
    const [items, setItems] = useState(() =>
        crossings.map((crossing) => ({
            transaction_id: crossing.id,
            amount: crossing.estimated_charge ?? '',
            expense_id: '',
        })),
    );
    const [paymentMode, setPaymentMode] = useState('');
    const [account, setAccount] = useState('');
    const [vendor, setVendor] = useState('');
    const [credit, setCredit] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string>();

    const update = (index: number, patch: Partial<(typeof items)[number]>) =>
        setItems((current) =>
            current.map((item, position) =>
                position === index ? { ...item, ...patch } : item,
            ),
        );

    const createsExpense = items.some((item) => item.expense_id === '');
    const used = new Set(items.map((item) => item.expense_id));

    const save = () => {
        router.post(
            recordExpenses.url(tripId),
            {
                items: items.map((item) => ({
                    transaction_id: item.transaction_id,
                    expense_id: item.expense_id || null,
                    amount: item.expense_id ? null : item.amount,
                })),
                payment_mode_id: credit ? null : paymentMode || null,
                paid_from_bank_cash_account_id: credit ? null : account || null,
                vendor_party_id: vendor || null,
                is_credit_payable: credit,
            },
            {
                preserveScroll: true,
                onStart: () => {
                    setSaving(true);
                    setError(undefined);
                },
                onFinish: () => setSaving(false),
                onSuccess: onClose,
                onError: (errors) => setError(Object.values(errors)[0]),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Record Toll Expense</DialogTitle>
                    <DialogDescription>
                        Confirm the actual amount for each crossing
                        {category ? ` under ${category}` : ''}. Suggested
                        amounts are estimates from the published tariff.
                    </DialogDescription>
                </DialogHeader>
                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save();
                    }}
                >
                    {category === null ? (
                        <p className="text-sm text-amber-700">
                            Add an active Toll / FASTag expense category to
                            record new toll expenses.
                        </p>
                    ) : null}
                    <ul className="divide-y divide-border rounded-md border border-border">
                        {crossings.map((crossing, index) => {
                            const item = items[index];
                            const linked = linkable.find(
                                (expense) => expense.id === item.expense_id,
                            );

                            return (
                                <li
                                    key={crossing.id}
                                    className="grid gap-2 p-3 sm:grid-cols-[1fr_10rem]"
                                >
                                    <div className="text-sm">
                                        <p className="font-medium">
                                            {crossing.toll_plaza_name}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {crossing.crossed_at}
                                            {crossing.estimated_charge
                                                ? ` · Estimated ${formatAmount(crossing.estimated_charge)}`
                                                : ''}
                                        </p>
                                    </div>
                                    {linked ? (
                                        <p className="self-center text-sm font-semibold">
                                            {formatAmount(linked.amount)}
                                        </p>
                                    ) : (
                                        <NumericInput
                                            aria-label={`Actual amount for ${crossing.toll_plaza_name}`}
                                            decimals={2}
                                            min={0.01}
                                            required
                                            placeholder="Actual amount"
                                            value={item.amount}
                                            onChange={(amount) =>
                                                update(index, { amount })
                                            }
                                        />
                                    )}
                                    {linkable.length > 0 ? (
                                        <select
                                            aria-label={`Link existing expense for ${crossing.toll_plaza_name}`}
                                            className={`${TOLL_SELECT_CLASS} sm:col-span-2`}
                                            value={item.expense_id}
                                            onChange={(event) =>
                                                update(index, {
                                                    expense_id:
                                                        event.target.value,
                                                })
                                            }
                                        >
                                            <option value="">
                                                Record a new expense
                                            </option>
                                            {linkable
                                                .filter(
                                                    (expense) =>
                                                        expense.id ===
                                                            item.expense_id ||
                                                        !used.has(expense.id),
                                                )
                                                .map((expense) => (
                                                    <option
                                                        key={expense.id}
                                                        value={expense.id}
                                                    >
                                                        Link existing:{' '}
                                                        {formatAmount(
                                                            expense.amount,
                                                        )}{' '}
                                                        · {expense.label}
                                                    </option>
                                                ))}
                                        </select>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ul>
                    {createsExpense ? (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="flex items-center gap-2 text-sm sm:col-span-2">
                                <input
                                    type="checkbox"
                                    checked={credit}
                                    onChange={(event) =>
                                        setCredit(event.target.checked)
                                    }
                                />
                                Credit payable to vendor
                            </label>
                            {credit ? null : (
                                <>
                                    <div className="space-y-1">
                                        <Label htmlFor="toll_payment_mode">
                                            Payment mode
                                        </Label>
                                        <select
                                            id="toll_payment_mode"
                                            className={TOLL_SELECT_CLASS}
                                            value={paymentMode}
                                            onChange={(event) =>
                                                setPaymentMode(
                                                    event.target.value,
                                                )
                                            }
                                        >
                                            <option value="">Optional</option>
                                            {options.payment_modes.map(
                                                (mode) => (
                                                    <option
                                                        key={mode.id}
                                                        value={mode.id}
                                                    >
                                                        {mode.name}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                    </div>
                                    <SearchableBankCashSelect
                                        id="toll_paid_from"
                                        name="toll_paid_from"
                                        label="Bank / cash account"
                                        accounts={options.bank_cash_accounts}
                                        value={account}
                                        onValueChange={setAccount}
                                        emptyMessage="No accounts available."
                                    />
                                </>
                            )}
                            <SearchablePartySelect
                                id="toll_vendor"
                                name="toll_vendor"
                                label="Vendor"
                                options={
                                    (options.vendors ?? []) as PartyOption[]
                                }
                                roles={['pump_vendor', 'general_vendor']}
                                required={credit}
                                value={vendor}
                                onValueChange={setVendor}
                                emptyMessage="No vendors available."
                            />
                        </div>
                    ) : null}
                    <InputError message={error} />
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                saving || (createsExpense && category === null)
                            }
                        >
                            {saving
                                ? 'Saving…'
                                : items.length === 1
                                  ? 'Record expense'
                                  : `Record ${items.length} expenses`}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
