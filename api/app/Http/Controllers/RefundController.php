<?php

namespace App\Http\Controllers;

use App\Models\PaymentSession;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Exception\ApiErrorException;
use Stripe\Refund;
use Stripe\Stripe;

class RefundController
{
    public function create(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        if (!$tenant->stripe_account_id) {
            return $this->error('Stripe Connect is not ready for this tenant.', 400);
        }

        $data = $request->validate([
            'session_id' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.5'],
            'currency' => ['nullable', 'string', 'size:3'],
            'reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'metadata' => ['nullable', 'array'],
        ]);

        $paymentSession = PaymentSession::where('tenant_id', $tenant->id)
            ->where('stripe_session_id', $data['session_id'])
            ->first();
        if (!$paymentSession) {
            return $this->error('Session de paiement introuvable.', 404);
        }

        Stripe::setApiKey((string) config('services.stripe.secret'));
        Stripe::setApiVersion('2026-05-27.dahlia');

        try {
            $paymentIntentId = $paymentSession->stripe_payment_intent_id;
            if (!$paymentIntentId) {
                $session = CheckoutSession::retrieve($paymentSession->stripe_session_id, ['stripe_account' => $tenant->stripe_account_id]);
                $paymentIntentId = is_string($session->payment_intent) ? $session->payment_intent : null;
                if ($paymentIntentId) {
                    $paymentSession->stripe_payment_intent_id = $paymentIntentId;
                    $paymentSession->save();
                }
            }

            if (!$paymentIntentId) {
                return $this->error('PaymentIntent introuvable pour cette session.', 400);
            }

            $currency = strtolower((string) ($data['currency'] ?? $paymentSession->currency ?? 'eur'));
            $amountCents = (int) round(((float) $data['amount']) * 100);
            $maxCents = (int) $paymentSession->amount_cents;
            if ($amountCents > $maxCents) {
                return $this->error('Le montant de remboursement dépasse le paiement initial.', 422);
            }

            $metadata = [
                'source' => 'tenant_refund',
                'tenant_id' => (string) $tenant->id,
                'tenant_key' => $tenant->tenant_key,
                'payment_type' => $paymentSession->payment_type,
                'reference_id' => $paymentSession->reference_id,
            ];
            foreach (($data['metadata'] ?? []) as $key => $value) {
                if (is_scalar($value) && preg_match('/^[a-zA-Z0-9_\-]{1,40}$/', (string) $key)) {
                    $metadata['extra_' . $key] = (string) $value;
                }
            }

            $refund = Refund::create([
                'payment_intent' => $paymentIntentId,
                'amount' => $amountCents,
                'metadata' => $metadata,
            ], [
                'stripe_account' => $tenant->stripe_account_id,
                'idempotency_key' => (string) ($data['idempotency_key'] ?? ('refund_' . $tenant->id . '_' . $paymentSession->stripe_session_id . '_' . $amountCents . '_' . bin2hex(random_bytes(8)))),
            ]);
        } catch (ApiErrorException $e) {
            $status = method_exists($e, 'getHttpStatus') ? (int) $e->getHttpStatus() : 0;
            if ($status < 400 || $status >= 500) {
                $status = 502;
            }
            return $this->error($e->getMessage(), $status);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'refund_id' => $refund->id,
                'status' => $refund->status,
                'amount' => round(((int) $refund->amount) / 100, 2),
                'currency' => strtoupper($currency),
                'payment_intent_id' => $paymentIntentId,
            ],
        ]);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'error' => ['message' => $message],
        ], $status);
    }
}
