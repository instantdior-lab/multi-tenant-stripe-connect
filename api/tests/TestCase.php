<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function signPortalRequest(string $body, string $secret = 'test-portal-secret', ?int $timestamp = null): array
    {
        $ts = (string) ($timestamp ?? time());

        return [
            'X-SEOS-Timestamp' => $ts,
            'X-SEOS-Signature' => hash_hmac('sha256', $ts . '.' . $body, $secret),
        ];
    }

    protected function signTenantRequest(string $tenantKey, string $body, string $secret, ?int $timestamp = null): array
    {
        $ts = (string) ($timestamp ?? time());

        return [
            'X-Tenant-Key' => $tenantKey,
            'X-SEOS-Timestamp' => $ts,
            'X-SEOS-Signature' => hash_hmac('sha256', $ts . '.' . $body, $secret),
        ];
    }
}
