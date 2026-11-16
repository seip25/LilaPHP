<?php

declare(strict_types=1);

namespace Core;

/**
 * High-Performance Zero-Dependency JSON Web Token (JWT) Helper.
 * 
 * Provides HMAC-SHA256 (HS256) token generation, verification, and payload extraction
 * without external Composer dependencies.
 * 
 * @package Core
 */
class Jwt
{
    /**
     * Encodes a payload dictionary into a signed JWT token string.
     * 
     * @param array $payload Claims and user data dictionary
     * @param int $ttlSeconds Token lifetime in seconds (default: 86400 = 24 hours)
     * @param string|null $secret Custom secret key (defaults to Config::$APP_KEY)
     * @return string Signed JWT token string (Header.Payload.Signature)
     */
    public static function encode(array $payload, int $ttlSeconds = 86400, ?string $secret = null): string
    {
        $key = self::secret($secret);
        $now = time();

        $claims = array_merge($payload, [
            'iat' => $now,
            'exp' => $now + $ttlSeconds
        ]);

        $header = ['alg' => 'HS256', 'typ' => 'JWT'];

        $headerJson = json_encode($header);
        $payloadJson = json_encode($claims);

        if ($headerJson === false || $payloadJson === false) {
            throw new \RuntimeException('JWT encoding failed: invalid payload data.');
        }

        $base64Header = self::base64UrlEncode($headerJson);
        $base64Payload = self::base64UrlEncode($payloadJson);

        $signature = hash_hmac('sha256', "{$base64Header}.{$base64Payload}", $key, true);
        $base64Signature = self::base64UrlEncode($signature);

        return "{$base64Header}.{$base64Payload}.{$base64Signature}";
    }

    /**
     * Decodes and verifies a JWT token.
     * 
     * @param string $token JWT token string
     * @param string|null $secret Custom secret key (defaults to Config::$APP_KEY)
     * @return array|false Returns payload array on success, false if expired or signature invalid
     */
    public static function decode(string $token, ?string $secret = null): array|false
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }

        [$base64Header, $base64Payload, $base64Signature] = $parts;

        $header = json_decode(self::base64UrlDecode($base64Header), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            return false;
        }

        $key = self::secret($secret);
        $expectedSignature = self::base64UrlEncode(hash_hmac('sha256', "{$base64Header}.{$base64Payload}", $key, true));

        if (!hash_equals($expectedSignature, $base64Signature)) {
            return false;
        }

        $payloadJson = self::base64UrlDecode($base64Payload);
        $payload = json_decode($payloadJson, true);

        if (!is_array($payload)) {
            return false;
        }

        if (isset($payload['exp']) && time() >= (int) $payload['exp']) {
            return false;
        }

        if (isset($payload['nbf']) && time() < (int) $payload['nbf']) {
            return false;
        }

        return $payload;
    }

    /**
     * Base64URL encoding helper.
     */
    private static function secret(?string $secret): string
    {
        $key = $secret ?? Config::$APP_KEY;
        if (strlen($key) < 32) {
            throw new \RuntimeException('JWT secret (APP_KEY) is missing or shorter than 32 chars. Run: php cli.php key:generate');
        }
        return $key;
    }

    private static function base64UrlEncode(string $data): string
    {
        return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($data));
    }

    /**
     * Base64URL decoding helper.
     */
    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(str_replace(['-', '_'], ['+', '/'], $data));
    }
}
