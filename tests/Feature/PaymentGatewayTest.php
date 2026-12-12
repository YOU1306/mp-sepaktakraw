<?php

namespace Tests\Feature;

use App\Exceptions\PaymentVerificationException;
use App\Models\District;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\RegistrationApplication;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\RazorpayGateway;
use App\Services\RegistrationReviewService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\TestCase;

class PaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.enabled' => true]);
        $this->seed(RoleSeeder::class);
        $this->seed(SettingSeeder::class);
    }

    private function pendingApplication(): RegistrationApplication
    {
        $district = District::firstOrCreate(['code' => 'BPL'], ['name' => 'Bhopal']);

        $application = RegistrationApplication::query()->create([
            'type' => RegistrationApplication::TYPE_INDIVIDUAL,
            'reference_no' => 'IND'.now()->format('ymd').'0001',
            'status' => RegistrationApplication::STATUS_PENDING_PAYMENT,
            'applicant_name' => 'Test Player',
            'applicant_email' => 'player@example.com',
            'applicant_phone' => '9876543210',
            'district_id' => $district->id,
            'billing_period' => 'quarterly',
            'expires_at' => now()->addMinutes(30),
        ]);

        $application->payments()->create([
            'amount' => 100,
            'currency' => 'INR',
            'gateway_order_id' => 'order_TEST123',
            'status' => Payment::STATUS_CREATED,
            'billing_period' => 'quarterly',
        ]);

        return $application->fresh(['payment']);
    }

    private function enableLiveKeys(): void
    {
        config([
            'services.razorpay.key' => 'rzp_test_key',
            'services.razorpay.secret' => 'test_secret_value',
            'services.razorpay.webhook_secret' => 'whsec_test_secret',
        ]);
    }

    private function signCheckout(string $orderId, string $paymentId): string
    {
        return hash_hmac('sha256', $orderId.'|'.$paymentId, (string) config('services.razorpay.secret'));
    }

    private function signWebhook(string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, (string) config('services.razorpay.webhook_secret'));
    }

    private function fakeCapturedPayment(Payment $payment, string $paymentId): void
    {
        $gateway = Mockery::mock(RazorpayGateway::class);
        $gateway->shouldReceive('fetchPayment')->once()->with($paymentId)->andReturn([
            'id' => $paymentId,
            'order_id' => $payment->gateway_order_id,
            'amount' => $payment->amount * 100,
            'currency' => $payment->currency,
            'status' => 'captured',
            'captured' => true,
            'method' => 'upi',
        ]);
        $this->app->instance(RazorpayGateway::class, $gateway);
    }

    public function test_is_test_mode_when_keys_are_blank(): void
    {
        config(['services.razorpay.key' => null, 'services.razorpay.secret' => null]);

        $this->assertTrue(PaymentService::isTestMode());
    }

    public function test_test_mode_process_marks_registration_paid(): void
    {
        config(['services.razorpay.key' => null, 'services.razorpay.secret' => null]);

        $application = $this->pendingApplication();

        $this->post(route('register.payment.process', $application->reference_no))
            ->assertRedirect(route('register.individual.success', ['ref' => $application->reference_no]));

        $this->assertSame(Payment::STATUS_PAID, $application->payment->fresh()->status);
        $this->assertSame(RegistrationApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
    }

    public function test_live_mode_process_requires_valid_signature(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();

        $this->post(route('register.payment.process', $application->reference_no), [
            'razorpay_order_id' => $application->payment->gateway_order_id,
            'razorpay_payment_id' => 'pay_fake',
            'razorpay_signature' => 'not-a-valid-signature',
        ])->assertRedirect()->assertSessionHasErrors('payment');

        $this->assertSame(Payment::STATUS_CREATED, $application->payment->fresh()->status);
    }

    public function test_live_mode_process_rejects_order_mismatch(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();

        $signature = $this->signCheckout('order_OTHER', 'pay_abc');

        $this->post(route('register.payment.process', $application->reference_no), [
            'razorpay_order_id' => 'order_OTHER',
            'razorpay_payment_id' => 'pay_abc',
            'razorpay_signature' => $signature,
        ])->assertRedirect()->assertSessionHasErrors('payment');

        $this->assertSame(Payment::STATUS_CREATED, $application->payment->fresh()->status);
    }

    public function test_live_mode_process_marks_paid_with_valid_signature(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        $orderId = $application->payment->gateway_order_id;
        $paymentId = 'pay_VALID123';
        $this->fakeCapturedPayment($application->payment, $paymentId);

        $this->post(route('register.payment.process', $application->reference_no), [
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => $this->signCheckout($orderId, $paymentId),
        ])->assertRedirect(route('register.individual.success', ['ref' => $application->reference_no]));

        $payment = $application->payment->fresh();
        $this->assertSame(Payment::STATUS_PAID, $payment->status);
        $this->assertSame($paymentId, $payment->gateway_payment_id);
        $this->assertSame(RegistrationApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
    }

    public function test_payment_page_exposes_checkout_when_keys_configured(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();

        $this->get(route('register.payment', $application->reference_no))
            ->assertOk()
            ->assertSee('checkout.razorpay.com', false)
            ->assertSee('rzp-button', false)
            ->assertDontSee('Test Mode');
    }

    public function test_webhook_rejects_bad_signature(): void
    {
        $this->enableLiveKeys();
        $body = json_encode(['event' => 'payment.captured']);

        $this->call('POST', route('webhooks.payment'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Razorpay-Signature' => 'bad-signature',
        ], $body)->assertStatus(400);
    }

    public function test_webhook_marks_payment_paid_on_payment_captured(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        $orderId = $application->payment->gateway_order_id;

        $body = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_WEBHOOK1',
                        'order_id' => $orderId,
                        'amount' => 10000,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'captured' => true,
                    ],
                ],
            ],
        ]);

        $this->call('POST', route('webhooks.payment'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Razorpay-Signature' => $this->signWebhook($body),
            'HTTP_X-Razorpay-Event-Id' => 'evt_CAPTURED_1',
        ], $body)->assertOk()->assertJson(['verified' => true]);

        $this->assertSame(Payment::STATUS_PAID, $application->payment->fresh()->status);
        $this->assertSame('pay_WEBHOOK1', $application->payment->fresh()->gateway_payment_id);
        $this->assertSame(RegistrationApplication::STATUS_UNDER_REVIEW, $application->fresh()->status);
    }

    public function test_webhook_is_idempotent_when_already_paid(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        PaymentService::markPaid($application->payment, 'pay_FIRST');

        $body = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_SECOND',
                        'order_id' => $application->payment->gateway_order_id,
                        'amount' => 10000,
                        'currency' => 'INR',
                        'status' => 'captured',
                        'captured' => true,
                    ],
                ],
            ],
        ]);

        $this->call('POST', route('webhooks.payment'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Razorpay-Signature' => $this->signWebhook($body),
            'HTTP_X-Razorpay-Event-Id' => 'evt_CAPTURED_2',
        ], $body)->assertOk()->assertJson(['verified' => true, 'result' => 'ignored']);

        $this->assertSame('pay_FIRST', $application->payment->fresh()->gateway_payment_id);
    }

    public function test_mark_paid_does_not_double_extend_membership(): void
    {
        $this->enableLiveKeys();

        $user = User::factory()->create([
            'user_id' => 'PLR000050',
            'membership_period' => 'quarterly',
            'membership_expires_at' => now()->addDays(10),
        ]);
        $user->assignRole('user');

        $payment = $user->payments()->create([
            'user_id' => $user->id,
            'amount' => 100,
            'currency' => 'INR',
            'gateway_order_id' => 'order_MEM1',
            'status' => Payment::STATUS_CREATED,
            'billing_period' => 'quarterly',
        ]);

        $originalExpiry = $user->membership_expires_at->copy();

        PaymentService::markPaid($payment, 'pay_A');
        PaymentService::markPaid($payment->fresh(), 'pay_B');

        $user->refresh();
        $this->assertTrue($user->membership_expires_at->equalTo($originalExpiry->copy()->addMonths(3)));
        $this->assertSame('pay_A', $payment->fresh()->gateway_payment_id);
    }

    public function test_membership_confirm_accepts_valid_signature(): void
    {
        $this->enableLiveKeys();

        $user = User::factory()->create([
            'user_id' => 'PLR000051',
            'membership_period' => 'quarterly',
            'membership_expires_at' => now()->subDay(),
        ]);
        $user->assignRole('user');

        $payment = $user->payments()->create([
            'user_id' => $user->id,
            'amount' => 100,
            'currency' => 'INR',
            'gateway_order_id' => 'order_MEM2',
            'status' => Payment::STATUS_CREATED,
            'billing_period' => 'quarterly',
        ]);

        $paymentId = 'pay_MEM2';
        $this->fakeCapturedPayment($payment, $paymentId);
        $this->actingAs($user)
            ->post(route('membership.renew.confirm', $payment), [
                'razorpay_order_id' => $payment->gateway_order_id,
                'razorpay_payment_id' => $paymentId,
                'razorpay_signature' => $this->signCheckout($payment->gateway_order_id, $paymentId),
            ])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(Payment::STATUS_PAID, $payment->fresh()->status);
        $this->assertTrue($user->fresh()->membership_expires_at->isFuture());
    }

    public function test_callback_rejects_gateway_amount_mismatch(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        $payment = $application->payment;
        $paymentId = 'pay_WRONG_AMOUNT';

        $gateway = Mockery::mock(RazorpayGateway::class);
        $gateway->shouldReceive('fetchPayment')->once()->andReturn([
            'id' => $paymentId,
            'order_id' => $payment->gateway_order_id,
            'amount' => 9900,
            'currency' => 'INR',
            'status' => 'captured',
            'captured' => true,
        ]);
        $this->app->instance(RazorpayGateway::class, $gateway);

        $this->post(route('register.payment.process', $application->reference_no), [
            'razorpay_order_id' => $payment->gateway_order_id,
            'razorpay_payment_id' => $paymentId,
            'razorpay_signature' => $this->signCheckout($payment->gateway_order_id, $paymentId),
        ])->assertRedirect()->assertSessionHasErrors('payment');

        $this->assertSame(Payment::STATUS_CREATED, $payment->fresh()->status);
    }

    public function test_reconciliation_rejects_currency_mismatch(): void
    {
        $payment = $this->pendingApplication()->payment;

        $this->expectException(PaymentVerificationException::class);
        PaymentService::validateCapturedEntity($payment, [
            'id' => 'pay_WRONG_CURRENCY',
            'order_id' => $payment->gateway_order_id,
            'amount' => $payment->amount * 100,
            'currency' => 'USD',
            'status' => 'captured',
            'captured' => true,
        ]);
    }

    public function test_duplicate_webhook_event_is_processed_once(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        $body = json_encode([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_DUPLICATE',
                'order_id' => $application->payment->gateway_order_id,
                'amount' => 10000,
                'currency' => 'INR',
                'status' => 'captured',
                'captured' => true,
            ]]],
        ]);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Razorpay-Signature' => $this->signWebhook($body),
            'HTTP_X-Razorpay-Event-Id' => 'evt_DUPLICATE',
        ];

        $this->call('POST', route('webhooks.payment'), [], [], [], $server, $body)->assertOk();
        $this->call('POST', route('webhooks.payment'), [], [], [], $server, $body)
            ->assertOk()
            ->assertJson(['verified' => true, 'idempotent' => true]);

        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_failed_webhook_records_attempt_and_allows_retry(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        $body = json_encode([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_FAILED',
                'order_id' => $application->payment->gateway_order_id,
                'amount' => 10000,
                'currency' => 'INR',
                'status' => 'failed',
                'method' => 'upi',
                'error_code' => 'BAD_REQUEST_ERROR',
                'error_reason' => 'payment_failed',
                'error_description' => 'Payment was declined.',
            ]]],
        ]);

        $this->call('POST', route('webhooks.payment'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Razorpay-Signature' => $this->signWebhook($body),
            'HTTP_X-Razorpay-Event-Id' => 'evt_FAILED',
        ], $body)->assertOk();

        $this->assertSame(Payment::STATUS_CREATED, $application->payment->fresh()->status);
        $this->assertDatabaseHas('payment_attempts', [
            'gateway_payment_id' => 'pay_FAILED',
            'status' => 'failed',
            'error_reason' => 'payment_failed',
        ]);
    }

    public function test_full_refund_lifecycle_is_idempotent(): void
    {
        $this->enableLiveKeys();
        $application = $this->pendingApplication();
        $payment = $application->payment;
        PaymentService::markPaid($payment, 'pay_TO_REFUND');

        $gateway = Mockery::mock(RazorpayGateway::class);
        $gateway->shouldReceive('createRefund')->once()->andReturn([
            'id' => 'rfnd_TEST1',
            'status' => 'pending',
        ]);
        $this->app->instance(RazorpayGateway::class, $gateway);

        $refund = PaymentService::initiateFullRefund($payment->fresh(), 'Registration rejected');
        $again = PaymentService::initiateFullRefund($payment->fresh(), 'Registration rejected');

        $this->assertSame($refund->id, $again->id);
        $this->assertSame(Payment::STATUS_REFUND_PENDING, $payment->fresh()->status);

        $body = json_encode([
            'event' => 'refund.processed',
            'payload' => ['refund' => ['entity' => [
                'id' => 'rfnd_TEST1',
                'payment_id' => 'pay_TO_REFUND',
                'amount' => 10000,
                'currency' => 'INR',
                'status' => 'processed',
            ]]],
        ]);

        $this->call('POST', route('webhooks.payment'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Razorpay-Signature' => $this->signWebhook($body),
            'HTTP_X-Razorpay-Event-Id' => 'evt_REFUND_1',
        ], $body)->assertOk();

        $this->assertSame(Payment::STATUS_REFUNDED, $payment->fresh()->status);
        $this->assertSame(PaymentRefund::STATUS_PROCESSED, $refund->fresh()->status);
    }

    public function test_signed_payment_receipt_can_be_viewed(): void
    {
        $application = $this->pendingApplication();
        PaymentService::markPaid($application->payment, 'pay_RECEIPT');
        $payment = $application->payment->fresh();

        $url = URL::temporarySignedRoute('payments.receipt', now()->addMinute(), ['payment' => $payment]);

        $this->get($url)
            ->assertOk()
            ->assertSee($payment->receipt_number)
            ->assertSee('pay_RECEIPT');
    }

    public function test_rejected_paid_registration_receives_full_refund(): void
    {
        Mail::fake();
        config(['services.razorpay.key' => null, 'services.razorpay.secret' => null]);
        $application = $this->pendingApplication();
        PaymentService::markPaid($application->payment, 'pay_REJECTED');
        $reviewer = User::factory()->create(['user_id' => 'AD000099']);

        RegistrationReviewService::reject($application->fresh(), $reviewer, 'Eligibility documents were invalid.');

        $this->assertSame(RegistrationApplication::STATUS_REJECTED, $application->fresh()->status);
        $this->assertSame(Payment::STATUS_REFUNDED, $application->payment->fresh()->status);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $application->payment->id,
            'amount' => 100,
            'status' => PaymentRefund::STATUS_PROCESSED,
        ]);
    }

    public function test_config_exposes_webhook_secret(): void
    {
        config(['services.razorpay.webhook_secret' => 'from_env']);

        $this->assertSame('from_env', config('services.razorpay.webhook_secret'));
    }
}
