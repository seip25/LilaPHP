<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Code generators.
 *
 *   php cli.php make:page contacto                 app/pages/contacto.php
 *   php cli.php make:page clientes/[id] --layout=admin --auth
 *   php cli.php make:route webhooks/stripe         app/routes/webhooks/stripe.php
 *   php cli.php make:api productos                 app/routes/api/productos.php (REST)
 *   php cli.php make:model Producto --fields=nombre:string,precio:decimal,activo:bool
 *   php cli.php make:crud Producto --fields=nombre:string,precio:decimal
 *   php cli.php make:component card
 *   php cli.php make:middleware Admin
 *   php cli.php make:job enviar_email
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#generadores
 */
class Make extends Command
{
    /**
     * Runs `php cli.php make:crud`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php make:crud Producto --fields=nombre:string,precio:decimal
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#generadores
     */
    public function run(array $args): int
    {
        $type = strtolower((string) ($args[0] ?? ''));
        $name = trim((string) ($args[1] ?? ''), '/');
        $rest = array_slice($args, 2);

        if ($name === '' || str_contains($name, '..')) {
            return $this->usage();
        }

        return match ($type) {
            'page' => $this->page($name, $rest),
            'route' => $this->route($name),
            'api' => $this->api($name),
            'model' => $this->model($name, $rest),
            'crud' => $this->crud($name, $rest),
            'component' => $this->component($name),
            'middleware' => $this->write('app/middleware/' . $this->studly($name) . '.php', $this->middlewareStub($this->studly($name))),
            'job' => $this->write("app/jobs/{$name}.php", $this->jobStub($name)),
            default => $this->usage(),
        };
    }

    /**
     * Creates the component and, when the project uses `lila ide`, adds it to the autocomplete.
     *
     * @param string $name
     * @return int
     */
    private function component(string $name): int
    {
        $code = $this->write(
            (is_dir(Config::$DIR_APP . '/ui') ? 'app/ui/components/' : 'app/components/') . "{$name}.php",
            $this->componentStub($name)
        );
        if ($code === 0 && Ide::isInstalled()) {
            (new Ide())->generate();
        }
        return $code;
    }

    /**
     * Prints the help.
     *
     * @return int
     */
    private function usage(): int
    {
        $this->line('make:page <path> [--layout=admin] [--auth] · make:route <path> · make:api <name>');
        $this->line('make:model <Name> [--fields=a:string,b:int] · make:crud <Name> [--fields=...]');
        $this->line('make:component <name> · make:middleware <Name> · make:job <name>');
        return 1;
    }

    /**
     * Writes a file, unless it already exists.
     *
     * @param string $relative
     * @param string $content
     * @param bool $force
     * @return int
     */
    private function write(string $relative, string $content, bool $force = false): int
    {
        $file = Config::$DIR_PROJECT . '/' . $relative;
        if (is_file($file) && !$force) {
            $this->warning($this->t("Ya existe {$relative} (no se sobrescribe)", "{$relative} already exists (not overwritten)"));
            return 1;
        }
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, $content);
        $this->success($relative);
        return 0;
    }

    // ------------------------------------------------------------------

    /**
     * `make:page`.
     *
     * @param string $path
     * @param array $args
     * @return int
     */
    private function page(string $path, array $args): int
    {
        $layout = (string) ($this->option($args, 'layout') ?: 'app');
        $auth = $this->hasFlag($args, 'auth') || $layout === 'admin';
        $base = basename($path);
        if (str_starts_with($base, '[') && str_contains($path, '/')) {
            $base = basename(dirname($path));
        }
        $title = ucfirst(str_replace(['-', '_', '[', ']'], ' ', $base));
        $meta = "    'title' => " . var_export(trim($title), true) . ",\n";
        if ($layout !== 'app') {
            $meta .= "    'layout' => " . var_export($layout, true) . ",\n";
        }
        if ($auth) {
            $meta .= $this->authMiddlewareLine();
        }
        $params = '';
        if (preg_match_all('/\[(\w+)\]/', $path, $m)) {
            foreach ($m[1] as $p) {
                $params .= "/** @var string \${$p} Route parameter (also param('{$p}')) */\n";
            }
        }

        $stub = <<<PHP
<?php

use Core\\UI;

{$params}
page([
{$meta}]);

// Server actions: <form data-bb-form data-bb-action="guardar"> or UI::form(['action' => 'guardar'], ...)
action('guardar', function (array \$input) {
    \$data = validate(['nombre' => 'required|max_length:100']);
    return ['message' => 'Guardado'];
});
?>
<h1 class="page-title">{$title}</h1>

PHP;
        return $this->write("app/pages/{$path}.php", $stub);
    }

    /**
     * `make:route`.
     *
     * @param string $path
     * @return int
     */
    private function route(string $path): int
    {
        $url = '/' . preg_replace('#/index$#', '', $path);
        $stub = <<<PHP
<?php

declare(strict_types=1);

use Core\\Request;

// {$url}
Request::GET(fn () => ['status' => 'ok']);

Request::POST(function () {
    \$data = validate(['name' => 'required']);
    return ['status' => 'success', 'data' => \$data];
});

PHP;
        return $this->write("app/routes/{$path}.php", $stub);
    }

    /**
     * `make:api`.
     *
     * @param string $name
     * @return int
     */
    private function api(string $name): int
    {
        $table = strtolower($name);
        $stub = <<<PHP
<?php

declare(strict_types=1);

/**
 * REST resource /api/{$table}
 *
 *   GET    /api/{$table}        list (paginated: ?page=1&per_page=20)
 *   GET    /api/{$table}/5      show
 *   POST   /api/{$table}        create
 *   PUT    /api/{$table}/5      update
 *   DELETE /api/{$table}/5      delete
 */

use Core\\Request;
use Core\\Response;

\$rules = ['nombre' => 'required|max_length:150'];

Request::GET(function () {
    if ((\$id = param('id')) !== null) {
        return DB::fetch('SELECT * FROM {$table} WHERE id = ?', [\$id]) ?? Response::error('Not found', 404);
    }
    \$page = max(1, (int) input('page', 1));
    \$per = min(100, max(1, (int) input('per_page', 20)));
    return [
        'data' => DB::fetchAll('SELECT * FROM {$table} ORDER BY id DESC LIMIT ' . \$per . ' OFFSET ' . ((\$page - 1) * \$per)),
        'meta' => ['page' => \$page, 'per_page' => \$per, 'total' => DB::count('{$table}')],
    ];
});

Request::POST(function () use (\$rules) {
    \$id = DB::insert('{$table}', validate(\$rules));
    Response::json(['status' => 'success', 'id' => \$id], 201);
});

Request::PUT(function () use (\$rules) {
    \$id = param('id') ?? Response::error('id required', 400);
    DB::update('{$table}', validate(\$rules), 'id = ?', [\$id]);
    return ['status' => 'success'];
});

Request::DELETE(function () {
    \$id = param('id') ?? Response::error('id required', 400);
    DB::delete('{$table}', 'id = ?', [\$id]);
    return ['status' => 'success'];
});

PHP;
        return $this->write("app/routes/api/{$table}.php", $stub);
    }

    /**
     * @param array $args
     * @return array<string, string> field => type
     */
    private function fields(array $args): array
    {
        $raw = (string) ($this->option($args, 'fields') ?: 'nombre:string');
        $fields = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $def) {
            [$field, $type] = array_pad(explode(':', $def, 2), 2, 'string');
            if (preg_match('/^[a-z_][a-z0-9_]*$/i', $field)) {
                $fields[$field] = strtolower($type);
            }
        }
        return $fields ?: ['nombre' => 'string'];
    }

    /**
     * `make:model`.
     *
     * @param string $name
     * @param array $args
     * @return int
     */
    private function model(string $name, array $args): int
    {
        $class = $this->studly($name);
        $table = $this->plural($this->snake($class));
        $fields = $this->fields($args);

        $schema = "            'id' => ['type' => 'int', 'autoIncrement' => true, 'primaryKey' => true, 'nullable' => false],\n";
        $rules = '';
        foreach ($fields as $field => $type) {
            $extra = match ($type) {
                'string' => ", 'length' => 150",
                'bool', 'boolean' => ", 'default' => 0",
                default => '',
            };
            $nullable = in_array($type, ['text', 'json', 'date'], true) ? 'true' : 'false';
            $schema .= "            '{$field}' => ['type' => '{$type}', 'nullable' => {$nullable}{$extra}],\n";
            $isRequired = $nullable === 'false' && !in_array($type, ['bool', 'boolean'], true);
            $rules .= "        '{$field}' => '" . $this->ruleFor($type, $isRequired) . "',\n";
        }

        $stub = <<<PHP
<?php

declare(strict_types=1);

namespace Models;

use Core\Model;

/**
 * Table `{$table}`. Run `php cli.php migrate` after editing getSchema().
 */
class {$class} extends Model
{
    protected string \$table = '{$table}';

    protected array \$rules = [
{$rules}    ];

    public static function getSchema(): array
    {
        return [
{$schema}        ];
    }
}

PHP;
        return $this->write("app/models/{$class}.php", $stub);
    }

    /**
     * `make:crud`.
     *
     * @param string $name
     * @param array $args
     * @return int
     */
    private function crud(string $name, array $args): int
    {
        $class = $this->studly($name);
        $plural = $this->plural($this->snake($class));
        $fields = $this->fields($args);
        $this->model($class, $args);

        $rules = [];
        $inputs = '';
        $editInputs = '';
        $columns = "        'id' => '#',\n";
        foreach ($fields as $field => $type) {
            $label = ucfirst(str_replace('_', ' ', $field));
            $rules[] = "'{$field}' => '" . $this->ruleFor($type, !in_array($type, ['text', 'json', 'date', 'bool', 'boolean'], true)) . "'";
            $columns .= "        '{$field}' => '{$label}',\n";
            [$create, $edit] = match ($type) {
                'text' => [
                    "<x-textarea name=\"{$field}\" label=\"{$label}\" />",
                    "<x-textarea name=\"{$field}\" label=\"{$label}\" :value=\"\$item->{$field}\" />",
                ],
                'bool', 'boolean' => [
                    "<x-checkbox name=\"{$field}\" label=\"{$label}\" />",
                    "<x-checkbox name=\"{$field}\" label=\"{$label}\" :checked=\"(bool) \$item->{$field}\" />",
                ],
                'int', 'integer', 'bigint', 'decimal', 'money', 'float' => [
                    "<x-input name=\"{$field}\" label=\"{$label}\" type=\"number\" :attrs=\"['step' => 'any']\" />",
                    "<x-input name=\"{$field}\" label=\"{$label}\" type=\"number\" :value=\"\$item->{$field}\" :attrs=\"['step' => 'any']\" />",
                ],
                'date' => [
                    "<x-input name=\"{$field}\" label=\"{$label}\" type=\"date\" />",
                    "<x-input name=\"{$field}\" label=\"{$label}\" type=\"date\" :value=\"\$item->{$field}\" />",
                ],
                default => [
                    "<x-input name=\"{$field}\" label=\"{$label}\" required />",
                    "<x-input name=\"{$field}\" label=\"{$label}\" :value=\"\$item->{$field}\" required />",
                ],
            };
            $inputs .= "        {$create}\n";
            $editInputs .= "            {$edit}\n";
        }
        $rulesStr = implode(', ', $rules);
        $boolFields = array_keys(array_filter($fields, static fn ($t) => in_array($t, ['bool', 'boolean'], true)));
        $boolFix = '';
        foreach ($boolFields as $b) {
            $boolFix .= "    \$data['{$b}'] = input('{$b}') ? 1 : 0;\n";
        }
        $title = ucfirst(str_replace('_', ' ', $plural));
        $authLine = $this->authMiddlewareLine();
        $authInline = $this->hasAuthMiddleware() ? ", 'middleware' => [Middleware\\Auth::class]" : '';

        $index = <<<PHP
<?php

use Models\\{$class};

page([
    'title' => '{$title}',
    'layout' => 'admin',
{$authLine}]);

\$rules = [{$rulesStr}];

action('crear', function () use (\$rules) {
    \$data = validate(\$rules);
{$boolFix}    (new {$class}(\$data))->save();
    redirect('/panel/{$plural}', 'Registro creado');
});

action('eliminar', function (array \$input) {
    \$item = {$class}::find((int) (\$input['id'] ?? 0));
    if (\$item === null) {
        fail('No existe', [], 404);
    }
    \$item->delete();
    return ['message' => 'Registro eliminado'];
});

\$items = array_map(static fn ({$class} \$m) => \$m->toArray(), {$class}::all('1=1 ORDER BY id DESC'));
?>
<div class="mb-6 flex items-center justify-between gap-3">
    <h1 class="page-title">{$title}</h1>
    <x-button modal="nuevo-{$plural}">+ Nuevo</x-button>
</div>

<x-datatable
    :rows="\$items"
    :columns="[
{$columns}    ]"
    :edit="['href' => '/panel/{$plural}/{id}']"
    :delete="['action' => 'eliminar', 'confirm' => '¿Eliminar #{id}?']" />

<x-modal id="nuevo-{$plural}" title="Nuevo">
    <x-form action="crear">
{$inputs}        <x-button type="submit">Guardar</x-button>
    </x-form>
</x-modal>

PHP;

        $edit = <<<PHP
<?php

use Models\\{$class};

/** @var string \$id */

page(['title' => 'Editar', 'layout' => 'admin'{$authInline}]);

\$item = {$class}::find((int) \$id) ?? abort(404);
\$rules = [{$rulesStr}];

action('guardar', function () use (\$item, \$rules) {
    \$data = validate(\$rules);
{$boolFix}    \$item->fill(\$data)->save();
    redirect('/panel/{$plural}', 'Cambios guardados');
});
?>
<a href="/panel/{$plural}" class="text-sm link">← Volver</a>
<h1 class="page-title mt-2 mb-6">Editar #<?= e(\$item->id) ?></h1>

<div class="max-w-2xl">
    <x-card>
        <x-form action="guardar">
{$editInputs}            <x-button type="submit">Guardar</x-button>
        </x-form>
    </x-card>
</div>

PHP;

        $this->write("app/pages/panel/{$plural}/index.php", $index);
        $this->write("app/pages/panel/{$plural}/[id].php", $edit);
        $layoutHint = is_dir(Config::$DIR_APP . '/ui/layouts') ? 'app/ui/layouts/admin.php' : 'app/layouts/admin.php';
        $this->info($this->t("Siguiente: php cli.php migrate y agregá /panel/{$plural} al menú en {$layoutHint}", "Next: php cli.php migrate and add /panel/{$plural} to the menu in {$layoutHint}"));
        return 0;
    }

    /**
     * True when the project has `app/middleware/Auth.php` (created by `init --auth=login|full`).
     *
     * @return bool
     */
    private function hasAuthMiddleware(): bool
    {
        return is_file(Config::$DIR_APP . '/middleware/Auth.php');
    }

    /**
     * `'middleware' => [Middleware\\Auth::class],` line for generated pages, or a commented hint
     * when the project was initialized without auth (`init --auth=none`, desktop apps).
     *
     * @return string
     */
    private function authMiddlewareLine(): string
    {
        if ($this->hasAuthMiddleware()) {
            return "    'middleware' => [Middleware\\Auth::class],\n";
        }
        static $warned = false;
        if (!$warned) {
            $warned = true;
            $this->warning($this->t(
                'No existe app/middleware/Auth.php (proyecto sin auth): las páginas se generan sin middleware Auth.',
                'app/middleware/Auth.php not found (project without auth): pages are generated without the Auth middleware.'
            ));
        }
        return "    // 'middleware' => [Middleware\\Auth::class], // requiere `init --auth=login`\n";
    }

    /**
     * Code of a new component.
     *
     * @param string $name
     * @return string
     */
    private function componentStub(string $name): string
    {
        return <<<PHP
<?php
/**
 * Usage: <?= component('{$name}', ['title' => 'Hola']) ?>
 *
 * @var string \$title
 * @var string \$slot  Inner HTML (third argument of component())
 */
?>
<div class="card p-4">
    <h3 class="card-title"><?= e(\$title ?? '') ?></h3>
    <?= \$slot ?>
</div>

PHP;
    }

    /**
     * Code of a new middleware.
     *
     * @param string $class
     * @return string
     */
    private function middlewareStub(string $class): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace Middleware;

/**
 * page(['middleware' => [Middleware\\{$class}::class]]) or Request::GET([Middleware\\{$class}::class], fn () => ...)
 * Return false to deny (403), or end the request yourself with redirect()/abort().
 */
class {$class}
{
    public static function handle(): bool
    {
        return true;
    }
}

PHP;
    }

    /**
     * Code of a new job.
     *
     * @param string $name
     * @return string
     */
    private function jobStub(string $name): string
    {
        return <<<PHP
<?php

/**
 * Job `{$name}` — queue it with Core\\Task::dispatch('{$name}', [...]).
 * Runs in `php cli.php task:work`. Return false to retry.
 *
 * @var array \$payload
 */

\\Core\\Logger::info('Job {$name}', \$payload);

return true;

PHP;
    }

    // ------------------------------------------------------------------

    /**
     * Validation rule for a field type.
     *
     * @param string $type
     * @param bool $required
     * @return string
     */
    private function ruleFor(string $type, bool $required): string
    {
        $base = $required ? 'required|' : '';
        return rtrim($base . match ($type) {
            'int', 'integer', 'bigint' => 'integer',
            'decimal', 'money', 'float', 'double' => 'numeric',
            'bool', 'boolean' => '',
            'date' => 'date',
            'text' => 'max_length:10000',
            'json' => 'json',
            default => 'max_length:150',
        }, '|');
    }

    /**
     * 'order_item' → 'OrderItem'.
     *
     * @param string $name
     * @return string
     */
    private function studly(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', basename($name))));
    }

    /**
     * 'OrderItem' → 'order_item'.
     *
     * @param string $name
     * @return string
     */
    private function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
    }

    /**
     * Plural of a word, for tables and URLs.
     *
     * @param string $word
     * @return string
     */
    private function plural(string $word): string
    {
        if (preg_match('/(s|x|z)$/', $word)) {
            return $word . 'es';
        }
        if (preg_match('/[aeiou]$/', $word)) {
            return $word . 's';
        }
        if (preg_match('/[^aeiou]y$/', $word)) {
            return substr($word, 0, -1) . 'ies';
        }
        return $word . 'es';
    }
}
