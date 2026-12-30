<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php css:build [--watch]`
 *
 * Compiles app/assets/app.css → public/css/app.css with the Tailwind v4 standalone binary
 * (single executable, no Node.js). The binary is downloaded once to `bin/tailwindcss`.
 * Layouts use the compiled file automatically in production (see View::styles()).
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#produccion
 */
class CssBuild extends Command
{
    /**
     * Runs `php cli.php css:build`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php css:build
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#produccion
     */
    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        if (\Core\View::framework() === 'bootstrap') {
            return $this->buildBootstrap();
        }
        $binary = $this->binary();
        if ($binary === null) {
            return 1;
        }

        $uiCss = Config::$DIR_APP . '/ui/assets/app.css';
        $input = is_file($uiCss) ? $uiCss : (Config::$DIR_APP . '/assets/app.css');
        $output = Config::$DIR_PUBLIC . '/css/app.css';
        if (!is_file($input)) {
            $this->error($this->t('Falta app/ui/assets/app.css o app/assets/app.css', 'Missing app/ui/assets/app.css or app/assets/app.css'));
            return 1;
        }
        @mkdir(dirname($output), 0775, true);

        $buildInput = $input;
        $tempEntry = null;
        $themeFile = \Core\View::themeCssPath();
        if ($themeFile !== null) {
            $tempEntry = Config::storage('cache/lila-css-entry.css');
            @mkdir(dirname($tempEntry), 0775, true);
            $userCss = (string) file_get_contents($input);
            $inputDir = dirname($input);
            $entryDir = dirname($tempEntry);

            // Rewrite relative @source paths from user's CSS dir to absolute paths so Tailwind CLI scans cleanly.
            $userCss = (string) preg_replace_callback(
                '/(@source\s+["\'])([^"\']+)(["\']\s*;)/m',
                static function (array $m) use ($inputDir): string {
                    $resolved = realpath($inputDir . DIRECTORY_SEPARATOR . $m[2]);
                    if ($resolved === false) {
                        return $m[0];
                    }
                    return $m[1] . str_replace('\\', '/', $resolved) . $m[3];
                },
                $userCss
            );
            $userBody = trim((string) preg_replace('/^\s*@import\s+["\']tailwindcss["\'];\s*$/m', '', $userCss));
            $themeCss = \Core\View::themeCss();
            file_put_contents($tempEntry, "@import \"tailwindcss\";\n\n{$themeCss}\n\n{$userBody}\n");
            $buildInput = $tempEntry;
        }

        $cmd = escapeshellarg($binary) . ' -i ' . escapeshellarg($buildInput) . ' -o ' . escapeshellarg($output)
            . ($this->hasFlag($args, 'watch') ? ' --watch' : ' --minify');

        $code = $this->execShell('cd ' . escapeshellarg(Config::$DIR_PROJECT) . ' && ' . $cmd);
        if ($tempEntry !== null && !$this->hasFlag($args, 'watch')) {
            @unlink($tempEntry);
        }
        if ($code === 0 && !$this->hasFlag($args, 'watch')) {
            file_put_contents($output, "\n" . self::signature(), FILE_APPEND);
            $this->success('public/css/app.css (' . round(filesize($output) / 1024, 1) . ' KB)');
        }
        return $code;
    }

    /**
     * With UI_FRAMEWORK=bootstrap there is nothing to compile: joins the theme CSS and your app.css in one file.
     *
     * @return int
     */
    private function buildBootstrap(): int
    {
        $output = Config::$DIR_PUBLIC . '/css/app.css';
        @mkdir(dirname($output), 0775, true);
        $css = (string) preg_replace(['#/\*.*?\*/#s', '/\s+/'], ['', ' '], \Core\View::bootstrapCss() . "\n" . \Core\View::userCss());
        if (file_put_contents($output, trim($css) . "\n" . self::signature()) === false) {
            $this->error($this->t('No se pudo escribir public/css/app.css', 'Could not write public/css/app.css'));
            return 1;
        }
        $this->success('public/css/app.css (' . round(filesize($output) / 1024, 1) . ' KB, Bootstrap)');
        return 0;
    }

    /**
     * Last line of the compiled file: View::styles() checks that it matches the active theme.
     *
     * @return string
     */
    private static function signature(): string
    {
        return '/*! lila-theme:' . \Core\View::framework() . '/' . \Core\View::themeName() . " */\n";
    }

    /**
     * Path of the Tailwind binary. Offers to download it when it is missing.
     *
     * @return string|null
     */
    private function binary(): ?string
    {
        $local = Config::$DIR_PROJECT . '/bin/tailwindcss' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        if (is_file($local)) {
            return $local;
        }
        if (($global = $this->which('tailwindcss')) !== null) {
            return $global;
        }

        $arch = in_array(php_uname('m'), ['arm64', 'aarch64'], true) ? 'arm64' : 'x64';
        $os = match (PHP_OS_FAMILY) {
            'Darwin' => 'macos',
            'Windows' => 'windows',
            default => 'linux',
        };
        $asset = "tailwindcss-{$os}-{$arch}" . ($os === 'windows' ? '.exe' : '');
        $version = (string) (getenv('TAILWIND_VERSION') ?: '');
        $url = $version !== ''
            ? "https://github.com/tailwindlabs/tailwindcss/releases/download/{$version}/{$asset}"
            : "https://github.com/tailwindlabs/tailwindcss/releases/latest/download/{$asset}";

        if (!$this->confirm($this->t("Descargar el binario de Tailwind ({$asset}, ~100 MB) a bin/?", "Download the Tailwind binary ({$asset}, ~100 MB) to bin/?"))) {
            return null;
        }

        @mkdir(dirname($local), 0775, true);
        $this->info($url);
        $ok = $this->which('curl') !== null
            ? $this->execShell('curl -fsSL -o ' . escapeshellarg($local) . ' ' . escapeshellarg($url)) === 0
            : (bool) @file_put_contents($local, @file_get_contents($url));

        if (!$ok || !is_file($local) || filesize($local) < 1_000_000) {
            @unlink($local);
            $this->error($this->t('No se pudo descargar. Bajalo a mano y guardalo como bin/tailwindcss', 'Download failed. Get it manually and save it as bin/tailwindcss'));
            return null;
        }
        @chmod($local, 0755);
        // GitHub rejects files over 100 MB: a project created before this rule would not be able to push.
        $ignore = Config::$DIR_PROJECT . '/.gitignore';
        if (is_file($ignore) && preg_match('#^/?bin/(\*|tailwindcss|$)#m', $rules = (string) file_get_contents($ignore)) !== 1) {
            file_put_contents($ignore, rtrim($rules) . "\nbin/tailwindcss*\n");
            $this->success('.gitignore: bin/tailwindcss*');
        }
        return $local;
    }
}
