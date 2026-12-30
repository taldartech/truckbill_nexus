import { Head, useForm } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { WhatsAppHistoryTable } from '@/components/communications/whatsapp-history-table';
import type { WhatsAppMessagePage } from '@/components/communications/whatsapp-history-table';
import InputError from '@/components/input-error';
import { OwnerPageHeader } from '@/components/owner/owner-page-header';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { update } from '@/routes/owner/whatsapp';

type MessageOption = {
    value: string;
    label: string;
    for_customers: boolean;
    can_be_automatic: boolean;
    template_ready: boolean;
};

type Props = {
    company: { id: string; name: string };
    canEdit: boolean;
    customerMessagesAvailable: boolean;
    settings: {
        alerts_enabled: boolean;
        alert_phone: string | null;
        alert_consent: boolean;
        customer_messages_enabled: boolean;
        enabled_purposes: string[];
        automatic_purposes: string[];
        authorized_user_ids: number[];
    };
    suggestedPhone: string | null;
    messages: MessageOption[];
    members: Array<{ id: number; name: string }>;
    usage: {
        month: string;
        requested: number;
        delivered: number;
        failed: number;
    };
    history: WhatsAppMessagePage;
};

function toggled<T>(values: T[], value: T, on: boolean): T[] {
    return on
        ? [...values.filter((entry) => entry !== value), value]
        : values.filter((entry) => entry !== value);
}

export default function OwnerWhatsApp({
    company,
    canEdit,
    customerMessagesAvailable,
    settings,
    suggestedPhone,
    messages,
    members,
    usage,
    history,
}: Props) {
    const form = useForm({
        ...settings,
        alert_phone: settings.alert_phone ?? suggestedPhone ?? '',
        customer_messages_confirmed: settings.customer_messages_enabled,
    });
    const alerts = messages.filter((message) => !message.for_customers);
    const customerMessages = messages.filter(
        (message) => message.for_customers,
    );

    const setAutomatic = (value: string, on: boolean) =>
        form.setData(
            'automatic_purposes',
            toggled(form.data.automatic_purposes, value, on),
        );

    return (
        <OwnerPageHeader title="WhatsApp">
            <Head title={`WhatsApp · ${company.name}`} />
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    form.submit(update(company.id), { preserveScroll: true });
                }}
            >
                <fieldset disabled={!canEdit} className="space-y-4">
                    <Section
                        title="Alerts from TruckBill"
                        description="Sent to one number for your company, alongside in-app and email."
                    >
                        <Option
                            id="alerts-enabled"
                            label="Send alerts on WhatsApp"
                            checked={form.data.alerts_enabled}
                            onChange={(on) =>
                                form.setData('alerts_enabled', on)
                            }
                        />
                        {form.data.alerts_enabled && (
                            <>
                                <div className="grid max-w-sm gap-1.5">
                                    <Label htmlFor="alert-phone">
                                        WhatsApp number
                                    </Label>
                                    <Input
                                        id="alert-phone"
                                        type="tel"
                                        value={form.data.alert_phone}
                                        onChange={(event) =>
                                            form.setData((data) => ({
                                                ...data,
                                                alert_phone: event.target.value,
                                                alert_consent: false,
                                            }))
                                        }
                                    />
                                    <InputError
                                        message={form.errors.alert_phone}
                                    />
                                </div>
                                <div>
                                    <Option
                                        id="alert-consent"
                                        label="The person using this number agrees to receive WhatsApp messages from TruckBill. They can reply STOP at any time."
                                        checked={form.data.alert_consent}
                                        onChange={(on) =>
                                            form.setData('alert_consent', on)
                                        }
                                    />
                                    <InputError
                                        message={form.errors.alert_consent}
                                    />
                                </div>
                                <ul className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                                    {alerts.map((message) => (
                                        <li key={message.value}>
                                            <Option
                                                id={`auto-${message.value}`}
                                                label={message.label}
                                                note={templateNote(message)}
                                                checked={form.data.automatic_purposes.includes(
                                                    message.value,
                                                )}
                                                onChange={(on) =>
                                                    setAutomatic(
                                                        message.value,
                                                        on,
                                                    )
                                                }
                                            />
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </Section>

                    {customerMessagesAvailable && (
                        <Section
                            title="Messages to your customers and partners"
                            description={`Sent from the TruckBill number and naming ${company.name}.`}
                        >
                            <Option
                                id="customer-messages-enabled"
                                label="Allow WhatsApp messages to customers and partners"
                                checked={form.data.customer_messages_enabled}
                                onChange={(on) =>
                                    form.setData(
                                        'customer_messages_enabled',
                                        on,
                                    )
                                }
                            />
                            {form.data.customer_messages_enabled && (
                                <>
                                    {!settings.customer_messages_enabled && (
                                        <div>
                                            <Option
                                                id="customer-messages-confirmed"
                                                label={`I authorize TruckBill to send these messages for ${company.name}, and we will only message people who agreed to it.`}
                                                checked={
                                                    form.data
                                                        .customer_messages_confirmed
                                                }
                                                onChange={(on) =>
                                                    form.setData(
                                                        'customer_messages_confirmed',
                                                        on,
                                                    )
                                                }
                                            />
                                            <InputError
                                                message={
                                                    form.errors
                                                        .customer_messages_confirmed
                                                }
                                            />
                                        </div>
                                    )}
                                    <h3 className="text-sm font-medium">
                                        Available messages
                                    </h3>
                                    <ul className="divide-y rounded-lg border">
                                        {customerMessages.map((message) => {
                                            const enabled =
                                                form.data.enabled_purposes.includes(
                                                    message.value,
                                                );

                                            return (
                                                <li
                                                    key={message.value}
                                                    className="flex flex-wrap items-start justify-between gap-x-6 gap-y-2 px-3 py-2.5"
                                                >
                                                    <Option
                                                        id={`use-${message.value}`}
                                                        label={message.label}
                                                        note={templateNote(
                                                            message,
                                                        )}
                                                        checked={enabled}
                                                        onChange={(on) =>
                                                            form.setData(
                                                                (data) => ({
                                                                    ...data,
                                                                    enabled_purposes:
                                                                        toggled(
                                                                            data.enabled_purposes,
                                                                            message.value,
                                                                            on,
                                                                        ),
                                                                    automatic_purposes:
                                                                        on
                                                                            ? data.automatic_purposes
                                                                            : toggled(
                                                                                  data.automatic_purposes,
                                                                                  message.value,
                                                                                  false,
                                                                              ),
                                                                }),
                                                            )
                                                        }
                                                    />
                                                    {message.can_be_automatic && (
                                                        <Option
                                                            id={`auto-${message.value}`}
                                                            label="Send automatically"
                                                            disabled={!enabled}
                                                            checked={form.data.automatic_purposes.includes(
                                                                message.value,
                                                            )}
                                                            onChange={(on) =>
                                                                setAutomatic(
                                                                    message.value,
                                                                    on,
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </li>
                                            );
                                        })}
                                    </ul>
                                    <h3 className="text-sm font-medium">
                                        Who can send
                                    </h3>
                                    <p className="text-xs text-muted-foreground">
                                        You can always send. Others also need
                                        the Send WhatsApp Messages permission in
                                        their role.
                                    </p>
                                    {members.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            No other team members yet.
                                        </p>
                                    ) : (
                                        <ul className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                                            {members.map((member) => (
                                                <li key={member.id}>
                                                    <Option
                                                        id={`member-${member.id}`}
                                                        label={member.name}
                                                        checked={form.data.authorized_user_ids.includes(
                                                            member.id,
                                                        )}
                                                        onChange={(on) =>
                                                            form.setData(
                                                                'authorized_user_ids',
                                                                toggled(
                                                                    form.data
                                                                        .authorized_user_ids,
                                                                    member.id,
                                                                    on,
                                                                ),
                                                            )
                                                        }
                                                    />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </>
                            )}
                        </Section>
                    )}

                    {canEdit && (
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? 'Saving…' : 'Save'}
                        </Button>
                    )}
                </fieldset>
            </form>

            <section className="space-y-3">
                <div>
                    <h2 className="text-base font-semibold">History</h2>
                    <p className="text-sm text-muted-foreground">
                        {usage.month}: {usage.requested} requested,{' '}
                        {usage.delivered} delivered, {usage.failed} failed
                    </p>
                </div>
                <WhatsAppHistoryTable messages={history} />
            </section>
        </OwnerPageHeader>
    );
}

function templateNote(message: MessageOption): string | undefined {
    return message.template_ready
        ? undefined
        : 'Not available yet. TruckBill is waiting for an approved template.';
}

function Section({
    title,
    description,
    children,
}: {
    title: string;
    description: string;
    children: ReactNode;
}) {
    return (
        <section className="space-y-4 rounded-xl border bg-card p-4">
            <div>
                <h2 className="text-base font-semibold">{title}</h2>
                <p className="text-sm text-muted-foreground">{description}</p>
            </div>
            {children}
        </section>
    );
}

function Option({
    id,
    label,
    note,
    checked,
    disabled = false,
    onChange,
}: {
    id: string;
    label: string;
    note?: string;
    checked: boolean;
    disabled?: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <div className="flex items-start gap-2">
            <Checkbox
                id={id}
                className="mt-0.5"
                checked={checked}
                disabled={disabled}
                aria-describedby={note ? `${id}-note` : undefined}
                onCheckedChange={(value) => onChange(value === true)}
            />
            <div>
                <Label htmlFor={id} className="leading-5 font-normal">
                    {label}
                </Label>
                {note && (
                    <p
                        id={`${id}-note`}
                        className="text-xs text-muted-foreground"
                    >
                        {note}
                    </p>
                )}
            </div>
        </div>
    );
}
