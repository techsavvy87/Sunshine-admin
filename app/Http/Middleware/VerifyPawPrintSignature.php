<?php

namespace App\Http\Middleware;

use App\Services\PlatformInvoice\PawPrintSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates requests from the PawPrint WordPress site:
 *  1. valid ECDSA signature from the WordPress public key,
 *  2. timestamp within the tolerance window,
 *  3. addressed to THIS platform's host (no cross-facility replay),
 *  4. not an exact replay of an earlier request.
 */
class VerifyPawPrintSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $publicKey = (string) config('pawprint.public_key');

        if ($publicKey === '') {
            Log::error('PawPrint invoice endpoint called but PAWPRINT_PUBLIC_KEY is not configured');
            return response()->json(['message' => 'Platform invoicing is not configured (PAWPRINT_PUBLIC_KEY).'], 503);
        }

        $signature = (string) $request->header(PawPrintSignature::SIGNATURE_HEADER);
        $tolerance = (int) config('pawprint.signature_tolerance', 300);
        $body = $request->getContent();

        if (!PawPrintSignature::verifyFromWordPress($body, $signature, $request->header(PawPrintSignature::TIMESTAMP_HEADER), $publicKey, $tolerance)) {
            Log::warning('Rejected PawPrint request with invalid signature', ['ip' => $request->ip()]);
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $targetHost = strtolower((string) data_get(json_decode($body, true), 'platform_host'));
        if ($targetHost === '' || !hash_equals(strtolower($request->getHttpHost()), $targetHost)) {
            Log::warning('Rejected PawPrint request addressed to another platform', [
                'expected' => $request->getHttpHost(),
                'received' => $targetHost,
            ]);
            return response()->json(['message' => 'This request is addressed to a different platform.'], 403);
        }

        if (!Cache::add('pawprint_signature:' . hash('sha256', $signature), true, $tolerance * 2)) {
            return response()->json(['message' => 'Request already processed.'], 409);
        }

        return $next($request);
    }
}
