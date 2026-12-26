<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** Worlds that changes have put aside. Nothing takes them away by itself: a world in them may be the only one of its kind. A person can. */
final readonly class Kept
{
    private ServerFiles $files;

    private ?string $world;

    public function __construct(private Server $server)
    {
        $this->files = new ServerFiles($server);
        $this->world = World::name($this->files);
    }

    /** @return list<array{name: string, why: 'before'|'after', size: int|null, needed: bool}> needed: the way back brings it */
    public function all(): array
    {
        $names = array_values(array_filter(array_map(strval(...), array_keys($this->files->in('/'))), fn (string $name): bool => $this->why($name) !== null));
        usort($names, fn (string $a, string $b): int => $this->number($b) <=> $this->number($a) ?: strcmp($a, $b));
        $last = Change::undoable($this->server);
        $until = microtime(true) + 15;

        return array_map(fn (string $name): array => [
            'name' => $name, 'why' => $this->why($name), 'size' => $this->size($name, $until), 'needed' => $last !== null && $this->number($name) === $last->id && $this->why($name) === 'before',
        ], $names);
    }

    public function delete(string $name): void
    {
        throw_if($this->why($name) === null || ! $this->files->has($name), Refused::class, 'gone');
        throw_if($this->server->status !== null || Change::runningOn($this->server) !== null || Held::stops($this->server), Refused::class, 'busy');
        $this->files->remove($name);
    }

    /** Only names that a change gives to a world of this server. */
    private function why(string $name): ?string
    {
        $known = $this->world !== null && preg_match('/^'.preg_quote($this->world, '/').'(?:_nether|_the_end)?_(before|after)_\d{1,12}$/D', $name, $found) === 1;

        return $known ? $found[1] : null;
    }

    private function number(string $name): int
    {
        return (int) substr($name, strrpos($name, '_') + 1);
    }

    /** Nothing writes into them, so what was counted once stays right. */
    private function size(string $name, float $until): ?int
    {
        $key = "versions:kept:{$this->server->id}:$name";
        $size = Cache::get($key);
        if (! is_int($size) && microtime(true) < $until) {
            $size = World::size($this->server, $name);
            $size === null || Cache::put($key, $size, 86400 * 7);
        }

        return $size;
    }
}
