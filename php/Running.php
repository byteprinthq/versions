<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Throwable;

/** What runs on a server now, read from its files and not from what somebody once typed. */
final class Running
{
    /** Forge and NeoForge start from a list of arguments instead of a jar. */
    public const string ARGUMENTS = 'unix_args.txt';

    private const int LARGEST = 400_000_000;

    public function __construct(private readonly Eggs $eggs) {}

    /**
     * What runs, as far as it is known. Null: the jar has to be read first, and the queue is doing that. No page ever waits for a jar.
     *
     * @return array{state: 'known'|'unknown'|'none', software: string|null, name: string|null, version: string|null, build: string|null, jar: string|null, sha: string|null}|null
     */
    public function known(Server $server): ?array
    {
        [$answer, $key, $root] = $this->look($server);
        if ($answer !== null) {
            return $answer;
        }
        $found = Cache::get($key);
        if ($found === null) {
            throw_if(Cache::has("$key:failed"), Refused::class, 'unread');
            if (Cache::add("$key:asked", true, Work::LONGEST + 60)) {
                ReadJar::dispatch($server->id);
            }

            return null;
        }
        if ($found['build'] === null) {
            $found['build'] = $this->build($server, $found, isset($root['version_history.json']) ? new ServerFiles($server) : null);
        }

        return ['state' => $found['name'] === null ? 'unknown' : 'known', 'jar' => $this->eggs->jar($server->startup, $server->egg, $server)] + $found;
    }

    /** Reads the jar, however long it takes, and keeps what it is until the file changes. */
    public function learn(Server $server): void
    {
        [$answer, $key] = $this->look($server);
        if ($answer !== null || Cache::has($key)) {
            return;
        }
        try {
            $jar = (string) $this->eggs->jar($server->startup, $server->egg, $server);
            Cache::put($key, (new ServerFiles($server))->borrow($jar, self::read(...)), 30 * 86400);
        } catch (Throwable $problem) {
            report($problem);
            Cache::put("$key:failed", true, 20);
        } finally {
            Cache::forget("$key:asked");
        }
    }

    /** @return array{0: array<string, mixed>|null, 1: string, 2: array<string, mixed>} the answer when no jar has to be read for it, the place of the jar's facts, the files */
    private function look(Server $server): array
    {
        $files = new ServerFiles($server);
        $root = $files->in('/');
        $jar = $this->eggs->jar($server->startup, $server->egg, $server);
        if (isset($root[self::ARGUMENTS]) && str_contains($server->startup, self::ARGUMENTS)) {
            // Many eggs make a link of it, and the node reads no links: then the folder of the loader says it.
            $found = $root[self::ARGUMENTS]['link'] ? self::loader($files) : self::arguments($files->text(self::ARGUMENTS));
            if ($found !== null) {
                return [['state' => 'known', 'jar' => null, 'sha' => null] + $found, '', $root];
            }
        }
        if ($jar === null || ! isset($root[$jar])) {
            return [['state' => 'none', 'jar' => $jar, 'sha' => null] + Jar::is(null), '', $root];
        }
        $facts = $root[$jar];
        if ($facts['size'] > self::LARGEST) {
            return [['state' => 'unknown', 'jar' => $jar, 'sha' => null] + Jar::is(null), '', $root];
        }

        return [null, 'versions:jar:'.hash('sha256', $server->uuid.$jar.$facts['size'].$facts['changed']), $root];
    }

    /** @return array{software: string|null, name: string|null, version: string|null, build: string|null, sha: string} */
    public static function read(string $path): array
    {
        return Jar::read($path) + ['sha' => hash_file('sha256', $path)];
    }

    /** The loader whose folder is the newest: an installer leaves the folders of earlier builds. @return array{software: string|null, name: string|null, version: string|null, build: string|null}|null */
    public static function loader(ServerFiles $files): ?array
    {
        $newest = null;
        foreach (['net/neoforged/neoforge', 'net/minecraftforge/forge', 'net/neoforged/forge'] as $folder) {
            foreach ($files->in("libraries/$folder") as $build => $facts) {
                $at = strtotime($facts['changed']) ?: 0;
                if (($newest === null || $at > $newest[0]) && ($found = self::arguments("$folder/$build/")) !== null) {
                    $newest = [$at, $found];
                }
            }
        }

        return $newest[1] ?? null;
    }

    /** @return array{software: string|null, name: string|null, version: string|null, build: string|null}|null */
    public static function arguments(string $text): ?array
    {
        if (preg_match('~net/neoforged/neoforge/([^/\s]+)/~', $text, $found)) {
            return Jar::is('neoforge', Sources::neoforgeGame($found[1]), $found[1]);
        }
        if (preg_match('~net/(?:minecraftforge|neoforged)/forge/((\d[\d.]*)-[^/\s]+)/~', $text, $found)) {
            return Jar::is('forge', $found[2], $found[1]);
        }

        return null;
    }

    /** The build is not written in the jar of Paper. We know it when we put the jar there, and Paper writes it down at its first start. */
    private function build(Server $server, array $found, ?ServerFiles $files): ?string
    {
        $ours = Change::query()->where('server_id', $server->id)->where('status', 'done')->latest('id')->limit(20)->get()
            ->first(fn (Change $change): bool => ($change->to['sha'] ?? null) === $found['sha']);
        if ($ours !== null) {
            return $ours->to['build'] ?? null;
        }
        if ($files === null || $found['version'] === null) {
            return null;
        }

        return self::history($files->text('version_history.json'), $found['version']);
    }

    /** "26.4.1-83-main@54df8c5 (MC: 26.4.1)" or, before 1.20.5, "git-Paper-196 (MC: 1.20.1)". */
    public static function history(string $text, string $version): ?string
    {
        $current = json_decode($text, true)['currentVersion'] ?? '';
        if (! is_string($current) || ! str_contains($current, "(MC: $version)")) {
            return null;
        }

        return preg_match('/^git-[A-Za-z]+-(\d+)\b/', $current, $part) || preg_match('/^'.preg_quote($version, '/').'-(\d+)\b/', $current, $part) ? $part[1] : null;
    }
}
