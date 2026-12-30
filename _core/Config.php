<?php

declare(strict_types=1);

namespace Core;

/**
 * Environment configuration loader.
 *
 * Parses `.env` once per process (compiled to `storage/cache/env.php` in production
 * so OPcache keeps it in memory) and exposes typed static properties.
 *
 * Values live in a private static array instead of `$_ENV`, so they survive between
 * requests in long-running runtimes (FrankenPHP worker mode) where superglobals are reset.
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#env
 */
class Config
{
    public static string $DIR_PROJECT = '';
    public static string $DIR_PACKAGE = '';
    public static string $DIR_CORE = '';
    public static string $DIR_APP = '';
    public static string $DIR_PUBLIC = '';
    public static string $DIR_STORAGE = '';

    public static string $APP_NAME = 'LilaPHP';
    public static string $APP_ENV = 'development';
    public static bool $DEBUG = true;
    public static string $APP_URL = 'http://localhost:8000';
    public static string $APP_LANG = 'es';
    public static string $APP_MODE = 'web';
    /** CSS framework (`UI_FRAMEWORK` in .env): tailwind (default) or bootstrap (5.3, no Tailwind at all). */
    public static string $UI_FRAMEWORK = 'tailwind';
    /** UI theme (`UI_THEME` in .env), see UI_FRAMEWORK_THEMES: lila (default, square glass), shadcn, material or bootstrap. */
    public static string $UI_THEME = 'lila';
    /** Palette of the active theme (`UI_ACCENT` in .env), see UI_THEME_ACCENTS. The first one is the default. */
    public static string $UI_ACCENT = 'blue';
    /** Themes of each framework; the first one is the default. */
    public const UI_FRAMEWORK_THEMES = [
        'tailwind' => ['lila', 'shadcn', 'material'],
        'bootstrap' => ['material', 'bootstrap'],
    ];
    public const UI_THEMES = ['lila', 'shadcn', 'material', 'bootstrap'];
    public const UI_THEME_ACCENTS = [
        // Soft fills and the gradient of .gradient-text.
        'lila' => ['blue', 'violet', 'teal', 'rose', 'graphite'],
        // Plain Bootstrap: its own --bs-* variables are the palette.
        'bootstrap' => ['default'],
        // Primary + Pink accent, like bootstrap-material's palette switcher.
        'material' => ['indigo', 'soft', 'pastel', 'deep-purple', 'teal'],
        // Only the primary button changes; everything else stays zinc.
        'shadcn' => ['black', 'blue', 'indigo', 'teal', 'pink', 'violet', 'orange'],
    ];
    /** Icons of icon() / <x-icon> (`UI_ICONS` in .env): `svg` (included, no internet), `material` (Google font) or `none`. */
    public static string $UI_ICONS = 'svg';
    /** @deprecated 2.5: shadcn accents, use UI_THEME_ACCENTS. */
    public const UI_ACCENTS = ['black', 'blue', 'indigo', 'teal', 'pink', 'violet', 'orange'];
    public static string $HOST = '127.0.0.1';
    public static int $PORT = 8000;

    public static string $DB_TYPE = 'sqlite';
    public static string $DB_HOST = '127.0.0.1';
    public static int $DB_PORT = 3306;
    public static string $DB_NAME = 'lilaphp';
    public static string $DB_USER = 'root';
    public static string $DB_PASSWORD = '';
    public static string $DB_FILE = '';

    public static string $REDIS_HOST = '127.0.0.1';
    public static int $REDIS_PORT = 6379;
    public static string $REDIS_PASSWORD = '';
    public static string $CACHE_DRIVER = 'auto';
    public static string $QUEUE_DRIVER = 'database';

    public static string $APP_KEY = '';
    public static string $API_KEY = '';
    public static string $DESKTOP_TOKEN = '';
    public static string $CORS_ALLOWED_ORIGINS = '';
    public static string $TRUSTED_PROXIES = '127.0.0.1,::1';
    public static bool $LOG_ENABLED = true;
    public static int $RATE_LIMIT = 0;
    public static int $RATE_LIMIT_WINDOW = 60;

    public static string $AI_PROVIDER = 'openai';
    public static string $AI_KEY = '';
    public static string $OPENAI_API_KEY = '';
    public static string $GEMINI_API_KEY = '';
    public static string $DEEPSEEK_API_KEY = '';
    public static string $ANTHROPIC_API_KEY = '';
    public static string $OLLAMA_BASE_URL = 'http://localhost:11434';

    public static string $MAIL_DRIVER = 'log';
    public static string $MAIL_HOST = '127.0.0.1';
    public static int $MAIL_PORT = 587;
    public static string $MAIL_USER = '';
    public static string $MAIL_PASSWORD = '';
    public static string $MAIL_ENCRYPTION = 'starttls';
    public static string $MAIL_FROM = 'noreply@localhost';
    public static string $MAIL_FROM_NAME = '';

    /** @var array<string, mixed> */
    private static array $env = [];
    private static bool $loaded = false;

    /**
     * Loads configuration once per process.
     *
     * @example
     * ```php
     * Config::load();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        self::initPaths();

        $envFile = self::activeConfigFile();
        $cacheFile = self::$DIR_STORAGE . '/cache/env.php';
        $vars = null;

        if (is_file($cacheFile) && (!is_file($envFile) || filemtime($envFile) <= filemtime($cacheFile))) {
            $cached = @include $cacheFile;
            $vars = is_array($cached) ? $cached : null;
        }

        if ($vars === null) {
            $vars = is_file($envFile) ? self::parseEnvFile($envFile) : [];
            $debug = filter_var($vars['APP_DEBUG'] ?? true, FILTER_VALIDATE_BOOLEAN);
            if (!$debug || ($vars['APP_ENV'] ?? '') === 'production') {
                self::saveCache($cacheFile, $vars);
            }
        }

        // Real process environment variables (systemd Environment=, Tauri sidecar...) win over .env.
        foreach ($vars as $key => $value) {
            $real = getenv((string) $key);
            if ($real !== false && $real !== '') {
                $vars[$key] = self::castValue($real);
            }
        }
        foreach (['APP_MODE', 'UI_FRAMEWORK', 'UI_THEME', 'UI_ACCENT', 'UI_ICONS', 'DATA_DIR', 'PORT', 'HOST', 'WS_PORT', 'APP_ENV', 'APP_DEBUG', 'DESKTOP_TOKEN', 'DB_FILE', 'APP_URL'] as $key) {
            $real = getenv($key);
            if ($real !== false && $real !== '' && !array_key_exists($key, $vars)) {
                $vars[$key] = self::castValue($real);
            }
        }

        self::$env = $vars;
        self::apply();
        self::$loaded = true;
    }

    /**
     * Returns a configuration value from the loaded environment.
     *
     * @param string $key Variable name, e.g. 'APP_NAME'.
     * @param mixed $default Returned when the variable is missing.
     * @return mixed
     *
     * @example
     * ```php
     * Config::get('STRIPE_KEY');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$env)) {
            return self::$env[$key];
        }
        $real = getenv($key);
        return $real !== false ? $real : $default;
    }

    /**
     * Overrides a value at runtime (tests, desktop shell...).
     *
     * @param string $key Variable name, e.g. 'APP_NAME'.
     * @param mixed $value New value for this process (.env is not modified).
     *
     * @example
     * ```php
     * Config::set('CACHE_DRIVER', 'memory');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function set(string $key, mixed $value): void
    {
        self::$env[$key] = $value;
        self::apply();
    }

    /**
     * Absolute path inside the writable storage directory.
     *
     * @param string $path Path relative to storage/ (or DATA_DIR).
     * @return string
     *
     * @example
     * ```php
     * Config::storage('exports/clientes.csv');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function storage(string $path = ''): string
    {
        return rtrim(self::$DIR_STORAGE . '/' . ltrim($path, '/'), '/');
    }

    /**
     * Name that separates this app from the others on the same server: `tienda-a1b2c3`. First part of every key in APCu
     * and Redis (`tienda-a1b2c3:cache:clientes`) and base of the session cookie. It comes from the service or app name
     * plus the data folder, so it stays the same in every release. CACHE_PREFIX replaces it.
     *
     * @return string
     *
     * @example
     * ```php
     * $key = Config::projectKey() . ':cache:clientes';
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function projectKey(): string
    {
        $slug = static fn (string $v): string => trim((string) preg_replace('/[^a-z0-9_.-]+/', '-', strtolower($v)), '-');
        $custom = $slug((string) self::get('CACHE_PREFIX', ''));
        if ($custom !== '') {
            return $custom;
        }
        $name = $slug((string) self::get('SERVICE_NAME', '')) ?: ($slug(self::$APP_NAME) ?: 'app');
        return $name . '-' . substr(md5(str_replace('\\', '/', realpath(self::$DIR_STORAGE) ?: self::$DIR_STORAGE)), 0, 6);
    }

    /**
     * True when the app runs as a desktop sidecar (APP_MODE=desktop).
     *
     * @return bool
     *
     * @example
     * ```php
     * if (Config::isDesktop()) { echo 'app de escritorio'; }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#detectar-modo
     */
    public static function isDesktop(): bool
    {
        return self::$APP_MODE === 'desktop';
    }

    /**
     * True for development environments with debug on (hot reload, verbose errors).
     *
     * @return bool
     *
     * @example
     * ```php
     * if (Config::isDev()) { dd($data); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function isDev(): bool
    {
        return self::$DEBUG && in_array(strtolower(self::$APP_ENV), ['dev', 'development', 'local'], true);
    }

    /**
     * Absolute path of the .env of the project.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function envFile(): string
    {
        if (self::$DIR_PROJECT === '') {
            self::initPaths();
        }
        return self::$DIR_PROJECT . '/.env';
    }

    /**
     * Path to the desktop-only `.secrets` file (never `.env`).
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#modo-liviano
     */
    public static function desktopSecretsFile(): string
    {
        if (self::$DIR_PROJECT === '') {
            self::initPaths();
        }
        $explicit = getenv('LILA_DESKTOP_SECRETS');
        if (is_string($explicit) && $explicit !== '') {
            return self::absolute($explicit);
        }
        $runtimeSecrets = self::$DIR_STORAGE . '/.secrets';
        $projectSecrets = self::$DIR_PROJECT . '/desktop/.secrets';
        if (is_file($runtimeSecrets)) {
            return $runtimeSecrets;
        }
        if (is_file($projectSecrets)) {
            if (!is_dir(self::$DIR_STORAGE)) {
                @mkdir(self::$DIR_STORAGE, 0775, true);
            }
            if (@copy($projectSecrets, $runtimeSecrets)) {
                @chmod($runtimeSecrets, 0600);
                return $runtimeSecrets;
            }
            return $projectSecrets;
        }
        return $runtimeSecrets;
    }

    /**
     * Active configuration source: `desktop/.secrets` (or `DATA_DIR/.secrets`) in desktop mode, `.env` otherwise.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#modo-liviano
     */
    public static function activeConfigFile(): string
    {
        $envMode = strtolower((string) (getenv('APP_MODE') ?: ''));
        if ($envMode === 'desktop' || (is_string(getenv('LILA_DESKTOP_SECRETS')) && getenv('LILA_DESKTOP_SECRETS') !== '')) {
            $file = self::desktopSecretsFile();
            if (!is_file($file)) {
                @mkdir(dirname($file), 0775, true);
                @file_put_contents($file, Desktop::buildSafeSecrets(self::envFile()), LOCK_EX);
                @chmod($file, 0600);
            }
            return $file;
        }
        return self::envFile();
    }

    /** Finds the folders of the package and of the project. */
    private static function initPaths(): void
    {
        self::$DIR_CORE = __DIR__;
        self::$DIR_PACKAGE = dirname(__DIR__);

        if (defined('LILA_ROOT') && is_string(LILA_ROOT) && LILA_ROOT !== '') {
            self::$DIR_PROJECT = rtrim(LILA_ROOT, '/\\');
        } elseif (str_ends_with(str_replace('\\', '/', self::$DIR_PACKAGE), '/vendor/seip25/lila-php')) {
            self::$DIR_PROJECT = dirname(self::$DIR_PACKAGE, 3);
        } else {
            self::$DIR_PROJECT = self::$DIR_PACKAGE;
        }

        self::$DIR_APP = self::$DIR_PROJECT . '/app';
        self::$DIR_PUBLIC = self::$DIR_PROJECT . '/public';

        $dataDir = getenv('DATA_DIR');
        self::$DIR_STORAGE = ($dataDir !== false && $dataDir !== '')
            ? rtrim($dataDir, '/\\')
            : self::$DIR_PROJECT . '/storage';
    }

    /** Copies the loaded variables to the typed properties of this class. */
    private static function apply(): void
    {
        $e = self::$env;
        $str = static fn(string $k, string $d = ''): string => (string) ($e[$k] ?? $d);
        $bool = static fn(string $k, bool $d): bool => filter_var($e[$k] ?? $d, FILTER_VALIDATE_BOOLEAN);

        if (!empty($e['DATA_DIR'])) {
            self::$DIR_STORAGE = self::absolute((string) $e['DATA_DIR']);
        }

        self::$APP_NAME = $str('APP_NAME', 'LilaPHP');
        self::$APP_ENV = $str('APP_ENV', 'development');
        self::$DEBUG = $bool('APP_DEBUG', true);
        self::$APP_URL = rtrim($str('APP_URL', 'http://localhost:8000'), '/');
        self::$APP_LANG = $str('APP_LANG', $str('LANG_DEFAULT', 'es'));
        self::$APP_MODE = strtolower($str('APP_MODE', 'web'));
        [self::$UI_FRAMEWORK, self::$UI_THEME, self::$UI_ACCENT] = self::resolveTheme($str('UI_THEME'), $str('UI_ACCENT'), $str('UI_FRAMEWORK'));
        $icons = strtolower(trim($str('UI_ICONS', 'svg')));
        self::$UI_ICONS = in_array($icons, ['material', 'none'], true) ? $icons : 'svg';
        self::$HOST = $str('HOST', '127.0.0.1');
        self::$PORT = (int) ($e['PORT'] ?? $e['HTTP_PORT'] ?? 8000);

        self::$DB_TYPE = strtolower($str('DB_TYPE', 'sqlite'));
        self::$DB_HOST = $str('DB_HOST', '127.0.0.1');
        self::$DB_PORT = (int) ($e['DB_PORT'] ?? (self::$DB_TYPE === 'pgsql' ? 5432 : 3306));
        self::$DB_NAME = $str('DB_NAME', 'lilaphp');
        self::$DB_USER = $str('DB_USER', 'root');
        self::$DB_PASSWORD = $str('DB_PASSWORD');
        $dbFile = $str('DB_FILE', 'storage/database/app.sqlite');
        // `storage/...` always means the writable storage dir (DATA_DIR in desktop/binary builds).
        self::$DB_FILE = str_starts_with($dbFile, 'storage/')
            ? self::$DIR_STORAGE . substr($dbFile, 7)
            : self::absolute($dbFile);

        self::$REDIS_HOST = $str('REDIS_HOST', '127.0.0.1');
        self::$REDIS_PORT = (int) ($e['REDIS_PORT'] ?? 6379);
        self::$REDIS_PASSWORD = $str('REDIS_PASSWORD');
        self::$CACHE_DRIVER = strtolower($str('CACHE_DRIVER', 'auto'));
        self::$QUEUE_DRIVER = strtolower($str('QUEUE_DRIVER', 'database'));

        self::$APP_KEY = $str('APP_KEY');
        self::$API_KEY = $str('API_KEY');
        self::$DESKTOP_TOKEN = $str('DESKTOP_TOKEN');
        self::$CORS_ALLOWED_ORIGINS = $str('CORS_ALLOWED_ORIGINS');
        self::$TRUSTED_PROXIES = $str('TRUSTED_PROXIES', '127.0.0.1,::1');
        self::$LOG_ENABLED = $bool('LOG_ENABLED', true);

        $rate = strtolower(trim($str('RATE_LIMIT', '0')));
        self::$RATE_LIMIT = in_array($rate, ['false', 'none', 'off', 'null', ''], true) ? 0 : (int) $rate;
        self::$RATE_LIMIT_WINDOW = (int) ($e['RATE_LIMIT_WINDOW'] ?? 60);

        self::$AI_PROVIDER = $str('AI_PROVIDER', 'openai');
        self::$AI_KEY = (string) ($e['AI_KEY'] ?? $e['API_IA_KEY'] ?? '');
        self::$OPENAI_API_KEY = $str('OPENAI_API_KEY', self::$AI_KEY);
        self::$GEMINI_API_KEY = $str('GEMINI_API_KEY', self::$AI_KEY);
        self::$DEEPSEEK_API_KEY = $str('DEEPSEEK_API_KEY', self::$AI_KEY);
        self::$ANTHROPIC_API_KEY = $str('ANTHROPIC_API_KEY', self::$AI_KEY);
        self::$OLLAMA_BASE_URL = $str('OLLAMA_BASE_URL', 'http://localhost:11434');

        self::$MAIL_DRIVER = strtolower($str('MAIL_DRIVER', 'log'));
        self::$MAIL_HOST = $str('MAIL_HOST', '127.0.0.1');
        self::$MAIL_PORT = (int) ($e['MAIL_PORT'] ?? 587);
        self::$MAIL_USER = $str('MAIL_USER');
        self::$MAIL_PASSWORD = $str('MAIL_PASSWORD');
        self::$MAIL_ENCRYPTION = strtolower($str('MAIL_ENCRYPTION', 'starttls'));
        self::$MAIL_FROM = $str('MAIL_FROM', 'noreply@localhost');
        self::$MAIL_FROM_NAME = $str('MAIL_FROM_NAME', self::$APP_NAME);
    }

    /**
     * Resolves a path relative to the project root.
     *
     * @param string $path Path of the file or folder.
     * @return string Absolute path, resolved from the project folder.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function absolute(string $path): string
    {
        if ($path === '' || $path === ':memory:') {
            return $path;
        }
        if (str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:[\\\\\/]/', $path)) {
            return $path;
        }
        return self::$DIR_PROJECT . '/' . ltrim($path, './');
    }

    /**
     * Parses a .env file without external dependencies.
     *
     * @param string $path Path of the file or folder.
     * @return array<string, string|bool|int|float> Variables by name.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function parseEnvFile(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return [];
        }

        $parsed = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            $quoted = strlen($value) >= 2
                && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")));
            if ($quoted) {
                $parsed[$key] = substr($value, 1, -1);
                continue;
            }

            // Strip trailing inline comments: VALUE # comment
            $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;
            $parsed[$key] = self::castValue($value);
        }

        return $parsed;
    }

    /**
     * Turns the UI_* values into a valid combination.
     *
     * @param string $theme lila, shadcn, material or bootstrap ('' = default of the framework).
     * @param string $accent Palette of the theme ('' = its first one).
     * @param string $framework tailwind or bootstrap ('' = deduced from the theme).
     * @return array{0: string, 1: string, 2: string} [framework, theme, accent]
     *
     * @example
     * ```php
     * [$framework, $theme, $accent] = Config::resolveTheme('shadcn', 'blue');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#temas-clases
     */
    public static function resolveTheme(string $theme, string $accent = '', string $framework = ''): array
    {
        [$theme, $accent, $framework] = array_map(static fn (string $v): string => strtolower(trim($v)), [$theme, $accent, $framework]);
        if (!isset(self::UI_FRAMEWORK_THEMES[$framework])) {
            $framework = $theme === 'bootstrap' ? 'bootstrap' : 'tailwind';
        }
        if (!in_array($theme, self::UI_FRAMEWORK_THEMES[$framework], true)) {
            // 2.4 projects only wrote UI_ACCENT (shadcn was the only style): keep them on shadcn.
            $legacy = $theme === '' && $accent !== '' && $framework === 'tailwind';
            $theme = $legacy ? 'shadcn' : self::UI_FRAMEWORK_THEMES[$framework][0];
        }
        $accents = self::UI_THEME_ACCENTS[$theme];
        return [$framework, $theme, in_array($accent, $accents, true) ? $accent : $accents[0]];
    }

    /**
     * Converts true/false and whole numbers, only when the original text is not lost.
     *
     * @param string $value
     * @return string|int|float|bool
     */
    private static function castValue(string $value): string|bool|int|float
    {
        $lower = strtolower($value);
        if ($lower === 'true') {
            return true;
        }
        if ($lower === 'false') {
            return false;
        }
        if ($lower === 'null') {
            return '';
        }
        // Only cast what survives the round trip: passwords, phones and ids such as "1e5" or "123.450" stay as text.
        if ((string) (int) $value === $value) {
            return (int) $value;
        }
        if (is_numeric($value) && (string) (float) $value === $value) {
            return (float) $value;
        }
        return $value;
    }

    /**
     * Writes a PHP array file that OPcache can keep in shared memory.
     *
     * @param string $path Path of the file or folder.
     * @param array $data Values to compile.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function saveCache(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok = @file_put_contents($tmp, "<?php\n\nreturn " . var_export($data, true) . ";\n", LOCK_EX) !== false;
        @chmod($tmp, 0600); // holds the secrets of .env
        return $ok && @rename($tmp, $path);
    }

    /**
     * Compiles .env into storage/cache/env.php (php cli.php optimize).
     *
     * @param string|null $envFile File to compile. Default: the active one.
     * @return bool True when the compiled file was written.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function cache(?string $envFile = null): bool
    {
        $envFile ??= self::activeConfigFile();
        if (!is_file($envFile)) {
            return false;
        }
        return self::saveCache(self::$DIR_STORAGE . '/cache/env.php', self::parseEnvFile($envFile));
    }

    /**
     * Deletes the compiled configuration (`php cli.php cache:clear`).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function clearCache(): bool
    {
        if (self::$DIR_STORAGE === '') {
            self::initPaths();
        }
        $file = self::$DIR_STORAGE . '/cache/env.php';
        return !is_file($file) || @unlink($file);
    }

    /**
     * Reloads configuration from disk (used by CLI after editing .env).
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#env
     */
    public static function reload(): void
    {
        self::$loaded = false;
        self::$env = [];
        self::load();
    }
}
