<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Simonet85\LaravelSasPay\Enums\TransactionStatus;
use Simonet85\LaravelSasPay\Models\SasPayTransaction;
use Throwable;

/**
 * Asks SasPay for the real status of an order's payment and applies a verified outcome to the order.
 *
 * Shared by the pending page, the customer's "check now" and the admin button. It answers with the
 * PaymentVerifier outcome words so both gateways can feed the same pages and controllers.
 */
class SasPayPaymentVerifier
{
    public function __construct(private SasPayGateway $gateway, private OrderPayments $orderPayments) {}

    /**
     * Verify the latest SasPay transaction of an order. Returns null when the order has none.
     * $minSecondsBetweenChecks limits how often the API is actually called while a page polls.
     */
    public function verifyOrder(Order $order, int $minSecondsBetweenChecks = 0): ?string
    {
        $transaction = SasPayTransaction::query()->forPayable($order)->latest('id')->first();

        if (! $transaction) {
            return null;
        }

        if ($transaction->isPaid()) {
            return $this->apply($transaction, $order);
        }

        if ($minSecondsBetweenChecks > 0 && ! Cache::add("saspay-check:{$transaction->id}", true, $minSecondsBetweenChecks)) {
            return $this->outcomeOf($transaction);
        }

        try {
            $transaction = $this->gateway->verify($transaction);
        } catch (Throwable $e) {
            Log::warning('SasPay verify: check failed', [
                'provider_id' => $transaction->provider_id,
                'error' => $e->getMessage(),
            ]);

            return PaymentVerifier::ERROR;
        }

        return $this->apply($transaction, $order);
    }

    /** Make the order reflect the (verified) state of the transaction. Idempotent. */
    public function apply(SasPayTransaction $transaction, ?Order $order): string
    {
        $outcome = $this->outcomeOf($transaction);

        if ($order) {
            match ($transaction->statusValue()) {
                TransactionStatus::Paid => $this->orderPayments->markPaid($order),
                TransactionStatus::Failed => $this->orderPayments->markFailed($order),
                TransactionStatus::Cancelled => $this->orderPayments->markCancelled($order),
                TransactionStatus::Expired => $this->orderPayments->markExpired($order),
                default => null,
            };
        }

        return $outcome;
    }

    private function outcomeOf(SasPayTransaction $transaction): string
    {
        return match ($transaction->statusValue()) {
            TransactionStatus::Paid => PaymentVerifier::PAID,
            TransactionStatus::Failed => PaymentVerifier::FAILED,
            TransactionStatus::Cancelled, TransactionStatus::Expired => PaymentVerifier::CANCELLED,
            default => PaymentVerifier::PENDING,
        };
    }
}
