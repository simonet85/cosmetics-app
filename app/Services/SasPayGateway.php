<?php

namespace App\Services;

use App\Models\Order;
use Simonet85\LaravelSasPay\Enums\TransactionKind;
use Simonet85\LaravelSasPay\Enums\TransactionStatus;
use Simonet85\LaravelSasPay\Facades\SasPay;
use Simonet85\LaravelSasPay\Models\SasPayTransaction;

/**
 * Starts a SasPay payment for an order and mirrors the outcome back onto it.
 *
 * The local row keeps the provider id used by the signed webhook to find the order, the amount
 * the webhook must confirm, and the payable link that the event listener uses to settle it.
 */
class SasPayGateway
{
    public const COUNTRY = 'CI';

    public const NETWORK = 'wave_ci';

    /**
     * @param  array{country?: string, network?: string, currency?: string}  $options
     */
    public function startPayment(Order $order, array $options = []): SasPayTransaction
    {
        $idempotencyKey = 'order-'.$order->id.'-saspay';

        $existing = SasPayTransaction::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing instanceof SasPayTransaction) {
            return $existing;
        }

        $amount = number_format((float) $order->total, 2, '.', '');
        $currency = $options['currency'] ?? config('saspay.default_currency', 'XOF');
        $country = $options['country'] ?? self::COUNTRY;
        $network = $options['network'] ?? self::NETWORK;

        $shipping = $order->shipping_address ?? [];

        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'country' => $country,
            'network' => $network,
            'description' => 'Commande '.$order->order_number,
            'customer' => array_filter([
                'email' => $order->customer_email,
                'phone' => $order->customer_phone,
                'first_name' => $shipping['first_name'] ?? null,
                'last_name' => $shipping['last_name'] ?? null,
            ]),
        ];

        $payment = SasPay::softpay($payload, $idempotencyKey);

        return SasPayTransaction::query()->createOrFirst(
            ['idempotency_key' => $idempotencyKey],
            [
                'provider_id' => (string) ($payment['id'] ?? ''),
                'kind' => TransactionKind::Payin,
                'status' => TransactionStatus::fromApi($payment['status'] ?? null),
                'provider_status' => $payment['status'] ?? null,
                'amount' => $amount,
                'currency' => $currency,
                'country' => $country,
                'method' => $network,
                'customer_name' => trim(($shipping['first_name'] ?? '').' '.($shipping['last_name'] ?? '')) ?: null,
                'customer_email' => $order->customer_email,
                'customer_phone' => $order->customer_phone,
                'description' => $payload['description'],
                'checkout_url' => $payment['checkout_url'] ?? null,
                'payload' => $payload,
                'response' => $payment,
                'payable_type' => $order->getMorphClass(),
                'payable_id' => $order->getKey(),
            ],
        );
    }

    /**
     * Ask SasPay for the authoritative status and store it on the local row.
     * Returns the refreshed transaction; an unknown status leaves it untouched.
     */
    public function verify(SasPayTransaction $transaction): SasPayTransaction
    {
        $data = $transaction->kind === TransactionKind::Payout
            ? SasPay::verifyPayout($transaction->provider_id)
            : SasPay::verifyPayment($transaction->provider_id);

        $status = TransactionStatus::fromApi($data['status'] ?? null);

        $attributes = [
            'provider_status' => $data['status'] ?? null,
            'last_checked_at' => now(),
        ];

        if ($status === TransactionStatus::Paid) {
            $attributes['paid_at'] = now();

            if ($transaction->requires_verification || config('saspay.webhook.require_verification')) {
                $attributes['verified_at'] = now();
            }
        }

        if ($status === TransactionStatus::Failed) {
            $attributes['failed_at'] = now();
        }

        $transaction->transitionTo($status, $attributes);

        return $transaction->fresh() ?? $transaction;
    }
}
