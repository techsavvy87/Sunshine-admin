<?php

namespace App\Services\PlatformInvoice;

/**
 * Request signing shared with the PawPrint WordPress site (pawprint-duke theme).
 *
 * WordPress → platform (invoices): ECDSA P-256 / SHA-256.
 *   X-PawPrint-Timestamp: <unix seconds>
 *   X-PawPrint-Signature: es256=<base64 signature of "<timestamp>.<raw body>">
 *   Verified with the WordPress PUBLIC key (config pawprint.public_key), which
 *   is the same for every platform.
 *
 * Platform → WordPress (paid-status sync): HMAC-SHA256, header "v1=<hex>",
 *   keyed with the per-invoice secret WordPress sent in the signed invoice.
 */
class PawPrintSignature
{
    public const TIMESTAMP_HEADER = 'X-PawPrint-Timestamp';
    public const SIGNATURE_HEADER = 'X-PawPrint-Signature';

    /**
     * Verify a WordPress-signed request with the public key.
     */
    public static function verifyFromWordPress(string $body, ?string $signature, ?string $timestamp, string $publicKey, int $tolerance): bool
    {
        if ($publicKey === '' || !$signature || !str_starts_with($signature, 'es256=') || !$timestamp || !ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $raw = base64_decode(substr($signature, 6), true);
        $key = openssl_pkey_get_public(self::publicKeyPem($publicKey));

        if ($raw === false || $key === false) {
            return false;
        }

        return openssl_verify($timestamp . '.' . $body, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Accepts the one-line base64 key from .env (or a full PEM).
     */
    public static function publicKeyPem(string $key): string
    {
        if (str_contains($key, '-----BEGIN')) {
            return $key;
        }

        $base64 = preg_replace('/\s+/', '', $key);

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split($base64, 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /* HMAC — platform → WordPress paid-status sync. */

    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function headers(string $body, string $secret): array
    {
        $timestamp = time();

        return [
            self::TIMESTAMP_HEADER => (string) $timestamp,
            self::SIGNATURE_HEADER => self::sign($body, $secret, $timestamp),
        ];
    }
}
