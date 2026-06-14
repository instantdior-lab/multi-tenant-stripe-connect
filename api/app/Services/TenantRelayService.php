<?php

namespace App\Services;

use App\Models\RelayEvent;
use App\Models\Tenant;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TenantRelayService
{
    public function post(Tenant $tenant, array $payload): bool
    {
        $payload['timestamp'] = time();
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }

        $relay = RelayEvent::create([
            'tenant_id' => $tenant->id,
            'event_type' => (string) ($payload['event_type'] ?? 'unknown'),
            'target_url' => $tenant->relay_url,
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
        ]);

        try {
            $secret = Crypt::decryptString($tenant->tenant_secret_encrypted);
            $signature = hash_hmac('sha256', $json, $secret);
            $response = Http::timeout(12)
                ->withHeaders(['X-Portal-Signature' => $signature])
                ->withBody($json, 'application/json')
                ->post($tenant->relay_url);

            $relay->attempts = 1;
            if ($response->successful()) {
                $relay->status = 'sent';
                $relay->save();
                return true;
            }

            $relay->status = 'failed';
            $relay->last_error = 'HTTP ' . $response->status() . ': ' . $response->body();
            $relay->next_retry_at = now()->addMinutes(5);
            $relay->save();

            Log::warning('Tenant relay failed.', [
                'tenant_id' => $tenant->id,
                'event_type' => $payload['event_type'] ?? null,
                'status' => $response->status(),
            ]);
        } catch (\Throwable $e) {
            $relay->attempts = 1;
            $relay->status = 'failed';
            $relay->last_error = $e->getMessage();
            $relay->next_retry_at = now()->addMinutes(5);
            $relay->save();

            Log::warning('Tenant relay exception.', [
                'tenant_id' => $tenant->id,
                'event_type' => $payload['event_type'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
