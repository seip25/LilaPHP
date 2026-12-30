<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `lila theme [name] [accent] [--framework=tailwind|bootstrap]`
 *
 * Changes the look of the project: writes UI_FRAMEWORK, UI_THEME and UI_ACCENT in .env. Pages and components stay the
 * same because every theme styles the same classes.
 *
 * @example php cli.php theme                                    // asks framework, theme and palette
 * @example php cli.php theme lila violet
 * @example php cli.php theme shadcn
 * @example php cli.php theme material --framework=bootstrap     // Bootstrap 5.3 + Material Design
 * @example php cli.php theme bootstrap                          // plain Bootstrap 5.3
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
class Theme extends Command
{
    use PicksTheme;

    /**
     * Runs `php cli.php theme`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php theme shadcn blue
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
    public function run(array $args): int
    {
        $this->banner($this->t('Tema visual', 'UI theme'));
        $words = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '-')));
        if (isset($words[0]) && !in_array(strtolower($words[0]), Config::UI_THEMES, true)) {
            $this->error($this->t("No existe el tema '{$words[0]}'. Opciones: ", "Unknown theme '{$words[0]}'. Options: ") . implode(', ', Config::UI_THEMES));
            return 1;
        }

        $current = Config::resolveTheme(Config::$UI_THEME, Config::$UI_ACCENT, Config::$UI_FRAMEWORK);
        if ($words === [] && $this->option($args, 'framework') === null && !$this->interactive()) {
            $this->line('  ' . implode(' · ', $current));
            return 0;
        }

        // `theme material` exists in both frameworks: without --framework the project keeps the one it has.
        $framework = (string) ($this->option($args, 'framework') ?? '');
        if ($framework === '' && in_array(strtolower($words[0] ?? ''), Config::UI_FRAMEWORK_THEMES[$current[0]], true)) {
            $framework = $current[0];
        }
        [$framework, $theme, $accent] = $this->pickTheme(
            $framework,
            $words[0] ?? '',
            $words[1] ?? '',
            $words !== []
        );
        $this->writeEnv(['UI_FRAMEWORK' => $framework, 'UI_THEME' => $theme, 'UI_ACCENT' => $accent]);
        $this->success(".env (UI_FRAMEWORK={$framework}, UI_THEME={$theme}, UI_ACCENT={$accent})");
        if (is_file(Config::$DIR_PUBLIC . '/css/app.css')) {
            $this->info($this->t('Para producción volvé a compilar: php cli.php css:build', 'For production, compile again: php cli.php css:build'));
        }
        return 0;
    }
}
