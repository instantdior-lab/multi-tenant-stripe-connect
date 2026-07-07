<?php

namespace App\Http\Controllers;

use App\Models\PaymentSession;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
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
            'idempotency_key' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_.:-]+$/'],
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

            // WS8: Para birimi session ile eşleşmeli (yanlış currency ile iade reddedilir)
            $sessionCurrency = strtolower((string) ($paymentSession->currency ?? 'eur'));
            $currency = strtolower((string) ($data['currency'] ?? $sessionCurrency));
            if ($currency !== $sessionCurrency) {
                return $this->error('La devise de remboursement ne correspond pas au paiement.', 422);
            }

            $amountCents = (int) round(((float) $data['amount']) * 100);
            $maxCents = (int) $paymentSession->amount_cents;
            if ($amountCents > $maxCents) {
                return $this->error('Le montant de remboursement dépasse le paiement initial.', 422);
            }

            // WS8: Kümülatif iade tavanı — bu PaymentIntent için daha önce iade edilen tutarı hesaba kat
            // (Stripe da aşırı-iadeyi engeller; bu savunma derinliğidir).
            try {
                $pi = PaymentIntent::retrieve(
                    ['id' => $paymentIntentId, 'expand' => ['latest_charge']],
                    ['stripe_account' => $tenant->stripe_account_id]
                );
                $charge = $pi->latest_charge ?? null;
                $alreadyRefundedCents = ($charge instanceof Charge) ? (int) $charge->amount_refunded : 0;
                if ($alreadyRefundedCents + $amountCents > $maxCents) {
                    return $this->error('Le remboursement cumulé dépasse le paiement initial.', 422);
                }
            } catch (ApiErrorException $e) {
                // Stripe erişilemezse yerel tavan (amountCents<=maxCents) yine geçerli; Stripe son savunma
                Log::warning('Refund cumulative check skipped.', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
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
                'idempotency_key' => (string) $data['idempotency_key'],
            ]);
        } catch (ApiErrorException $e) {
            $status = method_exists($e, 'getHttpStatus') ? (int) $e->getHttpStatus() : 0;
            if ($status < 400 || $status >= 500) {
                $status = 502;
            }
            Log::warning('Refund create failed.', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
            return $this->error('Le remboursement Stripe a échoué.', $status);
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

    public function fee(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        if (!$tenant->stripe_account_id) {
            return $this->error('Stripe Connect is not ready for this tenant.', 400);
        }

        $data = $request->validate([
            'session_id' => ['required', 'string', 'max:255'],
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
            $paymentIntentId = $this->resolvePaymentIntentId($paymentSession, $tenant->stripe_account_id);
            if (!$paymentIntentId) {
                return $this->error('PaymentIntent introuvable pour cette session.', 400);
            }

            $intent = PaymentIntent::retrieve([
                'id' => $paymentIntentId,
                'expand' => ['latest_charge.balance_transaction'],
            ], ['stripe_account' => $tenant->stripe_account_id]);

            $charge = $intent->latest_charge ?? null;
            if (is_string($charge)) {
                $charge = Charge::retrieve([
                    'id' => $charge,
                    'expand' => ['balance_transaction'],
                ], ['stripe_account' => $tenant->stripe_account_id]);
            }

            $balanceTransaction = is_object($charge) ? ($charge->balance_transaction ?? null) : null;
            if (is_string($balanceTransaction)) {
                $balanceTransaction = BalanceTransaction::retrieve($balanceTransaction, ['stripe_account' => $tenant->stripe_account_id]);
            }
            if (!is_object($balanceTransaction)) {
                return $this->error('Frais Stripe introuvables pour ce paiement.', 404);
            }

            $currency = strtoupper((string) ($balanceTransaction->currency ?? $paymentSession->currency ?? 'eur'));

            return response()->json([
                'success' => true,
                'data' => [
                    'fee' => $this->centsToAmount((int) ($balanceTransaction->fee ?? 0)),
                    'net' => $this->centsToAmount((int) ($balanceTransaction->net ?? 0)),
                    'gross' => $this->centsToAmount((int) ($balanceTransaction->amount ?? $paymentSession->amount_cents)),
                    'currency' => $currency,
                    'payment_intent_id' => $paymentIntentId,
                    'balance_transaction_id' => (string) ($balanceTransaction->id ?? ''),
                ],
            ]);
        } catch (ApiErrorException $e) {
            $status = method_exists($e, 'getHttpStatus') ? (int) $e->getHttpStatus() : 0;
            if ($status < 400 || $status >= 500) {
                $status = 502;
            }
            Log::warning('Refund fee lookup failed.', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
            return $this->error('Les frais Stripe n\'ont pas pu être récupérés.', $status);
        }
    }

    private function resolvePaymentIntentId(PaymentSession $paymentSession, string $stripeAccountId): ?string
    {
        $paymentIntentId = $paymentSession->stripe_payment_intent_id;
        if (!$paymentIntentId) {
            $session = CheckoutSession::retrieve($paymentSession->stripe_session_id, ['stripe_account' => $stripeAccountId]);
            $paymentIntentId = is_string($session->payment_intent) ? $session->payment_intent : null;
            if ($paymentIntentId) {
                $paymentSession->stripe_payment_intent_id = $paymentIntentId;
                $paymentSession->save();
            }
        }

        return $paymentIntentId ?: null;
    }

    private function centsToAmount(int $amount): float
    {
        return round($amount / 100, 2);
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
