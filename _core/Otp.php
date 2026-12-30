<?php

declare(strict_types=1);

namespace Core;

/**
 * Pure PHP RFC 6238 TOTP (2FA) and single-use recovery codes.
 *
 *   $secret = Otp::generateSecret();
 *   $uri    = Otp::provisioningUri($secret, $user['email']);
 *   $ok     = Otp::verify($secret, $code);
 *
 * @link https://seip25.github.io/LilaPHP/security.html#otp
 */
class Otp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Generates a random Base32-encoded TOTP secret (RFC 4648, no padding).
     *
     * @param int $bytes Length in bytes.
     * @return string
     *
     * @example
     * ```php
     * $secret = Otp::generateSecret();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
     */
    public static function generateSecret(int $bytes = 20): string
    {
        $raw = random_bytes(max(10, $bytes));
        return self::base32Encode($raw);
    }

    /**
     * Computes the TOTP code for a given secret and timestamp.
     *
     * @param string $secret Base32 secret of the user.
     * @param int|null $timestamp Unix time. Default: now.
     * @param int $period Seconds of each step.
     * @param int $digits Length of the code.
     * @return string
     *
     * @example
     * ```php
     * Otp::code($secret); // '492039'
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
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
     *
     * @param string $secret Base32 secret of the user.
     * @param string $code Code typed by the user.
     * @param int $window Steps of tolerance before and after (1 = ±30 s).
     * @param int|null $timestamp Unix time. Default: now.
     * @param int $period Seconds of each step.
     * @param int $digits Length of the code.
     * @return bool
     *
     * @example
     * ```php
     * if (!Otp::verify($secret, $data['code'])) { fail('Código inválido.'); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
     */
    public static function verify(string $secret, string $code, int $window = 1, ?int $timestamp = null, int $period = 30, int $digits = 6): bool
    {
        $clean = preg_replace('/[\s\-]/', '', trim($code)) ?? '';
        if ($clean === '' || !ctype_digit($clean) || strlen($clean) !== $digits) {
            return false;
        }

        $now = $timestamp ?? time();
        $window = max(0, $window);
        for ($step = -$window; $step <= $window; $step++) {
            $expected = self::code($secret, $now + ($step * $period), $period, $digits);
            if (hash_equals($expected, $clean)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Like verify(), but each code works only once: someone who sees it typed cannot reuse it while it is still valid.
     * Use it in the login step. Remembers used codes in the cache.
     *
     * @param string $secret Base32 secret of the user.
     * @param string $code Code typed by the user.
     * @param int $window Steps of tolerance before and after (1 = ±30 s).
     * @param int $period Seconds of each step.
     * @param int $digits Length of the code.
     * @return bool
     *
     * @example
     * ```php
     * if (!Otp::verifyOnce($user['totp_secret'], $data['code'])) { fail('Código inválido.'); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
     */
    public static function verifyOnce(string $secret, string $code, int $window = 1, int $period = 30, int $digits = 6): bool
    {
        if (!self::verify($secret, $code, $window, null, $period, $digits)) {
            return false;
        }
        $clean = (string) preg_replace('/\D/', '', $code);
        $key = 'otp:' . hash_hmac('sha256', $secret . '|' . $clean, Config::$APP_KEY);
        return Cache::increment($key, max(1, $period) * (2 * max(0, $window) + 1)) === 1;
    }

    /**
     * Builds an `otpauth://totp/...` URI compatible with Google Authenticator / Authy / 1Password.
     *
     * @param string $secret Base32 secret of the user.
     * @param string $account Account shown in the app, usually the e-mail.
     * @param string|null $issuer Name of the app. Default: APP_NAME.
     * @param int $period Seconds of each step.
     * @param int $digits Length of the code.
     * @return string
     *
     * @example
     * ```php
     * echo UI::qr(Otp::provisioningUri($secret, $user['email']));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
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
     * @param int $count How many.
     * @return array<int, string>
     *
     * @example
     * ```php
     * $codes = Otp::generateRecoveryCodes();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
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
     *
     * @example
     * ```php
     * DB::update('users', ['recovery_codes' => json_encode(Otp::hashRecoveryCodes($codes))], 'id = ?', [$id]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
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
     * @param string $input Code typed by the user.
     * @param array<int, string> $hashedCodes Saved hashes. The used one is removed: save the list again.
     * @return bool True when the code was valid.
     *
     * @example
     * ```php
     * if (Otp::consumeRecoveryCode($code, $hashes)) { DB::update('users', ['recovery_codes' => json_encode($hashes)], 'id = ?', [$id]); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#otp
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

    /**
     * Ignores case, spaces and dashes of a recovery code.
     *
     * @param string $code Code typed by the user.
     * @return string
     */
    private static function normalizeRecovery(string $code): string
    {
        return strtoupper((string) preg_replace('/[\s\-]/', '', trim($code)));
    }

    /**
     * Base32 (RFC 4648), the format of TOTP secrets.
     *
     * @param string $data
     * @return string
     */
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

    /**
     * Bytes of a Base32 secret.
     *
     * @param string $secret Base32 secret of the user.
     * @return string
     */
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
