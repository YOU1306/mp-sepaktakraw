@component('mail::message')
# Registration Approved

Dear {{ $application->applicant_name }},

Your **{{ $application->type === \App\Models\RegistrationApplication::TYPE_FEDERATION ? 'Association' : ucfirst($application->type) }}** registration (Ref: **{{ $application->reference_no }}**) has been **approved** by the Madhya Pradesh Sepaktakraw Association.

Your portal account has been created:

@component('mail::panel')
**User ID:** {{ $userId }}
@endcomponent

For your security, no password is sent by email. Use the one-time link below to choose your password. The link expires in {{ config('auth.passwords.users.expire') }} minutes and cannot be reused after a successful password setup.

@component('mail::button', ['url' => $accountSetupUrl])
Set up my password
@endcomponent

If the link expires, use **Forgot password** on the official login page with this registered email address.

Never share your password, OTP, Aadhaar QR, two-factor code or recovery codes by email or phone.

Thanks,
{{ config('app.name') }}
@endcomponent
