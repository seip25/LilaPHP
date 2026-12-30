<?php

declare(strict_types=1);

namespace Core;

/**
 * Zero-dependency mailer supporting `log`, `memory` (tests) and `smtp` (STARTTLS / SSL / plain).
 *
 *   Mail::send('user@example.com', 'Bienvenido', '<h1>Hola!</h1>');
 *   Mail::template('user@example.com', 'Recuperar clave', 'reset', ['link' => $url]);
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#mail
 */
class Mail
{
    /** @var array<int, array<string, mixed>> Recorded messages when driver is `memory`. */
    public static array $sent = [];

    /**
     * Forgets the messages recorded by the `memory` driver (tests).
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#mail
     */
    public static function clearSent(): void
    {
        self::$sent = [];
    }

    /**
     * Sends an email using the configured driver (`log`, `memory`, or `smtp`).
     *
     * Options:
     *   html (bool, default true), text (string), from (string), fromName (string),
     *   replyTo (string), cc (string|array), bcc (string|array), driver (string),
     *   attachments (array<int, array{path?:string, content?:string, name?:string, mime?:string}>)
     *
     * @param string|array<int, string> $to One address or several.
     * @param string $subject Subject.
     * @param string $body HTML of the message.
     * @param array<string, mixed> $options See send().
     * @return bool True when it was accepted by the driver.
     *
     * @example
     * ```php
     * Mail::send('cliente@ejemplo.com', 'Tu comprobante', '<p>Gracias por tu compra</p>', [
     *     'attachments' => [['path' => storage_path('facturas/001.pdf'), 'name' => 'factura-001.pdf']],
     * ]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#mail
     */
    public static function send(string|array $to, string $subject, string $body, array $options = []): bool
    {
        $recipients = self::normalizeAddresses($to);
        if ($recipients === []) {
            Logger::warning('Mail::send skipped: no valid recipients');
            return false;
        }

        $cc = self::normalizeAddresses($options['cc'] ?? []);
        $bcc = self::normalizeAddresses($options['bcc'] ?? []);
        $subject = self::sanitizeHeader($subject);
        $from = self::sanitizeHeader((string) ($options['from'] ?? Config::$MAIL_FROM));
        $fromName = self::sanitizeHeader((string) ($options['fromName'] ?? (Config::$MAIL_FROM_NAME !== '' ? Config::$MAIL_FROM_NAME : Config::$APP_NAME)));
        $replyTo = isset($options['replyTo']) ? self::sanitizeHeader((string) $options['replyTo']) : null;
        $isHtml = (bool) ($options['html'] ?? true);
        $text = isset($options['text']) ? (string) $options['text'] : ($isHtml ? trim(strip_tags($body)) : $body);
        $attachments = is_array($options['attachments'] ?? null) ? $options['attachments'] : [];
        $driver = strtolower((string) ($options['driver'] ?? Config::$MAIL_DRIVER));

        if ($driver === 'memory') {
            self::$sent[] = [
                'to' => $recipients,
                'cc' => $cc,
                'bcc' => $bcc,
                'from' => $from,
                'fromName' => $fromName,
                'replyTo' => $replyTo,
                'subject' => $subject,
                'body' => $body,
                'text' => $text,
                'html' => $isHtml,
                'attachments' => $attachments,
            ];
            return true;
        }

        if ($driver === 'log') {
            Logger::info('Mail [log]', [
                'to' => $recipients,
                'cc' => $cc,
                'subject' => $subject,
                'preview' => mb_substr(preg_replace('/\s+/', ' ', trim(strip_tags($body))) ?? '', 0, 200),
            ]);
            return true;
        }

        if ($driver !== 'smtp') {
            Logger::error("Unknown mail driver `{$driver}`.");
            return false;
        }

        return self::sendSmtp([
            'to' => $recipients,
            'cc' => $cc,
            'bcc' => $bcc,
            'from' => $from,
            'fromName' => $fromName,
            'replyTo' => $replyTo,
            'subject' => $subject,
            'body' => $body,
            'text' => $text,
            'html' => $isHtml,
            'attachments' => $attachments,
        ]);
    }

    /**
     * Renders a PHP email template (`app/views/emails/{name}.php` or `app/components/{name}.php`) and sends it.
     *
     * @param string|array<int, string> $to One address or several.
     * @param string $subject Subject.
     * @param string $template Name of the PHP template.
     * @param array<string, mixed> $data Variables of the template.
     * @param array<string, mixed> $options See send().
     * @return bool True when it was accepted by the driver.
     *
     * @example
     * ```php
     * Mail::template($user['email'], 'Restablecer contraseña', 'reset', ['link' => $url]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#mail
     */
    public static function template(string|array $to, string $subject, string $template, array $data = [], array $options = []): bool
    {
        $clean = trim(str_replace('\\', '/', $template), '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            throw new \InvalidArgumentException("Invalid mail template `{$template}`.");
        }

        $candidates = [
            Config::$DIR_APP . "/views/emails/{$clean}.php",
            Config::$DIR_APP . "/emails/{$clean}.php",
            Config::$DIR_APP . "/components/{$clean}.php",
        ];

        foreach ($candidates as $file) {
            if (is_file($file)) {
                $html = View::evaluate($file, $data);
                return self::send($to, $subject, $html, $options + ['html' => true]);
            }
        }

        throw new \RuntimeException("Mail template `{$template}` not found.");
    }

    // ------------------------------------------------------------------
    // SMTP client
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $msg
     * @return bool
     */
    private static function sendSmtp(array $msg): bool
    {
        $host = Config::$MAIL_HOST;
        $port = Config::$MAIL_PORT;
        $enc = Config::$MAIL_ENCRYPTION;
        $scheme = $enc === 'ssl' ? 'ssl://' : 'tcp://';

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("{$scheme}{$host}:{$port}", $errno, $errstr, 15);
        if (!is_resource($socket)) {
            Logger::error("SMTP connection failed ({$host}:{$port}): {$errstr} ({$errno})");
            return false;
        }

        stream_set_timeout($socket, 15);

        try {
            self::expect($socket, [220]);
            $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', (string) (parse_url(Config::$APP_URL, PHP_URL_HOST) ?: 'localhost')) ?: 'localhost';
            self::command($socket, "EHLO {$ehloHost}", [250]);

            if ($enc === 'starttls') {
                self::command($socket, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new \RuntimeException('STARTTLS handshake failed.');
                }
                self::command($socket, "EHLO {$ehloHost}", [250]);
            }

            if (Config::$MAIL_USER !== '') {
                self::command($socket, 'AUTH LOGIN', [334]);
                self::command($socket, base64_encode(Config::$MAIL_USER), [334]);
                self::command($socket, base64_encode(Config::$MAIL_PASSWORD), [235]);
            }

            self::command($socket, 'MAIL FROM:<' . $msg['from'] . '>', [250]);
            foreach (array_unique(array_merge($msg['to'], $msg['cc'], $msg['bcc'])) as $rcpt) {
                self::command($socket, 'RCPT TO:<' . $rcpt . '>', [250, 251]);
            }

            self::command($socket, 'DATA', [354]);
            $raw = self::buildMimeMessage($msg);
            // RFC 5321 dot-stuffing
            $stuffed = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $raw)) ?? $raw;
            $stuffed = str_replace("\n", "\r\n", $stuffed);
            fwrite($socket, $stuffed . "\r\n.\r\n");
            self::expect($socket, [250]);

            @fwrite($socket, "QUIT\r\n");
            return true;
        } catch (\Throwable $e) {
            Logger::error('SMTP error: ' . $e->getMessage());
            return false;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * @param resource $socket
     * @param string $cmd
     * @param array<int, int> $expected
     * @return string
     */
    private static function command($socket, string $cmd, array $expected): string
    {
        fwrite($socket, $cmd . "\r\n");
        return self::expect($socket, $expected);
    }

    /**
     * @param resource $socket
     * @param array<int, int> $expected
     * @return string
     */
    private static function expect($socket, array $expected): string
    {
        $response = '';
        $code = 0;
        while (($line = fgets($socket, 2048)) !== false) {
            $response .= $line;
            if (strlen($line) >= 4 && ($line[3] === ' ' || $line[3] === "\r" || $line[3] === "\n")) {
                $code = (int) substr($line, 0, 3);
                break;
            }
        }
        if (!in_array($code, $expected, true)) {
            throw new \RuntimeException('Unexpected SMTP response (' . $code . '): ' . trim($response));
        }
        return $response;
    }

    /**
     * @param array<string, mixed> $msg
     * @return string
     */
    private static function buildMimeMessage(array $msg): string
    {
        $headers = [
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (parse_url(Config::$APP_URL, PHP_URL_HOST) ?: 'localhost') . '>',
            'From: ' . self::formatAddress($msg['from'], $msg['fromName']),
            'To: ' . implode(', ', $msg['to']),
        ];
        if ($msg['cc'] !== []) {
            $headers[] = 'Cc: ' . implode(', ', $msg['cc']);
        }
        if (!empty($msg['replyTo'])) {
            $headers[] = 'Reply-To: ' . $msg['replyTo'];
        }
        $headers[] = 'Subject: ' . self::encodeHeader($msg['subject']);
        $headers[] = 'MIME-Version: 1.0';

        $attachments = $msg['attachments'];
        $bodyPart = self::buildBodyPart((string) $msg['body'], (string) $msg['text'], (bool) $msg['html']);

        if ($attachments === []) {
            return implode("\r\n", $headers) . "\r\n" . $bodyPart;
        }

        $mixed = '=_lila_mixed_' . bin2hex(random_bytes(8));
        $headers[] = "Content-Type: multipart/mixed; boundary=\"{$mixed}\"";
        $out = implode("\r\n", $headers) . "\r\n\r\n--{$mixed}\r\n" . $bodyPart . "\r\n";

        foreach ($attachments as $att) {
            $content = $att['content'] ?? (isset($att['path']) && is_file((string) $att['path']) ? (string) file_get_contents((string) $att['path']) : '');
            if ($content === '' && !isset($att['content'])) {
                continue;
            }
            $name = self::sanitizeHeader((string) ($att['name'] ?? (isset($att['path']) ? basename((string) $att['path']) : 'attachment.bin')));
            $mime = self::sanitizeHeader((string) ($att['mime'] ?? 'application/octet-stream'));
            $out .= "--{$mixed}\r\n"
                . "Content-Type: {$mime}; name=\"{$name}\"\r\n"
                . "Content-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"{$name}\"\r\n\r\n"
                . chunk_split(base64_encode($content)) . "\r\n";
        }

        return $out . "--{$mixed}--\r\n";
    }

    /**
     * HTML and plain text parts of the message.
     *
     * @param string $body
     * @param string $text
     * @param bool $isHtml
     * @return string
     */
    private static function buildBodyPart(string $body, string $text, bool $isHtml): string
    {
        if (!$isHtml) {
            return "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($body));
        }

        $alt = '=_lila_alt_' . bin2hex(random_bytes(8));
        return "Content-Type: multipart/alternative; boundary=\"{$alt}\"\r\n\r\n"
            . "--{$alt}\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text)) . "\r\n"
            . "--{$alt}\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body)) . "\r\n"
            . "--{$alt}--\r\n";
    }

    /**
     * @param string|array<int, string> $raw
     * @return array<int, string>
     */
    private static function normalizeAddresses(string|array $raw): array
    {
        $list = is_string($raw) ? array_map('trim', explode(',', $raw)) : $raw;
        $valid = [];
        foreach ($list as $addr) {
            $addr = trim((string) $addr);
            if ($addr === '' || strpbrk($addr, "\r\n\0") !== false) {
                continue;
            }
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $addr;
            }
        }
        return array_values(array_unique($valid));
    }

    /**
     * Removes line breaks, so nobody can inject headers.
     *
     * @param string $value
     * @return string
     */
    private static function sanitizeHeader(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }

    /**
     * Encodes non-ASCII text for a header.
     *
     * @param string $value
     * @return string
     */
    private static function encodeHeader(string $value): string
    {
        if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return '=?UTF-8?B?' . base64_encode($value) . '?=';
        }
        return $value;
    }

    /**
     * `Name <address>` for a header.
     *
     * @param string $email
     * @param string $name
     * @return string
     */
    private static function formatAddress(string $email, string $name): string
    {
        if ($name === '') {
            return $email;
        }
        return self::encodeHeader($name) . " <{$email}>";
    }
}
