<?php

namespace App\Http\Controllers;

use App\Models\StripeEvent;
use App\Models\Tenant;
use App\Services\PortalCallbackService;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Stripe;
use Stripe\Subscription;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeWebhookController
{
    public function __invoke(Request $request, PortalCallbackService $portalCallback, CheckoutService $checkout): JsonResponse
    {
        $secret = (string) config('services.stripe.connect_webhook_secret');
        if ($secret === '') {
            return response()->json(['success' => false, 'message' => 'Webhook secret is not configured.'], 503);
        }

        $payload = $request->getContent();
        $signature = (string) $request->header('Stripe-Signature', '');

        try {
            Stripe::setApiKey((string) config('services.stripe.secret'));
            $event = Webhook::constructEvent($payload, $signature, $secret);
        } catch (UnexpectedValueException|SignatureVerificationException $e) {
            Log::warning('Invalid Stripe Connect webhook.', ['error' => $e->getMessage()]);
            $portalCallback->sendHealthEvent('stripe_webhook_invalid', 'warning', $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Invalid webhook.'], 400);
        }

        $eventArray = $event->toArray();
        $accountId = $eventArray['account'] ?? ($eventArray['data']['object']['id'] ?? null);
        $tenant = $accountId ? Tenant::where('stripe_account_id', $accountId)->first() : null;

        $storedEvent = StripeEvent::firstOrCreate(
            ['stripe_event_id' => $event->id],
            [
                'tenant_id' => $tenant?->id,
                'type' => $event->type,
                'payload' => $eventArray,
            ]
        );

        // WS7: Atomik claim — aynı event.id'nin eşzamanlı iki teslimatı çift işlenmesin.
        // `stripe_event_id` UNIQUE olduğundan tek satır vardır; yalnızca processed_at NULL iken
        // sahipleniriz. 0 dönerse başka bir teslimat işliyor/işlemiş → duplicate.
        $claimed = StripeEvent::whereKey($storedEvent->getKey())
            ->whereNull('processed_at')
            ->update(['processed_at' => now()]);
        if ($claimed === 0) {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

        // Relay başarısız olursa claim'i geri al (processed_at = null) ki Stripe yeniden teslim
        // ettiğinde tekrar işlenebilsin.
        $releaseClaim = function () use ($storedEvent) {
            StripeEvent::whereKey($storedEvent->getKey())->update(['processed_at' => null]);
        };

        if ($event->type === 'account.updated') {
            $account = $eventArray['data']['object'] ?? [];
            $tenant = Tenant::where('stripe_account_id', $account['id'] ?? '')->first();
            if ($tenant) {
                $tenant->forceFill([
                    'stripe_charges_enabled' => (bool) ($account['charges_enabled'] ?? false),
                    'stripe_payouts_enabled' => (bool) ($account['payouts_enabled'] ?? false),
                    'stripe_details_submitted' => (bool) ($account['details_submitted'] ?? false),
                    'status' => !empty($account['charges_enabled']) && !empty($account['details_submitted']) ? 'active' : 'provisioned',
                ])->save();

                StripeEvent::whereKey($storedEvent->getKey())->update(['tenant_id' => $tenant->id]);
                $portalCallback->sendTenantStatus($tenant->fresh());
            }
        }

        if ($event->type === 'checkout.session.completed') {
            $sessionObject = $eventArray['data']['object'] ?? [];
            if (($sessionObject['metadata']['source'] ?? null) === 'tenant_payment' && !$checkout->relayCheckoutSession($sessionObject)) {
                $releaseClaim();
                $portalCallback->sendHealthEvent('stripe_relay_failed', 'error', 'Relay of checkout.session.completed to tenant site failed.', ['stripe_event_id' => $event->id], $tenant);
                return response()->json(['success' => false, 'message' => 'Tenant relay failed.'], 503);
            }
        }

        if (in_array($event->type, ['customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted'], true)) {
            $subscriptionObject = $eventArray['data']['object'] ?? [];
            if (($subscriptionObject['metadata']['source'] ?? null) === 'tenant_payment' && !$checkout->relaySubscriptionEvent($event->type, $subscriptionObject)) {
                $releaseClaim();
                $portalCallback->sendHealthEvent('stripe_relay_failed', 'error', "Relay of {$event->type} to tenant site failed.", ['stripe_event_id' => $event->id], $tenant);
                return response()->json(['success' => false, 'message' => 'Tenant relay failed.'], 503);
            }
        }

        if (in_array($event->type, ['invoice.paid', 'invoice.payment_failed'], true)) {
            $invoice = $eventArray['data']['object'] ?? [];
            $subscription = null;
            if (!empty($invoice['subscription']) && !empty($eventArray['account'])) {
                try {
                    $subscription = Subscription::retrieve((string) $invoice['subscription'], ['stripe_account' => $eventArray['account']]);
                    $subscription = $subscription->toArray();
                } catch (\Throwable $e) {
                    Log::warning('Stripe subscription retrieve failed for invoice relay.', [
                        'invoice_id' => $invoice['id'] ?? null,
                        'subscription_id' => $invoice['subscription'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            $metadata = $subscription['metadata'] ?? $invoice['metadata'] ?? [];
            if (($metadata['source'] ?? null) === 'tenant_payment' && !$checkout->relayInvoiceEvent($event->type, $invoice, $subscription)) {
                $releaseClaim();
                $portalCallback->sendHealthEvent('stripe_relay_failed', 'error', "Relay of {$event->type} to tenant site failed.", ['stripe_event_id' => $event->id, 'invoice_id' => $invoice['id'] ?? null], $tenant);
                return response()->json(['success' => false, 'message' => 'Tenant relay failed.'], 503);
            }
        }

        // processed_at atomik claim aşamasında zaten ayarlandı (WS7).
        return response()->json(['success' => true]);
    }
}
