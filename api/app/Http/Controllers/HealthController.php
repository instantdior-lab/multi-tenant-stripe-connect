<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => false,
            'redis' => false,
        ];

        try {
            DB::select('select 1');
            $checks['database'] = true;
        } catch (Throwable) {
            $checks['database'] = false;
        }

        try {
            Redis::connection()->ping();
            $checks['redis'] = true;
        } catch (Throwable) {
            $checks['redis'] = false;
        }

        return response()->json([
            'status' => in_array(false, $checks, true) ? 'degraded' : 'ok',
            'service' => 'seos-payments',
            'checks' => $checks,
        ], in_array(false, $checks, true) ? 503 : 200);
    }
}
