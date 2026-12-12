<?php

namespace App\Services;

use Razorpay\Api\Api;

class RazorpayGateway
{
    protected function api(): Api
    {
        return new Api(
            (string) config('services.razorpay.key'),
            (string) config('services.razorpay.secret'),
        );
    }

    public function createOrder(array $attributes): array
    {
        return $this->api()->order->create($attributes)->toArray();
    }

    public function fetchPayment(string $paymentId): array
    {
        return $this->api()->payment->fetch($paymentId)->toArray();
    }

    public function fetchOrderPayments(string $orderId): array
    {
        return $this->api()->order->fetch($orderId)->payments()->toArray();
    }

    public function createRefund(string $paymentId, array $attributes): array
    {
        return $this->api()->payment->fetch($paymentId)->refund($attributes)->toArray();
    }
}
