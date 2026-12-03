<?php

namespace App\Listeners;

use App\Models\Order;
use App\Services\OrderPayments;
use App\Services\SasPayGateway;
use Illuminate\Support\Facades\Log;
use Simonet85\LaravelSasPay\Enums\TransactionStatus;
use Simonet85\LaravelSasPay\Events\SasPayPaymentFailed;
use Simonet85\LaravelSasPay\Events\SasPayPaymentRequiresVerification;
use Simonet85\LaravelSasPay\Events\SasPayPaymentSucceeded;
use Simonet85\LaravelSasPay\Models\SasPayTransaction;
use Throwable;

/**
 * Applies a SasPay webhook outcome to the order behind the transaction.
 *
 * The package already verified the signature and moved the local transaction through a guarded
 * transition; this listener only maps that status onto the order and its emails. Idempotent:
 * OrderPayments only acts on the first outcome it sees.
 */
class ApplySasPayOutcome
{
    public function __construct(private OrderPayments $orderPayments) {}

    public function handle(SasPayPaymentSucceeded|SasPayPaymentFailed|SasPayPaymentRequiresVerification $event): void
    {
        $transaction = $event->transaction;

        if ($event instanceof SasPayPaymentRequiresVerification) {
            $transaction = $this->verify($transaction);

            if ($transaction === null || $transaction->statusValue() !== TransactionStatus::Paid) {
                return;
            }
        }

        $order = $transaction->payable;

        if (! $order instanceof Order) {
            return;
        }

        match ($transaction->statusValue()) {
            TransactionStatus::Paid => $this->orderPayments->markPaid($order),
            TransactionStatus::Failed => $this->orderPayments->markFailed($order),
            TransactionStatus::Cancelled => $this->orderPayments->markCancelled($order),
            TransactionStatus::Expired => $this->orderPayments->markExpired($order),
            default => null,
        };
    }

    /**
     * "Verify before deliver": the signed webhook only announced a success. Ask the API; when it
     * cannot be reached the transaction stays in processing for `saspay:verify-pending`.
     */
    private function verify(SasPayTransaction $transaction): ?SasPayTransaction
    {
        try {
            return app(SasPayGateway::class)->verify($transaction);
        } catch (Throwable $exception) {
            Log::warning('SasPay verify before deliver failed', [
                'provider_id' => $transaction->provider_id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
