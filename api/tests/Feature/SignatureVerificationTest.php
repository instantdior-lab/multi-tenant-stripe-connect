<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SignatureVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_endpoint_rejects_missing_or_invalid_signatures(): void
    {
        $this->postJson('/api/v1/tenants/provision', [])->assertStatus(401);

        $body = json_encode(['domain' => 'shop.example.com']);
        $expiredHeaders = $this->signPortalRequest($body, 'test-portal-secret', time() - 600);
        $this->postJson('/api/v1/tenants/provision', ['domain' => 'shop.example.com'], $expiredHeaders)
            ->assertStatus(401);

        $badHeaders = $this->signPortalRequest($body, 'wrong-secret');
        $this->postJson('/api/v1/tenants/provision', ['domain' => 'shop.example.com'], $badHeaders)
            ->assertStatus(401);
    }

    public function test_tenant_endpoint_enforces_signature_and_blocks_replay(): void
    {
        $secret = 'tenant-super-secret';

        Tenant::create([
            'portal_customer_site_id' => 101,
            'domain' => 'tenant.example.com',
            'tenant_key' => 'tenant_101',
            'tenant_secret_hash' => Hash::make($secret),
            'tenant_secret_encrypted' => Crypt::encryptString($secret),
            'relay_url' => 'https://tenant.example.com/relay',
            'portal_callback_url' => 'https://portal.example.com/callback',
            'status' => 'provisioned',
        ]);

        $payload = ['session_id' => 'cs_test_123'];
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = $this->signTenantRequest('tenant_101', $rawBody, $secret);

        // First request passes middleware and hits controller (400 because Stripe account is not connected yet)
        $this->call('POST', '/api/v1/checkout/confirm', [], [], [], $this->transformHeadersToServerVars(array_merge($headers, [
            'CONTENT_TYPE' => 'application/json',
            'Accept' => 'application/json',
        ])), $rawBody)->assertStatus(400);

        // Replaying the exact same signed request is blocked with 409
        $this->call('POST', '/api/v1/checkout/confirm', [], [], [], $this->transformHeadersToServerVars(array_merge($headers, [
            'CONTENT_TYPE' => 'application/json',
            'Accept' => 'application/json',
        ])), $rawBody)->assertStatus(409);
    }
}
