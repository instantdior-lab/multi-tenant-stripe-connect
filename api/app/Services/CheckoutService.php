<?php

namespace App\Services;

use App\Models\PaymentSession;
use App\Models\RelayEvent;
use App\Models\Tenant;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Stripe;

class CheckoutService
{
    public function __construct(private readonly TenantRelayService $relayService)
    {
        Stripe::setApiKey((string) config('services.stripe.secret'));
        Stripe::setApiVersion('2026-05-27.dahlia');
    }

    public function create(Tenant $tenant, array $data): CheckoutSession
    {
        $mode = $data['mode'] ?? 'payment';
        $currency = strtolower($data['currency'] ?? env('STRIPE_CURRENCY', 'eur'));
        $amountCents = (int) round(((float) $data['amount']) * 100);
        $metadata = $this->metadata($tenant, $data);

        $payload = [
            'mode' => $mode,
            'success_url' => $data['success_url'],
            'cancel_url' => $data['cancel_url'],
            'line_items' => [[
                'price_data' => [
                    'currency' => $currency,
                    'product_data' => ['name' => $data['description']],
                    'unit_amount' => $amountCents,
                ],
                'quantity' => 1,
            ]],
            'metadata' => $metadata,
        ];

        if ($mode === 'subscription') {
            $payload['line_items'][0]['price_data']['recurring'] = [
                'interval' => $data['interval'] ?? 'month',
                'interval_count' => (int) ($data['interval_count'] ?? 1),
            ];
            $payload['subscription_data'] = ['metadata' => $metadata];
        } else {
            $payload['payment_intent_data'] = ['metadata' => $metadata];
        }

        $session = CheckoutSession::create($payload, ['stripe_account' => $tenant->stripe_account_id]);

        PaymentSession::create([
            'tenant_id' => $tenant->id,
            'payment_type' => $data['payment_type'],
            'reference_id' => (string) $data['reference_id'],
            'stripe_session_id' => $session->id,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'status' => 'pending',
            'metadata' => $metadata,
        ]);

        return $session;
    }

    public function confirm(Tenant $tenant, string $sessionId): array
    {
        $session = CheckoutSession::retrieve($sessionId, ['stripe_account' => $tenant->stripe_account_id]);
        $relaySuccess = $this->relayCheckoutSession($session->toArray());

        return [
            'session_id' => $session->id,
            'payment_status' => $session->payment_status,
            'status' => $session->status,
            'relay_success' => $relaySuccess,
        ];
    }

    public function relayCheckoutSession(array $session): bool
    {
        $metadata = $session['metadata'] ?? [];
        if (($metadata['source'] ?? null) !== 'tenant_payment') {
            return false;
        }

        $tenant = $this->tenantFromMetadata($metadata);
        if (!$tenant) {
            return false;
        }

        PaymentSession::where('stripe_session_id', $session['id'] ?? '')
            ->update([
                'stripe_payment_intent_id' => $session['payment_intent'] ?? null,
                'stripe_subscription_id' => $session['subscription'] ?? null,
                'status' => $session['payment_status'] ?? $session['status'] ?? 'unknown',
            ]);

        $alreadySent = RelayEvent::where('tenant_id', $tenant->id)
            ->where('event_type', 'checkout.session.completed')
            ->where('status', 'sent')
            ->where('payload->stripe_session_id', (string) ($session['id'] ?? ''))
            ->exists();
        if ($alreadySent) {
            return true;
        }

        $payload = [
            'event_type' => 'checkout.session.completed',
            'payment_type' => (string) ($metadata['payment_type'] ?? ''),
            'reference_id' => (string) ($metadata['reference_id'] ?? ''),
            'stripe_session_id' => (string) ($session['id'] ?? ''),
            'stripe_subscription_id' => (string) ($session['subscription'] ?? ''),
            'payment_status' => (string) ($session['payment_status'] ?? ''),
            'amount_total' => isset($session['amount_total']) ? round(((int) $session['amount_total']) / 100, 2) : 0,
            'currency' => strtoupper((string) ($session['currency'] ?? 'EUR')),
        ];

        return $this->relayService->post($tenant, $payload);
    }

    public function relaySubscriptionEvent(string $eventType, array $object): bool
    {
        $metadata = $object['metadata'] ?? [];
        if (($metadata['source'] ?? null) !== 'tenant_payment') {
            return false;
        }

        $tenant = $this->tenantFromMetadata($metadata);
        if (!$tenant) {
            return false;
        }

        return $this->relayService->post($tenant, [
            'event_type' => $eventType,
            'payment_type' => (string) ($metadata['payment_type'] ?? ''),
            'reference_id' => (string) ($metadata['reference_id'] ?? ''),
            'stripe_subscription_id' => (string) ($object['id'] ?? $object['subscription'] ?? ''),
            'status' => (string) ($object['status'] ?? ''),
            'cancel_at_period_end' => !empty($object['cancel_at_period_end']),
            'canceled_at' => isset($object['canceled_at']) ? (string) $object['canceled_at'] : '',
            'amount_total' => isset($object['amount_paid']) ? round(((int) $object['amount_paid']) / 100, 2) : 0,
            'currency' => strtoupper((string) ($object['currency'] ?? 'EUR')),
        ]);
    }

    public function relayInvoiceEvent(string $eventType, array $invoice, ?array $subscription = null): bool
    {
        $metadata = $subscription['metadata'] ?? $invoice['metadata'] ?? [];
        if (($metadata['source'] ?? null) !== 'tenant_payment') {
            return false;
        }

        $tenant = $this->tenantFromMetadata($metadata);
        if (!$tenant) {
            return false;
        }

        return $this->relayService->post($tenant, [
            'event_type' => $eventType,
            'payment_type' => (string) ($metadata['payment_type'] ?? ''),
            'reference_id' => (string) ($metadata['reference_id'] ?? ''),
            'stripe_subscription_id' => (string) ($invoice['subscription'] ?? $subscription['id'] ?? ''),
            'stripe_invoice_id' => (string) ($invoice['id'] ?? ''),
            'billing_reason' => (string) ($invoice['billing_reason'] ?? ''),
            'status' => (string) ($subscription['status'] ?? $invoice['status'] ?? ''),
            'amount_total' => isset($invoice['amount_paid']) ? round(((int) $invoice['amount_paid']) / 100, 2) : 0,
            'currency' => strtoupper((string) ($invoice['currency'] ?? 'EUR')),
        ]);
    }

    private function metadata(Tenant $tenant, array $data): array
    {
        $metadata = [
            'source' => 'tenant_payment',
            'tenant_id' => (string) $tenant->id,
            'portal_customer_site_id' => (string) $tenant->portal_customer_site_id,
            'tenant_key' => $tenant->tenant_key,
            'tenant_domain' => $tenant->domain,
            'payment_type' => $data['payment_type'],
            'reference_id' => (string) $data['reference_id'],
        ];

        foreach (($data['metadata'] ?? []) as $key => $value) {
            if (is_scalar($value) && preg_match('/^[a-zA-Z0-9_\-]{1,40}$/', (string) $key)) {
                $metadata['extra_' . $key] = (string) $value;
            }
        }

        return $metadata;
    }

    private function tenantFromMetadata(array $metadata): ?Tenant
    {
        return Tenant::where('tenant_key', $metadata['tenant_key'] ?? '')
            ->where('id', (int) ($metadata['tenant_id'] ?? 0))
            ->first();
    }
}
