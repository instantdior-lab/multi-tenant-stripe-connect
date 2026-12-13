<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_returns_503_when_secret_is_not_configured(): void
    {
        config(['services.stripe.connect_webhook_secret' => '']);

        $this->postJson('/api/v1/webhooks/stripe', ['id' => 'evt_123'])
            ->assertStatus(503);
    }

    public function test_webhook_returns_400_on_invalid_stripe_signature(): void
    {
        config(['services.stripe.connect_webhook_secret' => 'whsec_test_secret']);

        $this->postJson('/api/v1/webhooks/stripe', ['id' => 'evt_123'], [
            'Stripe-Signature' => 't=12345,v1=invalidsignature',
        ])->assertStatus(400);
    }
}
