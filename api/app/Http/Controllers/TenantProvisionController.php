<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\PortalCallbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class TenantProvisionController
{
    public function __invoke(Request $request, PortalCallbackService $portalCallback): JsonResponse
    {
        $data = $request->validate([
            'portal_customer_site_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'order_id' => ['nullable', 'integer', 'min:1'],
            'template_site_id' => ['nullable', 'integer', 'min:1'],
            'domain' => ['required', 'string', 'max:255'],
            'tenant_key' => ['required', 'string', 'max:120'],
            'tenant_secret' => ['required', 'string', 'max:255'],
            'relay_url' => ['required', 'url', 'max:500'],
            'portal_callback_url' => ['required', 'url', 'max:500'],
            'portal_return_url' => ['nullable', 'url', 'max:500'],
            'status' => ['nullable', Rule::in(['provisioned', 'active', 'suspended'])],
        ]);

        $existing = Tenant::where('portal_customer_site_id', $data['portal_customer_site_id'])->first();
        $duplicate = Tenant::where(function ($query) use ($data): void {
            $query->where('domain', strtolower($data['domain']))
                ->orWhere('tenant_key', $data['tenant_key']);
        })
            ->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))
            ->first();

        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Domain or tenant key is already provisioned for another tenant.',
            ], 409);
        }

        try {
            $tenant = Tenant::updateOrCreate(
                ['portal_customer_site_id' => $data['portal_customer_site_id']],
                [
                    'user_id' => $data['user_id'] ?? null,
                    'order_id' => $data['order_id'] ?? null,
                    'template_site_id' => $data['template_site_id'] ?? null,
                    'domain' => strtolower($data['domain']),
                    'tenant_key' => $data['tenant_key'],
                    'tenant_secret_hash' => Hash::make($data['tenant_secret']),
                    'tenant_secret_encrypted' => Crypt::encryptString($data['tenant_secret']),
                    'relay_url' => $data['relay_url'],
                    'portal_callback_url' => $data['portal_callback_url'],
                    'portal_return_url' => $data['portal_return_url'] ?? null,
                    'status' => $data['status'] ?? 'provisioned',
                ]
            );
        } catch (\Throwable $e) {
            $portalCallback->sendHealthEvent(
                'provisioning_failed',
                'critical',
                $e->getMessage(),
                ['portal_customer_site_id' => $data['portal_customer_site_id'], 'domain' => $data['domain']]
            );
            throw $e;
        }

        return response()->json([
            'success' => true,
            'tenant' => [
                'id' => $tenant->id,
                'portal_customer_site_id' => $tenant->portal_customer_site_id,
                'domain' => $tenant->domain,
                'tenant_key' => $tenant->tenant_key,
                'stripe_account_id' => $tenant->stripe_account_id,
                'stripe_charges_enabled' => $tenant->stripe_charges_enabled,
                'stripe_payouts_enabled' => $tenant->stripe_payouts_enabled,
                'stripe_details_submitted' => $tenant->stripe_details_submitted,
                'status' => $tenant->status,
            ],
        ]);
    }
}
