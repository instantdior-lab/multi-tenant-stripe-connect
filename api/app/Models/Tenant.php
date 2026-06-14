<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    protected $fillable = [
        'portal_customer_site_id',
        'user_id',
        'order_id',
        'template_site_id',
        'domain',
        'tenant_key',
        'tenant_secret_hash',
        'tenant_secret_encrypted',
        'stripe_account_id',
        'stripe_charges_enabled',
        'stripe_payouts_enabled',
        'stripe_details_submitted',
        'status',
        'relay_url',
        'portal_callback_url',
        'portal_return_url',
    ];

    protected $casts = [
        'stripe_charges_enabled' => 'boolean',
        'stripe_payouts_enabled' => 'boolean',
        'stripe_details_submitted' => 'boolean',
    ];
}
