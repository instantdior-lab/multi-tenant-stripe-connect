<?php

use App\Http\Middleware\VerifyPortalSignature;
use App\Http\Middleware\VerifyTenantSignature;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\TenantProvisionController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/health', HealthController::class);

            Route::prefix('api/v1')->group(function (): void {
                Route::post('/tenants/provision', TenantProvisionController::class)->middleware('portal.signed');
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'portal.signed' => VerifyPortalSignature::class,
            'tenant.signed' => VerifyTenantSignature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Keep the default JSON exception handling for API routes.
    })
    ->create();
