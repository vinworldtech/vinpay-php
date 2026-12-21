<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Paystack;

/** @internal */
final class Signature
{
    /** Signed with the webhook signing secret (whsec_). Format: `t=<unix>,v1=<key id>:<hex>[,v1=...]`. */
    public const HEADER = 'paystack-signature';
    /** Older scheme: HMAC of the body with the sk_ secret key, sent only while the account has one. */
    public const LEGACY_HEADER = 'x-paystack-signature';
    /** Paystack's documented replay window. Retries are re-signed with a fresh `t`. */
    private const TOLERANCE_SECONDS = 300;

    /**
     * Every v1 entry is checked because a rotation overlap carries one per secret.
     *
     * @param list<string> $secrets
     */
    public static function matches(
        string $rawBody,
        string $header,
        #[\SensitiveParameter] array $secrets,
        int $now,
    ): bool {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', $part, 2);
            $key = trim($pair[0]);
            $value = trim($pair[1] ?? '');
            if ($key === 't') {
                // A second t is ambiguous, so the whole header is refused rather than guessed at.
                if ($timestamp !== null || preg_match('/^[0-9]{1,15}$/D', $value) !== 1) {
                    return false;
                }
                $timestamp = $value;
            } elseif ($key === 'v1' && str_contains($value, ':')) {
                $signatures[] = substr($value, strpos($value, ':') + 1);
            }
        }
        if ($timestamp === null || abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha512', "{$timestamp}.{$rawBody}", $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function matchesLegacy(string $rawBody, string $header, #[\SensitiveParameter] string $secretKey): bool
    {
        return hash_equals(hash_hmac('sha512', $rawBody, $secretKey), strtolower(trim($header)));
    }
}
