<x-layouts.storefront :title="__('Paiement en cours')" :description="__('Suivi de votre paiement.')" robots="noindex,nofollow">
    <div class="wrap py-8 sm:py-12" data-payment-status data-status-url="{{ $statusUrl }}">
        {{-- Waiting --}}
        <div id="pending-box" class="{{ $failed ? 'hidden' : '' }}">
            <x-storefront.status-page tone="warning" icon="alert" :title="__('Paiement en cours')">
                <p>{{ $order->payment_method === 'saspay'
                    ? __('Nous attendons la confirmation de votre paiement par SasPay. Cette page se met à jour toute seule : vous n\'avez rien à faire.')
                    : __('Nous attendons la confirmation de votre paiement par MoneyFusion. Cette page se met à jour toute seule : vous n\'avez rien à faire.') }}</p>

                @php $payUrl = $order->payment_method === 'saspay' ? $order->sasPayPayment?->checkout_url : $order->moneyfusion_payment_url; @endphp

                @if ($payUrl && $order->payment_status === 'pending')
                    <div class="space-y-2">
                        <x-ui.button :href="$payUrl" target="_blank" rel="noopener">{{ __('Payer maintenant') }}</x-ui.button>
                        <p class="text-sm text-ink-muted">{{ __('Le paiement s\'ouvre dans un nouvel onglet. Gardez cette page ouverte : elle affichera la confirmation dès que le paiement aura été validé.') }}</p>
                    </div>
                @endif

                <p id="pending-message" class="text-sm text-ink-muted" role="status" aria-live="polite">{{ __('Vérification en cours…') }}</p>

                <dl class="tnum grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 border-y border-ink py-3">
                    <dt class="text-ink-muted">{{ __('Commande') }}</dt><dd>{{ $order->order_number }}</dd>
                    <dt class="text-ink-muted">{{ __('Montant') }}</dt><dd>{{ format_fcfa($order->total) }}</dd>
                    <dt class="text-ink-muted">{{ __('E-mail') }}</dt><dd class="break-all">{{ $order->customer_email }}</dd>
                </dl>

                <div class="flex flex-col gap-3 sm:flex-row">
                    <x-ui.button type="button" id="check-now" variant="secondary">{{ __('Vérifier maintenant') }}</x-ui.button>
                    <x-ui.button variant="text" :href="route('home')">{{ __('Retour à l\'accueil') }}</x-ui.button>
                </div>
            </x-storefront.status-page>
        </div>

        {{-- Failed / cancelled --}}
        <div id="failed-box" class="{{ $failed ? '' : 'hidden' }}">
            <x-storefront.status-page tone="danger" icon="alert" :title="__('Le paiement n\'a pas abouti')">
                <p>{{ __('Votre commande :ordernumber a été annulée et aucun montant ne vous a été débité. Si vous avez tout de même payé, votre commande sera rétablie automatiquement dès confirmation.', ['ordernumber' => $order->order_number]) }}</p>
                <div><x-ui.button :href="route('checkout.index')">{{ __('Réessayer le paiement') }}</x-ui.button></div>
            </x-storefront.status-page>
        </div>
    </div>
</x-layouts.storefront>
