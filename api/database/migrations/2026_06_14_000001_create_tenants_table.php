<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('portal_customer_site_id')->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('template_site_id')->nullable();
            $table->string('domain')->unique();
            $table->string('tenant_key', 120)->unique();
            $table->string('tenant_secret_hash');
            $table->text('tenant_secret_encrypted');
            $table->string('stripe_account_id')->nullable()->index();
            $table->boolean('stripe_charges_enabled')->default(false);
            $table->boolean('stripe_payouts_enabled')->default(false);
            $table->boolean('stripe_details_submitted')->default(false);
            $table->string('status', 40)->default('provisioned')->index();
            $table->string('relay_url', 500);
            $table->string('portal_callback_url', 500);
            $table->string('portal_return_url', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
