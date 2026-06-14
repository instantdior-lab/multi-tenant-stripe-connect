<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class VerifyTenantSignature
{
    public function handle(Request $request, Closure $next): Response|JsonResponse
    {
        $tenantKey = (string) $request->header('X-Tenant-Key', '');
        $timestamp = (string) $request->header('X-SEOS-Timestamp', '');
        $signature = (string) $request->header('X-SEOS-Signature', '');
        $tenantSecret = (string) $request->header('X-Tenant-Secret', '');

        $payload = $request->json()->all();
        if ($tenantKey === '' && isset($payload['tenant_key'])) {
            $tenantKey = (string) $payload['tenant_key'];
        }
        if ($timestamp === '' && isset($payload['timestamp'])) {
            $timestamp = (string) $payload['timestamp'];
        }
        if ($signature === '' && isset($payload['signature'])) {
            $signature = (string) $payload['signature'];
        }

        if ($tenantKey === '' || $timestamp === '' || $signature === '' || abs(time() - (int) $timestamp) > 300) {
            return response()->json(['success' => false, 'message' => 'Invalid tenant signature headers.'], 401);
        }

        $tenant = Tenant::where('tenant_key', $tenantKey)->first();
        if (!$tenant || !in_array($tenant->status, ['provisioned', 'active'], true)) {
            return response()->json(['success' => false, 'message' => 'Tenant is not active.'], 403);
        }

        $tenantSecretPlain = Crypt::decryptString($tenant->tenant_secret_encrypted);
        $expected = hash_hmac('sha256', $timestamp . '.' . $request->getContent(), $tenantSecretPlain);
        if (hash_equals($expected, $signature)) {
            $request->attributes->set('tenant', $tenant);
            return $next($request);
        }

        if (isset($payload['signature'])) {
            $legacyPayload = $payload;
            unset($legacyPayload['signature']);
            ksort($legacyPayload);
            $legacyExpected = hash_hmac('sha256', http_build_query($legacyPayload), $tenantSecretPlain);
            if (hash_equals($legacyExpected, $signature)) {
                $request->attributes->set('tenant', $tenant);
                return $next($request);
            }
        }

        // Temporary bootstrap support for existing PHP clients.
        if ($tenantSecret !== '' && Hash::check($tenantSecret, $tenant->tenant_secret_hash)) {
            $request->attributes->set('tenant', $tenant);
            return $next($request);
        }

        return response()->json(['success' => false, 'message' => 'Invalid tenant signature.'], 401);
    }
}
