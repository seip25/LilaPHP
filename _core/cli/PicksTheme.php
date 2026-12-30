<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Framework → theme → palette questions shared by `init` and `theme`.
 */
trait PicksTheme
{
    /**
     * Asks only for what was not given.
     *
     * @param string $framework tailwind | bootstrap, or '' to ask
     * @param string $theme     One of Config::UI_THEMES, or '' to ask
     * @param string $accent    Palette of the theme, or '' to ask
     * @param bool   $defaults  true = do not ask, use the default of whatever is missing
     * @return array{0: string, 1: string, 2: string} [framework, theme, accent]
     */
    protected function pickTheme(string $framework = '', string $theme = '', string $accent = '', bool $defaults = false): array
    {
        [$framework, $theme, $accent] = array_map(static fn (string $v): string => strtolower(trim($v)), [$framework, $theme, $accent]);
        $ask = !$defaults && !$this->assumeYes;

        if (!isset(Config::UI_FRAMEWORK_THEMES[$framework])) {
            if ($framework !== '') {
                $this->warning($this->t("--framework={$framework} no existe: tailwind o bootstrap.", "--framework={$framework} does not exist: tailwind or bootstrap."));
            }
            $framework = match (true) {
                $theme !== '' => Config::resolveTheme($theme)[0],
                $ask => $this->choice($this->t('¿Qué preferís usar?', 'What do you prefer?'), [
                    'tailwind' => $this->t('Tailwind [recomendado para proyectos nuevos]', 'Tailwind [recommended for new projects]'),
                    'bootstrap' => $this->t('Bootstrap 5.3 (ideal si ya tenés pantallas hechas con Bootstrap)', 'Bootstrap 5.3 (best if you already have Bootstrap screens)'),
                ], 'tailwind'),
                default => 'tailwind',
            };
        }

        $themes = Config::UI_FRAMEWORK_THEMES[$framework];
        if (!in_array($theme, $themes, true)) {
            if ($theme !== '') {
                $this->warning($this->t("El tema {$theme} no existe en {$framework}: se usa ", "Theme {$theme} is not available in {$framework}: using ") . $themes[0]);
            }
            $theme = $theme === '' && $ask ? $this->choice($this->t('Estilo', 'Style'), $framework === 'bootstrap' ? [
                'material' => $this->t('Material Design para Bootstrap [recomendado]', 'Material Design for Bootstrap [recommended]'),
                'bootstrap' => $this->t('Bootstrap original, sin agregados', 'Plain Bootstrap'),
            ] : [
                'lila' => $this->t('LilaPHP: vidrio, relieve y bordes rectos, azul suave [recomendado]', 'LilaPHP: glass, depth and square corners, soft blue [recommended]'),
                'shadcn' => $this->t('Shadcn: minimalista, blanco y negro', 'Shadcn: minimal, black and white'),
            ], $themes[0]) : $themes[0];
        }

        $accents = Config::UI_THEME_ACCENTS[$theme];
        if (!in_array($accent, $accents, true)) {
            if ($accent !== '') {
                $this->warning($this->t("La paleta {$accent} no existe en {$theme}: se usa ", "{$accent} is not a {$theme} palette: using ") . $accents[0]);
            }
            $accent = $accent === '' && $ask && count($accents) > 1
                ? $this->choice($this->t('Paleta de colores', 'Color palette'), array_intersect_key($this->accentLabels($theme), array_flip($accents)), $accents[0])
                : $accents[0];
        }
        return [$framework, $theme, $accent];
    }

    /**
     * @param string $theme
     * @return array<string, string>
     */
    private function accentLabels(string $theme): array
    {
        return match ($theme) {
            'material' => [
                'indigo' => $this->t('Indigo + Pink clásico', 'Classic Indigo + Pink'),
                'soft' => $this->t('Indigo + Pink suave', 'Soft Indigo + Pink'),
                'pastel' => 'Pastel',
                'deep-purple' => 'Deep Purple + Pink',
                'teal' => 'Teal + Pink',
            ],
            'lila' => [
                'blue' => $this->t('Azul suave', 'Soft blue'),
                'violet' => $this->t('Violeta', 'Violet'),
                'teal' => 'Teal',
                'rose' => $this->t('Rosa', 'Rose'),
                'graphite' => $this->t('Grafito', 'Graphite'),
            ],
            default => [
                'black' => $this->t('Negro (monocromo)', 'Black (monochrome)'),
                'blue' => $this->t('Azul', 'Blue'),
                'indigo' => 'Indigo',
                'teal' => 'Teal',
                'pink' => $this->t('Rosa', 'Pink'),
                'violet' => $this->t('Violeta', 'Violet'),
                'orange' => $this->t('Naranja', 'Orange'),
            ],
        };
    }
}
