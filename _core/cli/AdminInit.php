<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php admin:init [--force] [--yes]`
 *
 * Scaffolds the built-in Lila Admin Panel (`/admin`) protected by 2FA, with system metrics,
 * cache purge, and declarative models/links/actions registration in `app/admin.php`.
 *
 * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
 */
class AdminInit extends Command
{
    /**
     * Runs `php cli.php admin:init`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php admin:init
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public function run(array $args): int
    {
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $force = $this->hasFlag($args, 'force');
        $root = Config::$DIR_PROJECT;

        $this->banner($this->t('Inicializar Panel Admin', 'Initialize Admin Panel'));

        $layoutRel = is_dir($root . '/app/ui') ? 'app/ui/layouts/admin.php' : 'app/layouts/admin.php';

        $files = [
            'app/admin.php' => $this->adminConfigStub(),
            'app/middleware/Admin.php' => $this->adminMiddlewareStub(),
            $layoutRel => Init::adminLayoutStub(Config::$APP_NAME),
            'app/pages/admin/index.php' => $this->adminPageStub(),
        ];

        foreach ($files as $rel => $content) {
            $path = "{$root}/{$rel}";
            if (is_file($path) && !$force) {
                $this->warning($this->t("{$rel} ya existe (se omite).", "{$rel} already exists (skipped)."));
                continue;
            }
            @mkdir(dirname($path), 0775, true);
            file_put_contents($path, $content);
            $this->success($rel);
        }

        $this->line();
        $this->info($this->t('Creá tu usuario administrador con 2FA:', 'Create your admin user with 2FA:'));
        $this->line('  php cli.php admin:create');
        $this->info($this->t('Abrí el panel en:', 'Open the panel at:'));
        $this->line('  /admin');
        return 0;
    }

    /**
     * Code of app/admin.php.
     *
     * @return string
     */
    private function adminConfigStub(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Core\Admin;

/**
 * Declarative configuration for the built-in `/admin` panel.
 */
Admin::register([
    'require2fa' => true,
    'models' => [
        Models\User::class => ['label' => 'Usuarios'],
    ],
    'links' => [
        ['label' => 'Dashboard', 'url' => '/dashboard'],
        ['label' => 'Mi Perfil & 2FA', 'url' => '/profile'],
        ['label' => 'Health JSON', 'url' => '/api/health', 'external' => true],
    ],
    'actions' => [
        // 'backup' => ['label' => 'Backup SQLite', 'handler' => fn () => \Core\Desktop::backupDatabase('admin')],
    ],
]);
PHP . "\n";
    }

    /**
     * Code of the Admin middleware.
     *
     * @return string
     */
    private function adminMiddlewareStub(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace Middleware;

class Admin
{
    public static function handle(): bool
    {
        \Core\Admin::guard();
        return true;
    }
}
PHP . "\n";
    }

    /**
     * Code of the /admin page.
     *
     * @return string
     */
    private function adminPageStub(): string
    {
        return <<<'ADMINPAGE'
<?php

use Core\Admin;
use Core\ServerStats;
use Core\UI;

page([
    'title' => 'Admin · ' . config('APP_NAME', 'LilaPHP'),
    'layout' => 'admin',
    'robots' => 'noindex',
    'middleware' => [Middleware\Admin::class],
]);

action('purgeCache', function () {
    $res = Admin::purgeCache();
    return ['message' => 'Caché purgada (' . (int) ($res['views_removed'] ?? 0) . ' vistas compiladas).'];
});

action('runCustom', function (array $input) {
    $key = (string) ($input['key'] ?? '');
    $actions = Admin::registeredActions();
    if (!isset($actions[$key]['handler']) || !is_callable($actions[$key]['handler'])) {
        fail('Acción administrativa no encontrada.', [], 404);
    }
    $out = $actions[$key]['handler']();
    return ['message' => is_string($out) && $out !== '' ? 'Ejecutado: ' . basename($out) : 'Acción completada.'];
});

$metrics = Admin::metrics();
$peaks = ServerStats::summary(24); // null hasta activar el registro: php cli.php deploy:stats --on
$models = Admin::registeredModels();
$links = Admin::registeredLinks();
$actions = Admin::registeredActions();

$modelTabs = [];
foreach ($models as $modelClass => $meta) {
    $label = (string) ($meta['label'] ?? basename(str_replace('\\', '/', $modelClass)));
    $rows = Admin::modelRows($modelClass, 100);
    if ($rows === []) {
        $modelTabs[$label] = UI::empty("Sin registros en {$label}.");
        continue;
    }
    $cols = ['id' => '#'];
    foreach (array_keys($rows[0]) as $col) {
        if ($col !== 'id') {
            $cols[$col] = ucfirst(str_replace('_', ' ', (string) $col));
        }
    }
    $modelTabs[$label] = UI::datatable($rows, $cols, ['rowsPerPage' => 10]);
}
?>

<x-page-header title="Panel Administrativo" :subtitle="'PHP ' . $metrics['php_version'] . ' (' . $metrics['sapi'] . ') · Caché: ' . $metrics['cache_driver'] . ' · DB: ' . $metrics['db_type']">
    <x-button action="purgeCache" variant="secondary" size="sm" confirm="¿Purgar toda la caché del sistema?">Purgar Caché</x-button>
    <?php foreach ($actions as $key => $act): ?>
        <x-button action="runCustom" :payload="['key' => $key]" variant="outline" size="sm"><?= e((string) ($act['label'] ?? $key)) ?></x-button>
    <?php endforeach; ?>
</x-page-header>

<div class="mb-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    <x-stat label="CPU / Carga" :value="(string) $metrics['cpu']" />
    <x-stat label="RAM PHP (pico)" :value="$metrics['ram_php_mb'] . ' MB'" :hint="$metrics['ram_system'] ? 'Sistema: ' . $metrics['ram_system'] : ('Pico: ' . $metrics['ram_peak_mb'] . ' MB')" />
    <x-stat label="Disco" :value="(string) $metrics['disk']" :hint="$metrics['db_size_kb'] !== null ? 'SQLite: ' . $metrics['db_size_kb'] . ' KB' : ''" />
    <x-stat label="Cola Jobs" :value="$metrics['jobs_pending'] . ' pendientes'" :hint="$metrics['jobs_failed'] . ' fallidos · OPcache: ' . ($metrics['opcache'] ? 'ON' : 'OFF')" />
</div>

<?php if ($peaks !== null): ?>
    <div class="mb-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <?php foreach (['cpu' => 'Pico de CPU (24 h)', 'ram' => 'Pico de RAM (24 h)', 'disk' => 'Pico de disco (24 h)', 'php' => 'Pico de procesos PHP (24 h)'] as $key => $label): ?>
            <?php $m = $peaks['metrics'][$key]; ?>
            <x-stat :label="$label" :value="$key === 'ram' ? ServerStats::size($m['max']) : $m['max'] . ($key === 'php' ? '' : ' %')" :hint="date('d/m H:i', $m['max_at']) . ($m['by'] !== '' ? ' · ' . $m['by'] : '')" />
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($links !== []): ?>
    <div class="mb-8">
        <x-card title="Accesos y URLs Registradas">
            <div class="flex flex-wrap gap-2">
                <?php foreach ($links as $lnk): ?>
                    <x-button :href="(string) ($lnk['url'] ?? '#')" :external="!empty($lnk['external'])" variant="outline" size="sm">
                        <?= e((string) ($lnk['label'] ?? $lnk['url'] ?? 'Enlace')) ?>
                    </x-button>
                <?php endforeach; ?>
            </div>
        </x-card>
    </div>
<?php endif; ?>

<?php if ($modelTabs !== []): ?>
    <x-card title="Modelos Registrados">
        <x-tabs :tabs="$modelTabs" />
    </x-card>
<?php endif; ?>
ADMINPAGE . "\n";
    }
}
