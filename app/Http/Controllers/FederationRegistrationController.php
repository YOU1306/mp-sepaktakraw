<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesOfficeBearers;
use App\Mail\RegistrationSubmittedMail;
use App\Models\District;
use App\Models\Document;
use App\Models\OfficeBearer;
use App\Models\RegistrationApplication;
use App\Models\Setting;
use App\Services\AadhaarSecureQrService;
use App\Services\AuditService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Throwable;

class FederationRegistrationController extends Controller
{
    use HandlesOfficeBearers;

    public function create(): View
    {
        return view('registration.federation', [
            'districts' => District::query()->orderBy('name')->get(),
            'designations' => OfficeBearer::DESIGNATIONS,
            'periods' => Setting::PERIODS,
            'fees' => Setting::feesForType('federation'),
        ]);
    }

    public function store(Request $request, AadhaarSecureQrService $aadhaarService): RedirectResponse
    {
        $paymentsEnabled = (bool) config('payments.enabled');

        $validator = validator($request->all(), array_merge([
            'registration_number' => ['required', 'string', 'max:255'],
            'district_id' => ['required', 'exists:districts,id'],
            'billing_period' => [$paymentsEnabled ? 'required' : 'nullable', 'in:'.implode(',', array_keys(Setting::PERIODS))],
            'acknowledgement' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ], $this->officeBearerRules()), $this->officeBearerMessages());

        $validator->after(function ($v) use ($request, $aadhaarService) {
            $this->validateSecretaryPresent($v, $request->input('office_bearers', []));
            $this->validateSecretaryEmail($v, $request->input('office_bearers', []));
            $this->validateOfficeBearerIdentity(
                $v,
                $request->input('office_bearers', []),
                $aadhaarService,
                $request,
            );
        });

        $validated = $validator->validate();

        $district = District::find($validated['district_id']);
        $bearers = $validated['office_bearers'];
        $billingPeriod = $paymentsEnabled ? $validated['billing_period'] : null;
        $fee = $paymentsEnabled
            ? PaymentService::feeForPeriod('federation', $billingPeriod)
            : 0;

        $application = DB::transaction(function () use ($request, $validated, $district, $bearers, $billingPeriod, $fee, $aadhaarService) {
            $this->consumeSecretaryEmailVerification($bearers);

            $application = RegistrationApplication::create([
                'type' => RegistrationApplication::TYPE_FEDERATION,
                'reference_no' => RegistrationApplication::generateReference(RegistrationApplication::TYPE_FEDERATION),
                'status' => $fee > 0
                    ? RegistrationApplication::STATUS_PENDING_PAYMENT
                    : RegistrationApplication::STATUS_UNDER_REVIEW,
                'applicant_name' => $district->name.' District Association',
                'applicant_email' => $this->secretaryEmail($bearers),
                'applicant_phone' => collect($bearers)->firstWhere('designation', OfficeBearer::DESIGNATION_SECRETARY)['contact'] ?? null,
                'district_id' => $district->id,
                'billing_period' => $billingPeriod,
                'submitted_at' => $fee > 0 ? null : now(),
                'expires_at' => $fee > 0 ? now()->addMinutes(PaymentService::windowMinutes()) : null,
            ]);

            $application->federation()->create([
                'registration_number' => $validated['registration_number'],
                'district_id' => $district->id,
            ]);

            DocumentService::store($application, $request->file('acknowledgement'), Document::KIND_ACKNOWLEDGEMENT);

            $this->persistOfficeBearers($request, $application, $bearers, $aadhaarService);

            if ($fee > 0) {
                PaymentService::createOrder($application, $fee, $billingPeriod);
            }

            AuditService::logModel('submitted', $application, ['fee' => $fee]);

            return $application;
        });

        if ($application->status === RegistrationApplication::STATUS_UNDER_REVIEW) {
            try {
                Mail::to($application->applicant_email)->queue(
                    new RegistrationSubmittedMail($application),
                );
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($fee > 0) {
            return redirect()->route('register.payment', $application->reference_no);
        }

        return redirect()->route('register.federation.success', ['ref' => $application->reference_no]);
    }

    public function success(Request $request): View
    {
        return view('registration.success', [
            'reference' => $request->query('ref'),
            'type' => 'District Association',
        ]);
    }
}
