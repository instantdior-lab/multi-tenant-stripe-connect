<?php

namespace App\Http\Controllers;

use App\Models\StripeEvent;
use App\Models\Tenant;
use App\Services\PortalCallbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Stripe;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeWebhookController
{
    public function __invoke(Request $request, PortalCallbackService $portalCallback): JsonResponse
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

        if ($storedEvent->processed_at) {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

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

                $storedEvent->tenant_id = $tenant->id;
                $portalCallback->sendTenantStatus($tenant->fresh());
            }
        }

        $storedEvent->processed_at = now();
        $storedEvent->save();

        return response()->json(['success' => true]);
    }
}
