<?php

declare(strict_types=1);

namespace Core;

/**
 * Runtime helpers for LilaPHP desktop applications (`APP_MODE=desktop`).
 *
 * Keeps desktop-specific behavior isolated from `app/`:
 *   - `isLoopback()`: strict check (`127.0.0.1`/`::1`, no `X-Forwarded-For`)
 *   - `autoAuth()`: offline single-user auto-login on loopback only
 *   - `backupDatabase()` / `backupBeforeMigration()`: automatic SQLite VACUUM INTO backups
 *   - `checkUpdate()` / `downloadUpdate()` / `pendingUpdate()`: verified updates applied by the launcher
 *   - `preferences()` / `setPreference()`: persistent JSON preferences in DATA_DIR
 *   - `pickFolder()` / `pickFile()`: native OS file/folder dialogs without CGO/Rust
 *
 * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
 */
class Desktop
{
    /** @var array<string, mixed>|null */
    private static ?array $config = null;
    private static bool $booted = false;

    /**
     * Clears the per-request state (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function reset(): void
    {
        self::$booted = false;
        if (Config::isDev()) {
            self::$config = null;
        }
    }

    /**
     * True only when running in desktop mode from a direct loopback client (no proxy headers).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function isLoopback(): bool
    {
        if (!Config::isDesktop()) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        return $forwarded === '' && in_array($remote, ['127.0.0.1', '::1'], true);
    }

    /**
     * Reads `desktop/desktop.json` merged with sensible defaults.
     *
     * @return array<string, mixed>
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function config(): array
    {
        if (self::$config !== null && !Config::isDev()) {
            return self::$config;
        }

        $name = Config::$APP_NAME !== '' ? Config::$APP_NAME : 'LilaApp';
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-')) ?: 'lilaapp';
        $defaults = [
            'name' => $name,
            'slug' => $slug,
            'version' => '0.1.0',
            'startUrl' => '/',
            'width' => 1280,
            'height' => 820,
            'autoLogin' => false,
            'updateUrl' => '',
            'browser' => 'auto',
        ];

        $file = Config::$DIR_PROJECT . '/desktop/desktop.json';
        if (is_file($file)) {
            // Strip a UTF-8 BOM (PowerShell 5.1 / some editors add it): json_decode() fails on it.
            $parsed = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file)), true);
            if (is_array($parsed)) {
                $defaults = array_merge($defaults, $parsed);
            } else {
                Logger::error('desktop/desktop.json is not valid JSON: ' . json_last_error_msg());
            }
        }

        return self::$config = $defaults;
    }

    /**
     * Persistent OS AppData folder (`%APPDATA%\<slug>` on Windows) that survives app updates.
     *
     * @param string|null $slug Folder name. Default: the one of the app.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function dataDir(?string $slug = null): string
    {
        $slug = $slug ?: (string) (self::config()['slug'] ?? 'lilaapp');

        if (PHP_OS_FAMILY === 'Windows') {
            $base = getenv('APPDATA') ?: ((getenv('USERPROFILE') ?: sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'AppData' . DIRECTORY_SEPARATOR . 'Roaming');
            return rtrim($base, '\\/') . DIRECTORY_SEPARATOR . $slug;
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            $home = getenv('HOME') ?: sys_get_temp_dir();
            return rtrim($home, '/') . '/Library/Application Support/' . $slug;
        }

        $xdg = getenv('XDG_DATA_HOME');
        if (is_string($xdg) && $xdg !== '') {
            return rtrim($xdg, '/') . '/' . $slug;
        }
        $home = getenv('HOME') ?: sys_get_temp_dir();
        return rtrim($home, '/') . '/.local/share/' . $slug;
    }

    /**
     * Runs desktop startup hooks once per request (`autoLogin`, `desktop/bootstrap.php`).
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function boot(): void
    {
        if (!Config::isDesktop() || self::$booted) {
            return;
        }
        self::$booted = true;

        $cfg = self::config();
        if (!empty($cfg['autoLogin'])) {
            self::autoAuth();
        }

        $hook = Config::$DIR_PROJECT . '/desktop/bootstrap.php';
        if (is_file($hook)) {
            require_once $hook;
        }
    }

    /**
     * Automatically authenticates the local desktop user when on loopback.
     *
     * @param callable|null $resolver Returns the row of the user to sign in. Default: the user of the local database.
     * @param Database|null $db Connection to use.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function autoAuth(?callable $resolver = null, ?Database $db = null): bool
    {
        if (!self::isLoopback()) {
            return false;
        }
        if (Auth::check()) {
            return true;
        }

        if ($resolver !== null) {
            $resolved = $resolver();
            if (is_array($resolved) && $resolved !== []) {
                Auth::login($resolved);
                return true;
            }
        }

        $database = $db ?? new Database();
        $pdo = $database->getConnection();
        $user = null;

        if ($pdo !== null && $database->tableExists('users')) {
            $cols = $database->getColumns('users');
            $where = in_array('deleted_at', $cols, true) ? 'WHERE deleted_at IS NULL' : '';
            $stmt = $pdo->query("SELECT * FROM `users` {$where} ORDER BY id ASC LIMIT 1");
            $row = $stmt ? $stmt->fetch() : false;
            if (is_array($row) && $row !== []) {
                $user = $row;
            } elseif (in_array('email', $cols, true) && in_array('password', $cols, true)) {
                $insertCols = ['email', 'password'];
                $insertVals = ['local@desktop.app', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)];
                if (in_array('name', $cols, true)) {
                    $insertCols[] = 'name';
                    $insertVals[] = 'Local';
                }
                if (in_array('role', $cols, true)) {
                    $insertCols[] = 'role';
                    $insertVals[] = 'admin';
                }
                foreach (['created_at', 'updated_at'] as $ts) {
                    if (in_array($ts, $cols, true)) {
                        $insertCols[] = $ts;
                        $insertVals[] = date('Y-m-d H:i:s');
                    }
                }
                $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
                $colList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $insertCols));
                $ins = $pdo->prepare("INSERT INTO `users` ({$colList}) VALUES ({$placeholders})");
                $ins->execute($insertVals);
                $id = $pdo->lastInsertId();
                $sel = $pdo->prepare('SELECT * FROM `users` WHERE id = ? LIMIT 1');
                $sel->execute([$id]);
                $created = $sel->fetch();
                if (is_array($created)) {
                    $user = $created;
                }
            }
        }

        $user ??= [
            'id' => 1,
            'name' => 'Local',
            'email' => 'local@desktop.app',
            'role' => 'admin',
        ];

        Auth::login($user);
        return true;
    }

    /**
     * Creates a consistent SQLite backup (`VACUUM INTO`) inside `storage/backups/`.
     *
     * @param string|null $label Suffix of the file name.
     * @return string|null Path of the copy, or null when there is nothing to copy.
     *
     * @example
     * ```php
     * Desktop::backupDatabase('antes-de-importar');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function backupDatabase(?string $label = null): ?string
    {
        if (Config::$DB_TYPE !== 'sqlite' || Config::$DB_FILE === '' || !is_file(Config::$DB_FILE)) {
            return null;
        }

        $backupDir = Config::storage('backups');
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            return null;
        }

        $safeLabel = $label !== null && $label !== ''
            ? preg_replace('/[^a-zA-Z0-9._-]/', '-', $label) . '-'
            : 'backup-';
        $dest = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $backupDir) . DIRECTORY_SEPARATOR . $safeLabel . date('Ymd-His') . '.sqlite';

        try {
            $db = new Database();
            $pdo = $db->getConnection();
            if ($pdo !== null) {
                $target = str_replace("'", "''", str_replace('\\', '/', $dest));
                $pdo->exec("VACUUM INTO '{$target}'");
                if (is_file($dest)) {
                    return $dest;
                }
            }
        } catch (\Throwable $e) {
            Logger::warning('SQLite VACUUM INTO failed, falling back to copy: ' . $e->getMessage());
        }

        return @copy(Config::$DB_FILE, $dest) ? $dest : null;
    }

    /**
     * Automatically backs up the SQLite database when the desktop app version changes.
     *
     * @param string|null $appVersion Version that is about to migrate.
     * @return string|null
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function backupBeforeMigration(?string $appVersion = null): ?string
    {
        if (!Config::isDesktop()) {
            return null;
        }

        $current = trim((string) ($appVersion ?? self::config()['version'] ?? '0.1.0'));
        $versionFile = Config::storage('desktop-version.txt');
        $previous = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '';

        $backup = null;
        if ($previous !== '' && $previous !== $current) {
            $backup = self::backupDatabase("pre-update-v{$previous}-to-v{$current}");
        }

        @mkdir(dirname($versionFile), 0775, true);
        @file_put_contents($versionFile, $current);
        return $backup;
    }

    /**
     * Checks a remote `latest.json` manifest (`{version, url, sha256, notes}`) for updates.
     *
     * @param string|null $updateUrl URL of latest.json. Default: the one of desktop/.
     * @param string|null $currentVersion Installed version. Default: the one of the app.
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * $update = Desktop::checkUpdate();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function checkUpdate(?string $updateUrl = null, ?string $currentVersion = null): array
    {
        $cfg = self::config();
        $url = trim((string) ($updateUrl ?? $cfg['updateUrl'] ?? ''));
        $current = trim((string) ($currentVersion ?? $cfg['version'] ?? '0.1.0'));

        if ($url === '') {
            return ['available' => false, 'current' => $current, 'reason' => 'no_update_url'];
        }
        // The manifest carries the hash of the installer: over plain http anyone on the network could replace both.
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (stripos($url, 'https://') !== 0 && !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
            return ['available' => false, 'current' => $current, 'reason' => 'insecure_update_url'];
        }

        try {
            $res = Http::get($url, ['Accept' => 'application/json'], 5);
            $status = (int) ($res['status'] ?? 0);
            $data = is_array($res['json'] ?? null) ? $res['json'] : json_decode((string) ($res['body'] ?? ''), true);
            if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['version'])) {
                return ['available' => false, 'current' => $current, 'reason' => 'invalid_manifest'];
            }

            $latest = ltrim(trim((string) $data['version']), 'vV');
            $available = version_compare($latest, ltrim($current, 'vV'), '>');

            return [
                'available' => $available,
                'current' => $current,
                'latest' => (string) $data['version'],
                'url' => (string) ($data['url'] ?? ''),
                'sha256' => (string) ($data['sha256'] ?? ''),
                'notes' => (string) ($data['notes'] ?? ''),
            ];
        } catch (\Throwable) {
            return ['available' => false, 'current' => $current, 'offline' => true];
        }
    }

    /**
     * Downloads the update announced by `latest.json`, verifies its SHA-256 and stages it in
     * `DATA_DIR/updates/` with a `pending.json` marker. The desktop launcher applies it when the
     * window closes (installer `.exe`/`.msi` silently, or a portable `.zip` replacing `app/`) and
     * reopens the app. Requires HTTPS (plain HTTP only for loopback test servers) and a checksum.
     *
     * @param string|null $updateUrl URL of latest.json. Default: the one of desktop/.
     * @param string|null $currentVersion Installed version. Default: the one of the app.
     * @return array<string, mixed> `status`: ready | up_to_date | error (+ `reason`)
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function downloadUpdate(?string $updateUrl = null, ?string $currentVersion = null): array
    {
        $info = self::checkUpdate($updateUrl, $currentVersion);
        if (empty($info['available'])) {
            return ['status' => 'up_to_date'] + $info;
        }

        $url = trim((string) ($info['url'] ?? ''));
        $sha = strtolower(trim((string) ($info['sha256'] ?? '')));
        $reason = self::updatePackageProblem($url, $sha);
        if ($reason !== null) {
            return ['status' => 'error', 'reason' => $reason] + $info;
        }
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        $dir = Config::storage('updates');
        @mkdir($dir, 0775, true);
        $version = preg_replace('/[^0-9A-Za-z._-]/', '', (string) ($info['latest'] ?? 'next')) ?: 'next';
        $file = $dir . '/update-' . $version . '.' . $ext;
        $tmp = $file . '.part';

        // Streams (no curl needed) follow redirects, e.g. GitHub release assets.
        $ctx = stream_context_create(['http' => ['timeout' => 30, 'follow_location' => 1, 'max_redirects' => 5]]);
        $in = @fopen($url, 'rb', false, $ctx);
        $out = $in !== false ? @fopen($tmp, 'wb') : false;
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            return ['status' => 'error', 'reason' => 'download_failed'] + $info;
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);

        if (!self::verifyFileHash($tmp, $sha)) {
            @unlink($tmp);
            Logger::error("Desktop update {$version}: SHA-256 mismatch, discarded.");
            return ['status' => 'error', 'reason' => 'checksum_mismatch'] + $info;
        }
        @unlink($file);
        rename($tmp, $file);
        file_put_contents($dir . '/pending.json', json_encode([
            'version' => (string) ($info['latest'] ?? ''),
            'from' => (string) ($info['current'] ?? ''),
            'file' => $file,
            'type' => $ext,
            'sha256' => $sha,
            'notes' => (string) ($info['notes'] ?? ''),
            'downloadedAt' => date('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return ['status' => 'ready', 'version' => (string) ($info['latest'] ?? ''), 'type' => $ext] + $info;
    }

    /**
     * Why a manifest's package must not be downloaded (null when acceptable): HTTPS only (plain HTTP
     * just for loopback test servers), a SHA-256 is mandatory and only .exe/.msi/.zip are applied.
     *
     * @param string $url URL of the package.
     * @param string $sha256 Expected hash.
     * @return string|null Reason to reject it, or null when it is acceptable.
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function updatePackageProblem(string $url, string $sha256): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true))) {
            return 'insecure_url';
        }
        if (preg_match('/^[a-f0-9]{64}$/', strtolower(trim($sha256))) !== 1) {
            return 'missing_sha256';
        }
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return in_array($ext, ['exe', 'msi', 'zip'], true) ? null : 'unsupported_package';
    }

    /**
     * Update staged by downloadUpdate() and waiting for the window to close, or null.
     *
     * @return array<string, mixed>|null
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function pendingUpdate(): ?array
    {
        $file = Config::storage('updates/pending.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? $data : null;
    }

    /**
     * Verifies a downloaded installer against its expected SHA-256 checksum.
     *
     * @param string $filePath File to check.
     * @param string $expectedSha256 Expected hash.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function verifyFileHash(string $filePath, string $expectedSha256): bool
    {
        $expected = strtolower(trim($expectedSha256));
        if ($expected === '' || !is_file($filePath)) {
            return false;
        }
        $actual = @hash_file('sha256', $filePath);
        return is_string($actual) && hash_equals($expected, strtolower($actual));
    }

    /**
     * Reads desktop preferences from `DATA_DIR/desktop_preferences.json`.
     *
     * @param string|null $key Name of the preference, or null for all of them.
     * @param mixed $default Returned when it was never saved.
     * @return mixed
     *
     * @example
     * ```php
     * Desktop::preferences('impresora', 'PDF');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function preferences(?string $key = null, mixed $default = null): mixed
    {
        $file = Config::storage('desktop_preferences.json');
        $data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        if ($key === null) {
            return $data;
        }
        return $data[$key] ?? $default;
    }

    /**
     * Saves a preference key into `DATA_DIR/desktop_preferences.json`.
     *
     * @param string $key Name of the preference.
     * @param mixed $value Any JSON value.
     *
     * @example
     * ```php
     * Desktop::setPreference('impresora', 'EPSON');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function setPreference(string $key, mixed $value): void
    {
        $file = Config::storage('desktop_preferences.json');
        @mkdir(dirname($file), 0775, true);
        $data = self::preferences();
        $data[$key] = $value;
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    }

    /**
     * Opens a native OS folder picker dialog (loopback desktop only).
     *
     * @param string $title Title of the dialog.
     * @return string|null Chosen folder, or null when cancelled.
     *
     * @example
     * ```php
     * $folder = Desktop::pickFolder('Elegí dónde guardar');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function pickFolder(string $title = 'Elegir carpeta'): ?string
    {
        if (!self::isLoopback()) {
            return null;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $t = str_replace("'", "''", $title);
            $ps = "Add-Type -AssemblyName System.Windows.Forms; \$d = New-Object System.Windows.Forms.FolderBrowserDialog; \$d.Description = '{$t}'; if (\$d.ShowDialog() -eq 'OK') { Write-Output \$d.SelectedPath }";
            $out = @shell_exec('powershell -NoProfile -STA -Command ' . escapeshellarg($ps));
            $path = trim((string) $out);
            return $path !== '' ? $path : null;
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            $t = addslashes($title);
            $out = @shell_exec('osascript -e ' . escapeshellarg("POSIX path of (choose folder with prompt \"{$t}\")") . ' 2>/dev/null');
            $path = trim((string) $out);
            return $path !== '' ? $path : null;
        }

        $out = @shell_exec('zenity --file-selection --directory --title=' . escapeshellarg($title) . ' 2>/dev/null');
        $path = trim((string) $out);
        return $path !== '' ? $path : null;
    }

    /**
     * Opens a native OS file picker dialog (loopback desktop only).
     *
     * @param string $title Title of the dialog.
     * @param string $filter Windows filter: 'Description|*.ext'.
     * @return string|null Chosen file, or null when cancelled.
     *
     * @example
     * ```php
     * $file = Desktop::pickFile('Importar', 'CSV|*.csv');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function pickFile(string $title = 'Elegir archivo', string $filter = 'Todos (*.*)|*.*'): ?string
    {
        if (!self::isLoopback()) {
            return null;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $t = str_replace("'", "''", $title);
            $f = str_replace("'", "''", $filter);
            $ps = "Add-Type -AssemblyName System.Windows.Forms; \$d = New-Object System.Windows.Forms.OpenFileDialog; \$d.Title = '{$t}'; \$d.Filter = '{$f}'; if (\$d.ShowDialog() -eq 'OK') { Write-Output \$d.FileName }";
            $out = @shell_exec('powershell -NoProfile -STA -Command ' . escapeshellarg($ps));
            $path = trim((string) $out);
            return $path !== '' ? $path : null;
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            $t = addslashes($title);
            $out = @shell_exec('osascript -e ' . escapeshellarg("POSIX path of (choose file with prompt \"{$t}\")") . ' 2>/dev/null');
            $path = trim((string) $out);
            return $path !== '' ? $path : null;
        }

        $out = @shell_exec('zenity --file-selection --title=' . escapeshellarg($title) . ' 2>/dev/null');
        $path = trim((string) $out);
        return $path !== '' ? $path : null;
    }

    /**
     * Builds a sanitized `.secrets` config for desktop apps from `.env` (strips server/DB/API secrets).
     *
     * @param string $sourceEnvFile File to read.
     * @param array<string, string> $overrides
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#modo-liviano
     */
    public static function buildSafeSecrets(string $sourceEnvFile, array $overrides = []): string
    {
        $parsed = is_file($sourceEnvFile) ? Config::parseEnvFile($sourceEnvFile) : [];
        $strip = [
            'APP_KEY', 'API_KEY', 'DESKTOP_TOKEN',
            'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD',
            'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD',
            'AI_KEY', 'API_IA_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY', 'DEEPSEEK_API_KEY', 'ANTHROPIC_API_KEY',
            'MAIL_HOST', 'MAIL_PORT', 'MAIL_USER', 'MAIL_PASSWORD',
            'CORS_ALLOWED_ORIGINS', 'TRUSTED_PROXIES', 'PHP_SECURITY_PATCHED',
        ];
        foreach ($strip as $key) {
            unset($parsed[$key]);
        }
        // The web .env may hold any other secret (STRIPE_SECRET, DATABASE_URL...) and this file ships to every PC.
        // What the developer wrote by hand in desktop/.secrets is deliberate and stays.
        if (basename($sourceEnvFile) !== '.secrets') {
            $parsed = array_filter($parsed, static fn (mixed $value, string $key): bool =>
                !preg_match('/SECRET|PASSW|PWD|TOKEN|PRIVATE|CREDENTIAL|(^|_)KEY$|_DSN$|WEBHOOK/i', $key)
                && !preg_match('#^[a-z][a-z0-9+.-]*://[^/\s]*@#i', (string) $value), ARRAY_FILTER_USE_BOTH);
        }

        $parsed['APP_NAME'] = (string) ($parsed['APP_NAME'] ?? (Config::$APP_NAME ?: 'LilaApp'));
        $parsed['APP_ENV'] = 'production';
        $parsed['APP_DEBUG'] = false;
        $parsed['APP_MODE'] = 'desktop';
        $parsed['APP_URL'] = 'http://127.0.0.1';
        $parsed['HOST'] = '127.0.0.1';
        $parsed['DB_TYPE'] = 'sqlite';
        $parsed['DB_FILE'] = 'storage/database/app.sqlite';
        $parsed['CACHE_DRIVER'] = 'file';
        $parsed['QUEUE_DRIVER'] = 'sync';
        $parsed['APP_KEY'] = 'base64:' . base64_encode(random_bytes(32));

        foreach ($overrides as $k => $v) {
            $parsed[$k] = $v;
        }

        $lines = ['# LilaPHP Desktop .secrets (isolated from web .env)'];
        foreach ($parsed as $k => $v) {
            if (is_bool($v)) {
                $val = $v ? 'true' : 'false';
            } else {
                $s = (string) $v;
                $val = preg_match('/[\s#"\']/', $s) ? '"' . str_replace('"', '\"', $s) . '"' : $s;
            }
            $lines[] = "{$k}={$val}";
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Reads desktop route include/exclude policy (`desktop/routes.php` or `desktop.json`).
     *
     * @return array{include: array<int, string>, exclude: array<int, string>}
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function routePolicy(): array
    {
        $routesFile = Config::$DIR_PROJECT . '/desktop/routes.php';
        if (is_file($routesFile)) {
            $policy = require $routesFile;
            if (is_array($policy)) {
                return [
                    'include' => array_values(array_map('strval', (array) ($policy['include'] ?? ['*']))),
                    'exclude' => array_values(array_map('strval', (array) ($policy['exclude'] ?? []))),
                ];
            }
        }
        $cfg = self::config();
        return [
            'include' => array_values(array_map('strval', (array) ($cfg['include'] ?? ['*']))),
            'exclude' => array_values(array_map('strval', (array) ($cfg['exclude'] ?? []))),
        ];
    }

    /**
     * Checks whether a web `app/` URL path is allowed in Desktop mode.
     *
     * @param string $path URL path.
     * @return bool
     *
     * @example
     * ```php
     * Desktop::allowsRoute('/admin');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function allowsRoute(string $path): bool
    {
        $norm = trim($path, '/');
        $policy = self::routePolicy();

        foreach ($policy['exclude'] as $pattern) {
            if (self::matchGlob($norm, trim($pattern, '/'))) {
                return false;
            }
        }
        foreach ($policy['include'] as $pattern) {
            if (self::matchGlob($norm, trim($pattern, '/'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * True when the path matches a pattern with `*`.
     *
     * @param string $value
     * @param string $pattern
     * @return bool
     */
    private static function matchGlob(string $value, string $pattern): bool
    {
        if ($pattern === '*') {
            return true;
        }
        if ($pattern === '' && $value === '') {
            return true;
        }
        $quoted = preg_quote($pattern, '#');
        $regex = '#^' . str_replace(['\*', '\?'], ['.*', '.'], $quoted) . '$#i';
        return preg_match($regex, $value) === 1;
    }

    /**
     * Runs `desktop/seed.php` once per database (flag stored in `lila_desktop_meta`) after migrations.
     *
     * @return bool True when desktop/seed.php ran now.
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function autoSeedOnce(): bool
    {
        if (!Config::isDesktop()) {
            return false;
        }
        $seedFile = Config::$DIR_PROJECT . '/desktop/seed.php';
        if (!is_file($seedFile)) {
            return false;
        }
        try {
            // The "seeded" flag lives inside the database itself, so deleting desktop/database/desktop.sqlite
            // (or the AppData DB) to start over seeds again, while an existing database is never seeded twice.
            Database::query('CREATE TABLE IF NOT EXISTS lila_desktop_meta (meta_key VARCHAR(64) PRIMARY KEY, meta_value TEXT)');
            if (Database::fetchColumn('SELECT meta_value FROM lila_desktop_meta WHERE meta_key = ?', ['seeded']) !== false) {
                return false;
            }
            $legacyMarker = Config::storage('.desktop_seeded');
            $seeded = !is_file($legacyMarker); // pre-2.3.3 installs: already seeded, only record it in the DB
            // One transaction: a seed that fails halfway leaves no partial rows and is retried on next start.
            Database::transaction(static function () use ($seeded, $seedFile): void {
                if ($seeded) {
                    (static function (string $__file): void {
                        require $__file;
                    })($seedFile);
                }
                Database::insert('lila_desktop_meta', ['meta_key' => 'seeded', 'meta_value' => date('c')]);
            });
            @unlink($legacyMarker);
            return $seeded;
        } catch (\Throwable $e) {
            Logger::error('Desktop seed failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Text of desktop/manual.md.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function manualMarkdown(): string
    {
        $file = Config::$DIR_PROJECT . '/desktop/manual.md';
        if (is_file($file)) {
            return (string) file_get_contents($file);
        }
        $name = (string) (self::config()['name'] ?? Config::$APP_NAME);
        return "# Manual de {$name}\n\nAgregá el contenido del manual en `desktop/manual.md`.";
    }

    /**
     * Text of desktop/about.md.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function aboutMarkdown(): string
    {
        $file = Config::$DIR_PROJECT . '/desktop/about.md';
        if (is_file($file)) {
            return (string) file_get_contents($file);
        }
        $cfg = self::config();
        $name = (string) ($cfg['name'] ?? Config::$APP_NAME);
        $ver = (string) ($cfg['version'] ?? '0.1.0');
        return "# {$name}\n\n- Versión: `{$ver}`\n- PHP: `" . PHP_VERSION . "`\n- Datos: `" . Config::storage() . "`";
    }

    /**
     * Minimal safe Markdown-to-HTML converter (escapes raw HTML first).
     *
     * @param string $markdown Basic Markdown. HTML inside it is escaped.
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#desktop-helpers
     */
    public static function renderMarkdown(string $markdown): string
    {
        $lines = preg_split('/\R/', str_replace("\r\n", "\n", $markdown)) ?: [];
        $html = '';
        $inList = false;
        $inCode = false;

        $inline = static function (string $text): string {
            $esc = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $esc = (string) preg_replace('/`([^`]+)`/', '<code class="rounded bg-zinc-100 px-1 py-0.5 font-mono text-xs dark:bg-zinc-800">$1</code>', $esc);
            $esc = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $esc);
            return $esc;
        };

        foreach ($lines as $line) {
            $trim = trim($line);
            if (str_starts_with($trim, '```')) {
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                $html .= $inCode ? '</code></pre>' : '<pre class="my-3 overflow-x-auto rounded-lg bg-zinc-900 p-3 text-xs text-zinc-100"><code>';
                $inCode = !$inCode;
                continue;
            }
            if ($inCode) {
                $html .= htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
                continue;
            }
            if ($trim === '') {
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                continue;
            }
            if (preg_match('/^(#{1,3})\s+(.+)$/', $trim, $m)) {
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                $lvl = strlen($m[1]);
                $cls = match ($lvl) {
                    1 => 'mt-2 mb-3 text-xl font-bold',
                    2 => 'mt-4 mb-2 text-base font-semibold',
                    default => 'mt-3 mb-1 text-sm font-semibold',
                };
                $html .= "<h{$lvl} class=\"{$cls}\">" . $inline($m[2]) . "</h{$lvl}>";
                continue;
            }
            if (str_starts_with($trim, '- ') || str_starts_with($trim, '* ')) {
                if (!$inList) {
                    $html .= '<ul class="my-2 list-disc space-y-1 pl-5 text-sm">';
                    $inList = true;
                }
                $html .= '<li>' . $inline(substr($trim, 2)) . '</li>';
                continue;
            }
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $html .= '<p class="my-2 text-sm leading-relaxed">' . $inline($trim) . '</p>';
        }
        if ($inList) {
            $html .= '</ul>';
        }
        if ($inCode) {
            $html .= '</code></pre>';
        }
        return $html;
    }
}
