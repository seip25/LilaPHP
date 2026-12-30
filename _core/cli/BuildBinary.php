<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php build:binary [--run]`
 *
 * Prepares `build/app/` (production copy of the project: no .git, docs, storage data or dev files,
 * APP_ENV=production) and builds a single self-contained executable with FrankenPHP's static builder:
 * the PHP runtime + your app + assets in one file.
 *
 *   ./build/my-app php-server --listen 127.0.0.1:8000     # serve
 *   ./build/my-app php-cli cli.php migrate                # run CLI commands
 *
 * `--run` executes the builder (requires Docker, or `FRANKENPHP_SRC=/path/to/frankenphp` with Go
 * on Linux/macOS). Without it, the exact commands are printed.
 *
 * @link https://seip25.github.io/LilaPHP/desktop.html#binario-unico
 */
class BuildBinary extends Command
{
    private const EXCLUDE = ['.git', '.github', 'build', 'deploy', 'docs', 'desktop', 'node_modules', 'bin', 'tests', '.env', '.env.bak', '.idea', '.vscode'];

    /**
     * Runs `php cli.php build:binary`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php build:binary
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#binario-unico
     */
    public function run(array $args): int
    {
        $project = Config::$DIR_PROJECT;
        $build = $project . '/build';
        $app = $build . '/app';
        $name = $this->slug(Config::$APP_NAME);

        $this->banner('build:binary');
        $this->prepareApp();
        $this->warning($this->t(
            'El .env queda embebido en el binario. Para distribuirlo a terceros, sacá secretos y pasalos como variables de entorno.',
            'The .env is embedded in the binary. Before distributing it, remove secrets and pass them as environment variables.'
        ));
        $this->warning($this->t(
            'Dentro del binario la app es de solo lectura: definí DATA_DIR (carpeta escribible para SQLite, caché y logs).',
            'Inside the binary the app is read-only: set DATA_DIR (writable folder for SQLite, cache and logs).'
        ));

        $this->success("build/app/ " . $this->t('listo', 'ready'));

        $extensions = 'ctype,curl,fileinfo,filter,mbstring,openssl,pdo,pdo_sqlite,pdo_mysql,session,sqlite3,tokenizer,zlib';

        // Dockerfile from the FrankenPHP "embed" docs (static builder image).
        file_put_contents("{$build}/static-build.Dockerfile", <<<DOCKER
FROM --platform=linux/amd64 dunglas/frankenphp:static-builder
WORKDIR /go/src/app/dist/app
COPY app/ .
WORKDIR /go/src/app/
RUN EMBED=dist/app/ PHP_EXTENSIONS={$extensions} ./build-static.sh

DOCKER);

        $docker = "cd {$build} && docker build -t {$name}-static -f static-build.Dockerfile . \\\n"
            . "  && docker cp \$(docker create --name {$name}-tmp {$name}-static):/go/src/app/dist/frankenphp-linux-x86_64 {$name} \\\n"
            . "  && docker rm {$name}-tmp";
        $native = "cd \$FRANKENPHP_SRC && EMBED={$app} PHP_EXTENSIONS={$extensions} ./build-static.sh && cp dist/frankenphp-* {$build}/{$name}";

        if (!$this->hasFlag($args, 'run')) {
            $this->line();
            $this->line($this->t('Compilar con Docker (Linux):', 'Build with Docker (Linux):'));
            $this->line("  \033[36m{$docker}\033[0m");
            $this->line($this->t('O nativo (Linux/macOS, requiere Go y el repo de FrankenPHP):', 'Or native (Linux/macOS, needs Go and the FrankenPHP repo):'));
            $this->line("  \033[36m{$native}\033[0m");
            $this->line();
            $this->line($this->t('Luego: ', 'Then: ') . "DATA_DIR=./data ./build/{$name} php-server --root public/ --listen 127.0.0.1:8000");
            $this->line($this->t('Windows: usá desktop:init (PHP estático de static-php-cli como sidecar).', 'Windows: use desktop:init (static PHP from static-php-cli as sidecar).'));
            return 0;
        }

        $src = getenv('FRANKENPHP_SRC');
        if (is_string($src) && $src !== '' && is_file($src . '/build-static.sh')) {
            return $this->execShell("FRANKENPHP_SRC=" . escapeshellarg($src) . " sh -c " . escapeshellarg($native));
        }
        if ($this->which('docker') !== null) {
            return $this->execShell(str_replace("\\\n", '', $docker));
        }
        $this->error($this->t('Se necesita Docker o FRANKENPHP_SRC para compilar.', 'Docker or FRANKENPHP_SRC is required to build.'));
        return 1;
    }

    /**
     * Copies the project to build/app/ with a production .env. Returns the path.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#binario-unico
     */
    public function prepareApp(): string
    {
        $project = Config::$DIR_PROJECT;
        $app = $project . '/build/app';

        self::removeTree($app);
        @mkdir($app, 0775, true);
        $this->copyTree($project, $app);

        foreach (['cache/data', 'logs', 'sessions', 'database', 'uploads'] as $dir) {
            @mkdir("{$app}/storage/{$dir}", 0775, true);
        }

        // Production .env (secrets can still be overridden with real environment variables).
        $envSource = is_file($project . '/.env') ? (string) file_get_contents($project . '/.env') : (string) file_get_contents($project . '/.env_example');
        $envSource = (string) preg_replace(['/^APP_ENV=.*$/m', '/^APP_DEBUG=.*$/m'], ['APP_ENV=production', 'APP_DEBUG=false'], $envSource);
        file_put_contents("{$app}/.env", $envSource);

        return $app;
    }

    /**
     * Recursive delete in PHP (works on Windows too).
     *
     * @param string $dir Folder to delete.
     *
     * @link https://seip25.github.io/LilaPHP/desktop.html#binario-unico
     */
    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Copies a folder without development files.
     *
     * @param string $from
     * @param string $to
     */
    private function copyTree(string $from, string $to): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $f) use ($from): bool {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
                    $top = explode('/', $rel)[0];
                    if (in_array($top, self::EXCLUDE, true)) {
                        return false;
                    }
                    // Never ship runtime data
                    if (str_starts_with($rel, 'storage/') && $f->isFile() && $f->getFilename() !== '.gitkeep') {
                        return false;
                    }
                    return !str_ends_with($rel, '.sqlite') && !str_ends_with($rel, '.sqlite-wal') && !str_ends_with($rel, '.sqlite-shm');
                }
            ),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
            if ($item->isDir()) {
                @mkdir($target, 0775, true);
            } else {
                copy($item->getPathname(), $target);
            }
        }
    }

    /**
     * Name for files: lower case letters, numbers and dashes.
     *
     * @param string $value
     * @return string
     */
    private function slug(string $value): string
    {
        return strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-')) ?: 'app';
    }
}
