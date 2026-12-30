<?php

declare(strict_types=1);

namespace Sockets;

use Core\Ws;

/**
 * Rules of your WebSocket rooms (`php cli.php ws:serve`). Delete the methods you do not need.
 *
 * `$connection->user` is the id of the user when the page sent a token made with Ws::token().
 */
class Handler
{
    /**
     * A visitor asks to join a room.
     *
     * @return bool true to let them in.
     */
    public static function onJoin(object $connection, string $room, array $payload = []): bool
    {
        return Ws::allows($connection, $room); // `public.*`, or the rooms of the token
    }

    /**
     * A visitor writes to a room they are in. Save it here if you need to.
     *
     * @return bool true to send it to the rest of the room; false to block it.
     */
    public static function onMessage(object $connection, string $event, array $payload, ?string $room, object $worker): bool
    {
        return true;
    }
}
