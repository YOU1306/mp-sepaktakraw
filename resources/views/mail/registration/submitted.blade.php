@component('mail::message')
# Registration Received

Dear {{ $application->applicant_name }},

We have received your **{{ $application->type === \App\Models\RegistrationApplication::TYPE_FEDERATION ? 'Association' : 'Individual' }}** registration.

@component('mail::panel')
**Application reference:** {{ $application->reference_no }}
**Current status:** Under review
@endcomponent

Please keep the reference number for future communication. The Association will review the submitted details and documents.

You will receive another email after a decision is made:

- If approved, it will contain your portal User ID and instructions for securely accessing your account.
- If rejected, it will explain the reason and next steps.

No payment is currently required. We will never ask you to send a password, OTP, Aadhaar QR, or recovery code by email.

@component('mail::button', ['url' => route('home')])
Visit the official portal
@endcomponent

Thanks,
{{ config('app.name') }}
@endcomponent
