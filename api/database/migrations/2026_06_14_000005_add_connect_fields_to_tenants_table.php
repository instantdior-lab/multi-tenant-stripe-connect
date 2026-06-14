<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            if (!Schema::hasColumn('tenants', 'tenant_secret_encrypted')) {
                $table->text('tenant_secret_encrypted')->nullable()->after('tenant_secret_hash');
            }
            if (!Schema::hasColumn('tenants', 'portal_return_url')) {
                $table->string('portal_return_url', 500)->nullable()->after('portal_callback_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            if (Schema::hasColumn('tenants', 'portal_return_url')) {
                $table->dropColumn('portal_return_url');
            }
            if (Schema::hasColumn('tenants', 'tenant_secret_encrypted')) {
                $table->dropColumn('tenant_secret_encrypted');
            }
        });
    }
};
