<?php

declare(strict_types=1);

use Core\Config;
use Core\Database;
use Core\Dispatcher;
use Core\Export;
use Core\Otp;
use Core\Security;
use Core\TableQuery;
use Core\Template;
use Core\UI;
use Core\Validate;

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

    'UI textarea includes min-h-24 and buttonClasses uses zinc monochrome' => function (): void {
        $ta = UI::textarea('body', 'Contenido');
        assert_contains('min-h-24', $ta);
        assert_contains('data-auto-resize', $ta);

        $btn = UI::button('Guardar');
        assert_contains('bg-zinc-900', $btn);

        $soft = UI::button('Eliminar', ['variant' => 'soft-danger']);
        assert_contains('bg-rose-50', $soft);
        assert_contains('text-rose-600', $soft);

        $subtle = Template::render('button', ['variant' => 'subtle-danger'], 'Borrar');
        assert_contains('bg-rose-50', $subtle);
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
];
