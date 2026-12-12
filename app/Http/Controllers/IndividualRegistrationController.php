<?php

namespace App\Http\Controllers;

use App\Mail\RegistrationSubmittedMail;
use App\Models\District;
use App\Models\Document;
use App\Models\Player;
use App\Models\RegistrationApplication;
use App\Models\Setting;
use App\Models\VerificationCode;
use App\Services\AadhaarNumberService;
use App\Services\AadhaarSecureQrService;
use App\Services\AuditService;
use App\Services\DocumentService;
use App\Services\OtpService;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class IndividualRegistrationController extends Controller
{
    public function create(): View
    {
        return view('registration.individual', [
            'categories' => Player::CATEGORIES,
            'sexes' => Player::SEXES,
            'memberRoles' => Player::MEMBER_ROLES,
            'districts' => District::query()->orderBy('name')->get(),
            'periods' => Setting::PERIODS,
            'fees' => Setting::feesForType('individual'),
        ]);
    }

    public function store(Request $request, AadhaarSecureQrService $aadhaarService): RedirectResponse
    {
        $photoRules = ['required', 'file', 'mimes:jpg,jpeg,png', 'max:5120'];
        $paymentsEnabled = (bool) config('payments.enabled');

        $validator = validator($request->all(), [
            'member_role' => ['required', 'in:'.implode(',', array_keys(Player::MEMBER_ROLES))],
            'category' => ['nullable', 'in:'.implode(',', array_keys(Player::CATEGORIES))],
            'name' => ['required', 'string', 'max:255'],
            'father_name' => ['required', 'string', 'max:255'],
            'mother_name' => ['required', 'string', 'max:255'],
            'dob' => ['required', 'date', 'before:today'],
            'sex' => ['required', 'in:'.implode(',', array_keys(Player::SEXES))],
            'email' => ['required', 'email', 'max:255'],
            'address' => ['required', 'string', 'max:1000'],
            'contact_number' => ['required', 'regex:/^[6-9]\d{9}$/'],
            'district_id' => ['required', 'exists:districts,id'],
            'billing_period' => [$paymentsEnabled ? 'required' : 'nullable', 'in:'.implode(',', array_keys(Setting::PERIODS))],
            'identity_verification_method' => ['required', 'in:aadhaar_qr,manual'],
            'aadhaar_token' => ['nullable', 'required_if:identity_verification_method,aadhaar_qr', 'string'],
            'identity_document' => ['nullable', 'required_if:identity_verification_method,manual', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'photo' => $photoRules,
            'marksheet' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'birth_certificate' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'email_token' => ['required', 'string'],
        ], [
            'contact_number.regex' => 'Enter a valid 10-digit Indian mobile number.',
        ]);

        $validator->after(function ($v) use ($request, $aadhaarService) {
            $isPlayer = $request->input('member_role') === Player::ROLE_PLAYER;

            if ($isPlayer) {
                if (empty($request->input('category'))) {
                    $v->errors()->add('category', 'Category is required for players.');
                }
                if (! $request->hasFile('marksheet')) {
                    $v->errors()->add('marksheet', 'Marksheet is required for players.');
                }
                if (! $request->hasFile('birth_certificate')) {
                    $v->errors()->add('birth_certificate', 'Birth certificate is required for players.');
                }
            }

            if (! OtpService::isVerifiedFor($request->input('email_token'), VerificationCode::CHANNEL_EMAIL, (string) $request->input('email'))) {
                $v->errors()->add('email_token', 'Please verify your email address with the code sent to it.');
            }

            if ($request->input('identity_verification_method') === 'aadhaar_qr') {
                if (! $aadhaarService->isVerifiedFor(
                    $request->input('aadhaar_token'),
                    (string) $request->input('name'),
                    (string) $request->input('dob'),
                    (string) $request->input('contact_number'),
                )) {
                    $v->errors()->add('aadhaar_token', 'Please complete Aadhaar Secure QR verification.');
                }
            }
        });

        $validated = $validator->validate();

        $isPlayer = $validated['member_role'] === Player::ROLE_PLAYER;
        $district = District::find($validated['district_id']);
        $billingPeriod = $paymentsEnabled ? $validated['billing_period'] : null;
        $fee = $paymentsEnabled
            ? PaymentService::feeForPeriod('individual', $billingPeriod)
            : 0;

        $application = DB::transaction(function () use ($request, $validated, $isPlayer, $district, $billingPeriod, $fee, $aadhaarService) {
            $emailConsumed = OtpService::consumeVerifiedFor(
                $validated['email_token'],
                VerificationCode::CHANNEL_EMAIL,
                $validated['email'],
            );

            if (! $emailConsumed) {
                throw ValidationException::withMessages([
                    'email_token' => 'The email verification code expired or was already used. Please verify your email again.',
                ]);
            }

            $aadhaarSession = null;
            if ($validated['identity_verification_method'] === 'aadhaar_qr') {
                $aadhaarSession = $aadhaarService->consumeVerifiedFor(
                    $validated['aadhaar_token'],
                    $validated['name'],
                    $validated['dob'],
                    $validated['contact_number'],
                );
                if (! $aadhaarSession) {
                    throw ValidationException::withMessages([
                        'aadhaar_token' => 'Aadhaar verification expired or was already used. Please verify again.',
                    ]);
                }
            }

            $application = RegistrationApplication::create([
                'type' => RegistrationApplication::TYPE_INDIVIDUAL,
                'reference_no' => RegistrationApplication::generateReference(RegistrationApplication::TYPE_INDIVIDUAL),
                'status' => $fee > 0
                    ? RegistrationApplication::STATUS_PENDING_PAYMENT
                    : RegistrationApplication::STATUS_UNDER_REVIEW,
                'applicant_name' => $validated['name'],
                'applicant_email' => $validated['email'],
                'applicant_phone' => $validated['contact_number'],
                'district_id' => $district->id,
                'billing_period' => $billingPeriod,
                'submitted_at' => $fee > 0 ? null : now(),
                'expires_at' => $fee > 0 ? now()->addMinutes(PaymentService::windowMinutes()) : null,
            ]);

            $player = Player::create([
                'application_id' => $application->id,
                'member_role' => $validated['member_role'],
                'category' => $isPlayer ? $validated['category'] : null,
                'name' => $validated['name'],
                'father_name' => $validated['father_name'],
                'mother_name' => $validated['mother_name'],
                'dob' => $validated['dob'],
                'sex' => $validated['sex'],
                'email' => $validated['email'],
                'contact_number' => $validated['contact_number'],
                'address' => $validated['address'],
            ]);

            DocumentService::store($player, $request->file('photo'), Document::KIND_PHOTO);
            if ($validated['identity_verification_method'] === 'manual') {
                DocumentService::store($player, $request->file('identity_document'), Document::KIND_IDENTITY_PROOF);
            }

            $player->update([
                'aadhaar_verified' => $aadhaarSession !== null,
                'aadhaar_number_masked' => $aadhaarSession ? AadhaarNumberService::mask($aadhaarSession->aadhaar_last_four) : null,
                'aadhaar_kyc_data' => $aadhaarSession ? [
                    'source' => $aadhaarSession->result_data['source'] ?? 'secure_qr',
                    'generated_at' => $aadhaarSession->result_data['generated_at'] ?? null,
                    'name_match' => true,
                    'dob_match' => true,
                    'mobile_match' => $aadhaarSession->result_data['mobile_match'] ?? null,
                ] : null,
                'aadhaar_kyc_note' => $aadhaarSession
                    ? 'UIDAI digital signature and applicant details verified from Aadhaar Secure QR (offline verification).'
                    : 'Alternate identity document submitted for manual review.',
                'aadhaar_identity_match' => $aadhaarSession ? true : null,
                'aadhaar_verification_status' => $aadhaarSession
                    ? Player::AADHAAR_STATUS_VERIFIED
                    : Player::AADHAAR_STATUS_PENDING,
            ]);

            if ($isPlayer) {
                DocumentService::store($player, $request->file('marksheet'), Document::KIND_MARKSHEET);
                DocumentService::store($player, $request->file('birth_certificate'), Document::KIND_BIRTH_CERTIFICATE);
            }

            if ($fee > 0) {
                PaymentService::createOrder($application, $fee, $billingPeriod);
            }

            AuditService::logModel('submitted', $application, [
                'fee' => $fee,
                'member_role' => $validated['member_role'],
                'aadhaar_verified' => $aadhaarSession !== null,
                'aadhaar_verification_status' => $aadhaarSession
                    ? Player::AADHAAR_STATUS_VERIFIED
                    : Player::AADHAAR_STATUS_PENDING,
            ]);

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

        return redirect()->route('register.individual.success', ['ref' => $application->reference_no]);
    }

    public function success(Request $request): View
    {
        return view('registration.success', [
            'reference' => $request->query('ref'),
            'type' => 'Individual',
        ]);
    }
}
