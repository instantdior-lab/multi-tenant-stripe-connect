<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PortalCallbackService
{
    public function sendTenantStatus(Tenant $tenant): bool
    {
        $secret = (string) config('services.portal.callback_secret');
        if ($secret === '' || !$tenant->portal_callback_url) {
            return false;
        }

        $payload = [
            'portal_customer_site_id' => $tenant->portal_customer_site_id,
            'tenant_key' => $tenant->tenant_key,
            'stripe_account_id' => $tenant->stripe_account_id,
            'stripe_charges_enabled' => $tenant->stripe_charges_enabled,
            'stripe_payouts_enabled' => $tenant->stripe_payouts_enabled,
            'stripe_details_submitted' => $tenant->stripe_details_submitted,
            'status' => ($tenant->stripe_charges_enabled && $tenant->stripe_details_submitted) ? 'active' : 'pending',
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $json, $secret);

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-SEOS-Timestamp' => $timestamp,
                    'X-SEOS-Signature' => $signature,
                ])
                ->withBody($json, 'application/json')
                ->post($tenant->portal_callback_url);

            if ($response->successful()) {
                return true;
            }

            Log::warning('Portal tenant status callback failed.', [
                'tenant_id' => $tenant->id,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Portal tenant status callback exception.', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
