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
        file_put_contents($env, "APP_NAME=x\nSTRIPE_SECRET=sk1\nMP_ACCESS_TOKEN=tk1\nFOO_PASSWORD=pw1\nMY_PRIVATE_KEY=k1\nDATABASE_URL=mysql://u:p@h/d\nUI_THEME=shadcn\n");
        $safe = Desktop::buildSafeSecrets($env);
        unlink($env);
        foreach (['sk1', 'tk1', 'pw1', 'k1', 'u:p@h'] as $secret) {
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
];
