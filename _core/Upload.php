<?php

declare(strict_types=1);

namespace Core;

/**
 * Secure High-Performance File Upload & Inspection Helper (`Core\Upload`).
 *
 * Protects against MIME spoofing, PHP script injection (`<?php`), double extensions,
 * and oversized files while assigning cryptographically random filenames.
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#uploads
 */
class Upload
{
    private static ?string $lastError = null;

    private static array $defaultAllowedMimes = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/jpg'       => 'jpg',
        'image/gif'       => 'gif',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf'
    ];

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#uploads
     */
    public static function reset(): void
    {
        self::$lastError = null;
    }

    /**
     * Reason of the last rejected file, or null.
     *
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#uploads
     */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /**
     * Safely processes and saves an uploaded file (`$_FILES['key']`).
     *
     * @param array $file $_FILES['input_name'] associative array
     * @param string|null $destinationDir Absolute storage directory (defaults to `storage/uploads/`)
     * @param array|null $allowedMimes Map of allowed MIME types => extension
     * @param int $maxSizeMax Max allowed bytes (default: 10MB)
     * @return string|false Saved filename or false on error/security failure
     *
     * @example
     * ```php
     * $name = Upload::save(Request::file('foto'), null, ['image/jpeg' => 'jpg', 'image/png' => 'png'], 2 * 1024 * 1024)
     *     ?: fail(Upload::lastError() ?? 'Archivo no permitido');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#uploads
     */
    public static function save(
        array $file,
        ?string $destinationDir = null,
        ?array $allowedMimes = null,
        int $maxSizeMax = 10485760
    ): string|false {
        self::$lastError = null;

        if (!isset($file['tmp_name'], $file['error'], $file['size']) || $file['error'] !== UPLOAD_ERR_OK) {
            self::$lastError = 'Invalid upload or upload error code ' . ($file['error'] ?? 'unknown');
            Logger::warning('Upload failure: ' . self::$lastError);
            return false;
        }

        if ($file['size'] > $maxSizeMax || $file['size'] <= 0) {
            self::$lastError = "File size ({$file['size']} bytes) is empty or exceeds {$maxSizeMax} bytes.";
            Logger::warning('Upload rejected: ' . self::$lastError);
            return false;
        }

        $tmpPath = (string) $file['tmp_name'];
        if (!is_uploaded_file($tmpPath)) {
            self::$lastError = 'File is not a legitimate HTTP POST upload.';
            Logger::error('Upload security warning: ' . self::$lastError);
            return false;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            self::$lastError = 'Unable to initialize MIME inspection.';
            return false;
        }
        $realMime = finfo_file($finfo, $tmpPath);

        $allowed = $allowedMimes ?? self::$defaultAllowedMimes;
        if (!isset($allowed[$realMime])) {
            self::$lastError = "Disallowed MIME type `{$realMime}`.";
            Logger::warning('Upload rejected: ' . self::$lastError);
            return false;
        }

        $safeExtension = $allowed[$realMime];

        $chunk = file_get_contents($tmpPath, false, null, 0, 8192);
        if ($chunk !== false && (stripos($chunk, '<?php') !== false || stripos($chunk, '<?=') !== false || stripos($chunk, '<script') !== false)) {
            self::$lastError = 'Executable PHP or script payload detected inside file.';
            Logger::error('Upload security blocked: ' . self::$lastError);
            @unlink($tmpPath);
            return false;
        }

        $destDir = rtrim($destinationDir ?? (Config::storage('uploads')), '/');
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }

        $newFilename = bin2hex(random_bytes(16)) . '.' . $safeExtension;
        $finalPath = "{$destDir}/{$newFilename}";

        if (move_uploaded_file($tmpPath, $finalPath)) {
            return $newFilename;
        }

        self::$lastError = 'Failed to move uploaded file to storage.';
        return false;
    }

    /**
     * Safely serves an uploaded file from storage (prevents path traversal and forces nosniff).
     *
     * @param string $filename Name returned by save().
     * @param string|null $directory Folder. Default: storage/uploads/.
     * @param bool $download true = always download.
     * @return never
     *
     * @example
     * ```php
     * Upload::serve($row['file']); // después de chequear permisos
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#uploads
     */
    public static function serve(string $filename, ?string $directory = null, bool $download = false): never
    {
        $cleanName = basename($filename);
        $dir = rtrim($directory ?? Config::storage('uploads'), '/');
        $path = "{$dir}/{$cleanName}";

        if ($cleanName === '' || !is_file($path) || !is_readable($path)) {
            View::error(404, 'File not found.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo !== false ? (finfo_file($finfo, $path) ?: 'application/octet-stream') : 'application/octet-stream';
        // Only passive types open in the browser: an SVG or HTML file would run its scripts on this domain.
        $inline = !$download && preg_match('#^(image/(jpeg|png|gif|webp|avif|bmp|x-icon|vnd\.microsoft\.icon)|application/pdf|text/plain|(audio|video)/.+)$#', $mime) === 1;

        Response::discardOutput();
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string) filesize($path));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=3600');
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[\x00-\x1F"\\\\]/', '', $cleanName) . '"');
        }

        if (Request::getMethod() !== 'HEAD') {
            readfile($path);
        }

        throw new HaltResponse();
    }

    /**
     * Deletes a previously uploaded file from the storage directory.
     *
     * @param string $filename Filename to delete
     * @param string|null $directory Storage directory (defaults to `storage/uploads/`)
     * @return bool
     *
     * @example
     * ```php
     * Upload::delete($row['file']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#uploads
     */
    public static function delete(string $filename, ?string $directory = null): bool
    {
        $cleanName = basename($filename);
        $dir = rtrim($directory ?? (Config::storage('uploads')), '/');
        $path = "{$dir}/{$cleanName}";

        if (file_exists($path) && is_file($path)) {
            return @unlink($path);
        }
        return false;
    }
}
