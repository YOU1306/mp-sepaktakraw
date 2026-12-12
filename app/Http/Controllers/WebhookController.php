<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentVerificationException;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Services\AuditService;
use App\Services\PaymentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Razorpay webhook endpoint (payment.captured). This is the authoritative
 * source of truth for a payment: it completes registrations/memberships even
 * when the user closes the browser before the Checkout callback fires, and it
 * is safe against replays/duplicates because markPaid() only acts on unpaid
 * orders and every request's signature is verified against the raw body.
 */
class WebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        abort_unless(config('payments.enabled'), 404);

        // Signature must be computed over the RAW body exactly as received.
        $payload = $request->getContent();

        if (! PaymentService::verifyWebhook($payload, $request->header('X-Razorpay-Signature'))) {
            Log::warning('Razorpay webhook rejected — signature verification failed.');

            return response()->json(['verified' => false], 400);
        }

        $data = json_decode($payload, true);
        $event = $data['event'] ?? null;
        $eventId = $request->header('X-Razorpay-Event-Id');

        if (! is_array($data) || ! is_string($event) || ! $eventId) {
            return response()->json(['verified' => false, 'message' => 'Invalid webhook envelope.'], 400);
        }

        try {
            $webhook = PaymentWebhookEvent::query()->create([
                'event_id' => $eventId,
                'event_type' => $event,
                'payload_hash' => hash('sha256', $payload),
                'status' => 'processing',
            ]);
        } catch (UniqueConstraintViolationException) {
            $webhook = PaymentWebhookEvent::query()->where('event_id', $eventId)->firstOrFail();
            if ($webhook->status !== 'failed') {
                return response()->json(['verified' => true, 'idempotent' => true]);
            }

            $webhook->update(['status' => 'processing']);
        }

        try {
            $result = match ($event) {
                'payment.captured' => $this->captured($data),
                'payment.failed' => $this->failed($data),
                'refund.created', 'refund.processed', 'refund.failed' => $this->refund($data),
                default => 'ignored',
            };

            $webhook->update([
                'status' => $result,
                'processed_at' => now(),
            ]);

            AuditService::log('payment_webhook_processed', 'payment_webhook_events', $webhook->id, [
                'event_id' => $eventId,
                'event_type' => $event,
                'result' => $result,
            ]);

            return response()->json(['verified' => true, 'result' => $result]);
        } catch (PaymentVerificationException $exception) {
            $webhook->update(['status' => 'rejected', 'processed_at' => now()]);

            return response()->json(['verified' => true, 'message' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            $webhook->update(['status' => 'failed']);
            Log::error('Razorpay webhook processing failed.', [
                'event_id' => $eventId,
                'event_type' => $event,
                'exception' => $exception::class,
            ]);

            throw $exception;
        }
    }

    protected function captured(array $data): string
    {
        $entity = $data['payload']['payment']['entity'] ?? null;
        $orderId = $entity['order_id'] ?? null;

        if (! is_array($entity) || ! $orderId) {
            throw new PaymentVerificationException('Invalid captured-payment payload.');
        }

        $payment = Payment::query()->where('gateway_order_id', $orderId)->first();
        if (! $payment) {
            Log::warning('Razorpay webhook references an unknown order.', ['gateway_order_id' => $orderId]);

            return 'unknown_order';
        }

        if ($payment->status === Payment::STATUS_PAID) {
            return 'ignored';
        }

        if (in_array($payment->status, [Payment::STATUS_REFUNDED, Payment::STATUS_REFUND_PENDING], true)) {
            return 'ignored';
        }

        PaymentService::validateCapturedEntity($payment, $entity);
        PaymentService::recordAttempt($payment, $entity, 'captured');
        PaymentService::markPaid($payment, (string) $entity['id']);

        return 'processed';
    }

    protected function failed(array $data): string
    {
        $entity = $data['payload']['payment']['entity'] ?? null;
        $orderId = $entity['order_id'] ?? null;
        if (! is_array($entity) || ! $orderId) {
            return 'ignored';
        }

        $payment = Payment::query()->where('gateway_order_id', $orderId)->first();
        if (! $payment || $payment->status === Payment::STATUS_PAID) {
            return $payment ? 'ignored' : 'unknown_order';
        }

        PaymentService::recordFailedAttempt($payment, $entity);

        return 'processed';
    }

    protected function refund(array $data): string
    {
        $entity = $data['payload']['refund']['entity'] ?? null;

        return is_array($entity) && PaymentService::applyRefundEvent($entity)
            ? 'processed'
            : 'unknown_refund';
    }
}
