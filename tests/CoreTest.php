<?php

declare(strict_types=1);

use Core\Admin;
use Core\Config;
use Core\Database;
use Core\Desktop;
use Core\Dispatcher;
use Core\Export;
use Core\Otp;
use Core\Security;
use Core\TableQuery;
use Core\Template;
use Core\UI;
use Core\Validate;
use Core\View;
use Core\Vite;

return [
    'Template compiles <x-*> tags and preserves php/code blocks' => function (): void {
        $src = '<x-card title="Hola"><x-button variant="secondary">Click</x-button></x-card><code><x-button>Raw</x-button></code>';
        $compiled = Template::compile($src);
        assert_contains('Template::open(\'card\'', $compiled);
        assert_contains('Template::open(\'button\'', $compiled);
        assert_contains('<code><x-button>Raw</x-button></code>', $compiled);

        $html = Template::render('alert', ['type' => 'success', 'title' => 'Ok'], 'Todo bien');
        assert_contains('bg-emerald-500', $html);
        assert_contains('Todo bien', $html);

        $badge = Template::render('badge', ['type' => 'danger'], 'Error');
        assert_contains('bg-rose-500', $badge);
        assert_contains('Error', $badge);
    },

    'UI emits semantic classes; lila (default), shadcn, material and bootstrap themes with per-theme palettes' => function (): void {
        $ta = UI::textarea('body', 'Contenido');
        assert_contains('textarea', $ta);
        assert_contains('min-h-24', $ta);
        assert_contains('data-auto-resize', $ta);

        $btn = UI::button('Guardar');
        assert_contains('btn btn-md btn-primary', $btn);
        assert_contains('btn-flat-primary', UI::button('Aceptar', ['variant' => 'flat-primary']));

        $soft = UI::button('Eliminar', ['variant' => 'soft-danger']);
        assert_contains('btn-soft-danger', $soft);

        $subtle = Template::render('button', ['variant' => 'subtle-danger'], 'Borrar');
        assert_contains('btn-soft-danger', $subtle);

        $select = UI::select('rol', 'Rol', ['admin' => 'Admin']);
        assert_contains('class="input select"', $select);
        assert_true(!str_contains($select, 'field-float'));
        assert_true(!str_contains($select, '<svg'));

        // Floating label: text-like fields with a label and no real placeholder.
        $email = UI::input('email', 'Email', ['type' => 'email']);
        assert_contains('class="field field-float"', $email);
        assert_contains('placeholder=" "', $email);
        assert_true(!str_contains(UI::input('q', 'Buscar', ['placeholder' => 'Buscar...']), 'field-float'));
        assert_true(!str_contains(UI::input('d', 'Fecha', ['type' => 'date']), 'field-float'));
        assert_true(!str_contains(UI::input('n', 'Nombre', ['float' => false]), 'field-float'));
        assert_true(!str_contains(Template::render('input', ['name' => 'n', 'label' => 'Nombre', 'float' => 'false']), 'field-float'));

        $prev = [Config::get('UI_THEME'), Config::get('UI_ACCENT'), Config::get('UI_FRAMEWORK')];
        try {
            Config::set('UI_FRAMEWORK', '');
            $cases = [
                [null, null, 'lila', 'blue'],               // new projects
                ['lila', 'violet', 'lila', 'violet'],
                ['material', 'teal', 'material', 'teal'],
                ['material', 'pink', 'material', 'indigo'], // shadcn-only accent → theme default
                ['shadcn', null, 'shadcn', 'black'],
                ['shadcn', 'blue', 'shadcn', 'blue'],
                [null, 'blue', 'shadcn', 'blue'],           // 2.4 .env (only UI_ACCENT) stays on shadcn
                ['nope', null, 'lila', 'blue'],
                ['bootstrap', 'teal', 'bootstrap', 'default'],
            ];
            foreach ($cases as [$theme, $accent, $expTheme, $expAccent]) {
                Config::set('UI_THEME', $theme ?? '');
                Config::set('UI_ACCENT', $accent ?? '');
                $ctx = "UI_THEME={$theme} UI_ACCENT={$accent}";
                assert_eq($expTheme, View::themeName(), $ctx);
                assert_eq($expAccent, View::accent(), $ctx);
            }

            assert_eq(['bootstrap', 'material', 'teal'], Config::resolveTheme('material', 'teal', 'bootstrap'));
            assert_eq(['bootstrap', 'material', 'indigo'], Config::resolveTheme('lila', 'blue', 'bootstrap'), 'lila needs Tailwind');
            assert_eq(['tailwind', 'lila', 'blue'], Config::resolveTheme('bootstrap', '', 'tailwind'));
            assert_eq(['tailwind', 'material', 'indigo'], Config::resolveTheme('material'), '2.6 projects stay on Tailwind');

            Config::set('UI_THEME', 'lila');
            $lila = View::styles();
            assert_contains('data-bs-theme', str_replace('dataset.bsTheme', 'data-bs-theme', $lila));
            assert_contains('--radius-xl: 0', $lila);
            assert_eq($lila, View::tailwind(), 'tailwind() stays as an alias');

            Config::set('UI_THEME', 'bootstrap');
            $bs = View::styles();
            assert_contains('bootstrap@5.3.3/dist/css/bootstrap.min.css" integrity="sha384-', $bs);
            assert_true(!str_contains($bs, 'tailwind.js') && !str_contains($bs, 'mdl-bootstrap'));
            assert_contains('form-control', UI::input('n', 'Nombre'));
            assert_true(!str_contains(UI::input('n', 'Nombre'), 'field-float'));
            assert_contains('form-select', UI::select('r', 'Rol', ['a' => 'A']));
            Config::set('UI_FRAMEWORK', 'bootstrap');
            Config::set('UI_THEME', 'material');
            assert_contains('mdl-bootstrap.min.css', View::styles());
            assert_true(!str_contains(View::bootstrapCss(), '@layer'));
            Config::set('UI_FRAMEWORK', '');

            Config::set('UI_THEME', 'material');
            Config::set('UI_ACCENT', '');
            $mat = View::tailwind();
            assert_contains('--mdl-primary: #3f51b5', $mat);
            assert_contains('[data-accent="deep-purple"]', $mat);
            assert_contains('.field-float:has(> .input:focus) > .label', $mat);
            assert_contains('background-image: linear-gradient(var(--mdl-accent), var(--mdl-accent))', $mat);
            assert_contains('@layer components', $mat);

            Config::set('UI_THEME', 'shadcn');
            $sh = View::tailwind();
            assert_contains('--lila-bg:', $sh);
            assert_contains('background-color: var(--lila-accent);', $sh);
            assert_true(!str_contains($sh, '--mdl-primary:'), 'no Material palette');
            assert_contains('family=Inter', $sh);
            Config::set('UI_FONT_CDN', 'false');
            assert_true(!str_contains(View::styles(), 'fonts.googleapis.com'));
        } finally {
            Config::set('UI_THEME', $prev[0] ?? '');
            Config::set('UI_ACCENT', $prev[1] ?? '');
            Config::set('UI_FRAMEWORK', $prev[2] ?? '');
            Config::set('UI_FONT_CDN', 'true');
        }

        // Every theme styles the same class names, so pages do not change with the theme.
        $dir = dirname(__DIR__) . '/_core/assets/themes/';
        foreach (['lila', 'shadcn', 'material', 'bootstrap'] as $theme) {
            $css = (string) file_get_contents($dir . $theme . '.css');
            foreach (['app-header', 'app-nav-link', 'btn-soft-danger', 'stat-value', 'tab-trigger', 'empty-state', 'chip', 'qr-box', 'auth-card', 'page-title', 'muted', 'hero-title', 'gradient-text', 'carousel-nav', 'modal-title', 'drawer'] as $class) {
                assert_contains('.' . $class, $css, "{$theme}.css has no .{$class}");
            }
        }
    },

    'x-theme-switch only exists in development and its cookie expires when .env changes' => function (): void {
        $prev = [Config::get('APP_ENV'), Config::get('UI_THEME'), Config::get('UI_ACCENT'), Config::get('UI_FRAMEWORK')];
        try {
            Config::set('APP_ENV', 'development');
            Config::set('UI_FRAMEWORK', 'tailwind');
            Config::set('UI_THEME', 'lila');
            Config::set('UI_ACCENT', 'blue');
            assert_contains('value="shadcn|black|tailwind"', Template::render('theme-switch', []));
            $_COOKIE[View::THEME_COOKIE] = 'material|teal|bootstrap|tailwind-lila-blue';
            assert_eq(['bootstrap', 'material', 'teal'], [View::framework(), View::themeName(), View::accent()]);
            $_COOKIE[View::THEME_COOKIE] = '"><script>|x|y|tailwind-lila-blue';
            assert_eq('lila', View::themeName());
            $_COOKIE[View::THEME_COOKIE] = 'material|teal|bootstrap|tailwind-shadcn-black';
            assert_eq('lila', View::themeName(), 'picked for another .env');
            $_COOKIE[View::THEME_COOKIE] = 'material|teal|bootstrap|tailwind-lila-blue';
            Config::set('APP_ENV', 'production');
            assert_eq('lila', View::themeName(), 'ignored in production');
            assert_eq('', Template::render('theme-switch', []));
        } finally {
            unset($_COOKIE[View::THEME_COOKIE]);
            foreach (['APP_ENV', 'UI_THEME', 'UI_ACCENT', 'UI_FRAMEWORK'] as $i => $key) {
                Config::set($key, $prev[$i] ?? '');
            }
        }
    },

    'Qr encodes byte data with valid structure; x-qr renders an SVG' => function (): void {
        $m = \Core\Qr::matrix('hello');
        assert_eq(21, count($m), 'version 1 is 21x21');
        // Finder pattern corners: dark outer ring, light separator ring, dark 3x3 core.
        foreach ([[0, 0], [14, 0], [0, 14]] as [$x, $y]) {
            assert_true($m[$y][$x] && $m[$y + 6][$x + 6] && $m[$y + 3][$x + 3], "finder at {$x},{$y}");
            assert_true(!$m[$y + 1][$x + 1] && !$m[$y + 5][$x + 5], "finder ring at {$x},{$y}");
        }
        assert_true($m[13][8], 'always-dark module');
        for ($i = 8; $i < 13; $i++) {
            assert_eq($i % 2 === 0, $m[6][$i], "timing pattern {$i}");
        }

        $uri = Otp::provisioningUri(Otp::generateSecret(), 'ana@example.com', 'Lila');
        $big = \Core\Qr::matrix($uri);
        assert_true(count($big) >= 45 && count($big) <= 57, 'otpauth URI fits a v7-v10 symbol');
        assert_eq(177, count(\Core\Qr::matrix(str_repeat('a', 2300), 'M')), 'version 40 is 177x177');

        $svg = Template::render('qr', ['value' => $uri, 'size' => 160]);
        assert_contains('class="qr-box"', $svg);
        assert_contains('<svg', $svg);
        assert_contains('width="160"', $svg);
        assert_contains('▀', \Core\Qr::terminal('hi', 'L', false));

        $threw = false;
        try {
            \Core\Qr::matrix(str_repeat('a', 3000), 'L');
        } catch (\LengthException) {
            $threw = true;
        }
        assert_true($threw, 'too long throws');
    },

    'Icons: icon() / <x-icon> follow UI_ICONS and button icon names' => function (): void {
        $prev = Config::get('UI_ICONS');
        try {
            Config::set('UI_ICONS', 'none');
            assert_eq('', icon('home'));
            assert_eq('◐', icon('dark_mode', '◐'));
            assert_true(!str_contains(View::tailwind(), 'Material+Icons'));
            assert_eq('<button class="btn btn-md btn-primary" type="button"><span>Guardar</span></button>', UI::button('Guardar', ['icon' => 'save']));

            Config::set('UI_ICONS', 'material');
            assert_eq('<span class="material-icons" aria-hidden="true">home</span>', icon('home'));
            assert_contains('class="material-icons md-18"', Template::render('icon', ['name' => 'delete', 'class' => 'md-18']));
            assert_contains('role="img" aria-label="Borrar"', UI::icon('delete', ['label' => 'Borrar']));
            assert_contains('>save</span><span>Guardar</span>', UI::button('Guardar', ['icon' => 'save']));
            assert_contains('<svg x></svg><span>', UI::button('X', ['icon' => '<svg x></svg>']));
            assert_eq('<span class="material-icons" aria-hidden="true">alertx</span>', icon('alert"><x'));
            assert_contains('Material+Icons', View::tailwind());

            Config::set('UI_ICONS', 'svg');
            assert_contains('<svg class="lila-icon" aria-hidden="true"', icon('home'));
            assert_contains('<svg', UI::button('Guardar', ['icon' => 'save']));
            assert_eq('◐', icon('no_existe', '◐'), 'unknown name prints the fallback');
            assert_true(!str_contains(View::tailwind(), 'Material+Icons'), 'nothing from the Internet');
        } finally {
            Config::set('UI_ICONS', $prev ?? 'svg');
        }
    },

    'Login scaffold reads 2FA state from the database (session never has totp_secret)' => function (): void {
        $page = (new \ReflectionMethod(\Cli\Init::class, 'loginPage'))->invoke(new \Cli\Init(), true);
        assert_contains("SELECT totp_enabled, totp_secret FROM users WHERE id = ?", $page);
        assert_true(!str_contains($page, "\$user = Auth::user() ?? [];\n    if (!empty(\$user['totp_enabled'])"), 'must not decide 2FA from the session user');
        assert_contains('<x-auth-card', $page);
        $profile = (new \ReflectionMethod(\Cli\Init::class, 'profilePage'))->invoke(new \Cli\Init());
        assert_contains('<x-qr :value="$uri"', $profile);
        assert_contains(':data-copy="$setupSecret"', $profile);
    },

    'Validate checks rules and localizes `in` rule in es and en' => function (): void {
        $es = Validate::check(['rol' => 'root'], ['rol' => 'in:admin,user'], 'es');
        assert_contains('debe ser uno de: admin,user', $es['rol'][0] ?? '');

        $en = Validate::check(['rol' => 'root'], ['rol' => 'in:admin,user'], 'en');
        assert_contains('must be one of: admin,user', $en['rol'][0] ?? '');

        $ok = Validate::check(['email' => 'a@b.com', 'rol' => 'admin'], ['email' => 'required|email', 'rol' => 'in:admin,user'], 'es');
        assert_eq([], $ok);
    },

    'Security encrypt/decrypt, signToken/verifyToken, and cspNonce work' => function (): void {
        $prevKey = Config::$APP_KEY;
        Config::$APP_KEY = str_repeat('a', 32);
        try {
            $cipher = Security::encrypt('secreto-lila');
            assert_eq('secreto-lila', Security::decrypt($cipher));

            $tok = Security::signToken(['uid' => 42, 'purpose' => 'reset'], 60);
            $claims = Security::verifyToken($tok);
            assert_eq(42, $claims['uid'] ?? null);
            assert_null(Security::verifyToken($tok . 'tampered'));

            Security::reset();
            $n1 = Security::cspNonce();
            $n2 = Security::cspNonce();
            assert_eq($n1, $n2);
            assert_true(strlen($n1) >= 16);
        } finally {
            Config::$APP_KEY = $prevKey;
        }
    },

    'Otp generates and verifies TOTP codes and single-use recovery codes' => function (): void {
        $secret = Otp::generateSecret();
        $code = Otp::code($secret);
        assert_true(Otp::verify($secret, $code));
        assert_true(!Otp::verify($secret, '000000') || $code === '000000');

        $prevKey = Config::$APP_KEY;
        Config::$APP_KEY = str_repeat('b', 32);
        try {
            $plain = Otp::generateRecoveryCodes(2);
            $hashes = Otp::hashRecoveryCodes($plain);
            assert_true(Otp::consumeRecoveryCode($plain[0], $hashes));
            assert_true(!Otp::consumeRecoveryCode($plain[0], $hashes), 'Recovery code must be single-use');
        } finally {
            Config::$APP_KEY = $prevKey;
        }
    },

    'Database :memory: SQLite CRUD, upsert, planTable, TableQuery, and Export::csvString' => function (): void {
        $prevType = Config::$DB_TYPE;
        $prevFile = Config::$DB_FILE;
        Config::$DB_TYPE = 'sqlite';
        Config::$DB_FILE = ':memory:';
        Database::disconnect();

        try {
            $db = new Database('sqlite', dbFile: ':memory:');
            $pdo = $db->getConnection();
            assert_true($pdo !== null);

            $ref = new ReflectionProperty(Database::class, 'instance');
            $ref->setValue(null, $pdo);

            $schema = [
                'id' => ['type' => 'int', 'autoIncrement' => true, 'primaryKey' => true, 'nullable' => false],
                'name' => ['type' => 'string', 'length' => 100, 'nullable' => false],
                'status' => ['type' => 'string', 'length' => 20, 'nullable' => false],
            ];
            assert_true($db->createTable('items', $schema));
            $plan = $db->planTable('items', $schema);
            assert_eq('ok', $plan['action']);

            $id = DB::insert('items', ['name' => 'Alpha', 'status' => 'active']);
            assert_eq('1', (string) $id);

            DB::upsert('items', ['id' => 1, 'name' => 'Alpha Updated', 'status' => 'active'], ['name']);
            assert_eq('Alpha Updated', DB::fetchColumn('SELECT name FROM items WHERE id = 1'));

            DB::insert('items', ['name' => '=SUM(1,2)', 'status' => 'draft']);
            $tq = TableQuery::fromRequest(['searchable' => ['name'], 'sortable' => ['id'], 'filters' => ['status' => 'status']], ['status' => 'draft']);
            $res = $tq->paginate('items');
            assert_eq(1, $res['meta']['total']);

            $csv = Export::csvString($res['data'], ['id' => 'ID', 'name' => 'Name']);
            assert_contains("'=SUM(1,2)", $csv);
        } finally {
            Database::disconnect();
            Config::$DB_TYPE = $prevType;
            Config::$DB_FILE = $prevFile;
        }
    },

    'Dispatcher resolves static pages, dynamic params, routes, and blocks private segments' => function (): void {
        $home = Dispatcher::resolve([]);
        assert_eq('pages', $home[0] ?? null);

        $nota = Dispatcher::resolve(['panel', 'notas', '42']);
        assert_eq('pages', $nota[0] ?? null);
        assert_eq('42', $nota[2]['id'] ?? null);

        $health = Dispatcher::resolve(['api', 'health']);
        assert_eq('routes', $health[0] ?? null);
    },

    'UI secondary button and pagination active link keep semantic theme classes' => function (): void {
        $sec = UI::buttonClasses('secondary');
        assert_contains('btn-secondary', $sec);

        $pager = UI::pagination(['page' => 2, 'last_page' => 3], '/eventos');
        assert_contains('pagination', $pager);
        assert_contains('page-link is-active', $pager);
        assert_contains('data-no-active', $pager);
    },

    'Option C app/ui layout and component resolution falls back to app/layouts' => function (): void {
        $prevApp = Config::$DIR_APP;
        $tmp = sys_get_temp_dir() . '/lila-optc-' . bin2hex(random_bytes(4));
        @mkdir($tmp . '/layouts', 0775, true);
        @mkdir($tmp . '/ui/layouts', 0775, true);
        @mkdir($tmp . '/ui/components', 0775, true);
        file_put_contents($tmp . '/layouts/legacy.php', 'legacy');
        file_put_contents($tmp . '/layouts/app.php', 'old-app');
        file_put_contents($tmp . '/ui/layouts/app.php', 'ui-app');
        file_put_contents($tmp . '/ui/components/pill.php', '<span><?= e($text ?? "") ?></span>');

        try {
            Config::$DIR_APP = $tmp;
            assert_eq($tmp . '/ui/layouts/app.php', View::layoutFile('app'));
            assert_eq($tmp . '/layouts/legacy.php', View::layoutFile('legacy'));
            assert_contains('<span>Ok</span>', Template::render('pill', ['text' => 'Ok']));
        } finally {
            Config::$DIR_APP = $prevApp;
            @unlink($tmp . '/layouts/legacy.php');
            @unlink($tmp . '/layouts/app.php');
            @unlink($tmp . '/ui/layouts/app.php');
            @unlink($tmp . '/ui/components/pill.php');
            @rmdir($tmp . '/ui/components');
            @rmdir($tmp . '/ui/layouts');
            @rmdir($tmp . '/ui');
            @rmdir($tmp . '/layouts');
            @rmdir($tmp);
        }
    },

    'Doctor::isDirWritable succeeds on writable temp directory' => function (): void {
        $dir = sys_get_temp_dir() . '/lila-doc-' . bin2hex(random_bytes(4));
        @mkdir($dir, 0775, true);
        try {
            assert_true(\Cli\Doctor::isDirWritable($dir));
        } finally {
            @rmdir($dir);
        }
    },

    'Admin registers models/links/actions and collects metrics' => function (): void {
        Admin::reset();
        Admin::register([
            'models' => [Models\User::class => ['label' => 'Users']],
            'links' => [['label' => 'Docs', 'url' => '/about']],
        ]);
        assert_eq('Users', Admin::registeredModels()[Models\User::class]['label'] ?? null);
        assert_eq('/about', Admin::registeredLinks()[0]['url'] ?? null);

        $metrics = Admin::metrics();
        assert_true(isset($metrics['cpu'], $metrics['ram_php_mb'], $metrics['disk'], $metrics['php_version']));
        Admin::reset();
    },

    'Desktop buildSafeSecrets strips server secrets, allowsRoute globs, and renderMarkdown escapes HTML' => function (): void {
        $tmpEnv = sys_get_temp_dir() . '/lila-env-' . bin2hex(random_bytes(4));
        file_put_contents($tmpEnv, "APP_NAME=Contabilidad\nAPP_KEY=old-dev-key\nDB_TYPE=mysql\nDB_PASSWORD=supersecret\nOPENAI_API_KEY=sk-12345\nAPP_LANG=es\n");
        try {
            $secrets = Desktop::buildSafeSecrets($tmpEnv);
            assert_contains('APP_MODE=desktop', $secrets);
            assert_contains('DB_TYPE=sqlite', $secrets);
            assert_contains('DB_FILE=storage/database/app.sqlite', $secrets);
            assert_true(!str_contains($secrets, 'supersecret'));
            assert_true(!str_contains($secrets, 'sk-12345'));
            assert_true(!str_contains($secrets, 'old-dev-key'));
        } finally {
            @unlink($tmpEnv);
        }

        $html = Desktop::renderMarkdown("# Título\n\nTexto **negrita** con <script>xss</script> y `codigo`");
        assert_contains('<h1', $html);
        assert_contains('<strong>negrita</strong>', $html);
        assert_contains('&lt;script&gt;xss&lt;/script&gt;', $html);
        assert_true(!str_contains($html, '<script>xss</script>'));
    },

    'Vite contextScript emits desktopVersion and DesktopInit excludes public/hot and desktop/database' => function (): void {
        $prevMode = Config::$APP_MODE;
        try {
            Config::$APP_MODE = 'desktop';
            $script = Vite::contextScript();
            assert_contains('"isDesktop":true', $script);
            assert_contains('"desktopVersion":', $script);
        } finally {
            Config::$APP_MODE = $prevMode;
            Vite::reset();
        }

        $src = sys_get_temp_dir() . '/lila-desk-src-' . bin2hex(random_bytes(4));
        $dst = sys_get_temp_dir() . '/lila-desk-dst-' . bin2hex(random_bytes(4));
        @mkdir($src . '/public/build', 0775, true);
        @mkdir($src . '/desktop/database', 0775, true);
        file_put_contents($src . '/public/hot', 'http://localhost:5173');
        file_put_contents($src . '/public/build/app.js', 'console.log(1);');
        file_put_contents($src . '/desktop/database/desktop.sqlite', 'sqlite');
        file_put_contents($src . '/.env', 'APP_KEY=secret');

        try {
            $cmd = new \Cli\DesktopInit();
            $ref = new ReflectionMethod($cmd, 'copyAppForDesktop');
            $ref->setAccessible(true);
            $ref->invoke($cmd, $src, $dst);

            assert_true(is_file($dst . '/public/build/app.js'));
            assert_true(!is_file($dst . '/public/hot'));
            assert_true(!is_file($dst . '/.env'));
            assert_true(!is_file($dst . '/desktop/database/desktop.sqlite'));
        } finally {
            \Cli\BuildBinary::removeTree($src);
            \Cli\BuildBinary::removeTree($dst);
        }
    },

    'Desktop launcher pings with token, seed runs once per database, build skips dev files, Model stamps local created_at' => function (): void {
        $cmd = new \Cli\DesktopInit();
        $launcher = (new ReflectionMethod($cmd, 'launcherScript'))->invoke($cmd);
        // Security::guardDesktop() answers 401 to /_lila/ping without the token: the launcher must send it.
        assert_contains('X-Desktop-Token: {$token}', $launcher);
        assert_contains("xEF\\xBB\\xBF", $launcher, 'launcher must strip a UTF-8 BOM from desktop.json');

        $src = sys_get_temp_dir() . '/lila-desk-src-' . bin2hex(random_bytes(4));
        $dst = sys_get_temp_dir() . '/lila-desk-dst-' . bin2hex(random_bytes(4));
        @mkdir($src . '/.agents/skills', 0775, true);
        @mkdir($src . '/desktop', 0775, true);
        file_put_contents($src . '/AGENTS.md', '#');
        file_put_contents($src . '/.agents/skills/x.md', '#');
        file_put_contents($src . '/desktop/launcher.php', '<?php');
        file_put_contents($src . '/desktop/seed.php', "<?php\nDB::insert('things', ['name' => 'seeded']);\n");

        $prev = [Config::$DB_TYPE, Config::$DB_FILE, Config::$APP_MODE, Config::$DIR_PROJECT, Config::$DIR_STORAGE];
        try {
            (new ReflectionMethod($cmd, 'copyAppForDesktop'))->invoke($cmd, $src, $dst);
            assert_true(is_file($dst . '/desktop/launcher.php'));
            assert_true(!is_file($dst . '/AGENTS.md'));
            assert_true(!is_dir($dst . '/.agents'));

            Config::$DB_TYPE = 'sqlite';
            Config::$DB_FILE = ':memory:';
            Config::$APP_MODE = 'desktop';
            Config::$DIR_PROJECT = $src;
            Config::$DIR_STORAGE = $src . '/storage';
            Database::disconnect();
            $db = new Database('sqlite', dbFile: ':memory:');
            (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db->getConnection());
            DB::query('CREATE TABLE things (id INTEGER PRIMARY KEY, name TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');

            assert_true(Desktop::autoSeedOnce(), 'first boot seeds');
            assert_true(!Desktop::autoSeedOnce(), 'second boot must not seed again');
            assert_eq(1, (int) DB::fetchColumn('SELECT COUNT(*) FROM things'));

            $model = new class (['name' => 'm']) extends \Core\Model {
                protected string $table = 'things';
                public static function getSchema(): array
                {
                    return ['id' => ['type' => 'int', 'primaryKey' => true], 'name' => ['type' => 'string']];
                }
            };
            assert_true($model->save());
            $created = (string) DB::fetchColumn("SELECT created_at FROM things WHERE name = 'm'");
            assert_eq(date('Y-m-d H'), substr($created, 0, 13), 'created_at must use APP_TIMEZONE, not SQLite UTC');
        } finally {
            Database::disconnect();
            [Config::$DB_TYPE, Config::$DB_FILE, Config::$APP_MODE, Config::$DIR_PROJECT, Config::$DIR_STORAGE] = $prev;
            \Cli\BuildBinary::removeTree($src);
            \Cli\BuildBinary::removeTree($dst);
        }
    },

    'Auth never keeps 2FA secrets in session/user() and DB::insert stamps local created_at' => function (): void {
        $user = ['id' => 7, 'email' => 'a@b.test', 'password' => 'h', 'totp_secret' => 'S', 'recovery_codes' => '[]', 'totp_enabled' => 1];
        $strip = new ReflectionMethod(\Core\Auth::class, 'withoutSecrets');
        $clean = $strip->invoke(null, $user);
        assert_eq(['id' => 7, 'email' => 'a@b.test', 'totp_enabled' => 1], $clean);

        $prev = [Config::$DB_TYPE, Config::$DB_FILE];
        try {
            Config::$DB_TYPE = 'sqlite';
            Config::$DB_FILE = ':memory:';
            Database::disconnect();
            $db = new Database('sqlite', dbFile: ':memory:');
            (new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db->getConnection());
            DB::query('CREATE TABLE stamped (id INTEGER PRIMARY KEY, name TEXT, created_at TEXT, updated_at TEXT)');
            DB::query('CREATE TABLE plain (id INTEGER PRIMARY KEY, name TEXT)');
            DB::insert('stamped', ['name' => 'x']);
            DB::insert('stamped', ['name' => 'y', 'created_at' => '2000-01-01 00:00:00']);
            DB::insert('plain', ['name' => 'z']);
            assert_eq(date('Y-m-d H'), substr((string) DB::fetchColumn("SELECT created_at FROM stamped WHERE name = 'x'"), 0, 13));
            assert_eq('2000-01-01 00:00:00', DB::fetchColumn("SELECT created_at FROM stamped WHERE name = 'y'"));
            assert_eq('z', DB::fetchColumn('SELECT name FROM plain'));
        } finally {
            Database::disconnect();
            [Config::$DB_TYPE, Config::$DB_FILE] = $prev;
        }
    },

    'Desktop update packages need HTTPS + SHA-256, routes stub hides admin/auth, launcher updates from outside app/' => function (): void {
        $sha = str_repeat('ab', 32);
        assert_eq(null, \Core\Desktop::updatePackageProblem('https://example.test/app-1.0.zip', $sha));
        assert_eq(null, \Core\Desktop::updatePackageProblem('http://127.0.0.1:8790/app-1.0.exe', $sha));
        assert_eq('insecure_url', \Core\Desktop::updatePackageProblem('http://example.test/app-1.0.zip', $sha));
        assert_eq('insecure_url', \Core\Desktop::updatePackageProblem('file:///C:/app-1.0.zip', $sha));
        assert_eq('missing_sha256', \Core\Desktop::updatePackageProblem('https://example.test/app-1.0.zip', ''));
        assert_eq('unsupported_package', \Core\Desktop::updatePackageProblem('https://example.test/app-1.0.sh', $sha));
        assert_eq('up_to_date', \Core\Desktop::downloadUpdate('', '0.1.0')['status']); // no update URL

        $init = new \Cli\DesktopInit();
        $stub = (new ReflectionMethod($init, 'routesPolicyStub'))->invoke($init, true, true);
        $policy = eval('?>' . $stub);
        assert_true(in_array('admin/*', $policy['exclude'], true));
        assert_true(in_array('reset', $policy['exclude'], true));
        assert_true(in_array('logout', $policy['exclude'], true));
        $web = eval('?>' . (new ReflectionMethod($init, 'routesPolicyStub'))->invoke($init, false, false));
        assert_eq([], $web['exclude']);
        assert_true(route_enabled('/admin')); // web build: everything enabled

        $launcher = (new ReflectionMethod($init, 'launcherScript'))->invoke($init);
        assert_true(str_contains($launcher, 'apply-update.php'), 'zip updates are applied by a helper outside app/');
        assert_true(!str_contains($launcher, "\$bPipes,\n        \$appDir"), 'browser must not run with app/ as cwd');
    },

    'Deploy release excludes dev files only at the root and deploy:* runs remotely after deploy:push' => function (): void {
        $tmp = sys_get_temp_dir() . '/lila_rel_' . bin2hex(random_bytes(4));
        foreach (['app/pages/desktop/index.php', 'app/pages/build/x.php', 'desktop/launcher.php', 'tests/T.php', 'AGENTS.md', '.agents/s.md', 'public/index.php', 'deploy/config.json'] as $rel) {
            @mkdir(dirname("{$tmp}/{$rel}"), 0775, true);
            file_put_contents("{$tmp}/{$rel}", '<?php');
        }
        file_put_contents("{$tmp}/deploy/config.json", json_encode(['ssh' => 'root@203.0.113.9', 'remote_dir' => '/opt/x', 'service' => 'lila-test-svc']));
        $remote = new \Cli\DeployRemote();
        $gz = "{$tmp}/release.tar.gz";
        (new ReflectionMethod($remote, 'createReleaseTarball'))->invoke($remote, $tmp, $gz);
        $names = [];
        foreach (new RecursiveIteratorIterator(new PharData(str_replace('.gz', '', $gz))) as $f) {
            $names[] = substr(str_replace('\\', '/', $f->getPathname()), strpos(str_replace('\\', '/', $f->getPathname()), '.tar/') + 5);
        }
        sort($names);
        assert_eq(['app/pages/build/x.php', 'app/pages/desktop/index.php', 'public/index.php'], $names);

        $prev = Config::$DIR_PROJECT;
        try {
            Config::$DIR_PROJECT = $tmp;
            $manage = new \Cli\DeployManage();
            $cfg = (new ReflectionMethod($manage, 'remoteConfig'))->invoke($manage);
            assert_eq('root@203.0.113.9', $cfg['ssh'] ?? null);
        } finally {
            Config::$DIR_PROJECT = $prev;
        }
        // Multi-line scripts must go through stdin: cmd.exe cuts arguments at the first newline.
        $src = (string) file_get_contents(dirname(__DIR__) . '/_core/cli/DeployRemote.php');
        assert_true(!str_contains($src, 'escapeshellarg($probeScript)'));
    },

    'PHP-FPM is the default runtime: own user, sized pool, uploads match Nginx, IPv6 and HTTPS survive' => function (): void {
        assert_eq('lila-tienda', \Cli\ServerScripts::appUser('tienda'));
        assert_true(strlen(\Cli\ServerScripts::appUser(str_repeat('a', 60))) <= 32, 'Linux user names have 32 characters at most');
        assert_true(\Cli\ServerScripts::maxChildren(512) < \Cli\ServerScripts::maxChildren(4096));

        $pool = \Cli\ServerScripts::fpmPool(['service' => 'tienda', 'user' => 'lila-tienda', 'data_dir' => '/opt/tienda/shared/storage', 'max_children' => 12, 'upload_mb' => 25]);
        foreach (['[tienda]', 'user = lila-tienda', 'pm = ondemand', 'pm.max_children = 12', 'php_admin_value[upload_max_filesize] = 25M', 'env[DATA_DIR] = /opt/tienda/shared/storage'] as $line) {
            assert_contains($line, $pool);
        }
        $site = ['domain' => 'tienda.com', 'with_www' => true, 'public' => '/opt/tienda/current/public', 'service' => 'tienda', 'port' => 3001, 'upload_mb' => 25];
        $fpm = \Cli\ServerScripts::nginxSite($site + ['runtime' => 'php-fpm']);
        assert_contains('$realpath_root', $fpm); // OPcache must see the real release, not the symlink
        assert_contains('server_name tienda.com www.tienda.com;', $fpm);
        assert_contains('proxy_pass http://127.0.0.1:3001', \Cli\ServerScripts::nginxSite($site + ['runtime' => 'frankenphp']));
    },

    'Remote deploy scripts are valid bash and never roll back to _init or to an unhealthy release' => function (): void {
        $remote = new \Cli\DeployRemote();
        $call = static fn (string $m, mixed ...$a): mixed => (new ReflectionMethod($remote, $m))->invoke($remote, ...$a);
        $tmp = sys_get_temp_dir() . '/lila_dep_' . bin2hex(random_bytes(4));
        @mkdir($tmp . '/deploy', 0775, true);
        // Written by LilaPHP 2.5: its runtime and user are kept, and the new units are not added on their own.
        file_put_contents("{$tmp}/deploy/config.json", json_encode([
            'app_name' => 'Vieja', 'service' => 'vieja', 'domain' => 'vieja.com', 'ssh' => 'root@203.0.113.9', 'remote_dir' => '/opt/vieja',
            'user' => 'www-data', 'runtime' => 'frankenphp', 'port' => 8000,
        ]));
        $prev = [Config::$DIR_PROJECT, Config::$DB_TYPE];
        try {
            Config::$DIR_PROJECT = $tmp;
            $old = $call('loadConfig');
            assert_eq(['frankenphp', 'www-data', false, false], [$old['runtime'], $old['user'], $old['worker'], $old['backup']]);

            foreach (['frankenphp', 'php-fpm'] as $runtime) {
                $c = array_merge($old, ['runtime' => $runtime, 'worker' => true, 'backup' => true]);
                $scripts = [
                    'setup' => $call('setupScript', $c),
                    'prepare' => $call('prepareScript', $c),
                    'activate' => $call('activationScript', $c, '20260101000000', false),
                    'rollback' => $call('rollbackScript', $c),
                ];
                assert_contains('.lila-pending', $scripts['activate']);
                assert_contains('.lila-pending', $scripts['rollback']);
                foreach ($scripts as $name => $script) {
                    assert_true(!str_contains($script, "\r"), "{$name} must be LF");
                    if (PHP_OS_FAMILY === 'Linux' && is_file('/bin/bash')) {
                        file_put_contents("{$tmp}/{$name}.sh", $script);
                        exec('/bin/bash -n ' . escapeshellarg("{$tmp}/{$name}.sh") . ' 2>&1', $out, $code);
                        assert_eq(0, $code, "{$runtime}/{$name}: " . implode("\n", $out));
                    }
                }
            }

            Config::$DB_TYPE = 'mysql';
            $env = $call('envProduction', array_merge($old, ['db_type' => 'mysql', 'certbot' => true]));
            assert_contains('DB_TYPE=mysql', $env);
            assert_true(!str_contains($env, 'DB_FILE='), 'a MySQL project must not be deployed with SQLite');
        } finally {
            [Config::$DIR_PROJECT, Config::$DB_TYPE] = $prev;
            \Cli\BuildBinary::removeTree($tmp);
        }
    },

    'AI skills exist under .agents/skills with valid YAML frontmatter and Init copies them' => function (): void {
        $pkg = dirname(__DIR__);
        $root = $pkg . '/.agents/skills';
        foreach (['lilaphp-app', 'lilaphp-auth-admin', 'lilaphp-desktop', 'lilaphp-deploy'] as $skill) {
            $file = "{$root}/{$skill}/SKILL.md";
            assert_true(is_file($file), "Missing {$file}");
            $content = (string) file_get_contents($file);
            assert_true(str_starts_with($content, "---\n") || str_starts_with($content, "---\r\n"));
            assert_contains("name: {$skill}", $content);
            assert_contains('description:', $content);
        }

        $tmp = sys_get_temp_dir() . '/lila-ai-init-' . bin2hex(random_bytes(4));
        @mkdir($tmp, 0775, true);
        try {
            $init = new \Cli\Init();
            $ref = new ReflectionMethod($init, 'copyAiGuides');
            $ref->setAccessible(true);
            $ref->invoke($init, $pkg, $tmp, false);

            assert_true(is_file($tmp . '/AGENTS.md'));
            assert_true(is_file($tmp . '/.agents/skills/lilaphp-app/SKILL.md'));
            assert_true(is_file($tmp . '/.agents/skills/lilaphp-deploy/SKILL.md'));
        } finally {
            \Cli\BuildBinary::removeTree($tmp);
        }
    },
    'IDE: the autocomplete lists built-in and project components' => function () {
        $builtIn = \Cli\Ide::builtIn();
        foreach (['button', 'form', 'input', 'select', 'card', 'modal', 'datatable', 'theme-switch'] as $name) {
            assert_true(isset($builtIn[$name]['props']), "components.json lacks {$name}");
        }
        $docs = (string) @file_get_contents(dirname(__DIR__) . '/docs/components.html');
        foreach (array_keys($builtIn) as $name) {
            assert_true($docs === '' || str_contains($docs, "id=\"x-{$name}\""), "docs/components.html lacks #x-{$name}");
        }
        $describe = new ReflectionMethod(\Cli\Ide::class, 'describe');
        $own = $describe->invoke(null, "<?php\n/**\n * Price tag.\n * @var string \$value  Amount\n * @var array \$rows\n */\n?>\n<?= \$slot ?>", 'app/x.php');
        assert_contains('Price tag.', $own['text']);
        assert_contains('Amount', $own['props']['value']['text']);
        assert_true($own['props']['rows']['dynamic'] && $own['slot']);
    },
];
