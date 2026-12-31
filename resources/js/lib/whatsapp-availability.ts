import { usePage } from '@inertiajs/react';

export type ExternalChannel = 'whatsapp' | 'sms' | 'email';

export function useWhatsAppEnabled(): boolean {
    return usePage().props.whatsapp?.enabled === true;
}

/** Channels to offer, without WhatsApp while the integration is switched off. */
export function useExternalChannels(): ExternalChannel[] {
    return useWhatsAppEnabled()
        ? ['whatsapp', 'sms', 'email']
        : ['sms', 'email'];
}
