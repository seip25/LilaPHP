<?php

declare(strict_types=1);

namespace Core;

/**
 * Pure PHP RFC 6238 TOTP (2FA) and single-use recovery codes.
 *
 *   $secret = Otp::generateSecret();
 *   $uri    = Otp::provisioningUri($secret, $user['email']);
 *   $ok     = Otp::verify($secret, $code);
 */
class Otp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Generates a random Base32-encoded TOTP secret (RFC 4648, no padding).
     */
    public static function generateSecret(int $bytes = 20): string
    {
        $raw = random_bytes(max(10, $bytes));
        return self::base32Encode($raw);
    }

    /**
     * Computes the TOTP code for a given secret and timestamp.
     */
    public static function code(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
    {
        $key = self::base32Decode($secret);
        if ($key === '') {
            throw new \InvalidArgumentException('Invalid Base32 TOTP secret.');
        }

        $period = max(1, $period);
        $digits = max(6, min(8, $digits));
        $counter = intdiv($timestamp ?? time(), $period);
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);

        $offset = ord($hash[19]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);

        $mod = 10 ** $digits;
        return str_pad((string) ($binary % $mod), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verifies a user-supplied TOTP code allowing ±$window time steps.
     */
    public static function verify(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30, int $digits = 6): bool
    {
        return self::matchStep($secret, $code, $window, $timestamp, $period, $digits) !== null;
    }

    /**
     * Time step (unix time / period) the code belongs to, or null when it does not match. Lets the caller
     * accept each code only once (see Auth::verify2fa()).
     */
    public static function matchStep(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30, int $digits = 6): ?int
    {
        $clean = preg_replace('/[\s\-]/', '', trim($code)) ?? '';
        if ($clean === '' || !ctype_digit($clean) || strlen($clean) !== $digits) {
            return null;
        }

        $now = $timestamp ?? time();
        $window = max(0, $window);
        for ($step = -$window; $step <= $window; $step++) {
            $expected = self::code($secret, $now + ($step * $period), $period, $digits);
            if (hash_equals($expected, $clean)) {
                return intdiv($now, $period) + $step;
            }
        }
        return null;
    }

    /**
     * Builds an `otpauth://totp/...` URI compatible with Google Authenticator / Authy / 1Password.
     */
    public static function provisioningUri(string $secret, string $account, ?string $issuer = null, int $period = 30, int $digits = 6): string
    {
        $issuer = trim($issuer ?? Config::$APP_NAME);
        $label = $issuer !== '' ? "{$issuer}:{$account}" : $account;
        $params = [
            'secret' => strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret) ?? ''),
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => $digits,
            'period' => $period,
        ];
        return 'otpauth://totp/' . rawurlencode($label) . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Generates single-use recovery codes (`XXXX-XXXX`).
     *
     * @return array<int, string>
     */
    public static function generateRecoveryCodes(int $count = 8): array
    {
        $codes = [];
        $max = strlen(self::RECOVERY_ALPHABET) - 1;
        for ($i = 0; $i < $count; $i++) {
            $part = '';
            for ($j = 0; $j < 8; $j++) {
                $part .= self::RECOVERY_ALPHABET[random_int(0, $max)];
            }
            $codes[] = substr($part, 0, 4) . '-' . substr($part, 4, 4);
        }
        return $codes;
    }

    /**
     * Hashes recovery codes with HMAC-SHA256 for safe database storage.
     *
     * @param array<int, string> $codes
     * @return array<int, string>
     */
    public static function hashRecoveryCodes(array $codes): array
    {
        $key = Config::$APP_KEY !== '' ? Config::$APP_KEY : 'lila-otp';
        return array_values(array_map(static function (string $code) use ($key): string {
            return hash_hmac('sha256', self::normalizeRecovery($code), $key);
        }, $codes));
    }

    /**
     * Verifies and consumes a recovery code from `$hashedCodes` (single use).
     *
     * @param array<int, string> $hashedCodes
     */
    public static function consumeRecoveryCode(string $input, array &$hashedCodes): bool
    {
        $norm = self::normalizeRecovery($input);
        if ($norm === '') {
            return false;
        }
        $key = Config::$APP_KEY !== '' ? Config::$APP_KEY : 'lila-otp';
        $candidate = hash_hmac('sha256', $norm, $key);

        foreach ($hashedCodes as $idx => $stored) {
            if (is_string($stored) && hash_equals($stored, $candidate)) {
                unset($hashedCodes[$idx]);
                $hashedCodes = array_values($hashedCodes);
                return true;
            }
        }
        return false;
    }

    private static function normalizeRecovery(string $code): string
    {
        return strtoupper((string) preg_replace('/[\s\-]/', '', trim($code)));
    }

    private static function base32Encode(string $data): string
    {
        if ($data === '') {
            return '';
        }
        $bits = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;
    }

    private static function base32Decode(string $secret): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z2-7]/', '', $secret));
        if ($clean === '') {
            return '';
        }
        $bits = '';
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                return '';
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }
        return $out;
    }
}
