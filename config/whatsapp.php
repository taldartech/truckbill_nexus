<?php

declare(strict_types=1);

/**
 * Meta WhatsApp Business Cloud API configuration.
 *
 * Read through App\Domains\WhatsApp\WhatsAppFeatureAvailability and WhatsAppAccountResolver.
 * Credentials stay on the server and are never shared with the frontend.
 */
return [
    /**
     * Master switch. When false every WhatsApp screen, action, send and webhook is unavailable.
     */
    'enabled' => (bool) env('WHATSAPP_ENABLED', false),

    /**
     * Documents sent to a transport company's own customers from the TruckBill number.
     * Keep off until Meta confirms this use of a shared sender. See docs/WHATSAPP_INTEGRATION.md.
     */
    'customer_messages_enabled' => (bool) env('WHATSAPP_CUSTOMER_MESSAGES_ENABLED', false),

    'graph_version' => env('WHATSAPP_GRAPH_VERSION') ?: 'v27.0',
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),

    /*
    | Fixed technical defaults — not operator-configurable.
    */
    'graph_host' => 'https://graph.facebook.com',
    'connect_timeout' => 5,
    'request_timeout' => 20,
    'media_timeout' => 30,
];
