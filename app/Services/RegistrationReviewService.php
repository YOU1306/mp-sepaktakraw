<?php

namespace App\Services;

use App\Mail\RegistrationApprovedMail;
use App\Mail\RegistrationRejectedMail;
use App\Models\Payment;
use App\Models\RegistrationApplication;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

class RegistrationReviewService
{
    /**
     * Map an application type to the login role + user_id prefix type.
     *
     * @return array{role: string, type: string}
     */
    protected static function roleFor(string $applicationType): array
    {
        return match ($applicationType) {
            RegistrationApplication::TYPE_INDIVIDUAL => ['role' => 'user', 'type' => 'user'],
            RegistrationApplication::TYPE_FEDERATION => ['role' => 'super-user', 'type' => 'super-user'],
            default => ['role' => 'user', 'type' => 'user'],
        };
    }

    public static function approve(RegistrationApplication $application, User $reviewer): array
    {
        return DB::transaction(function () use ($application, $reviewer) {
            $map = self::roleFor($application->type);
            $period = $application->billing_period ?? Setting::PERIOD_QUARTERLY;
            $paymentsEnabled = (bool) config('payments.enabled');

            $credentials = CredentialService::createAccount(
                role: $map['role'],
                attributes: [
                    'name' => $application->applicant_name,
                    'email' => $application->applicant_email,
                    'phone' => $application->applicant_phone,
                    'district_id' => $application->district_id,
                    'email_verified_at' => now(),
                    'membership_period' => $paymentsEnabled ? $period : null,
                    'membership_expires_at' => $paymentsEnabled
                        ? now()->addMonths(Setting::periodMonths($period))
                        : null,
                ],
                type: $map['type'],
            );

            /** @var User $account */
            $account = $credentials['user'];

            $application->update([
                'status' => RegistrationApplication::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'user_id' => $account->id,
            ]);

            if ($application->player) {
                $application->player->update(['user_id' => $account->id]);
            }

            AuditService::logModel('approved', $application, ['created_user' => $account->user_id]);

            if ($application->applicant_email) {
                $setupToken = Password::broker()->createToken($account);
                $setupUrl = route('password.reset', [
                    'token' => $setupToken,
                    'email' => $account->email,
                ]);

                Mail::to($application->applicant_email)->queue(
                    (new RegistrationApprovedMail($application, $credentials['user_id'], $setupUrl))
                        ->afterCommit(),
                );
            }

            if ($application->applicant_phone) {
                SmsService::send(
                    $application->applicant_phone,
                    "Your MP Sepaktakraw registration ({$application->reference_no}) is approved. User ID: {$credentials['user_id']}. Use the secure password setup link sent to your email.",
                    SmsService::TPL_APPROVED
                );
            }

            return $credentials;
        });
    }

    public static function reject(RegistrationApplication $application, User $reviewer, ?string $reason = null): void
    {
        $application->update([
            'status' => RegistrationApplication::STATUS_REJECTED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => $reason,
        ]);

        AuditService::logModel('rejected', $application, ['reason' => $reason]);

        $payment = $application->payment;
        if (config('payments.enabled')
            && $payment instanceof Payment
            && $payment->status === Payment::STATUS_PAID) {
            PaymentService::initiateFullRefund(
                $payment,
                'Registration rejected: '.($reason ?: 'Application did not meet eligibility requirements.'),
            );
        }

        if ($application->applicant_email) {
            Mail::to($application->applicant_email)->send(
                new RegistrationRejectedMail($application, $reason)
            );
        }

        if ($application->applicant_phone) {
            SmsService::send(
                $application->applicant_phone,
                "Your MP Sepaktakraw registration ({$application->reference_no}) was not approved. Please submit a new request. Check your email for details.",
                SmsService::TPL_REJECTED
            );
        }
    }
}
