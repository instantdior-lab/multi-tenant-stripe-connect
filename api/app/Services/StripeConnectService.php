<?php

namespace App\Services;

use App\Models\Tenant;
use Stripe\Exception\ApiErrorException;
use Illuminate\Support\Facades\Crypt;
use Stripe\Account;
use Stripe\AccountLink;
use Stripe\Stripe;

class StripeConnectService
{
    public function __construct()
    {
        Stripe::setApiKey((string) config('services.stripe.secret'));
        Stripe::setApiVersion('2026-05-27.dahlia');
    }

    public function ensureAccount(Tenant $tenant): Tenant
    {
        if ($tenant->stripe_account_id) {
            return $tenant;
        }

        $account = Account::create([
            'type' => (string) config('services.stripe.connect_account_type', 'express'),
            'capabilities' => [
                'card_payments' => ['requested' => true],
                'transfers' => ['requested' => true],
            ],
            'metadata' => [
                'tenant_id' => (string) $tenant->id,
                'tenant_key' => $tenant->tenant_key,
                'portal_customer_site_id' => (string) $tenant->portal_customer_site_id,
                'domain' => $tenant->domain,
            ],
        ]);

        $tenant->forceFill(['stripe_account_id' => $account->id])->save();

        return $tenant->fresh();
    }

    public function onboardingUrl(Tenant $tenant, ?string $returnUrl = null, ?string $refreshUrl = null): string
    {
        $tenant = $this->ensureAccount($tenant);
        $state = $this->signedState($tenant);
        $fallbackReturnUrl = rtrim((string) config('app.url'), '/') . '/connect/return?tenant_key=' . urlencode($tenant->tenant_key) . '&state=' . urlencode($state);
        $fallbackRefreshUrl = rtrim((string) config('app.url'), '/') . '/connect/refresh?tenant_key=' . urlencode($tenant->tenant_key) . '&state=' . urlencode($state);

        $link = AccountLink::create([
            'account' => $tenant->stripe_account_id,
            'refresh_url' => $refreshUrl ?: $fallbackRefreshUrl,
            'return_url' => $returnUrl ?: $fallbackReturnUrl,
            'type' => 'account_onboarding',
        ]);

        return $link->url;
    }

    public function syncAccountStatus(Tenant $tenant): Tenant
    {
        if (!$tenant->stripe_account_id) {
            return $tenant;
        }

        $account = Account::retrieve($tenant->stripe_account_id);
        $tenant->forceFill([
            'stripe_charges_enabled' => (bool) $account->charges_enabled,
            'stripe_payouts_enabled' => (bool) $account->payouts_enabled,
            'stripe_details_submitted' => (bool) $account->details_submitted,
            'status' => ((bool) $account->charges_enabled && (bool) $account->details_submitted) ? 'active' : 'provisioned',
        ])->save();

        return $tenant->fresh();
    }

    public function validState(Tenant $tenant, string $state): bool
    {
        return $state !== '' && hash_equals($this->signedState($tenant), $state);
    }

    private function signedState(Tenant $tenant): string
    {
        return hash_hmac('sha256', 'connect.' . $tenant->tenant_key . '.' . $tenant->id, Crypt::decryptString($tenant->tenant_secret_encrypted));
    }
}
