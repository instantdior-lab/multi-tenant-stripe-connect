<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class TenantProvisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_portal_can_provision_and_update_tenant(): void
    {
        $payload = [
            'portal_customer_site_id' => 42,
            'domain' => 'Shop.Example.com',
            'tenant_key' => 'tenant_42',
            'tenant_secret' => 's3cr3t-value',
            'relay_url' => 'https://shop.example.com/api/payments/relay',
            'portal_callback_url' => 'https://portal.example.com/api/payments/callback',
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = $this->signPortalRequest($rawBody);

        $response = $this->call('POST', '/api/v1/tenants/provision', [], [], [], $this->transformHeadersToServerVars(array_merge($headers, [
            'CONTENT_TYPE' => 'application/json',
            'Accept' => 'application/json',
        ])), $rawBody);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('tenant.domain', 'shop.example.com')
            ->assertJsonPath('tenant.tenant_key', 'tenant_42')
            ->assertJsonPath('tenant.status', 'provisioned');

        $tenant = Tenant::where('tenant_key', 'tenant_42')->firstOrFail();
        $this->assertSame('s3cr3t-value', Crypt::decryptString($tenant->tenant_secret_encrypted));
    }

    public function test_provision_rejects_duplicate_domain_for_different_site_id(): void
    {
        $first = [
            'portal_customer_site_id' => 1,
            'domain' => 'dup.example.com',
            'tenant_key' => 'tenant_1',
            'tenant_secret' => 'secret-1',
            'relay_url' => 'https://dup.example.com/relay',
            'portal_callback_url' => 'https://portal.example.com/callback',
        ];
        $rawFirst = json_encode($first, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->call('POST', '/api/v1/tenants/provision', [], [], [], $this->transformHeadersToServerVars(array_merge(
            $this->signPortalRequest($rawFirst),
            ['CONTENT_TYPE' => 'application/json', 'Accept' => 'application/json']
        )), $rawFirst)->assertOk();

        $second = [
            'portal_customer_site_id' => 2,
            'domain' => 'dup.example.com',
            'tenant_key' => 'tenant_2',
            'tenant_secret' => 'secret-2',
            'relay_url' => 'https://dup.example.com/relay',
            'portal_callback_url' => 'https://portal.example.com/callback',
        ];
        $rawSecond = json_encode($second, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->call('POST', '/api/v1/tenants/provision', [], [], [], $this->transformHeadersToServerVars(array_merge(
            $this->signPortalRequest($rawSecond),
            ['CONTENT_TYPE' => 'application/json', 'Accept' => 'application/json']
        )), $rawSecond)->assertStatus(409);
    }
}
