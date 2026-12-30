<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `lila ide`
 *
 * Autocomplete for the `<x-*>` components in VS Code (tags, attributes, values and help on hover), both the ones of
 * LilaPHP and those of the project. Writes inside `.vscode/`:
 *
 * - `lila.html-data.json`: every component, also referenced from `html.customData` for .html files.
 * - `lila.code-snippets`: snippets that work without installing anything.
 * - `extensions/lilaphp/`: a small local extension. VS Code offers it in Extensions → Recommended.
 *
 * Run it again after creating components (`make:component` does it by itself).
 *
 * @link https://seip25.github.io/LilaPHP/components.html#autocompletado
 */
class Ide extends Command
{
    private const DOCS = 'https://seip25.github.io/LilaPHP/components.html';

    /**
     * Runs `php cli.php ide`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php ide
     * ```
     */
    public function run(array $args): int
    {
        $this->banner($this->t('Autocompletado para VS Code', 'VS Code autocomplete'));
        $own = self::projectComponents();
        if (!$this->generate($own)) {
            $this->error($this->t('No se pudo escribir en .vscode/', 'Could not write to .vscode/'));
            return 1;
        }
        $this->success('.vscode/lila.html-data.json, lila.code-snippets, extensions/lilaphp');
        $this->info($this->t(count($own) . ' componentes propios incluidos.', count($own) . ' project components included.'));
        $this->info($this->t(
            'En VS Code: Extensiones → Recomendadas → LilaPHP → Instalar extensión del área de trabajo.',
            'In VS Code: Extensions → Recommended → LilaPHP → Install Workspace Extension.'
        ));
        return 0;
    }

    /**
     * True when the project already uses the generated files.
     *
     * @return bool
     */
    public static function isInstalled(): bool
    {
        return is_file(Config::$DIR_PROJECT . '/.vscode/lila.html-data.json');
    }

    /**
     * Writes every file. Existing settings are kept.
     *
     * @param array<string, array<string, mixed>>|null $own Components of the project. Default: reads them now.
     * @return bool false when the folder is not writable.
     */
    public function generate(?array $own = null): bool
    {
        $dir = Config::$DIR_PROJECT . '/.vscode';
        $source = dirname(__DIR__) . '/assets/ide/vscode';
        $extension = $dir . '/extensions/lilaphp';
        if (!is_dir($extension) && !@mkdir($extension, 0775, true)) {
            return false;
        }
        $components = ($own ?? self::projectComponents()) + self::builtIn();
        $ok = $this->writeJson($dir . '/lila.html-data.json', ['version' => 1.1, 'tags' => self::tags($components)])
            && $this->writeJson($dir . '/lila.code-snippets', self::snippets($components));
        foreach (['package.json', 'extension.js'] as $file) {
            $ok = $ok && copy("{$source}/{$file}", "{$extension}/{$file}");
        }
        $this->updateSettings($dir . '/settings.json');
        return $ok;
    }

    /**
     * Components that come with LilaPHP.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function builtIn(): array
    {
        return (array) json_decode((string) file_get_contents(dirname(__DIR__) . '/assets/ide/components.json'), true);
    }

    /**
     * Components of the project, documented with their own docblock: the first lines are the description and each
     * `@var type $name text` is an attribute.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function projectComponents(): array
    {
        $found = [];
        foreach (['/ui/components', '/components'] as $base) {
            $root = Config::$DIR_APP . $base;
            if (!is_dir($root)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1, -4));
                $name = (string) preg_replace('#/index$#', '', $name);
                $found[$name] ??= self::describe((string) file_get_contents($file->getPathname()), 'app' . $base . '/' . $name . '.php');
            }
        }
        ksort($found);
        return $found;
    }

    /**
     * @param string $code
     * @param string $file
     * @return array<string, mixed>
     */
    private static function describe(string $code, string $file): array
    {
        $text = [];
        $props = [];
        if (preg_match('#/\*\*(.*?)\*/#s', $code, $doc)) {
            foreach (preg_split('/\R/', $doc[1]) ?: [] as $line) {
                $line = trim((string) preg_replace('/^\s*\*\s?/', '', $line));
                if (preg_match('/^@(?:var|param)\s+(.+?)\s+\$(\w+)\s*(.*)$/', $line, $m)) {
                    $props[$m[2]] = ['text' => trim($m[3] . " ({$m[1]})")];
                    if (preg_match('/^(array|list|callable|\?array)/', $m[1])) {
                        $props[$m[2]]['dynamic'] = true;
                    } elseif (str_contains($m[1], 'bool')) {
                        $props[$m[2]]['values'] = ['true', 'false'];
                    }
                } elseif ($line !== '' && $line[0] !== '@') {
                    $text[] = $line;
                }
            }
        }
        $slot = str_contains($code, '$slot');
        unset($props['slot']);
        return ['text' => trim(implode(' ', $text) . "\n\n`{$file}`"), 'slot' => $slot, 'props' => $props, 'own' => true];
    }

    /**
     * Same data in the format of VS Code's HTML custom data.
     *
     * @param array<string, array<string, mixed>> $components
     * @return array<int, array<string, mixed>>
     */
    private static function tags(array $components): array
    {
        $tags = [];
        foreach ($components as $name => $component) {
            $attributes = [];
            foreach ((array) $component['props'] as $prop => $info) {
                $attributes[] = ['name' => $prop, 'description' => ['kind' => 'markdown', 'value' => (string) $info['text']]]
                    + (isset($info['values']) ? ['values' => array_map(static fn (string $v): array => ['name' => $v], $info['values'])] : [])
                    + (empty($info['dynamic']) ? [] : ['dynamic' => true]);
            }
            $tags[] = [
                'name' => 'x-' . $name,
                'description' => ['kind' => 'markdown', 'value' => (string) $component['text']],
                'attributes' => $attributes,
                'snippet' => self::snippet((string) $name, $component),
            ] + (empty($component['own']) ? ['references' => [['name' => 'Documentación', 'url' => self::DOCS . '#x-' . $name]]] : []);
        }
        return $tags;
    }

    /**
     * @param string $name
     * @param array<string, mixed> $component
     * @return string
     */
    private static function snippet(string $name, array $component): string
    {
        if (isset($component['snippet'])) {
            return (string) $component['snippet'];
        }
        $out = '<x-' . $name;
        $i = 1;
        foreach ((array) $component['props'] as $prop => $info) {
            $out .= ' ' . (empty($info['dynamic']) ? '' : ':') . $prop . '="$' . $i++ . '"';
        }
        return $out . ($component['slot'] ? '>$0</x-' . $name . '>' : ' />');
    }

    /**
     * @param array<string, array<string, mixed>> $components
     * @return array<string, array<string, mixed>>
     */
    private static function snippets(array $components): array
    {
        $snippets = [];
        foreach ($components as $name => $component) {
            $snippets["LilaPHP <x-{$name}>"] = [
                'scope' => 'php,html',
                'prefix' => "x-{$name}",
                'body' => explode("\n", self::snippet((string) $name, $component)),
                'description' => strtok((string) $component['text'], "\n"),
            ];
        }
        $php = [
            'lila-page' => ["<?php\n\npage(['title' => '\${1:Título}', 'layout' => '\${2|app,admin|}']);\n\naction('\${3:save}', function (array \\\$input) {\n\t\\\$data = validate(['\${4:name}' => 'required']);\n\t\$0\n\treturn ['message' => 'Guardado'];\n});\n?>\n<h1 class=\"page-title\">\${1:Título}</h1>", 'Página con una acción'],
            'lila-action' => ["action('\${1:save}', function (array \\\$input) {\n\t\\\$data = validate(['\${2:name}' => 'required']);\n\t\$0\n\treturn ['message' => 'Guardado'];\n});", 'Acción de servidor'],
            'lila-route' => ["Request::\${1|GET,POST,PUT,PATCH,DELETE|}(function () {\n\treturn [\$0];\n});", 'Handler de una ruta'],
        ];
        foreach ($php as $prefix => [$body, $description]) {
            $snippets["LilaPHP {$prefix}"] = ['scope' => 'php,html', 'prefix' => $prefix, 'body' => explode("\n", $body), 'description' => $description];
        }
        return $snippets;
    }

    /**
     * Adds `html.customData` to settings.json. A file with comments is left alone: rewriting it would delete them.
     *
     * @param string $file
     */
    private function updateSettings(string $file): void
    {
        $data = './.vscode/lila.html-data.json';
        $raw = is_file($file) ? trim((string) file_get_contents($file)) : '';
        $settings = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($settings)) {
            if (!str_contains($raw, $data)) {
                $this->warning($this->t(
                    ".vscode/settings.json tiene comentarios: agregá a mano \"html.customData\": [\"{$data}\"]",
                    ".vscode/settings.json has comments: add \"html.customData\": [\"{$data}\"] by hand"
                ));
            }
            return;
        }
        $current = (array) ($settings['html.customData'] ?? []);
        if (!in_array($data, $current, true)) {
            $settings['html.customData'] = [...$current, $data];
            $this->writeJson($file, $settings);
        }
    }

    /**
     * @param string $file
     * @param array<string, mixed> $data
     * @return bool
     */
    private function writeJson(string $file, array $data): bool
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json !== false && file_put_contents($file, $json . "\n") !== false;
    }
}
