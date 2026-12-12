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

    'razorpay' => [
        'key' => env('RAZORPAY_KEY'),
        'secret' => env('RAZORPAY_SECRET'),
        // Used to verify X-Razorpay-Signature on /webhooks/payment (raw body HMAC).
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

    'payment_receipt' => [
        'legal_name' => env('PAYMENT_RECEIPT_LEGAL_NAME', env('APP_NAME')),
        'address' => env('PAYMENT_RECEIPT_ADDRESS'),
        'support_email' => env('PAYMENT_RECEIPT_SUPPORT_EMAIL', env('MAIL_FROM_ADDRESS')),
        'support_phone' => env('PAYMENT_RECEIPT_SUPPORT_PHONE'),
        'pan' => env('PAYMENT_RECEIPT_PAN'),
        'gstin' => env('PAYMENT_RECEIPT_GSTIN'),
    ],

    'msg91' => [
        'otp_enabled' => (bool) env('PHONE_OTP_ENABLED', false),
        'auth_key' => env('MSG91_AUTH_KEY'),
        'sender_id' => env('MSG91_SENDER_ID', 'MPSTKW'),

        /*
        |----------------------------------------------------------------------
        | DLT-approved MSG91 Flow template IDs — one per SMS message type.
        |----------------------------------------------------------------------
        |
        | Indian DLT regulation requires every transactional SMS to match an
        | approved template. Register each template (with a single content
        | placeholder) on your DLT portal + MSG91 dashboard, then put the
        | template IDs here. The full message text is sent as the template's
        | first variable ("1"). Until an ID is set, that message type falls
        | back to free text, which DLT-locked accounts will reject.
        */

        'templates' => [
            'otp' => env('MSG91_TEMPLATE_OTP'),
            'approved' => env('MSG91_TEMPLATE_APPROVED'),
            'rejected' => env('MSG91_TEMPLATE_REJECTED'),
            'membership_expiry' => env('MSG91_TEMPLATE_MEMBERSHIP_EXPIRY'),
        ],
        'template_variables' => [
            'otp' => env('MSG91_VARIABLE_OTP', 'OTP'),
            'approved' => env('MSG91_VARIABLE_APPROVED', 'MESSAGE'),
            'rejected' => env('MSG91_VARIABLE_REJECTED', 'MESSAGE'),
            'membership_expiry' => env('MSG91_VARIABLE_MEMBERSHIP_EXPIRY', 'MESSAGE'),
        ],
    ],

    'aadhaar' => [
        // "fake" is accepted only in local/testing. Production fails closed
        // until an authorized AUA/KUA provider adapter is configured.
        'auth_driver' => env('AADHAAR_AUTH_DRIVER', 'fake'),
        // Legacy Offline e-KYC XML verifier.
        'certificate_path' => env('AADHAAR_UIDAI_CERT_PATH', storage_path('app/uidai/uidai_offline_kyc_cert.pem')),
        // Comma-separated UIDAI Offline e-KYC certificates. Keep historical
        // certificates when old printed Secure QR documents must remain valid.
        'offline_certificates' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'AADHAAR_OFFLINE_CERTIFICATES',
                resource_path('certificates/uidai_offline_publickey_2026.cer'),
            )),
        ))),
        'offline_certificate_fingerprints' => array_values(array_filter(array_map(
            static fn (string $fingerprint): string => mb_strtoupper(str_replace(':', '', trim($fingerprint))),
            explode(',', (string) env(
                'AADHAAR_OFFLINE_CERTIFICATE_FINGERPRINTS',
                'E0304B9E61EE3640ECDDAE2DB4B617F2E2678F57DBC2826C2F86AC5C04F277DF',
            )),
        ))),
        // Printed Aadhaar documents do not expire by default. Set a number only
        // when policy explicitly requires rejecting older QR issue dates.
        'secure_qr_max_age_days' => env('AADHAAR_SECURE_QR_MAX_AGE_DAYS'),
    ],

];
