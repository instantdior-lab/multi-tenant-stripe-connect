<?php

use App\Http\Middleware\VerifyPortalSignature;
use App\Http\Middleware\VerifyTenantSignature;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ConnectController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TenantProvisionController;
use App\Services\PortalCallbackService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Queue\Events\JobFailed;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/health', HealthController::class);
            Route::get('/connect/return', [ConnectController::class, 'return']);
            Route::get('/connect/refresh', [ConnectController::class, 'refresh']);

            Route::prefix('api/v1')->group(function (): void {
                Route::post('/tenants/provision', TenantProvisionController::class)->middleware('portal.signed');
                Route::post('/connect/start', [ConnectController::class, 'start'])->middleware('tenant.signed');
                Route::post('/connect/status', [ConnectController::class, 'status'])->middleware('tenant.signed');
                Route::post('/connect/dashboard', [ConnectController::class, 'dashboard'])->middleware('tenant.signed');
                Route::post('/tenant/connect/start', [ConnectController::class, 'start'])->middleware('tenant.signed');
                Route::post('/tenant/connect/status', [ConnectController::class, 'status'])->middleware('tenant.signed');
                Route::post('/tenant/connect/dashboard', [ConnectController::class, 'dashboard'])->middleware('tenant.signed');
                Route::post('/checkout/create', [CheckoutController::class, 'create'])->middleware('tenant.signed');
                Route::post('/checkout/confirm', [CheckoutController::class, 'confirm'])->middleware('tenant.signed');
                Route::post('/tenant/checkout/create', [CheckoutController::class, 'create'])->middleware('tenant.signed');
                Route::post('/tenant/checkout/confirm', [CheckoutController::class, 'confirm'])->middleware('tenant.signed');
                Route::post('/tenant/payments/fee', [RefundController::class, 'fee'])->middleware('tenant.signed');
                Route::post('/tenant/refunds/create', [RefundController::class, 'create'])->middleware('tenant.signed');
                Route::post('/webhooks/stripe', StripeWebhookController::class);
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
    ->booted(function (Application $app): void {
        // Monitoring: report every failed queue job to the portal (Stripe webhook
        // retries, relay jobs, ...) so it shows up in the admin incident list.
        // Best-effort — PortalCallbackService::sendHealthEvent() never throws.
        Queue::failing(function (JobFailed $event): void {
            try {
                app(PortalCallbackService::class)->sendHealthEvent(
                    'queue_failed',
                    'error',
                    $event->exception?->getMessage() ?? 'Job failed.',
                    [
                        'connection' => $event->connectionName,
                        'job' => method_exists($event->job, 'resolveName') ? $event->job->resolveName() : get_class($event->job),
                    ]
                );
            } catch (\Throwable $e) {
                // Never let the monitoring hook break queue failure handling itself.
            }
        });

        // GÜVENLİK: Üretimde placeholder/boş APP_KEY ile açılmayı engelle (fail-closed).
        // APP_KEY, tenant_secret'ların Crypt şifrelemesini korur; genel bir anahtar sızarsa
        // DB okuyan biri tüm tenant secret'larını çözebilir. docker-compose APP_ENV/DEBUG/URL'i
        // override ediyor ama APP_KEY'i etmiyor — bu guard placeholder'la üretime çıkışı durdurur.
        if (!$app->environment('production')) {
            return;
        }
        $key = (string) config('app.key');
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        $isPlaceholder = $key === ''
            || $key === 'base64:generate-a-real-key-before-deploy'
            || ($raw !== false && trim((string) $raw, "\0") === ''); // tümü sıfır byte
        if ($isPlaceholder) {
            throw new \RuntimeException('APP_KEY üretimde placeholder/boş olamaz. `php artisan key:generate` ile gerçek anahtar üretin.');
        }
    })
    ->create();
