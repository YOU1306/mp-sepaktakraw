@component('mail::message')
# Registration Not Approved

Dear {{ $application->applicant_name }},

We regret to inform you that your **{{ $application->type === \App\Models\RegistrationApplication::TYPE_FEDERATION ? 'Association' : ucfirst($application->type) }}** registration (Ref: **{{ $application->reference_no }}**) could not be approved at this time.

@if ($reason)
**Reason:** {{ $reason }}
@endif

@if (in_array($application->payment?->status, [\App\Models\Payment::STATUS_REFUND_PENDING, \App\Models\Payment::STATUS_REFUNDED], true))
The full registration payment has been refunded to the original payment method. Banks may take 5–10 working days to reflect it.
@elseif ($application->payment?->status === \App\Models\Payment::STATUS_REFUND_FAILED)
We could not initiate the automatic refund. The association accounts team has a recorded failure to resolve; please contact support if you do not receive an update.
@endif

Please review the details and **submit a new registration request**. We will be happy to review it again.

@component('mail::button', ['url' => route('register')])
Start a new registration
@endcomponent

Thanks,
{{ config('app.name') }}
@endcomponent
