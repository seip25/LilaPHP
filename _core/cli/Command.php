<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Base CLI command: colored output, options parsing and interactive prompts.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
 */
abstract class Command
{
    /** Accept every default without asking (--yes / -y). */
    protected bool $assumeYes = false;

    /**
     * Runs the command.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    abstract public function run(array $args): int;

    /**
     * Prints a › line.
     *
     * @param string $message Text.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function info(string $message): void
    {
        echo "\033[36m›\033[0m {$message}" . PHP_EOL;
    }

    /**
     * Prints a green ✔ line.
     *
     * @param string $message Text.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function success(string $message): void
    {
        echo "\033[32m✔\033[0m {$message}" . PHP_EOL;
    }

    /**
     * Prints a yellow ⚠ line.
     *
     * @param string $message Text.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function warning(string $message): void
    {
        echo "\033[33m⚠\033[0m  {$message}" . PHP_EOL;
    }

    /**
     * Prints a red ✖ line.
     *
     * @param string $message Text.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function error(string $message): void
    {
        fwrite(STDERR, "\033[31m✖ {$message}\033[0m" . PHP_EOL);
    }

    /**
     * Prints a plain line.
     *
     * @param string $message Text.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function line(string $message = ''): void
    {
        echo $message . PHP_EOL;
    }

    /**
     * Prints the title of the command.
     *
     * @param string $title Title.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function banner(string $title): void
    {
        echo PHP_EOL . "\033[1;35m🌸 {$title}\033[0m" . PHP_EOL . PHP_EOL;
    }

    /**
     * Translates between Spanish and English according to APP_LANG.
     *
     * @param string $es Text in Spanish.
     * @param string $en Text in English.
     * @return string
     *
     * @example
     * ```php
     * $this->info($this->t('Listo', 'Done'));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function t(string $es, string $en): string
    {
        return Config::$APP_LANG === 'en' ? $en : $es;
    }

    /**
     * Reads `--name=value` or `--name value`. Returns true for bare flags, null if absent.
     *
     * @param array $args Arguments of the command.
     * @param string $name Name without dashes.
     * @return string|bool|null
     *
     * @example
     * ```php
     * $keep = (int) ($this->option($args, 'keep') ?: 14);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function option(array $args, string $name): string|bool|null
    {
        foreach ($args as $i => $arg) {
            if ($arg === "--{$name}") {
                $next = $args[$i + 1] ?? null;
                return ($next !== null && !str_starts_with((string) $next, '-')) ? (string) $next : true;
            }
            if (str_starts_with((string) $arg, "--{$name}=")) {
                return substr((string) $arg, strlen($name) + 3);
            }
        }
        return null;
    }

    /**
     * True when one of the flags is present.
     *
     * @param array $args Arguments of the command.
     * @param string ...$names Names without dashes.
     * @return bool
     *
     * @example
     * ```php
     * $force = $this->hasFlag($args, 'force', 'f');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function hasFlag(array $args, string ...$names): bool
    {
        foreach ($names as $name) {
            if (in_array(strlen($name) === 1 ? "-{$name}" : "--{$name}", $args, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Asks a question; Enter accepts the default.
     *
     * @param string $question Question.
     * @param string $default Used when the user presses Enter, with --yes or without a terminal.
     * @return string
     *
     * @example
     * ```php
     * $name = $this->ask('Nombre', 'LilaApp');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function ask(string $question, string $default = ''): string
    {
        if ($this->assumeYes || !$this->interactive()) {
            return $default;
        }
        $suffix = $default !== '' ? " \033[2m[{$default}]\033[0m" : '';
        echo "\033[36m?\033[0m {$question}{$suffix} ";
        $answer = fgets(STDIN);
        $answer = $answer === false ? '' : trim($answer);
        return $answer === '' ? $default : $answer;
    }

    /**
     * Yes/No question. Accepts s/si/y/yes and n/no.
     *
     * @param string $question Question.
     * @param bool $default Used when the user presses Enter, with --yes or without a terminal.
     * @return bool
     *
     * @example
     * ```php
     * if (!$this->confirm('¿Borrar?', false)) { return 0; }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function confirm(string $question, bool $default = true): bool
    {
        if ($this->assumeYes || !$this->interactive()) {
            return $default;
        }
        $hint = $default ? $this->t('S/n', 'Y/n') : $this->t('s/N', 'y/N');
        while (true) {
            echo "\033[36m?\033[0m {$question} \033[2m[{$hint}]\033[0m ";
            $answer = fgets(STDIN);
            $answer = strtolower(trim($answer === false ? '' : $answer));
            if ($answer === '') {
                return $default;
            }
            if (in_array($answer, ['s', 'si', 'sí', 'y', 'yes'], true)) {
                return true;
            }
            if (in_array($answer, ['n', 'no'], true)) {
                return false;
            }
        }
    }

    /**
     * Pick one option by number or value.
     *
     * @param string $question Question.
     * @param array<string, string> $options value => label
     * @param string $default Used when the user presses Enter, with --yes or without a terminal.
     * @return string
     *
     * @example
     * ```php
     * $db = $this->choice('Base', ['sqlite' => 'SQLite', 'mysql' => 'MySQL'], 'sqlite');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function choice(string $question, array $options, string $default): string
    {
        if ($this->assumeYes || !$this->interactive()) {
            return $default;
        }
        $this->line("\033[36m?\033[0m {$question}");
        $values = array_keys($options);
        foreach ($values as $i => $value) {
            $mark = $value === $default ? "\033[32m●\033[0m" : ' ';
            $this->line("  {$mark} " . ($i + 1) . ") {$options[$value]}");
        }
        $answer = $this->ask($this->t('Opción', 'Option'), (string) (array_search($default, $values, true) + 1));
        if (ctype_digit($answer) && isset($values[(int) $answer - 1])) {
            return $values[(int) $answer - 1];
        }
        return in_array($answer, $values, true) ? $answer : $default;
    }

    /**
     * True when somebody can answer (a real terminal, not a pipe or CI).
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function interactive(): bool
    {
        // stream_isatty() also works on Windows (posix_* does not exist there), so piped/CI runs never block on prompts.
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDIN);
        }
        return function_exists('posix_isatty') ? @posix_isatty(STDIN) : true;
    }

    /**
     * Runs a shell command printing it first. Returns the exit code.
     *
     * @param string $command Command line.
     * @param bool $echo Prints the command first.
     * @return int Exit code.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function execShell(string $command, bool $echo = true): int
    {
        if ($echo) {
            echo "  \033[2m\$ {$command}\033[0m" . PHP_EOL;
        }
        passthru($command, $status);
        return (int) $status;
    }

    /**
     * Shell prefix to run PHP CLI scripts with the same PHP that runs this command
     * (`'/usr/bin/php8.4'` or `'/usr/bin/frankenphp' php-cli`).
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function phpCommand(): string
    {
        $prefix = getenv('LILA_PHP_CMD');
        return is_string($prefix) && $prefix !== '' ? $prefix : escapeshellarg(PHP_BINARY);
    }

    /**
     * Same as phpCommand() but without shell quotes, for systemd ExecStart lines.
     *
     * @return string
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function phpExec(): string
    {
        return str_replace("'", '', $this->phpCommand());
    }

    /**
     * True when a binary exists in PATH.
     *
     * @param string $binary Program name.
     * @return string|null Its path, or null.
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function which(string $binary): ?string
    {
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ';
        $out = trim((string) @shell_exec($cmd . escapeshellarg($binary) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
        return $out !== '' ? strtok($out, "\n") : null;
    }

    /**
     * Name for files, services and folders: lower case letters, numbers and dashes ("Gestión Ñandú" → "gestion-nandu").
     *
     * @param string $value
     * @param string $default Used when nothing is left.
     * @return string
     *
     * @example
     * ```php
     * $this->slug('Mi Tienda'); // "mi-tienda"
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function slug(string $value, string $default = 'lilaphp'): string
    {
        $plain = strtr(mb_strtolower($value), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n', 'ç' => 'c']);
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', $plain), '-') ?: $default;
    }

    /**
     * Updates (or appends) KEY=value lines in the project .env.
     *
     * @param array<string, string> $values Variable => value.
     * @param bool $backup Saves .env.bak first.
     *
     * @example
     * ```php
     * $this->writeEnv(['APP_ENV' => 'production']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#comandos-propios
     */
    protected function writeEnv(array $values, bool $backup = false): void
    {
        $file = Config::envFile();
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        if ($backup && $content !== '') {
            file_put_contents($file . '.bak', $content);
            @chmod($file . '.bak', 0600);
        }
        foreach ($values as $key => $value) {
            $needsQuotes = preg_match('/[\s#"\']/', $value) === 1;
            $line = $key . '=' . ($needsQuotes ? '"' . str_replace('"', '\"', $value) . '"' : $value);
            $pattern = '/^' . preg_quote($key, '/') . '\s*=.*$/m';
            $content = preg_match($pattern, $content)
                ? (string) preg_replace($pattern, str_replace('$', '\$', $line), $content)
                : rtrim($content) . PHP_EOL . $line . PHP_EOL;
        }
        file_put_contents($file, $content);
        Config::clearCache();
        Config::reload();
    }
}
