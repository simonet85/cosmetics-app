<?php

namespace Tests\Feature;

use App\Mail\OrderPaid;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Simonet85\LaravelSasPay\Models\SasPayTransaction;
use Tests\TestCase;

class SasPayCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKOUT_URL = 'https://checkout.saspay.test/pay';

    private function cartWith(Product $product, int $quantity = 1): array
    {
        return ['cart' => [(string) $product->id => ['product_id' => $product->id, 'variant_id' => null, 'quantity' => $quantity]]];
    }

    private function checkoutData(string $method = 'saspay'): array
    {
        return [
            'checkout_token' => \App\Support\CheckoutToken::make(),
            'first_name' => 'Awa',
            'last_name' => 'Koné',
            'email' => 'awa@example.com',
            'phone' => '0701020304',
            'city' => 'Abidjan',
            'quartier' => 'Cocody',
            'payment_method' => $method,
            'billing_same_as_shipping' => '1',
        ];
    }

    private function setting(string $key, string $value): void
    {
        DB::table('settings')->insert([
            'key' => $key,
            'value' => $value,
            'type' => 'text',
            'group' => 'general',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::forget('settings');
    }

    private function fakeSoftpay(string $providerId = 'sp_checkout', string $status = 'pending'): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            '*payments/softpay*' => Http::response(['success' => true, 'data' => [
                'id' => $providerId,
                'status' => $status,
                'checkout_url' => self::CHECKOUT_URL,
            ]]),
        ]);
    }

    public function test_choosing_saspay_creates_the_order_and_transaction_then_opens_the_pending_page(): void
    {
        $this->fakeSoftpay();
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $response = $this->withSession($this->cartWith($product, 2))->post(route('checkout.process'), $this->checkoutData());

        $order = Order::firstOrFail();
        $response->assertRedirect($order->pendingUrl());

        $this->assertSame('saspay', $order->payment_method);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame(3, $product->fresh()->stock);

        $transaction = SasPayTransaction::query()->sole();
        $this->assertSame('sp_checkout', $transaction->provider_id);
        $this->assertSame(self::CHECKOUT_URL, $transaction->checkout_url);
        $this->assertTrue($transaction->payable->is($order));
        $this->assertTrue($order->sasPayPayment->is($transaction));

        // The cart is kept until the payment is confirmed, like MoneyFusion
        $this->assertNotEmpty(session('cart'));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->data()['amount'] === '23000.00'
            && $request->data()['currency'] === 'XOF'
            && $request->data()['country'] === 'CI'
            && $request->data()['customer']['email'] === 'awa@example.com'
            && $request->data()['customer']['phone'] === '0701020304'
            && $request->data()['description'] === 'Commande '.$order->order_number
            && $request->hasHeader('Idempotency-Key', 'order-'.$order->id.'-saspay'));
    }

    public function test_the_pending_page_offers_the_saspay_checkout_link(): void
    {
        $this->fakeSoftpay();
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product))->post(route('checkout.process'), $this->checkoutData());
        $order = Order::firstOrFail();

        $this->get($order->pendingUrl())
            ->assertOk()
            ->assertSee('SasPay')
            ->assertSee(self::CHECKOUT_URL, false);
    }

    public function test_a_gateway_error_leaves_no_order_and_puts_the_stock_back(): void
    {
        Http::swap(new HttpFactory);
        Http::fake(['*payments/softpay*' => Http::response('gateway down', 500)]);
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product, 2))
            ->post(route('checkout.process'), $this->checkoutData())
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('saspay_transactions', 0);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_a_gateway_answer_without_a_provider_id_is_treated_as_a_failure(): void
    {
        $this->fakeSoftpay('');
        $product = Product::factory()->create(['stock' => 5]);

        $this->withSession($this->cartWith($product))
            ->post(route('checkout.process'), $this->checkoutData())
            ->assertSessionHas('error');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('saspay_transactions', 0);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_saspay_can_be_switched_off_while_moneyfusion_stays_on(): void
    {
        $this->setting('payment_saspay_enabled', '0');
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product))
            ->post(route('checkout.process'), $this->checkoutData('saspay'))
            ->assertSessionHasErrors('payment_method');

        $this->assertDatabaseCount('orders', 0);

        Http::swap(new HttpFactory);
        Http::fake(['moneyfusion.test/pay' => Http::response([
            'statut' => true,
            'token' => 'tok_still_on',
            'url' => 'https://pay.moneyfusion.test/checkout/tok_still_on',
        ])]);

        $this->withSession($this->cartWith($product))
            ->post(route('checkout.process'), $this->checkoutData('moneyfusion'))
            ->assertSessionHasNoErrors();

        $this->assertSame('moneyfusion', Order::firstOrFail()->payment_method);
    }

    public function test_moneyfusion_can_be_switched_off_while_saspay_stays_on(): void
    {
        $this->setting('payment_moneyfusion_enabled', '0');
        $this->fakeSoftpay();
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product))
            ->post(route('checkout.process'), $this->checkoutData('moneyfusion'))
            ->assertSessionHasErrors('payment_method');

        $this->assertDatabaseCount('orders', 0);

        $this->withSession($this->cartWith($product))
            ->post(route('checkout.process'), $this->checkoutData('saspay'))
            ->assertSessionHasNoErrors();

        $this->assertSame('saspay', Order::firstOrFail()->payment_method);
        $this->assertDatabaseCount('saspay_transactions', 1);
    }

    public function test_the_status_endpoint_verifies_a_saspay_payment_and_marks_the_order_paid(): void
    {
        Mail::fake();
        $this->fakeSoftpay();
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product))->post(route('checkout.process'), $this->checkoutData());
        $order = Order::firstOrFail();
        $transaction = SasPayTransaction::query()->sole();

        Http::swap(new HttpFactory);
        Http::fake(['*payments/*/verify*' => Http::response(['success' => true, 'data' => [
            'id' => $transaction->provider_id,
            'status' => 'success',
        ]])]);

        $this->get($order->paymentStatusUrl())
            ->assertOk()
            ->assertJsonPath('state', 'paid')
            ->assertJsonPath('redirect', $order->successUrl());

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('processing', $order->status);

        $transaction->refresh();
        $this->assertTrue($transaction->isPaid());
        $this->assertNotNull($transaction->paid_at);

        Mail::assertSent(OrderPaid::class, fn ($mail) => $mail->order->is($order));
    }

    public function test_an_admin_can_check_a_saspay_payment_and_the_order_page_shows_its_details(): void
    {
        Mail::fake();
        $this->fakeSoftpay();
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product))->post(route('checkout.process'), $this->checkoutData());
        $order = Order::firstOrFail();
        $transaction = SasPayTransaction::query()->sole();

        Http::swap(new HttpFactory);
        Http::fake(['*payments/*/verify*' => Http::response(['success' => true, 'data' => [
            'id' => $transaction->provider_id,
            'status' => 'success',
        ]])]);

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSee($transaction->provider_id)
            ->assertSee('N° de transaction SasPay')
            ->assertSee('Vérifier le paiement');

        $this->actingAs($admin)->post(route('admin.orders.check-payment', $order))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'SasPay'));

        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_a_bulk_admin_check_verifies_saspay_orders_too(): void
    {
        Mail::fake();
        $this->fakeSoftpay();
        $product = Product::factory()->create(['price' => 10000, 'stock' => 5]);

        $this->withSession($this->cartWith($product))->post(route('checkout.process'), $this->checkoutData());
        $order = Order::firstOrFail();
        $transaction = SasPayTransaction::query()->sole();

        Http::swap(new HttpFactory);
        Http::fake(['*payments/*/verify*' => Http::response(['success' => true, 'data' => [
            'id' => $transaction->provider_id,
            'status' => 'success',
        ]])]);

        $this->setting('moneyfusion_bulk_check_pause_ms', '0');

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.orders.bulk-check-payments'), ['ids' => [$order->id]])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 paiement(s) vérifié(s)')
                && str_contains($m, '1 payé(s)'));

        $this->assertSame('paid', $order->fresh()->payment_status);
    }
}
