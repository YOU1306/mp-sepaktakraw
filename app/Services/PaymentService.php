<?php

namespace App\Services;

use App\Exceptions\PaymentVerificationException;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\PaymentRefund;
use App\Models\RegistrationApplication;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PaymentService
{
    public static function feeForPeriod(string $type, string $period): int
    {
        return Setting::feeForPeriod($type, $period);
    }

    public static function windowMinutes(): int
    {
        return Setting::sessionMinutes();
    }

    /**
     * Real Razorpay is used only when API keys are configured; otherwise a
     * test-mode stub lets the workflow complete locally.
     */
    public static function isTestMode(): bool
    {
        return empty(config('services.razorpay.key')) || empty(config('services.razorpay.secret'));
    }

    public static function createOrder(Model $payable, int $amount, ?string $period = null): Payment
    {
        if (! config('payments.enabled')) {
            throw new \LogicException('Payment processing is disabled.');
        }

        $receipt = $payable->reference_no
            ?? $payable->user_id
            ?? Str::upper(Str::random(10));

        // Razorpay receipt max length is 40 characters.
        $receipt = Str::limit((string) $receipt, 40, '');

        $orderId = self::isTestMode()
            ? 'TEST_'.Str::upper(Str::random(16))
            : self::createRazorpayOrder($amount, $receipt, $payable);

        return $payable->payments()->create([
            'user_id' => $payable instanceof User ? $payable->id : null,
            'amount' => $amount,
            'currency' => 'INR',
            'gateway_order_id' => $orderId,
            'status' => Payment::STATUS_CREATED,
            'billing_period' => $period,
        ]);
    }

    /**
     * Mark a payment as paid and move the application into review, or
     * extend a membership renewal — depending on what it is paying for.
     *
     * Idempotent under concurrent browser callback + webhook: a row lock
     * ensures side effects (district notify, membership extension) run once.
     */
    public static function markPaid(Payment $payment, ?string $gatewayPaymentId = null, ?string $signature = null): void
    {
        DB::transaction(function () use ($payment, $gatewayPaymentId, $signature) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === Payment::STATUS_PAID) {
                return;
            }

            $locked->update([
                'status' => Payment::STATUS_PAID,
                'gateway_payment_id' => $gatewayPaymentId ?? 'TEST_PAY_'.Str::upper(Str::random(12)),
                'gateway_signature' => $signature ?? $locked->gateway_signature,
                'receipt_number' => $locked->receipt_number ?? self::receiptNumber($locked),
                'paid_at' => $locked->paid_at ?? now(),
            ]);

            $payable = $locked->payable;

            if ($payable instanceof RegistrationApplication) {
                $payable->update([
                    'status' => RegistrationApplication::STATUS_UNDER_REVIEW,
                    'submitted_at' => now(),
                    'expires_at' => null,
                ]);

                AuditService::logModel('payment_completed', $payable, ['amount' => $locked->amount]);

                NotificationService::notifyDistrictOfPayment($payable);
            }

            if ($payable instanceof User) {
                $period = $locked->billing_period ?? $payable->membership_period ?? Setting::PERIOD_QUARTERLY;
                $base = $payable->isMembershipExpired() || ! $payable->membership_expires_at
                    ? now()
                    : $payable->membership_expires_at;

                $payable->update([
                    'membership_period' => $period,
                    'membership_expires_at' => $base->copy()->addMonths(Setting::periodMonths($period)),
                    'membership_reminder_sent_at' => null,
                ]);

                AuditService::logModel('membership_renewed', $payable, ['amount' => $locked->amount, 'period' => $period]);
            }
        });
    }

    public static function confirmCapturedPayment(Payment $payment, string $paymentId, ?string $signature = null): void
    {
        $entity = app(RazorpayGateway::class)->fetchPayment($paymentId);
        self::validateCapturedEntity($payment, $entity);
        self::recordAttempt($payment, $entity, 'captured');
        self::markPaid($payment, $paymentId, $signature);
    }

    public static function validateCapturedEntity(Payment $payment, array $entity): void
    {
        $valid = ($entity['id'] ?? null) !== null
            && hash_equals((string) $payment->gateway_order_id, (string) ($entity['order_id'] ?? ''))
            && (int) ($entity['amount'] ?? -1) === $payment->amount * 100
            && hash_equals($payment->currency, (string) ($entity['currency'] ?? ''))
            && ($entity['status'] ?? null) === 'captured'
            && ($entity['captured'] ?? true) === true;

        if (! $valid) {
            Log::warning('Razorpay payment reconciliation failed.', [
                'payment_id' => $payment->id,
                'gateway_order_id' => $payment->gateway_order_id,
                'gateway_payment_id' => $entity['id'] ?? null,
            ]);

            throw new PaymentVerificationException('We could not verify this payment. No account or application changes were made.');
        }
    }

    public static function recordAttempt(Payment $payment, array $entity, ?string $status = null): PaymentAttempt
    {
        $gatewayPaymentId = $entity['id'] ?? null;
        $values = [
            'status' => $status ?? ($entity['status'] ?? 'unknown'),
            'amount' => isset($entity['amount']) ? (int) round(((int) $entity['amount']) / 100) : null,
            'currency' => $entity['currency'] ?? null,
            'method' => $entity['method'] ?? null,
            'error_code' => $entity['error_code'] ?? null,
            'error_reason' => $entity['error_reason'] ?? null,
            'error_description' => $entity['error_description'] ?? null,
            'attempted_at' => isset($entity['created_at'])
                ? now()->setTimestamp((int) $entity['created_at'])
                : now(),
        ];

        return $gatewayPaymentId
            ? $payment->attempts()->updateOrCreate(['gateway_payment_id' => $gatewayPaymentId], $values)
            : $payment->attempts()->create($values);
    }

    public static function recordFailedAttempt(Payment $payment, array $entity): void
    {
        self::recordAttempt($payment, $entity, 'failed');

        AuditService::logModel('payment_attempt_failed', $payment, [
            'gateway_payment_id' => $entity['id'] ?? null,
            'reason' => $entity['error_reason'] ?? null,
        ]);
    }

    public static function initiateFullRefund(Payment $payment, string $reason): PaymentRefund
    {
        $existing = $payment->refunds()
            ->whereIn('status', [PaymentRefund::STATUS_PENDING, PaymentRefund::STATUS_PROCESSED])
            ->latest()
            ->first();

        if ($existing) {
            return $existing;
        }

        if (! in_array($payment->status, [Payment::STATUS_PAID, Payment::STATUS_REFUND_FAILED], true)
            || ! $payment->gateway_payment_id) {
            throw new PaymentVerificationException('Only a captured payment can be refunded.');
        }

        $refund = $payment->refunds()->create([
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => PaymentRefund::STATUS_PENDING,
            'reason' => $reason,
            'initiated_by' => Auth::id(),
        ]);

        $payment->update(['status' => Payment::STATUS_REFUND_PENDING]);

        if (self::isTestMode()) {
            $refund->update([
                'gateway_refund_id' => 'TEST_REFUND_'.Str::upper(Str::random(12)),
                'status' => PaymentRefund::STATUS_PROCESSED,
            ]);
            self::markRefundProcessed($refund);

            return $refund->fresh();
        }

        try {
            $entity = app(RazorpayGateway::class)->createRefund($payment->gateway_payment_id, [
                'amount' => $payment->amount * 100,
                'speed' => 'normal',
                'receipt' => 'refund-'.$payment->id.'-'.$refund->id,
                'notes' => ['reason' => Str::limit($reason, 240, '')],
            ]);

            $refund->update([
                'gateway_refund_id' => $entity['id'] ?? null,
                'status' => ($entity['status'] ?? null) === 'processed'
                    ? PaymentRefund::STATUS_PROCESSED
                    : PaymentRefund::STATUS_PENDING,
                'processed_at' => null,
            ]);

            if ($refund->status === PaymentRefund::STATUS_PROCESSED) {
                self::markRefundProcessed($refund);
            }
        } catch (Throwable $exception) {
            $refund->update([
                'status' => PaymentRefund::STATUS_FAILED,
                'failure_reason' => Str::limit($exception->getMessage(), 1000),
            ]);
            $payment->update(['status' => Payment::STATUS_REFUND_FAILED]);

            Log::error('Razorpay refund initiation failed.', [
                'payment_id' => $payment->id,
                'refund_id' => $refund->id,
                'exception' => $exception::class,
            ]);
        }

        AuditService::logModel('refund_initiated', $payment, [
            'refund_id' => $refund->id,
            'reason' => $reason,
        ]);

        return $refund->fresh();
    }

    public static function applyRefundEvent(array $entity): bool
    {
        $refundId = $entity['id'] ?? null;
        if (! $refundId) {
            return false;
        }

        $refund = PaymentRefund::query()->where('gateway_refund_id', $refundId)->first();
        if (! $refund) {
            return false;
        }

        if (isset($entity['amount']) && (int) $entity['amount'] !== $refund->amount * 100) {
            throw new PaymentVerificationException('Refund amount does not match the local payment record.');
        }

        if (isset($entity['currency']) && ! hash_equals($refund->currency, (string) $entity['currency'])) {
            throw new PaymentVerificationException('Refund currency does not match the local payment record.');
        }

        if (isset($entity['payment_id'])
            && ! hash_equals((string) $refund->payment->gateway_payment_id, (string) $entity['payment_id'])) {
            throw new PaymentVerificationException('Refund payment reference does not match the local payment record.');
        }

        if (($entity['status'] ?? null) === 'processed') {
            self::markRefundProcessed($refund);
        } elseif (($entity['status'] ?? null) === 'failed') {
            $refund->update([
                'status' => PaymentRefund::STATUS_FAILED,
                'failure_reason' => $entity['error_description'] ?? 'Razorpay reported that the refund failed.',
            ]);
            $refund->payment()->update(['status' => Payment::STATUS_REFUND_FAILED]);
        }

        return true;
    }

    protected static function markRefundProcessed(PaymentRefund $refund): void
    {
        DB::transaction(function () use ($refund) {
            $locked = PaymentRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === PaymentRefund::STATUS_PROCESSED && $locked->processed_at) {
                return;
            }

            $locked->update(['status' => PaymentRefund::STATUS_PROCESSED, 'processed_at' => now()]);
            $locked->payment()->update(['status' => Payment::STATUS_REFUNDED, 'refunded_at' => now()]);
            AuditService::logModel('refund_processed', $locked->payment, ['refund_id' => $locked->id]);
        });
    }

    protected static function receiptNumber(Payment $payment): string
    {
        return 'MPSF-'.now()->format('Y').'-'.str_pad((string) $payment->id, 8, '0', STR_PAD_LEFT);
    }

    /**
     * Verify the HMAC-SHA256 signature Razorpay returns to the browser for an
     * order/payment. Format: hash_hmac('sha256', order_id . "|" . payment_id, secret).
     * Always compare with hash_equals to avoid timing attacks.
     */
    public static function verifySignature(string $orderId, string $paymentId, string $signature): bool
    {
        $expected = hash_hmac('sha256', $orderId.'|'.$paymentId, (string) config('services.razorpay.secret'));

        return hash_equals($expected, $signature);
    }

    /**
     * Verify the HMAC-SHA256 signature on a Razorpay webhook request. The body
     * must be the RAW request payload (not json-encoded/decoded) and the header
     * is X-Razorpay-Signature. Returns false if no webhook secret is configured.
     */
    public static function verifyWebhook(string $rawBody, ?string $signatureHeader): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');

        if ($secret === '' || ! $signatureHeader) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $signatureHeader);
    }

    /**
     * $amountRupees is stored as-is in our DB; Razorpay's API requires paise,
     * so it is only multiplied by 100 at this API boundary.
     */
    protected static function createRazorpayOrder(int $amountRupees, string $receipt, Model $payable): string
    {
        $notes = [
            'payable_type' => class_basename($payable),
            'payable_id' => (string) $payable->getKey(),
        ];

        if ($payable instanceof RegistrationApplication) {
            $notes['reference_no'] = (string) $payable->reference_no;
        }

        if ($payable instanceof User) {
            $notes['user_id'] = (string) $payable->user_id;
        }

        $order = app(RazorpayGateway::class)->createOrder([
            'amount' => $amountRupees * 100,
            'currency' => 'INR',
            'receipt' => $receipt,
            'payment_capture' => 1,
            'notes' => $notes,
        ]);

        return (string) $order['id'];
    }
}
