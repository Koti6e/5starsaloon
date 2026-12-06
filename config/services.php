<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials_path' => env('FIREBASE_CREDENTIALS_PATH'),
        'credentials_json' => env('FIREBASE_CREDENTIALS_JSON'),
        'web_api_key' => env('VITE_FIREBASE_API_KEY'),
        'auth_domain' => env('VITE_FIREBASE_AUTH_DOMAIN'),
        'messaging_sender_id' => env('VITE_FIREBASE_MESSAGING_SENDER_ID'),
        'app_id' => env('VITE_FIREBASE_APP_ID'),
        'vapid_key' => env('VITE_FIREBASE_VAPID_KEY'),
    ],

    'search_console' => [
        'site_url' => env('GOOGLE_SEARCH_CONSOLE_SITE_URL', 'https://5star.sushako.in/'),
        'client_id' => env('GOOGLE_SEARCH_CONSOLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_SEARCH_CONSOLE_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_SEARCH_CONSOLE_REFRESH_TOKEN'),
    ],
'whatsapp' => [
    'billing_provider' => env('WHATSAPP_BILLING_PROVIDER', 'meta'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'api_version' => env('WHATSAPP_API_VERSION', 'v26.0'),
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    'invoice_template' => env('WHATSAPP_INVOICE_TEMPLATE', 'salon_invoice'),
    'invoice_template_language' => env('WHATSAPP_INVOICE_TEMPLATE_LANGUAGE', 'en'),
],
'msg91' => [
    'auth_key' => env('MSG91_AUTH_KEY'),
    // The approved salon sender is fixed; customer recipients are always dynamic.
    'integrated_number' => '918072617168',
    'invoice_template' => env('MSG91_WHATSAPP_INVOICE_TEMPLATE', 'salon_billing_booking'),
    'invoice_template_id' => env('MSG91_WHATSAPP_INVOICE_TEMPLATE_ID'),
    'invoice_language' => env('MSG91_WHATSAPP_INVOICE_LANGUAGE', 'en'),
    'invoice_namespace' => env('MSG91_WHATSAPP_INVOICE_NAMESPACE', '9e4f0796_3b7e_48fb_82a7_fea43b258eac'),
    'invoice_url_prefix' => env('MSG91_WHATSAPP_INVOICE_URL_PREFIX', 'https://5star.sushako.in/invoices/'),
    'invoice_url_button_approved' => filter_var(env('MSG91_WHATSAPP_INVOICE_URL_BUTTON_APPROVED', false), FILTER_VALIDATE_BOOL),
    'invoice_link_lifetime_days' => (int) env('MSG91_INVOICE_LINK_LIFETIME_DAYS', 3650),
    // Keep the account-generated URL configurable until MSG91 confirms the
    // account-specific host; the published OpenAPI currently names control.msg91.com.
    'endpoint' => env('MSG91_WHATSAPP_API_URL', 'https://api.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/'),
    'logs_endpoint' => env('MSG91_WHATSAPP_LOGS_API_URL', 'https://control.msg91.com/api/v5/report/logs/wa'),
],
];
