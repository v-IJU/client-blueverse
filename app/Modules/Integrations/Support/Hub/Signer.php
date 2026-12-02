<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Hub;

use Illuminate\Http\Request;
use RuntimeException;

/**
 * HMAC signatures between an install and the Connect Hub, with the install's shared secret.
 *
 *  - Browser hand-offs (redirects): a signed, expiring token  base64url(json).signature
 *  - Server-to-server calls: headers X-Hub-Install, X-Hub-Timestamp, X-Hub-Signature over
 *    "timestamp.METHOD.path.body". Older than 5 minutes = rejected (replay protection).
 */
class Signer
{
    public const MAX_SKEW = 300;

    /** @param array<string, mixed> $payload */
    public static function token(array $payload, string $secret, int $ttl = 600): string
    {
        $body = self::b64(json_encode($payload + ['exp' => time() + $ttl], JSON_THROW_ON_ERROR));

        return $body.'.'.self::b64(hash_hmac('sha256', $body, $secret, true));
    }

    /** @return array<string, mixed> */
    public static function verifyToken(string $token, string $secret): array
    {
        [$body, $signature] = array_pad(explode('.', $token, 2), 2, '');
        if (! hash_equals(self::b64(hash_hmac('sha256', $body, $secret, true)), $signature)) {
            throw new RuntimeException('Invalid signature.');
        }
        $payload = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        if (! is_array($payload) || (int) ($payload['exp'] ?? 0) < time()) {
            throw new RuntimeException('This link has expired. Please try again.');
        }

        return $payload;
    }

    /** Only the unverified part, to find out which install signed it. @return array<string, mixed> */
    public static function peek(string $token): array
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $token, 2)[0], '-_', '+/')), true);

        return is_array($payload) ? $payload : [];
    }

    /** @return array<string, string> */
    public static function headers(string $installId, string $secret, string $method, string $path, string $body): array
    {
        $timestamp = (string) time();

        return [
            'X-Hub-Install' => $installId,
            'X-Hub-Timestamp' => $timestamp,
            'X-Hub-Signature' => hash_hmac('sha256', $timestamp.'.'.strtoupper($method).'.'.$path.'.'.$body, $secret),
        ];
    }

    public static function verifyRequest(Request $request, string $secret): bool
    {
        $timestamp = (int) $request->header('X-Hub-Timestamp');
        if (abs(time() - $timestamp) > self::MAX_SKEW) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$request->method().'.'.'/'.ltrim($request->path(), '/').'.'.$request->getContent(), $secret);

        return hash_equals($expected, (string) $request->header('X-Hub-Signature'));
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
