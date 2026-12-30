<?php

declare(strict_types=1);

namespace App\Auth;

use Closure;
use Throwable;

/**
 * Verifies Clerk session JWTs locally with Clerk's public JWKS.
 *
 * No Clerk secret is needed by PHP. The token is checked for its RS256
 * signature, issuer, audience (when configured), and time claims before its
 * subject is used as an external identity reference. The JWKS is fetched on
 * demand and cached only for the current PHP request; no daemon is required.
 */
final class ClerkJwtVerifier implements TokenVerifier
{
    private const MAX_TOKEN_BYTES = 16_384;
    private const MAX_JWKS_BYTES = 1_048_576;

    private string $issuer;
    private string $jwksUrl;
    private ?string $audience;
    private ?Closure $fetcher;
    private int $clockSkew;
    private ?int $now;

    /** @var list<array<string,mixed>>|null */
    private ?array $keys = null;

    public function __construct(
        string $issuer,
        string $jwksUrl = '',
        ?string $audience = null,
        ?Closure $fetcher = null,
        int $clockSkew = 60,
        ?int $now = null,
    ) {
        $this->issuer = rtrim(trim($issuer), '/');
        $this->jwksUrl = trim($jwksUrl) !== ''
            ? trim($jwksUrl)
            : $this->issuer . '/.well-known/jwks.json';
        $this->audience = $audience === null || trim($audience) === '' ? null : trim($audience);
        $this->fetcher = $fetcher;
        $this->clockSkew = max(0, $clockSkew);
        $this->now = $now;

        if ($this->issuer === '' || preg_match('#^https://#i', $this->issuer) !== 1) {
            throw new AuthException('E1102', 'CLERK_ISSUER must be an HTTPS Clerk issuer URL.');
        }
        if (preg_match('#^https://#i', $this->jwksUrl) !== 1) {
            throw new AuthException('E1102', 'CLERK_JWKS_URL must be an HTTPS URL.');
        }
    }

    public function verify(string $token): array
    {
        try {
            return $this->verifyToken($token);
        } catch (AuthException $error) {
            throw $error;
        } catch (Throwable) {
            // Do not expose key material, token contents, URLs, or parser errors.
            throw new AuthException('E1101', 'The sign-in session could not be verified.');
        }
    }

    /** @return array<string,mixed> */
    private function verifyToken(string $token): array
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_BYTES || substr_count($token, '.') !== 2) {
            throw new AuthException('E1101', 'The bearer token is not a valid JWT.');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = explode('.', $token);
        $header = $this->decodeJson($encodedHeader);
        $claims = $this->decodeJson($encodedPayload);
        $signature = self::base64UrlDecode($encodedSignature);

        if (($header['alg'] ?? null) !== 'RS256' || !is_string($header['kid'] ?? null) || $header['kid'] === '') {
            throw new AuthException('E1101', 'The token uses an unsupported signing algorithm.');
        }
        if ($signature === '') {
            throw new AuthException('E1101', 'The token signature is empty.');
        }
        if (!function_exists('openssl_verify')) {
            throw new AuthException('E1102', 'PHP OpenSSL is required to verify sign-in sessions.');
        }

        $publicKey = $this->publicKey((string) $header['kid']);
        $verified = openssl_verify(
            $encodedHeader . '.' . $encodedPayload,
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256,
        );
        if ($verified !== 1) {
            throw new AuthException('E1101', 'The token signature is invalid.');
        }

        $this->validateClaims($claims);
        return $claims;
    }

    /** @param array<string,mixed> $claims */
    private function validateClaims(array $claims): void
    {
        $now = $this->now ?? time();
        $expires = $this->numericClaim($claims, 'exp', true);
        if ($expires === null || $now >= $expires + $this->clockSkew) {
            throw new AuthException('E1101', 'The sign-in session has expired.');
        }
        $notBefore = $this->numericClaim($claims, 'nbf', false);
        if ($notBefore !== null && $now + $this->clockSkew < $notBefore) {
            throw new AuthException('E1101', 'The sign-in session is not active yet.');
        }
        $issuedAt = $this->numericClaim($claims, 'iat', false);
        if ($issuedAt !== null && $now + $this->clockSkew < $issuedAt) {
            throw new AuthException('E1101', 'The sign-in session has an invalid issue time.');
        }

        $issuer = $claims['iss'] ?? null;
        if (!is_string($issuer) || rtrim($issuer, '/') !== $this->issuer) {
            throw new AuthException('E1101', 'The token issuer is not trusted.');
        }
        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 191) {
            throw new AuthException('E1101', 'The token has no usable external identity.');
        }

        if ($this->audience !== null) {
            $audience = $claims['aud'] ?? null;
            $matches = is_string($audience)
                ? hash_equals($this->audience, $audience)
                : (is_array($audience) && in_array($this->audience, $audience, true));
            if (!$matches) {
                throw new AuthException('E1101', 'The token audience is not trusted.');
            }
        }
    }

    private function numericClaim(array $claims, string $name, bool $required): ?float
    {
        $value = $claims[$name] ?? null;
        if ($value === null && !$required) {
            return null;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return (float) $value;
        }
        // An present but malformed optional claim is just as untrusted as a
        // missing required one; never silently discard it.
        throw new AuthException('E1101', 'The token has invalid time claims.');
    }

    /** @return array<string,mixed> */
    private function decodeJson(string $segment): array
    {
        try {
            $decoded = json_decode(self::base64UrlDecode($segment), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new AuthException('E1101', 'The token could not be decoded.');
        }
        if (!is_array($decoded)) {
            throw new AuthException('E1101', 'The token could not be decoded.');
        }
        return $decoded;
    }

    public static function base64UrlDecode(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            throw new AuthException('E1101', 'The token contains invalid base64url data.');
        }
        $remainder = strlen($value) % 4;
        if ($remainder === 1) {
            throw new AuthException('E1101', 'The token contains invalid base64url data.');
        }
        $padded = $value . str_repeat('=', (4 - $remainder) % 4);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        if ($decoded === false) {
            throw new AuthException('E1101', 'The token contains invalid base64url data.');
        }
        return $decoded;
    }

    /** @return list<array<string,mixed>> */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        try {
            $payload = $this->fetcher !== null
                ? ($this->fetcher)($this->jwksUrl)
                : $this->fetchJson($this->jwksUrl);
            if (is_string($payload)) {
                $payload = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (AuthException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AuthException('E1102', 'Clerk signing keys are temporarily unavailable.');
        }
        if (!is_array($payload) || !is_array($payload['keys'] ?? null)) {
            throw new AuthException('E1102', 'Clerk returned an unusable signing-key response.');
        }
        $this->keys = array_values(array_filter(
            $payload['keys'],
            static fn (mixed $key): bool => is_array($key),
        ));
        return $this->keys;
    }

    /** @return string PEM public key */
    private function publicKey(string $kid): string
    {
        foreach ($this->keys() as $key) {
            if (($key['kid'] ?? null) !== $kid || ($key['kty'] ?? null) !== 'RSA') {
                continue;
            }
            if (isset($key['use']) && $key['use'] !== 'sig') {
                continue;
            }
            if (isset($key['alg']) && $key['alg'] !== 'RS256') {
                continue;
            }
            if (!is_string($key['n'] ?? null) || !is_string($key['e'] ?? null)) {
                continue;
            }
            return $this->rsaPublicKeyPem($key['n'], $key['e']);
        }
        throw new AuthException('E1101', 'The token signing key is not recognised.');
    }

    private function rsaPublicKeyPem(string $modulus, string $exponent): string
    {
        $n = self::base64UrlDecode($modulus);
        $e = self::base64UrlDecode($exponent);
        if ($n === '' || $e === '') {
            throw new AuthException('E1101', 'The signing key is invalid.');
        }

        // SubjectPublicKeyInfo for rsaEncryption, containing RSAPublicKey.
        $rsa = self::der(0x30, self::derInteger($n) . self::derInteger($e));
        $algorithm = self::der(
            0x30,
            self::der(0x06, "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01") . self::der(0x05, ''),
        );
        $spki = self::der(0x30, $algorithm . self::der(0x03, "\0" . $rsa));
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        if (!function_exists('openssl_pkey_get_public') || openssl_pkey_get_public($pem) === false) {
            throw new AuthException('E1101', 'The signing key could not be loaded.');
        }
        return $pem;
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '') {
            $bytes = "\0";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0" . $bytes;
        }
        return self::der(0x02, $bytes);
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 128) {
            $encodedLength = chr($length);
        } else {
            $bytes = '';
            while ($length > 0) {
                $bytes = chr($length & 0xff) . $bytes;
                $length >>= 8;
            }
            $encodedLength = chr(0x80 | strlen($bytes)) . $bytes;
        }
        return chr($tag) . $encodedLength . $content;
    }

    /** @return mixed */
    private function fetchJson(string $url): mixed
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            ]);
            $raw = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            curl_close($handle);
            if (!is_string($raw) || $status < 200 || $status >= 300) {
                throw new AuthException('E1102', 'Clerk signing keys could not be fetched.');
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "Accept: application/json\r\n",
                    'timeout' => 10,
                    'follow_location' => 0,
                    'max_redirects' => 0,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $raw = @file_get_contents($url, false, $context);
            if (!is_string($raw)) {
                throw new AuthException('E1102', 'Clerk signing keys could not be fetched.');
            }
        }
        if (strlen($raw) > self::MAX_JWKS_BYTES) {
            throw new AuthException('E1102', 'Clerk signing-key response is too large.');
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new AuthException('E1102', 'Clerk returned invalid signing-key JSON.');
        }
    }
}
