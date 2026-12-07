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
 *   - `checkUpdate()` / `verifyFileHash()`: manifest-based update verification
 *   - `preferences()` / `setPreference()`: persistent JSON preferences in DATA_DIR
 *   - `pickFolder()` / `pickFile()`: native OS file/folder dialogs without CGO/Rust
 */
class Desktop
{
    /** @var array<string, mixed>|null */
    private static ?array $config = null;
    private static bool $booted = false;

    public static function reset(): void
    {
        self::$booted = false;
        if (Config::isDev()) {
            self::$config = null;
        }
    }

    /**
     * True only when running in desktop mode from a direct loopback client (no proxy headers).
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
            $parsed = json_decode((string) file_get_contents($file), true);
            if (is_array($parsed)) {
                $defaults = array_merge($defaults, $parsed);
            }
        }

        return self::$config = $defaults;
    }

    /**
     * Persistent OS AppData folder (`%APPDATA%\<slug>` on Windows) that survives app updates.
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
        $dest = $backupDir . DIRECTORY_SEPARATOR . $safeLabel . date('Ymd-His') . '.sqlite';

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
     * @return array<string, mixed>
     */
    public static function checkUpdate(?string $updateUrl = null, ?string $currentVersion = null): array
    {
        $cfg = self::config();
        $url = trim((string) ($updateUrl ?? $cfg['updateUrl'] ?? ''));
        $current = trim((string) ($currentVersion ?? $cfg['version'] ?? '0.1.0'));

        if ($url === '') {
            return ['available' => false, 'current' => $current, 'reason' => 'no_update_url'];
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
     * Verifies a downloaded installer against its expected SHA-256 checksum.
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
}
