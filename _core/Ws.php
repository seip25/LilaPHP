<?php

declare(strict_types=1);

namespace Core;

/**
 * WebSockets (optional): a process of its own, `php cli.php ws:serve`, that needs `composer require workerman/workerman`.
 *
 * It listens on 127.0.0.1:WS_PORT (8001) and Nginx publishes it at `/ws`. The app talks to it with Ws::publish() through
 * a second local port (WS_PORT + 1) with messages signed with APP_KEY, so it needs no Redis and no other app of the same
 * server can write to your visitors.
 *
 * Rooms are closed by default. Anybody joins the ones that start with `public.`; for the others the page asks
 * Ws::token(['pedidos.7']) and sends it in the first message. `app/sockets/Handler.php` can decide otherwise.
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#websockets
 */
class Ws
{
    private const MAX_BYTES = 65536;
    private const MAX_ROOMS = 50;
    private const MAX_MESSAGES = 60; // per connection in 10 seconds
    private const IDLE_SECONDS = 120;

    /**
     * Port of the WebSocket server: WS_PORT or 8001. The next one receives the messages of the app.
     *
     * @return int
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function port(): int
    {
        return (int) Config::get('WS_PORT', 8001) ?: 8001;
    }

    /**
     * Address for `new WebSocket()` in the browser: `wss://yoursite.com/ws` in production (Nginx) and the local port
     * in development.
     *
     * @return string
     *
     * @example
     * ```php
     * <div id="chat" data-url="<?= e(Ws::url()) ?>"></div>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function url(): string
    {
        $host = (string) preg_replace('/[^a-z0-9.:\[\]-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        if (Config::isDev()) {
            return 'ws://127.0.0.1:' . self::port();
        }
        return (Request::isSecure() ? 'wss://' : 'ws://') . $host . '/ws';
    }

    /**
     * Sends an event to the browsers connected to a room (or to everybody).
     *
     * @param string $event Name of the event.
     * @param mixed $data Data of the event; must be convertible to JSON.
     * @param string|null $room Room that receives it. null = every connection.
     * @return bool false when the WebSocket server is not running.
     *
     * @example
     * ```php
     * Ws::publish('pedido.listo', ['id' => 7], 'pedidos.7');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function publish(string $event, mixed $data = [], ?string $room = null): bool
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . (self::port() + 1), $code, $error, 0.5);
        if ($socket === false) {
            Logger::warning("Ws::publish: the WebSocket server is not running ({$error}).");
            return false;
        }
        stream_set_timeout($socket, 1);
        $line = Security::signToken(['ws' => 'publish', 'event' => $event, 'data' => $data, 'room' => $room], 30) . "\n";
        for ($sent = 0; $sent < strlen($line); $sent += $wrote) {
            $wrote = @fwrite($socket, substr($line, $sent));
            if ($wrote === false || $wrote === 0) {
                fclose($socket);
                return false;
            }
        }
        $ok = trim((string) fgets($socket)) === 'ok';
        fclose($socket);
        return $ok;
    }

    /**
     * Pass for the browser: who the visitor is and which rooms they may join.
     *
     * @param array<int, string> $rooms Rooms, with `*` at the end for a whole family (`pedidos.*`).
     * @param int $ttl Seconds to use it. It is only checked when connecting.
     * @return string
     *
     * @example
     * ```php
     * <div id="avisos" data-ws-token="<?= e(Ws::token(['usuario.' . Auth::id()])) ?>"></div>
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function token(array $rooms = [], int $ttl = 300): string
    {
        return Security::signToken(['ws' => 'client', 'uid' => Auth::id(), 'rooms' => array_values($rooms)], $ttl);
    }

    /**
     * True when a connection may use a room: it starts with `public.` or the token of the connection includes it.
     *
     * @param object $connection Connection of the visitor.
     * @param string $room Name of the room.
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function allows(object $connection, string $room): bool
    {
        if (str_starts_with($room, 'public.')) {
            return true;
        }
        foreach ((array) ($connection->allowedRooms ?? []) as $allowed) {
            $allowed = (string) $allowed;
            if ($allowed === $room || (str_ends_with($allowed, '*') && str_starts_with($room, substr($allowed, 0, -1)))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs the server. Does not return until it stops.
     *
     * @param int|null $port Port. Default: WS_PORT.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function serve(?int $port = null): void
    {
        if (!class_exists(\Workerman\Worker::class)) {
            echo "\n [ERROR] Workerman is not installed. Run: composer require workerman/workerman\n\n";
            return;
        }
        if (!extension_loaded('pcntl') && DIRECTORY_SEPARATOR !== '\\') {
            echo "\n [ERROR] The PHP `pcntl` extension is not enabled. It comes with the PHP CLI packages of Debian/Ubuntu (`php-cli`).\n\n";
            return;
        }
        Security::key(); // without APP_KEY nothing can be signed: say it now

        $port ??= self::port();
        $host = (string) Config::get('WS_HOST', '127.0.0.1') ?: '127.0.0.1';
        \Workerman\Connection\TcpConnection::$defaultMaxPackageSize = self::MAX_BYTES;

        // Its pid and log go with the rest of the writable files: several apps can run their own server.
        @mkdir(Config::storage('logs'), 0775, true);
        \Workerman\Worker::$pidFile = Config::storage('ws.pid');
        \Workerman\Worker::$logFile = Config::storage('logs/ws.log');
        if (property_exists(\Workerman\Worker::class, 'statusFile')) {
            \Workerman\Worker::$statusFile = Config::storage('ws.status');
        }

        $worker = new \Workerman\Worker("websocket://{$host}:{$port}");
        $worker->count = 1; // rooms live in the memory of this process
        $worker->name = Config::projectKey() . '-ws';

        $worker->onConnect = static function (object $connection): void {
            $connection->rooms = [];
            $connection->allowedRooms = [];
            $connection->user = null;
            $connection->seen = time();
            $connection->window = [0, 0];
            $connection->onWebSocketConnect = static function (object $connection, mixed $request = null): void {
                $header = static fn (string $name): string => is_object($request) && method_exists($request, 'header')
                    ? (string) $request->header($name, '')
                    : (string) ($_SERVER['HTTP_' . strtoupper($name)] ?? '');
                // Browsers let any page open a WebSocket to any site: only accept the ones of this app.
                $origin = $header('origin');
                if (Config::isDev() && in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
                    return; // `dev` serves the pages from another port
                }
                if ($origin !== '' && !Security::originAllowed($origin, $header('host'), explode(',', (string) Config::get('WS_ORIGINS', '')))) {
                    $connection->close();
                }
            };
            self::hook('onConnect', $connection);
        };

        $worker->onMessage = static function (object $connection, mixed $data) use ($worker): void {
            self::receive($worker, $connection, (string) $data);
        };

        $worker->onClose = static function (object $connection): void {
            self::hook('onClose', $connection);
            $connection->rooms = [];
        };

        $worker->onWorkerStart = static function (object $worker) use ($port): void {
            $inner = new \Workerman\Worker('text://127.0.0.1:' . ($port + 1));
            $inner->onMessage = static function (object $connection, mixed $line) use ($worker): void {
                $message = Security::verifyToken(trim((string) $line));
                if ($message === null || ($message['ws'] ?? '') !== 'publish') {
                    $connection->close('no');
                    return;
                }
                self::broadcastToConnections($worker, (string) $message['event'], $message['data'] ?? [], $message['room'] ?? null);
                $connection->close('ok');
            };
            $inner->listen();

            \Workerman\Timer::add(30, static function () use ($worker): void {
                foreach ($worker->connections as $connection) {
                    if (time() - ($connection->seen ?? 0) > self::IDLE_SECONDS) {
                        $connection->close();
                    }
                }
            });
        };

        $action = array_values(array_intersect(['stop', 'restart', 'reload', 'status', 'connections'], $_SERVER['argv'] ?? []))[0] ?? 'start';
        $argv = [$_SERVER['argv'][0] ?? 'cli.php', $action];
        if (array_intersect(['-d', '--daemon'], $_SERVER['argv'] ?? []) !== []) {
            $argv[] = '-d';
        }
        $GLOBALS['argv'] = $_SERVER['argv'] = $argv;
        $_SERVER['argc'] = count($argv);

        \Workerman\Worker::runAll();
    }

    /** Handles one message of a visitor: auth, ping, join, leave, emit or an event for Handler::onEvent(). */
    private static function receive(object $worker, object $connection, string $data): void
    {
        $connection->seen = time();
        $window = intdiv(time(), 10);
        $connection->window = [$window, $connection->window[0] === $window ? $connection->window[1] + 1 : 1];
        if ($connection->window[1] > self::MAX_MESSAGES) {
            $connection->close();
            return;
        }

        $message = json_decode($data, true);
        if (!is_array($message)) {
            return;
        }
        $action = is_string($message['action'] ?? null) ? $message['action'] : (is_string($message['event'] ?? null) ? $message['event'] : '');
        $room = is_string($message['room'] ?? null) && $message['room'] !== '' ? substr($message['room'], 0, 120) : null;
        $payload = is_array($message['data'] ?? null) ? $message['data'] : [];
        $reply = static fn (array $answer) => $connection->send((string) json_encode($answer, JSON_UNESCAPED_UNICODE));

        if ($action === 'ping' || $action === 'heartbeat') {
            $reply(['event' => 'pong', 'timestamp' => time()]);
            return;
        }

        if ($action === 'auth') {
            $token = is_string($message['token'] ?? null) ? Security::verifyToken($message['token']) : null;
            if ($token === null || ($token['ws'] ?? '') !== 'client') {
                $reply(['event' => 'error', 'message' => 'invalid_token']);
                return;
            }
            $connection->user = $token['uid'] ?? null;
            $connection->allowedRooms = (array) ($token['rooms'] ?? []);
            $reply(['event' => 'authenticated', 'user' => $connection->user]);
            return;
        }

        if ($action === 'join' && $room !== null) {
            $allowed = self::hook('onJoin', $connection, $room, $payload) ?? self::allows($connection, $room);
            if ($allowed !== true || count($connection->rooms) >= self::MAX_ROOMS) {
                $reply(['event' => 'error', 'message' => 'room_denied', 'room' => $room]);
                return;
            }
            $connection->rooms[$room] = true;
            $reply(['event' => 'joined_room', 'room' => $room, 'socket_id' => $connection->socket_id ?? $connection->id]);
            return;
        }

        if ($action === 'leave' && $room !== null) {
            unset($connection->rooms[$room]);
            $reply(['event' => 'left_room', 'room' => $room]);
            return;
        }

        if (in_array($action, ['emit', 'broadcast', 'broadcastAll'], true)) {
            // Only to rooms the visitor is in: nobody writes to a room they could not join, nor to everybody.
            if ($room === null || !isset($connection->rooms[$room])) {
                $reply(['event' => 'error', 'message' => 'room_denied', 'room' => $room]);
                return;
            }
            $event = is_string($message['event'] ?? null) ? substr($message['event'], 0, 120) : 'message';
            if (self::hook('onMessage', $connection, $event, $payload, $room, $worker) === false) {
                return;
            }
            self::broadcastToConnections($worker, $event, $payload, $room, $action === 'broadcastAll' ? null : $connection->id);
            return;
        }

        self::hook('onEvent', $connection, $action, $payload, $room, $worker);
    }

    /** Calls a method of app/sockets/Handler.php; null when it does not exist. An error there never stops the server. */
    private static function hook(string $method, mixed ...$args): mixed
    {
        if (!class_exists(\Sockets\Handler::class) || !method_exists(\Sockets\Handler::class, $method)) {
            return null;
        }
        try {
            return \Sockets\Handler::$method(...$args);
        } catch (\Throwable $e) {
            Logger::error("Sockets\\Handler::{$method}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Sends an event to the connections of this process.
     *
     * @param object $worker Worker that holds the connections.
     * @param string $event Name of the event.
     * @param mixed $data Data of the event.
     * @param string|null $room Room that receives it. null = everybody.
     * @param string|int|null $excludeSocketId Connection that does not receive it.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#websockets
     */
    public static function broadcastToConnections(object $worker, string $event, mixed $data, ?string $room = null, string|int|null $excludeSocketId = null): void
    {
        $json = (string) json_encode([
            'event' => $event,
            'data' => $data,
            'room' => $room,
            'timestamp' => microtime(true),
        ], JSON_UNESCAPED_UNICODE);

        foreach ($worker->connections as $connection) {
            if ($excludeSocketId !== null && (string) $connection->id === (string) $excludeSocketId) {
                continue;
            }
            if ($room !== null && $room !== '' && !isset($connection->rooms[$room])) {
                continue;
            }
            $connection->send($json);
        }
    }
}
