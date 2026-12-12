<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Document;
use App\Models\OfficeBearer;
use App\Models\RegistrationApplication;
use App\Models\VerificationCode;
use App\Services\AadhaarNumberService;
use App\Services\AadhaarSecureQrService;
use App\Services\DocumentService;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

trait HandlesOfficeBearers
{
    protected function officeBearerRules(): array
    {
        return [
            'office_bearers' => ['required', 'array', 'min:7', 'max:14'],
            'office_bearers.*.name' => ['required', 'string', 'max:255'],
            'office_bearers.*.contact' => ['required', 'regex:/^[6-9]\d{9}$/'],
            'office_bearers.*.address' => ['required', 'string', 'max:1000'],
            'office_bearers.*.phone' => ['nullable', 'string', 'max:20'],
            'office_bearers.*.email' => ['required', 'email', 'max:255'],
            'office_bearers.*.email_token' => ['nullable', 'string'],
            'office_bearers.*.designation' => ['required', 'in:'.implode(',', array_keys(OfficeBearer::DESIGNATIONS))],
            'office_bearers.*.identity_verification_method' => ['required', 'in:aadhaar_qr,manual'],
            'office_bearers.*.aadhaar_dob' => ['nullable', 'date', 'before:today'],
            'office_bearers.*.aadhaar_token' => ['nullable', 'string'],
            'office_bearers.*.identity_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ];
    }

    protected function officeBearerMessages(): array
    {
        return [
            'office_bearers.min' => 'At least 7 office bearers are required.',
            'office_bearers.max' => 'A maximum of 14 office bearers is allowed.',
            'office_bearers.*.contact.regex' => 'Each office bearer needs a valid 10-digit Indian mobile number.',
            'office_bearers.*.aadhaar_dob.before' => 'Each Secure QR date of birth must be before today.',
        ];
    }

    /**
     * Ensure exactly the Secretary designation is present at least once.
     */
    protected function validateSecretaryPresent(Validator $validator, array $bearers): void
    {
        $secretaryCount = collect($bearers)
            ->filter(fn ($b) => ($b['designation'] ?? null) === OfficeBearer::DESIGNATION_SECRETARY)
            ->count();

        if ($secretaryCount !== 1) {
            $validator->errors()->add('office_bearers', 'Exactly one office bearer must be designated as Secretary.');
        }
    }

    protected function validateSecretaryEmail(Validator $validator, array $bearers): void
    {
        foreach ($bearers as $index => $bearer) {
            if (($bearer['designation'] ?? null) !== OfficeBearer::DESIGNATION_SECRETARY) {
                continue;
            }

            if (! OtpService::isVerifiedFor(
                $bearer['email_token'] ?? null,
                VerificationCode::CHANNEL_EMAIL,
                (string) ($bearer['email'] ?? ''),
            )) {
                $validator->errors()->add(
                    "office_bearers.$index.email_token",
                    'Verify the Secretary email address with the code sent to it.',
                );
            }
        }
    }

    protected function consumeSecretaryEmailVerification(array $bearers): void
    {
        $secretary = collect($bearers)
            ->firstWhere('designation', OfficeBearer::DESIGNATION_SECRETARY);

        if (! $secretary || ! OtpService::consumeVerifiedFor(
            $secretary['email_token'] ?? null,
            VerificationCode::CHANNEL_EMAIL,
            (string) ($secretary['email'] ?? ''),
        )) {
            throw ValidationException::withMessages([
                'office_bearers' => 'Secretary email verification expired or was already used. Please verify it again.',
            ]);
        }
    }

    protected function validateOfficeBearerIdentity(
        Validator $validator,
        array $bearers,
        AadhaarSecureQrService $aadhaarService,
        Request $request,
    ): void {
        foreach ($bearers as $index => $bearer) {
            if (($bearer['identity_verification_method'] ?? null) === 'aadhaar_qr') {
                if (empty($bearer['aadhaar_dob'])) {
                    $validator->errors()->add("office_bearers.$index.aadhaar_dob", 'Enter the office bearer date of birth before scanning the Secure QR.');
                } elseif (! $aadhaarService->isVerifiedFor(
                    $bearer['aadhaar_token'] ?? null,
                    (string) ($bearer['name'] ?? ''),
                    (string) $bearer['aadhaar_dob'],
                    (string) ($bearer['contact'] ?? ''),
                )) {
                    $validator->errors()->add("office_bearers.$index.aadhaar_token", 'Complete Aadhaar Secure QR verification.');
                }
            } elseif (! $request->hasFile("office_bearers.$index.identity_document")) {
                $validator->errors()->add("office_bearers.$index.identity_document", 'Upload an alternate government identity document.');
            }
        }
    }

    protected function persistOfficeBearers(
        Request $request,
        RegistrationApplication $application,
        array $bearers,
        AadhaarSecureQrService $aadhaarService,
    ): void {
        foreach ($bearers as $index => $bearer) {
            $aadhaarSession = null;
            if ($bearer['identity_verification_method'] === 'aadhaar_qr') {
                $aadhaarSession = $aadhaarService->consumeVerifiedFor(
                    $bearer['aadhaar_token'] ?? null,
                    $bearer['name'],
                    $bearer['aadhaar_dob'],
                    $bearer['contact'],
                );
                if (! $aadhaarSession) {
                    throw ValidationException::withMessages([
                        "office_bearers.$index.aadhaar_token" => 'Aadhaar verification expired or was already used.',
                    ]);
                }
            }

            $record = $application->officeBearers()->create([
                'name' => $bearer['name'],
                'contact' => $bearer['contact'],
                'address' => $bearer['address'],
                'phone' => $bearer['phone'] ?? null,
                'email' => $bearer['email'],
                'designation' => $bearer['designation'],
                'aadhaar_number_masked' => $aadhaarSession ? AadhaarNumberService::mask($aadhaarSession->aadhaar_last_four) : null,
                'aadhaar_verification_status' => $aadhaarSession
                    ? OfficeBearer::AADHAAR_STATUS_VERIFIED
                    : OfficeBearer::AADHAAR_STATUS_PENDING,
                'aadhaar_verification_note' => $aadhaarSession
                    ? 'UIDAI digital signature and office bearer details verified from Aadhaar Secure QR (offline verification).'
                    : 'Alternate identity document submitted for manual review.',
            ]);

            if ($file = $request->file("office_bearers.$index.identity_document")) {
                DocumentService::store($record, $file, Document::KIND_IDENTITY_PROOF);
            }
        }
    }

    protected function secretaryEmail(array $bearers): ?string
    {
        return collect($bearers)
            ->firstWhere('designation', OfficeBearer::DESIGNATION_SECRETARY)['email'] ?? null;
    }
}
