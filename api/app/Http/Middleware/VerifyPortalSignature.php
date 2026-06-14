<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyPortalSignature
{
    public function handle(Request $request, Closure $next): Response|JsonResponse
    {
        $secret = (string) config('services.portal.callback_secret');
        if ($secret === '') {
            return response()->json(['success' => false, 'message' => 'Portal auth is not configured.'], 503);
        }

        $timestamp = (string) $request->header('X-SEOS-Timestamp', '');
        $signature = (string) $request->header('X-SEOS-Signature', '');

        if ($timestamp === '' || $signature === '' || abs(time() - (int) $timestamp) > 300) {
            return response()->json(['success' => false, 'message' => 'Invalid signature headers.'], 401);
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $request->getContent(), $secret);
        if (!hash_equals($expected, $signature)) {
            return response()->json(['success' => false, 'message' => 'Invalid signature.'], 401);
        }

        return $next($request);
    }
}
