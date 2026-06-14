<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\PortalCallbackService;
use App\Services\StripeConnectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;
use Stripe\Account;
use Stripe\Stripe;

class ConnectController
{
    public function start(Request $request, StripeConnectService $stripeConnect): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        $data = $request->validate([
            'return_url' => ['nullable', 'url', 'max:500'],
            'refresh_url' => ['nullable', 'url', 'max:500'],
        ]);

        try {
            $url = $stripeConnect->onboardingUrl($tenant, $data['return_url'] ?? null, $data['refresh_url'] ?? null);
        } catch (ApiErrorException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }

        $tenant = $tenant->fresh();

        return response()->json([
            'success' => true,
            'connect_url' => $url,
            'data' => [
                'onboarding_url' => $url,
                'stripe_account_id' => $tenant->stripe_account_id,
                'stripe_charges_enabled' => $tenant->stripe_charges_enabled,
                'stripe_payouts_enabled' => $tenant->stripe_payouts_enabled,
                'stripe_details_submitted' => $tenant->stripe_details_submitted,
                'status' => $tenant->status,
            ],
            'tenant' => $this->tenantPayload($tenant),
        ]);
    }

    public function status(Request $request, StripeConnectService $stripeConnect): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        try {
            $tenant = $stripeConnect->syncAccountStatus($tenant);
        } catch (ApiErrorException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }

        return response()->json([
            'success' => true,
            'data' => $this->tenantPayload($tenant),
            'tenant' => $this->tenantPayload($tenant),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        Stripe::setApiKey((string) config('services.stripe.secret'));
        Stripe::setApiVersion('2026-05-27.dahlia');

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get('tenant');
        if (!$tenant->stripe_account_id) {
            return $this->error('Stripe account is missing.', 400);
        }

        try {
            $account = Account::retrieve($tenant->stripe_account_id);
            if (($account->type ?? null) === 'standard') {
                return $this->error('Ce compte Stripe est un compte Standard. Le propriétaire doit se connecter directement à Stripe avec son propre compte. Pour un accès dashboard depuis le club, reconnectez ce club avec un compte Express.', 400);
            }

            $link = Account::createLoginLink($tenant->stripe_account_id);
            return response()->json([
                'success' => true,
                'data' => ['dashboard_url' => $link->url],
                'dashboard_url' => $link->url,
            ]);
        } catch (ApiErrorException $e) {
            return $this->error($e->getMessage(), 400);
        }
    }

    public function return(Request $request, StripeConnectService $stripeConnect, PortalCallbackService $portalCallback): RedirectResponse
    {
        $tenant = Tenant::where('tenant_key', (string) $request->query('tenant_key', ''))->firstOrFail();
        if (!$stripeConnect->validState($tenant, (string) $request->query('state', ''))) {
            abort(403);
        }

        try {
            $tenant = $stripeConnect->syncAccountStatus($tenant);
        } catch (ApiErrorException) {
            return redirect()->away($tenant->portal_return_url ?: rtrim((string) config('app.url'), '/') . '/health');
        }

        $portalCallback->sendTenantStatus($tenant);

        return redirect()->away($tenant->portal_return_url ?: rtrim((string) config('app.url'), '/') . '/health');
    }

    public function refresh(Request $request, StripeConnectService $stripeConnect): RedirectResponse
    {
        $tenant = Tenant::where('tenant_key', (string) $request->query('tenant_key', ''))->firstOrFail();
        if (!$stripeConnect->validState($tenant, (string) $request->query('state', ''))) {
            abort(403);
        }

        try {
            return redirect()->away($stripeConnect->onboardingUrl($tenant));
        } catch (ApiErrorException) {
            return redirect()->away($tenant->portal_return_url ?: rtrim((string) config('app.url'), '/') . '/health');
        }
    }

    private function tenantPayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->id,
            'portal_customer_site_id' => $tenant->portal_customer_site_id,
            'domain' => $tenant->domain,
            'tenant_key' => $tenant->tenant_key,
            'stripe_account_id' => $tenant->stripe_account_id,
            'stripe_charges_enabled' => $tenant->stripe_charges_enabled,
            'stripe_payouts_enabled' => $tenant->stripe_payouts_enabled,
            'stripe_details_submitted' => $tenant->stripe_details_submitted,
            'status' => $tenant->status,
        ];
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
