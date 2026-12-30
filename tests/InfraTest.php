<?php

declare(strict_types=1);

use Cli\ServerScripts;
use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Desktop;
use Core\Task;

/**
 * Cache and job queue on every driver this machine has. APCu needs `-d apc.enable_cli=1`; Redis runs when a server
 * answers and LILA_TEST_REDIS=1. The database driver uses the DB_* of .env, so the same file checks SQLite, MySQL and
 * PostgreSQL.
 */
$redis = static function (): ?\Redis {
    return getenv('LILA_TEST_REDIS') === '1' ? Cache::getRedis() : null;
};

$queueDrivers = static function () use ($redis): array {
    return $redis() !== null ? ['database', 'redis'] : ['database'];
};

$emptyQueue = static function (string $driver): void {
    Config::$QUEUE_DRIVER = $driver;
    Task::pending(); // creates the table
    if ($driver === 'redis') {
        Cache::getRedis()->del('queue:ready', 'queue:delayed', 'queue:reserved', 'queue:body', 'queue:attempts');
        return;
    }
    Database::delete('lila_jobs', '1 = 1');
};

/** Moves every waiting date to the past. */
$timeTravel = static function (string $driver): void {
    if ($driver === 'redis') {
        foreach (['queue:delayed', 'queue:reserved'] as $set) {
            foreach (Cache::getRedis()->zRange($set, 0, -1) as $id) {
                Cache::getRedis()->zAdd($set, 1, $id);
            }
        }
        return;
    }
    Database::update('lila_jobs', ['available_at' => 1], '1 = 1');
};

return [
    'The project key survives deploys and tells apps apart' => function (): void {
        $prev = [Config::$DIR_PROJECT, Config::$DIR_STORAGE, Config::$APP_NAME];
        try {
            $key = Config::projectKey();
            assert_true((bool) preg_match('/^[a-z0-9_.-]+$/', $key), $key);
            Config::$DIR_PROJECT = '/var/www/x/releases/20990101000000';
            assert_eq($key, Config::projectKey(), 'a new release keeps cache, queue and sessions');
            $cookie = \Core\Session::cookieName();
            Config::$DIR_STORAGE = sys_get_temp_dir();
            assert_true($key !== Config::projectKey(), 'same name, other folder');
            assert_true($cookie !== \Core\Session::cookieName());
        } finally {
            [Config::$DIR_PROJECT, Config::$DIR_STORAGE, Config::$APP_NAME] = $prev;
        }
    },

    'Cache: every driver stores, counts, expires and clears only its own keys' => function () use ($redis): void {
        $drivers = ['file', 'memory'];
        if (Cache::apcuEnabled()) {
            $drivers[] = 'apcu';
            apcu_store('vecino-ffffff:cache:x', 'ajeno');
        }
        if ($redis() !== null) {
            $drivers[] = 'redis';
            Cache::getRedis()->set('queue:testigo', 'cola');
        }
        foreach ($drivers as $driver) {
            Cache::delete('infra', $driver);
            Cache::delete('infra-n', $driver);
            assert_eq('no', Cache::get('infra', 'no', $driver), $driver);
            foreach ([['a' => [1, 'ñ']], false, 0, '', null] as $value) {
                Cache::set('infra', $value, 60, $driver);
                assert_eq($value, Cache::get('infra', 'no', $driver), $driver);
            }
            assert_eq([1, 2, 3], [Cache::increment('infra-n', 60, $driver), Cache::increment('infra-n', 60, $driver), Cache::increment('infra-n', 60, $driver)], $driver);
            Cache::set('infra', 'x', 60, $driver);
        }
        if (in_array('apcu', $drivers, true)) {
            assert_true(apcu_exists(Config::projectKey() . ':cache:infra'), 'project:cache:name');
        }
        if (in_array('redis', $drivers, true)) {
            assert_true(Cache::getRedis()->ttl('cache:infra-n') > 0, 'counters always expire');
        }
        $prev = Config::$CACHE_DRIVER;
        Config::$CACHE_DRIVER = in_array('redis', $drivers, true) ? 'redis' : $prev;
        try {
            Cache::clear();
        } finally {
            Config::$CACHE_DRIVER = $prev;
        }
        foreach ($drivers as $driver) {
            assert_eq('no', Cache::get('infra', 'no', $driver), "clear {$driver}");
        }
        if (in_array('apcu', $drivers, true)) {
            assert_eq('ajeno', apcu_fetch('vecino-ffffff:cache:x'), 'other apps keep their cache');
            apcu_delete('vecino-ffffff:cache:x');
        }
        if (in_array('redis', $drivers, true)) {
            assert_eq('cola', Cache::getRedis()->get('queue:testigo'), 'the job queue is not cache');
            Cache::getRedis()->del('queue:testigo');
        }
    },

    'Queue: order, delay, retries and failures' => function () use ($queueDrivers, $emptyQueue, $timeTravel): void {
        $prev = Config::$QUEUE_DRIVER;
        try {
            foreach ($queueDrivers() as $driver) {
                $emptyQueue($driver);
                Task::dispatch('uno', ['n' => 1, 'vacio' => [], 'id' => 9007199254740993]);
                Task::dispatch('dos', ['n' => 2]);
                Task::dispatch('luego', [], 3600);
                assert_eq(3, Task::pending(), $driver);

                $ran = [];
                $run = function (string $job, array $payload) use (&$ran): bool {
                    $ran[] = [$job, $payload];
                    return true;
                };
                Task::work($run, 10);
                assert_eq([['uno', ['n' => 1, 'vacio' => [], 'id' => 9007199254740993]], ['dos', ['n' => 2]]], $ran, "{$driver}: in order, the delayed one waits");
                $timeTravel($driver);
                Task::work($run, 10);
                assert_eq('luego', $ran[2][0], $driver);
                assert_eq(0, Task::pending(), $driver);

                $failed = count(Task::failed(1000));
                Task::dispatch('falla');
                $tries = 0;
                for ($i = 0; $i < 5; $i++) {
                    Task::work(function () use (&$tries): bool {
                        $tries++;
                        throw new RuntimeException('ups');
                    }, 1);
                    $timeTravel($driver);
                }
                assert_eq(3, $tries, "{$driver}: three attempts");
                assert_eq(0, Task::pending(), $driver);
                assert_eq($failed + 1, count(Task::failed(1000)), "{$driver}: kept in the failed list");
            }
        } finally {
            Config::$QUEUE_DRIVER = $prev;
        }
    },

    'Queue: a job whose worker died is taken again' => function () use ($queueDrivers, $emptyQueue, $timeTravel): void {
        $prev = Config::$QUEUE_DRIVER;
        try {
            foreach ($queueDrivers() as $driver) {
                $emptyQueue($driver);
                Task::dispatch('importante', ['id' => 7]);
                $pop = new ReflectionMethod(Task::class, $driver === 'redis' ? 'popRedis' : 'popDatabase');
                assert_eq('importante', $pop->invoke(null)['job']); // the worker takes it and dies here
                assert_eq(null, $pop->invoke(null), "{$driver}: nobody else takes it meanwhile");
                assert_eq(1, Task::pending(), "{$driver}: but it is not lost");
                $timeTravel($driver);
                $again = [];
                Task::work(function (string $job, array $payload) use (&$again): bool {
                    $again[] = $payload['id'];
                    return true;
                }, 5);
                assert_eq([7], $again, $driver);
                assert_eq(0, Task::pending(), $driver);
            }
        } finally {
            Config::$QUEUE_DRIVER = $prev;
        }
    },

    'Screens: auth card, admin card, app shell and page header' => function (): void {
        $card = \Core\Template::render('auth-card', ['title' => 'Entrar <b>', 'links' => ['/register' => 'Crear cuenta']], '<form></form>');
        assert_contains('auth-card', $card);
        assert_contains('Entrar &lt;b&gt;', $card);
        assert_contains('href="/register"', $card);
        assert_contains('auth-card-admin', \Core\Template::render('admin-auth-card', ['title' => 'Admin'], ''));

        $shell = \Core\UI::appShell(['/panel' => ['label' => 'Inicio', 'icon' => 'home', 'badge' => 3], 'Ventas', '/x' => '<i>X</i>'], '<p>contenido</p>', ['user' => '<u>Ana</u>']);
        foreach (['href="/panel"', 'Ventas', '&lt;i&gt;X&lt;/i&gt;', '&lt;u&gt;Ana&lt;/u&gt;', '<p>contenido</p>'] as $part) {
            assert_contains($part, $shell);
        }
        assert_contains('128 activos', \Core\UI::pageHeader('Clientes', '128 activos'));
    },

    'A compiled view is rebuilt when the source changes, also to an older date' => function (): void {
        $file = sys_get_temp_dir() . '/lila-view-' . bin2hex(random_bytes(4)) . '.php';
        try {
            file_put_contents($file, '<x-badge>uno</x-badge>');
            $compiled = \Core\Template::compileFile($file);
            assert_contains('uno', (string) file_get_contents($compiled));
            file_put_contents($file, '<x-badge>dos</x-badge>');
            touch($file, time() - 86400); // files inside a .zip or a release keep their old date
            clearstatcache();
            assert_contains('dos', (string) file_get_contents(\Core\Template::compileFile($file)));
        } finally {
            @unlink($file);
            @unlink($compiled ?? '');
        }
    },

    'Names with accents become plain folder and service names' => function (): void {
        $slug = new ReflectionMethod(\Cli\Command::class, 'slug');
        assert_eq('gestion-nandu', $slug->invoke(new \Cli\Doctor(), 'Gestión Ñandú'));
        assert_eq('lilaphp', $slug->invoke(new \Cli\Doctor(), '///'));
    },

    'Server files: pool, Nginx, WebSocket unit and PHP extensions' => function (): void {
        $app = ['service' => 'tienda', 'user' => 'lila-tienda', 'data_dir' => '/var/www/tienda/shared/storage'];
        $pool = ServerScripts::fpmPool($app);
        assert_contains("pm = ondemand\n", $pool);
        assert_contains("user = lila-tienda\n", $pool);
        $pool = ServerScripts::fpmPool($app + ['pm' => 'dynamic', 'max_children' => 8, 'memory_mb' => 96, 'ws_port' => 8003]);
        foreach (["pm = dynamic\n", "pm.max_children = 8\n", "pm.max_spare_servers = 4", '[memory_limit] = 96M', 'env[WS_PORT] = 8003'] as $line) {
            assert_contains($line, $pool);
        }
        assert_contains("pm = static\n", ServerScripts::fpmPool($app + ['pm' => 'static']));
        assert_contains("pm = ondemand\n", ServerScripts::fpmPool($app + ['pm' => "static\nuser = root"]), 'only known values');

        $unit = ServerScripts::wsUnit('tienda', 'lila-tienda', 'lila-tienda', '/var/www/tienda/current', '/usr/bin/php8.3', 8003);
        assert_contains('ExecStart=/usr/bin/php8.3 cli.php ws:serve', $unit);
        assert_contains('Environment=WS_PORT=8003', $unit);
        assert_true(!str_contains($unit, 'task:work'));

        assert_true(in_array('pdo_pgsql', ServerScripts::extensions('pgsql'), true));
        assert_true(!in_array('redis', ServerScripts::extensions('sqlite'), true) && in_array('redis', ServerScripts::extensions('sqlite', true), true));
        assert_eq("A='x'\\''; rm -rf /'", trim(ServerScripts::vars(['A' => "x'; rm -rf /"])), 'values cannot run commands');

        if (DIRECTORY_SEPARATOR === '/') {
            foreach ((new ReflectionClass(ServerScripts::class))->getReflectionConstants() as $block) {
                if (is_string($block->getValue())) {
                    $file = (string) tempnam(sys_get_temp_dir(), 'lila');
                    file_put_contents($file, $block->getValue());
                    exec('bash -n ' . escapeshellarg($file) . ' 2>&1', $out, $code);
                    unlink($file);
                    assert_eq(0, $code, $block->getName() . ': ' . implode(' ', $out));
                }
            }
        }
    },

    'Desktop: menu of the window, update address and secrets by name' => function (): void {
        $lang = Config::$APP_LANG;
        try {
            Config::$APP_LANG = 'es';
            $menu = (string) json_encode(Desktop::menu(), JSON_UNESCAPED_UNICODE);
            foreach (['&Archivo', 'Crear &copia de seguridad', '"action":"manual"', '"action":"about"'] as $part) {
                assert_contains($part, $menu);
            }
            assert_true(!str_contains($menu, '"action":"update"'), 'no updateUrl, no entry');
            Config::$APP_LANG = 'en';
            assert_eq('&File', Desktop::menu()[0]['label']);
        } finally {
            Config::$APP_LANG = $lang;
        }

        assert_eq('https://x.com/app/latest.json', Desktop::manifestUrl('https://x.com/app/'));
        assert_eq('https://x.com/v.json?a=1', Desktop::manifestUrl('https://x.com/v.json?a=1'));
        assert_eq('', Desktop::manifestUrl(''));

        $env = (string) tempnam(sys_get_temp_dir(), 'lila');
        file_put_contents($env, "UI_THEME=shadcn\nAPI_INTERNA=http://10.0.0.5\nMYSQL_PWD=clave\n");
        $safe = Desktop::buildSafeSecrets($env);
        unlink($env);
        assert_contains('UI_THEME', $safe);
        assert_true(!str_contains($safe, '10.0.0.5') && !str_contains($safe, 'clave'), 'unknown names stay in the web .env');
    },

    'ServerStats finds the peaks, the gaps and the processes killed for lack of RAM' => function (): void {
        $dir = Config::storage('cache/stats-test');
        @mkdir($dir, 0770, true);
        $now = time();
        $line = static fn (int $minutes, float $cpu, int $ram, int $disk, int $oom = 0, string $by = '-'): string
            => implode("\t", [$now - $minutes * 60, $cpu, $ram, 4000, 0, $disk, 20000, 3, $oom, $by, 'mysqld']) . "\n";
        try {
            assert_eq(null, Core\ServerStats::summary(24, $dir));
            file_put_contents($dir . '/b.log', $line(3000, 99, 3999, 1) // older than the period
                . $line(60, 5, 1000, 4000) . $line(59, 95.5, 3700, 4100, 0, 'php') . "1798\t5\n" . $line(58, 10, 900, 4100, 2)
                . $line(30, 0, 800, 6000) . $line(40, 100, 4000, 9000)); // the last one goes back in time
            $s = Core\ServerStats::summary(24, $dir);
            assert_eq([4, 2, 1, 1, 2000], [$s['samples'], $s['oom'], $s['cpu_high'], $s['ram_high'], $s['disk_growth']]);
            assert_eq([95.5, $now - 59 * 60, 'php'], [$s['metrics']['cpu']['max'], $s['metrics']['cpu']['max_at'], $s['metrics']['cpu']['by']]);
            assert_eq([3700.0, 'mysqld', 30.0], [$s['metrics']['ram']['max'], $s['metrics']['ram']['by'], $s['metrics']['disk']['now']]);
            assert_eq([[$now - 58 * 60, $now - 30 * 60]], $s['gaps']);
            assert_eq(['812 MB', '1.4 GB'], [Core\ServerStats::size(812), Core\ServerStats::size(1434)]);
        } finally {
            @unlink($dir . '/b.log');
            @rmdir($dir);
        }
    },
];
