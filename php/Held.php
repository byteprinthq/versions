<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** Another extension is in the middle of something of which our change is only a part: until it is done, nobody else changes the software. */
final class Held
{
    /** On whose behalf we are being asked right now. */
    private static ?string $asks = null;

    public static function take(Server $server, string $by, int $minutes): void
    {
        Cache::put(self::key($server), $by, max(1, $minutes) * 60);
    }

    public static function free(Server $server, string $by): void
    {
        if (Cache::get(self::key($server)) === $by) {
            Cache::forget(self::key($server));
        }
    }

    public static function stops(Server $server): bool
    {
        $by = Cache::get(self::key($server));

        return $by !== null && $by !== self::$asks;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function as(string $by, callable $do): mixed
    {
        $before = self::$asks;
        self::$asks = $by;
        try {
            return $do();
        } finally {
            self::$asks = $before;
        }
    }

    private static function key(Server $server): string
    {
        return "versions:held:$server->id";
    }
}
