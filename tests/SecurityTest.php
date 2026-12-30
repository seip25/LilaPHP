<?php

declare(strict_types=1);

use Core\Auth;
use Core\Config;
use Core\Database;
use Core\Desktop;
use Core\Dispatcher;
use Core\Http;
use Core\Model;
use Core\Otp;
use Core\Page;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Session;
use Core\TableQuery;
use Core\Validate;
use Core\View;

/**
 * Regression tests for the security audit of 2.7. Every case failed before its fix.
 */
return [
    'Response::safeUrl only lets redirects stay in the app' => function (): void {
        $prev = [Config::$APP_URL, $_SERVER['HTTP_HOST'] ?? null];
        Config::$APP_URL = 'http://app.test';
        $_SERVER['HTTP_HOST'] = 'app.test';
        try {
            foreach (["/\t//evil.com", "/\t/evil.com", 'http://evil.com\\@app.test/', 'javascript://app.test/%0aalert(1)', '\\\\evil.com', '/\\evil.com', '//evil.com', ' javascript:alert(1)'] as $url) {
                assert_eq('/', Response::safeUrl($url), json_encode($url));
            }
            foreach (['/a?b=1#c', 'http://app.test/x', '/panel/ñ'] as $url) {
                assert_eq($url, Response::safeUrl($url));
            }
        } finally {
            Config::$APP_URL = $prev[0];
            if ($prev[1] === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $prev[1];
            }
        }
    },

    'User content cannot print the CSRF token of a cached page' => function (): void {
        $session = $_SESSION ?? null;
        $token = str_repeat('a', 64);
        $_SESSION = ['_csrf_token' => $token];
        try {
            assert_true(!str_contains(View::finalize('<p>%%LILA_CSRF_TOKEN%%</p>'), $token));
            View::setCacheMode(true);
            $field = View::csrfField();
            View::setCacheMode(false);
            assert_true(!str_contains($field, $token), 'cached HTML never holds a token');
            assert_contains($token, View::finalize($field));
        } finally {
            View::setCacheMode(false);
            $_SESSION = $session ?? [];
        }
    },

    'The page cache key changes with the signed-in user' => function (): void {
        $state = [$_SESSION ?? [], $_COOKIE, $_SERVER['REQUEST_URI'] ?? null, Config::get('APP_ENV'), Config::get('APP_DEBUG')];
        try {
            Config::set('APP_ENV', 'production');
            Config::set('APP_DEBUG', 'false');
            $_SERVER['REQUEST_URI'] = '/cached';
            $_COOKIE[Session::cookieName()] = 'x';
            $keys = [];
            foreach ([1, 2] as $id) {
                Auth::reset();
                Page::reset();
                $_SESSION = ['_auth_user' => ['id' => $id], '_auth_id' => $id];
                Page::meta(['cache' => 60]);
                $keys[] = (new ReflectionProperty(Page::class, 'cacheKey'))->getValue();
            }
            assert_true($keys[0] !== null && $keys[0] !== $keys[1]);
        } finally {
            [$_SESSION, $_COOKIE] = $state;
            $_SERVER['REQUEST_URI'] = $state[2] ?? '/';
            Config::set('APP_ENV', $state[3] ?? 'development');
            Config::set('APP_DEBUG', $state[4] ?? 'true');
            Auth::reset();
            Page::reset();
        }
    },

    'Mass assignment cannot touch model internals and JSON never has the password' => function (): void {
        $model = new class (['table' => 'users', 'softDelete' => false, 'title' => 'x', 'password' => 'HASH']) extends Model {
            protected string $table = 'notes';
            public ?string $password = null;
            public ?string $title = null;
            public static function getSchema(): array
            {
                return ['id' => ['type' => 'int', 'primaryKey' => true], 'title' => ['type' => 'string'], 'password' => ['type' => 'string']];
            }
        };
        assert_eq('notes', (new ReflectionProperty($model, 'table'))->getValue($model));
        assert_eq('x', $model->title);
        assert_true(!str_contains((string) json_encode($model), 'HASH'));
        assert_eq('HASH', $model->toArray()['password'], 'save() still sees it');
    },

    'Arrays where text is expected never break validation, CSRF, _method or TableQuery' => function (): void {
        $state = [$_SESSION ?? [], $_POST, $_COOKIE, $_SERVER['REQUEST_METHOD'] ?? null];
        try {
            $errors = Validate::check(['n' => ['x'], 'e' => ['x']], ['n' => 'required|min_length:2|max_length:5|alpha', 'e' => 'email|url|numeric|in:a,b|date']);
            assert_true($errors !== []);
            assert_eq([], Validate::check(['n' => 'Muñoz'], ['n' => 'alpha']));

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['_method' => ['x'], '_csrf' => ['x']];
            assert_eq('POST', Request::getMethod());
            $_SESSION = ['_csrf_token' => str_repeat('a', 64)];
            $_COOKIE[Session::cookieName()] = 'x';
            assert_true(Security::validateCsrfToken() === false);

            TableQuery::fromRequest(
                ['searchable' => ['a'], 'filters' => ['s' => 's']],
                ['q' => ['x'], 'sort' => ['x'], 'dir' => ['x'], 's' => ['z'], 'page' => ['1'], 'per_page' => ['3']]
            );
        } finally {
            [$_SESSION, $_POST, $_COOKIE] = $state;
            $_SERVER['REQUEST_METHOD'] = $state[3] ?? 'GET';
        }
    },

    'Private segments, secrets and local files stay private' => function (): void {
        assert_true(!Dispatcher::isPublicSegment('admin\\users'));
        assert_true(!Dispatcher::isPublicSegment('_x') && Dispatcher::isPublicSegment('users'));

        $env = (string) tempnam(sys_get_temp_dir(), 'lila');
        file_put_contents($env, "APP_NAME=x\nSTRIPE_SECRET=secreto-stripe\nMP_ACCESS_TOKEN=secreto-token\nFOO_PASSWORD=secreto-clave\nMY_PRIVATE_KEY=secreto-llave\nDATABASE_URL=mysql://u:p@h/d\nUI_THEME=shadcn\n");
        $safe = Desktop::buildSafeSecrets($env);
        unlink($env);
        foreach (['secreto-', 'u:p@h'] as $secret) {
            assert_true(!str_contains($safe, $secret), $secret);
        }
        assert_contains('UI_THEME', $safe);

        $session = $_SESSION ?? [];
        Session::flashInput([], ['email' => 'a', 'new_password' => 'zz', 'totp' => '123456', 'card_number' => '4111', 'nested' => ['current_password' => 'q']]);
        $old = (string) json_encode($_SESSION['_old'] ?? []);
        $_SESSION = $session;
        assert_contains('"email":"a"', $old);
        foreach (['zz', '123456', '4111', '"q"'] as $secret) {
            assert_true(!str_contains($old, $secret), $secret);
        }

        $file = Http::get('file:///' . str_replace('\\', '/', __FILE__));
        assert_eq('', $file['body'], 'only http and https');
    },

    'A TOTP code works once' => function (): void {
        $secret = Otp::generateSecret();
        $code = Otp::code($secret);
        assert_true(Otp::verifyOnce($secret, $code));
        assert_true(!Otp::verifyOnce($secret, $code), 'replayed code');
    },

    '.env values are cast only when nothing is lost, and SQL defaults are quoted' => function (): void {
        $cast = new ReflectionMethod(Config::class, 'castValue');
        foreach (['1e5', '123.450', '12345678901234567890', '1.0', '+5', '.5'] as $value) {
            assert_eq($value, (string) $cast->invoke(null, $value));
        }
        assert_eq(8000, $cast->invoke(null, '8000'));
        assert_eq(true, $cast->invoke(null, 'true'));

        $db = new Database(dbFile: ':memory:');
        $db->createTable('quotes', ['id' => ['type' => 'int', 'primaryKey' => true, 'autoIncrement' => true], 'title' => ['type' => 'string', 'default' => "it's"], 'n' => ['type' => 'int']]);
        $db->getConnection()->exec('INSERT INTO quotes (n) VALUES (1)');
        assert_eq("it's", $db->getConnection()->query('SELECT title FROM quotes')->fetchColumn());
    },

    'Login: an account is protected from many IPs, and its owner is not locked out' => function (): void {
        $prev = [$_SERVER['REMOTE_ADDR'] ?? null, $_SESSION ?? null, Config::$CACHE_DRIVER];
        Config::$CACHE_DRIVER = 'memory';
        $table = 'sec_accounts';
        $db = new Database();
        $db->createTable($table, ['id' => ['type' => 'int', 'primaryKey' => true, 'autoIncrement' => true], 'email' => ['type' => 'string'], 'password' => ['type' => 'string'], 'deleted_at' => ['type' => 'datetime']]);
        $email = 'dueno' . bin2hex(random_bytes(4)) . '@test.dev';
        Database::insert($table, ['email' => $email, 'password' => password_hash('correcta-1', PASSWORD_BCRYPT, ['cost' => 4])]);
        $try = static function (string $ip, string $password) use ($email, $table): string {
            $_SERVER['REMOTE_ADDR'] = $ip;
            try {
                return Auth::attempt($email, $password, $table) ? 'ok' : 'no';
            } catch (\Core\HttpException $e) {
                return (string) $e->getCode();
            }
        };
        try {
            assert_eq('ok', $try('10.1.1.1', 'correcta-1'));
            $answers = [];
            for ($i = 1; $i <= 25; $i++) {
                $answers[] = $try("10.2.0.{$i}", 'adivinanza');
            }
            assert_eq(20, count(array_keys($answers, 'no', true)), 'twenty tries from different addresses');
            assert_eq('429', $answers[20]);
            assert_eq('429', $try('10.2.0.99', 'correcta-1'), 'locked, even with the right password');
            assert_eq('ok', $try('10.1.1.1', 'correcta-1'), 'the usual address of the owner still works');
            for ($i = 0; $i < 5; $i++) {
                $try('10.1.1.1', 'mal');
            }
            assert_eq('429', $try('10.1.1.1', 'mal'), 'five per address');
        } finally {
            Auth::logout();
            Database::delete($table, 'email = ?', [$email]);
            $db->getConnection()->exec("DROP TABLE {$table}");
            [$_SERVER['REMOTE_ADDR'], $_SESSION, Config::$CACHE_DRIVER] = [$prev[0] ?? '127.0.0.1', $prev[1] ?? [], $prev[2]];
        }
    },

    'Changing the password closes the other sessions' => function (): void {
        $prev = [$_SESSION ?? null, $_COOKIE];
        $table = 'sec_accounts';
        $db = new Database();
        $db->createTable($table, ['id' => ['type' => 'int', 'primaryKey' => true, 'autoIncrement' => true], 'name' => ['type' => 'string'], 'password' => ['type' => 'string']]);
        try {
            $id = Database::insert($table, ['name' => 'Ana', 'password' => 'hash-viejo']);
            $row = Database::fetch("SELECT * FROM {$table} WHERE id = ?", [$id]);
            $_COOKIE[Session::cookieName()] = 'x';
            $recheck = static function (): ?array {
                Session::set('_auth_checked', 0);
                Auth::reset();
                return Auth::user();
            };
            Auth::login($row, $table);
            assert_true(!str_contains((string) json_encode($_SESSION), 'hash-viejo'), 'the hash is not in the session');
            assert_eq('Ana', $recheck()['name'] ?? null);
            Database::update($table, ['password' => 'hash-nuevo'], 'id = ?', [$id]);
            $other = $_SESSION;
            Auth::refresh(['password' => 'hash-nuevo']);
            assert_eq('Ana', $recheck()['name'] ?? null, 'the session that changed it stays open');
            $_SESSION = $other;
            assert_eq(null, $recheck(), 'any other one closes');
        } finally {
            $db->getConnection()->exec("DROP TABLE {$table}");
            Auth::reset();
            [$_SESSION, $_COOKIE] = [$prev[0] ?? [], $prev[1]];
        }
    },

    'Origins and webhook signatures' => function (): void {
        $prev = [Config::$APP_URL, Config::$CORS_ALLOWED_ORIGINS];
        [Config::$APP_URL, Config::$CORS_ALLOWED_ORIGINS] = ['https://app.test', 'https://panel.test'];
        try {
            foreach (['https://app.test' => true, 'https://app.test:443/x' => true, 'http://127.0.0.1:8000' => true, 'https://panel.test' => true, 'https://otro.test' => true,
                'https://app.test.evil.com' => false, 'https://evil.com' => false, 'null' => false, 'http://127.0.0.1:9000' => false, 'https://app.test@evil.com' => false] as $origin => $ok) {
                assert_eq($ok, Security::originAllowed($origin, '127.0.0.1:8000', ['https://otro.test']), $origin);
            }
        } finally {
            [Config::$APP_URL, Config::$CORS_ALLOWED_ORIGINS] = $prev;
        }

        $body = '{"id":7}';
        $signature = Security::signWebhook($body, 'clave');
        assert_true(Security::verifyWebhook('clave', $signature, $body));
        assert_true(!Security::verifyWebhook('clave', $signature, $body . ' '), 'changed body');
        assert_true(!Security::verifyWebhook('otra', $signature, $body));
        assert_true(!Security::verifyWebhook('', $signature, $body), 'no secret, no access');
        $old = time() - 400;
        assert_true(!Security::verifyWebhook('clave', "t={$old},v1=" . hash_hmac('sha256', "{$old}.{$body}", 'clave'), $body), 'too old');
        assert_true(Security::verifyWebhook('clave', 'sha256=' . hash_hmac('sha256', $body, 'clave'), $body), 'GitHub');
        assert_true(!Security::verifyWebhook('clave', 'sha256=', $body));
    },

    'A visit without a session writes nothing and its CSRF token belongs to that visitor' => function (): void {
        $prev = [$_SESSION ?? [], $_COOKIE, $_POST, Config::$APP_KEY];
        $name = Session::cookieName() . '_v';
        try {
            [$_SESSION, $_COOKIE, $_POST, Config::$APP_KEY] = [[], [], [], str_repeat('k', 32)];
            $token = Security::getCsrfToken();
            assert_eq([], $_SESSION, 'the session is not opened');
            assert_eq($token, Security::getCsrfToken(), 'same token in the same request');
            assert_true(Security::validateCsrfToken($token) && Security::requestNeedsCsrf());
            assert_true(!Security::validateCsrfToken($_COOKIE[$name]), 'the cookie is not the token');

            $mine = $_COOKIE;
            foreach ([[], [$name => str_repeat('a', 32)], [$name => ['x']], [$name => $token]] as $cookies) {
                $_COOKIE = $cookies;
                assert_true(!Security::validateCsrfToken($token), (string) json_encode($cookies));
            }

            // A session opened later keeps the token; one that has its own ignores the cookie.
            [$_COOKIE, $_SESSION] = [$mine, ['_flash' => []]];
            assert_eq($token, Security::getCsrfToken());
            $_SESSION = ['_csrf_token' => str_repeat('b', 64)];
            assert_true(!Security::validateCsrfToken($token) && Security::validateCsrfToken(str_repeat('b', 64)));

            // Without APP_KEY nothing can be signed: back to the session.
            [$_COOKIE, $_SESSION, Config::$APP_KEY] = [[], [], ''];
            assert_eq(Security::getCsrfToken(), $_SESSION['_csrf_token'] ?? null);
            assert_eq([], $_COOKIE);
        } finally {
            [$_SESSION, $_COOKIE, $_POST, Config::$APP_KEY] = $prev;
        }
    },

    'Expired session files are deleted, the active ones and other files are kept' => function (): void {
        $dir = Config::storage('sessions');
        @mkdir($dir, 0770, true);
        $files = array_map(static fn (string $name): string => "{$dir}/{$name}", ['sess_testvieja', 'sess_testactiva', 'otro-test.txt']);
        try {
            foreach ($files as $i => $file) {
                file_put_contents($file, 'x');
                touch($file, $i === 1 ? time() : time() - 400 * 86400);
            }
            assert_true(Session::prune() >= 1);
            clearstatcache();
            assert_eq([false, true, true], array_map('is_file', $files));
        } finally {
            array_map(static fn (string $file): bool => is_file($file) && unlink($file), $files);
        }
    },
];
