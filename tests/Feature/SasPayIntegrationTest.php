<?php

namespace Tests\Feature;

use App\Mail\OrderPaid;
use App\Mail\PaymentFailed;
use App\Models\Order;
use App\Services\SasPayGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Simonet85\LaravelSasPay\Enums\TransactionStatus;
use Simonet85\LaravelSasPay\Models\SasPayTransaction;
use Tests\TestCase;

class SasPayIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_cosmetics_test';

    private function order(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'total' => 23000,
            'customer_email' => 'awa@example.com',
            'customer_phone' => '0701020304',
        ], $overrides));
    }

    /**
     * Start a payment through the gateway with a faked softpay answer, then reset the HTTP fake
     * so each test records only its own calls.
     *
     * @return array{0: Order, 1: SasPayTransaction}
     */
    private function startedPayment(array $overrides = []): array
    {
        Http::swap(new HttpFactory);
        Http::fake([
            '*payments/softpay*' => Http::response(['success' => true, 'data' => [
                'id' => 'sp_'.uniqid(),
                'status' => 'pending',
                'checkout_url' => 'https://checkout.saspay.test/pay',
            ]]),
        ]);

        $order = $this->order($overrides);
        $transaction = app(SasPayGateway::class)->startPayment($order);

        Http::swap(new HttpFactory);

        return [$order, $transaction];
    }

    private function deliver(array $payload, bool $validSignature = true): TestResponse
    {
        $body = json_encode($payload);
        $timestamp = (string) time();
        $signature = $validSignature ? hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET) : 'deadbeef';

        return $this->call('POST', '/api/saspay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
        ], $body);
    }

    private function paymentEvent(string $event, SasPayTransaction $transaction, array $overrides = []): array
    {
        return [
            'event' => $event,
            'data' => array_merge([
                'id' => $transaction->provider_id,
                'status' => 'success',
                'amount' => (string) $transaction->amount,
                'currency' => $transaction->currency,
            ], $overrides),
        ];
    }

    public function test_starting_a_payment_stores_a_transaction_linked_to_the_order(): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            '*payments/softpay*' => Http::response(['success' => true, 'data' => [
                'id' => 'sp_123',
                'status' => 'pending',
                'checkout_url' => 'https://checkout.saspay.test/pay',
            ]]),
        ]);

        $order = $this->order();
        $transaction = app(SasPayGateway::class)->startPayment($order);

        Http::assertSent(function (Request $request) use ($order) {
            return $request->method() === 'POST'
                && $request->data()['amount'] === '23000.00'
                && $request->data()['currency'] === 'XOF'
                && $request->data()['description'] === 'Commande '.$order->order_number
                && $request->hasHeader('Idempotency-Key', 'order-'.$order->id.'-saspay');
        });

        $this->assertSame('sp_123', $transaction->provider_id);
        $this->assertSame(TransactionStatus::Pending, $transaction->statusValue());
        $this->assertSame('https://checkout.saspay.test/pay', $transaction->checkout_url);
        $this->assertTrue($transaction->payable->is($order));

        // Asking twice for the same order returns the stored row without a second API call
        $again = app(SasPayGateway::class)->startPayment($order);

        $this->assertTrue($again->is($transaction));
        $this->assertSame(1, SasPayTransaction::query()->count());
        Http::assertSentCount(1);
    }

    public function test_a_signed_paid_webhook_marks_the_order_paid_and_emails_the_customer(): void
    {
        Mail::fake();
        [$order, $transaction] = $this->startedPayment();

        $this->deliver($this->paymentEvent('transaction.completed', $transaction))
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('processing', $order->status);

        $transaction->refresh();
        $this->assertTrue($transaction->isPaid());
        $this->assertNotNull($transaction->paid_at);

        Mail::assertSent(OrderPaid::class, fn ($mail) => $mail->hasTo('awa@example.com') && $mail->order->is($order));
        Mail::assertSentCount(1);
    }

    public function test_an_unsigned_webhook_is_rejected_and_leaves_the_order_pending(): void
    {
        Mail::fake();
        [$order, $transaction] = $this->startedPayment();

        $this->deliver($this->paymentEvent('transaction.completed', $transaction), validSignature: false)
            ->assertStatus(401);

        $order->refresh();
        $this->assertSame('pending', $order->payment_status);
        $this->assertTrue($transaction->fresh()->statusValue() === TransactionStatus::Pending);
        Mail::assertNothingSent();
    }

    public function test_an_amount_mismatch_never_marks_the_order_paid(): void
    {
        Mail::fake();
        [$order, $transaction] = $this->startedPayment();

        $this->deliver($this->paymentEvent('transaction.completed', $transaction, ['amount' => '22900.00']))
            ->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertTrue($transaction->fresh()->statusValue() === TransactionStatus::Pending);
        Mail::assertNothingSent();
    }

    public function test_a_failed_webhook_cancels_the_unpaid_order(): void
    {
        Mail::fake();
        [$order, $transaction] = $this->startedPayment();

        $this->deliver($this->paymentEvent('transaction.failed', $transaction, ['status' => 'failure']))
            ->assertOk();

        $order->refresh();
        $this->assertSame('failed', $order->payment_status);
        $this->assertSame('cancelled', $order->status);
        $this->assertTrue($transaction->fresh()->statusValue() === TransactionStatus::Failed);

        Mail::assertSent(PaymentFailed::class, fn ($mail) => $mail->order->is($order));
    }

    public function test_verify_before_deliver_confirms_with_the_api_before_crediting(): void
    {
        Mail::fake();
        config(['saspay.webhook.require_verification' => true]);
        [$order, $transaction] = $this->startedPayment();

        Http::fake([
            '*payments/*/verify*' => Http::response(['success' => true, 'data' => [
                'id' => $transaction->provider_id,
                'status' => 'success',
            ]]),
        ]);

        $this->deliver($this->paymentEvent('transaction.completed', $transaction))->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/verify/'));

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);

        $transaction->refresh();
        $this->assertTrue($transaction->isPaid());
        $this->assertNotNull($transaction->verified_at);
        Mail::assertSent(OrderPaid::class);
    }

    public function test_a_duplicate_delivery_credits_the_order_once(): void
    {
        Mail::fake();
        [$order, $transaction] = $this->startedPayment();

        $payload = $this->paymentEvent('transaction.completed', $transaction);

        $this->deliver($payload)->assertOk();
        $this->deliver($payload)->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        Mail::assertSent(OrderPaid::class);
        Mail::assertSentCount(1);
    }
}
