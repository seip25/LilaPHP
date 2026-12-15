<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Base CLI command: colored output, options parsing and interactive prompts.
 */
abstract class Command
{
    /** Accept every default without asking (--yes / -y). */
    protected bool $assumeYes = false;

    abstract public function run(array $args): int;

    protected function info(string $message): void
    {
        echo "\033[36m›\033[0m {$message}" . PHP_EOL;
    }

    protected function success(string $message): void
    {
        echo "\033[32m✔\033[0m {$message}" . PHP_EOL;
    }

    protected function warning(string $message): void
    {
        echo "\033[33m⚠\033[0m  {$message}" . PHP_EOL;
    }

    protected function error(string $message): void
    {
        fwrite(STDERR, "\033[31m✖ {$message}\033[0m" . PHP_EOL);
    }

    protected function line(string $message = ''): void
    {
        echo $message . PHP_EOL;
    }

    protected function banner(string $title): void
    {
        echo PHP_EOL . "\033[1;35m🌸 {$title}\033[0m" . PHP_EOL . PHP_EOL;
    }

    /**
     * Translates between Spanish and English according to APP_LANG.
     */
    protected function t(string $es, string $en): string
    {
        return Config::$APP_LANG === 'en' ? $en : $es;
    }

    /**
     * Reads `--name=value` or `--name value`. Returns true for bare flags, null if absent.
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
     * @param array<string, string> $options value => label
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
     */
    protected function phpCommand(): string
    {
        $prefix = getenv('LILA_PHP_CMD');
        return is_string($prefix) && $prefix !== '' ? $prefix : escapeshellarg(PHP_BINARY);
    }

    /**
     * Same as phpCommand() but without shell quotes, for systemd ExecStart lines.
     */
    protected function phpExec(): string
    {
        return str_replace("'", '', $this->phpCommand());
    }

    /**
     * True when a binary exists in PATH.
     */
    protected function which(string $binary): ?string
    {
        $cmd = PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ';
        $out = trim((string) @shell_exec($cmd . escapeshellarg($binary) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
        return $out !== '' ? strtok($out, "\n") : null;
    }

    /**
     * Updates (or appends) KEY=value lines in the project .env.
     *
     * @param array<string, string> $values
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
