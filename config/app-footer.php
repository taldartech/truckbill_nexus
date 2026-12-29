<?php

declare(strict_types=1);

$website = rtrim((string) env('MAIL_BRAND_WEBSITE', env('WEBSITE_URL', 'https://www.truckbill.in')), '/');
$supportEmail = (string) env('MAIL_BRAND_SUPPORT_EMAIL', env('SUPPORT_EMAIL', 'support@truckbill.in'));

return [

    /*
    |--------------------------------------------------------------------------
    | Shared application footer
    |--------------------------------------------------------------------------
    |
    | Single source for branding, policy links, Help & Support navigation,
    | Contact Us details, copyright and version. Layouts read this through
    | AppFooterPresenter.
    |
    */

    'product_name' => 'TruckBill',

    'company_name' => env('APP_COMPANY_NAME', 'Fleetezee Private Limited'),

    'company_url' => env('APP_COMPANY_URL', 'https://fleetezee.com/'),

    'privacy_url' => env(
        'APP_FOOTER_PRIVACY_URL',
        $website.'/policies/privacy-policy.html',
    ),

    'terms_url' => env(
        'APP_FOOTER_TERMS_URL',
        $website.'/policies/terms-and-conditions.html',
    ),

    'contact' => [
        'subtitle' => 'TruckBill Technical & Operational Assistance',
        'intro' => 'Need assistance with billing, lorry receipts (LR), GST compliance, or fleet operations? Contact our support team:',
        'email' => $supportEmail,
        'email_subject' => 'TruckBill Support Inquiry',
        'primary_phone' => env('APP_FOOTER_PRIMARY_PHONE', '+91 97844 51256'),
        'secondary_phone' => env('APP_FOOTER_SECONDARY_PHONE', '+91 97849 46004'),
        'working_hours' => env('APP_FOOTER_WORKING_HOURS', 'Mon – Sat: 10:00 AM – 7:00 PM IST'),
    ],

];
