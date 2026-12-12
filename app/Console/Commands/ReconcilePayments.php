<?php

namespace App\Console\Commands;

use App\Exceptions\PaymentVerificationException;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Services\RazorpayGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile {--limit=500}';

    protected $description = 'Reconcile recent local payment orders against Razorpay';

    public function handle(RazorpayGateway $gateway): int
    {
        if (! config('payments.enabled')) {
            $this->info('Payments are disabled; reconciliation skipped.');

            return self::SUCCESS;
        }

        if (PaymentService::isTestMode()) {
            $this->info('Razorpay credentials are not configured; reconciliation skipped.');

            return self::SUCCESS;
        }

        $mismatches = 0;
        Payment::query()
            ->whereIn('status', [Payment::STATUS_CREATED, Payment::STATUS_PAID])
            ->latest()
            ->limit(max(1, (int) $this->option('limit')))
            ->each(function (Payment $payment) use ($gateway, &$mismatches): void {
                try {
                    if ($payment->status === Payment::STATUS_PAID && $payment->gateway_payment_id) {
                        PaymentService::validateCapturedEntity(
                            $payment,
                            $gateway->fetchPayment($payment->gateway_payment_id),
                        );

                        return;
                    }

                    $collection = $gateway->fetchOrderPayments($payment->gateway_order_id);
                    $captured = collect($collection['items'] ?? $collection)
                        ->first(fn ($item) => ($item['status'] ?? null) === 'captured');

                    if ($captured) {
                        PaymentService::validateCapturedEntity($payment, $captured);
                        PaymentService::recordAttempt($payment, $captured, 'captured');
                        PaymentService::markPaid($payment, (string) $captured['id']);
                    }
                } catch (PaymentVerificationException $exception) {
                    $mismatches++;
                    Log::warning('Scheduled payment reconciliation mismatch.', ['payment_id' => $payment->id]);
                } catch (\Throwable $exception) {
                    $mismatches++;
                    Log::error('Scheduled payment reconciliation failed.', [
                        'payment_id' => $payment->id,
                        'exception' => $exception::class,
                    ]);
                }
            });

        $this->info("Payment reconciliation complete; {$mismatches} item(s) require attention.");

        return $mismatches === 0 ? self::SUCCESS : self::FAILURE;
    }
}
