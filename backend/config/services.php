<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // Text messages (OTP, password links). log (development) and array (tests)
    // are refused outside local and testing; there it must be a real gateway
    // (msg91). Drivers are listed in config/integrations.php.
    'sms' => [
        'driver' => env('SMS_DRIVER'),

        // MSG91 (India). Every message goes out under the DLT sender id
        // (header) with the DLT template id of its type; see
        // docs/report/how-to/third-party-keys.md.
        'msg91' => [
            'auth_key' => env('MSG91_AUTH_KEY'),
            'sender_id' => env('MSG91_SENDER_ID'),
            'base_url' => env('MSG91_BASE_URL', 'https://api.msg91.com'),
            // 4 = transactional (OTPs and account messages).
            'route' => env('MSG91_ROUTE', '4'),
            'country' => env('MSG91_COUNTRY', '91'),
            'timeout' => 10,
            // One DLT template id per message type (App\Support\Sms\SmsSender::TYPES).
            'templates' => [
                'parent_otp' => env('MSG91_TEMPLATE_PARENT_OTP'),
                'activation_otp' => env('MSG91_TEMPLATE_ACTIVATION_OTP'),
                'password_set_link' => env('MSG91_TEMPLATE_PASSWORD_SET_LINK'),
                'password_reset_link' => env('MSG91_TEMPLATE_PASSWORD_RESET_LINK'),
                'password_changed' => env('MSG91_TEMPLATE_PASSWORD_CHANGED'),
                'chief_recovery_otp' => env('MSG91_TEMPLATE_CHIEF_RECOVERY_OTP'),
                'integration_test' => env('MSG91_TEMPLATE_INTEGRATION_TEST'),
            ],
        ],
    ],

];
