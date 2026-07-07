<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;

class CheckoutController
{
    public function create(Request $request, CheckoutService $checkout): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        if (!$tenant->stripe_account_id || !$tenant->stripe_charges_enabled) {
            return $this->error('Stripe Connect is not ready for this tenant.', 400);
        }

        $data = $request->validate([
            'payment_type' => ['required', 'string', 'max:80'],
            'reference_id' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0.5'],
            'currency' => ['nullable', 'string', 'size:3'],
            'description' => ['required', 'string', 'max:255'],
            'success_url' => ['required', 'string', 'max:500'],
            'cancel_url' => ['required', 'string', 'max:500'],
            'mode' => ['nullable', 'string', 'in:payment,subscription'],
            'interval' => ['nullable', 'string', 'in:day,week,month,year'],
            'interval_count' => ['nullable', 'integer', 'min:1', 'max:12'],
            'metadata' => ['nullable', 'array'],
        ]);

        foreach (['success_url', 'cancel_url'] as $field) {
            $candidate = str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_placeholder', (string) $data[$field]);
            // GÜVENLİK: yalnızca http/https şemasına izin ver (javascript:/data:/ftp: reddedilir)
            $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
            if (!filter_var($candidate, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                return $this->error('URL de retour invalide.', 422);
            }
        }

        try {
            $session = $checkout->create($tenant, $data);
        } catch (ApiErrorException $e) {
            Log::warning('Checkout create failed.', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
            return $this->error('La session de paiement n\'a pas pu être créée.', 400);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'checkout_url' => $session->url,
                'session_id' => $session->id,
                'stripe_account_id' => $tenant->stripe_account_id,
                'checkout_mode' => 'connected_account_direct',
            ],
        ]);
    }

    public function confirm(Request $request, CheckoutService $checkout): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'session_id' => ['required', 'string', 'max:255'],
        ]);

        if (!$tenant->stripe_account_id) {
            return $this->error('Stripe Connect is not ready for this tenant.', 400);
        }

        try {
            return response()->json(['success' => true, 'data' => $checkout->confirm($tenant, $data['session_id'])]);
        } catch (ApiErrorException $e) {
            Log::warning('Checkout confirm failed.', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
            return $this->error('La confirmation du paiement a échoué.', 400);
        }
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
