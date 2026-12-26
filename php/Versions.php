<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Number;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * What other extensions may ask of Versions, with plain values in and out. The rights of the person are checked here, each time, so whoever calls
 * cannot do more than that person could on our own page. Copy share/Versioned.php into your extension and use that: it also works without Versions.
 *
 * The names and the meaning of what is here stay as they are; new keys may be added.
 */
final class Versions
{
    /** Grows when something is added that a caller may want to rely on. */
    public const int CONTRACT = 1;

    /**
     * What a change would mean. Nothing is touched.
     *
     * want: software (Software::ids()), version, build (that one or, if its makers no longer have it, a newer one; null: the one they recommend),
     *       world (along: the world as it is now is kept under another name and a copy goes on; fresh: it is kept and a new one begins;
     *       as_is: it is only touched where the software makes that necessary)
     *
     * stops: why it cannot be done, [code, sentence]. rights: what the person lacks, [right, words]. worlds: older means that the world is of a newer
     * game than this version can open; begin() then only takes it with a new world. held: the game version of the world. egg: the server gets this one.
     * apart: folders of the Nether and the End that do not come along. space: what the copy of the world needs, in bytes.
     *
     * @param  array{software: string, version: string, build?: string|null, world?: 'along'|'fresh'|'as_is'|null}  $want
     * @return array{stops: list<array{code: string, text: string}>, rights: list<array{right: string, text: string}>, to?: array{software: string, name: string, version: string, build: string}, now?: array<string, mixed>, java?: array<string, mixed>, egg?: array{name: string, needed: bool, move: bool}|null, reinstall?: bool, size?: int|null, world?: string|null, worlds?: string, held?: string|null, apart?: list<string>, space?: array<string, mixed>|null, backup?: array{possible: bool, why: string|null}, running?: bool}
     */
    public static function plan(Server $server, User $user, array $want, string $by): array
    {
        return self::told($user, $server, $by, function () use ($server, $user, $want): array {
            [$software, $build] = self::wanted($server, $want);
            $plan = app(Plan::class)->change($server, $user, $software, $want['version'], $build, wish: self::world($want));

            return self::shown($plan);
        });
    }

    /**
     * Starts it and answers with its number. The server should be off already: then it stays off afterwards, and starting it is up to the caller.
     *
     * @param  array{software: string, version: string, build?: string|null, world?: 'along'|'fresh'|'as_is'|null}  $want
     *
     * @throws Refused the message is a code of stops
     * @throws SourceDown
     * @throws HttpException 403
     */
    public static function begin(Server $server, User $user, array $want, string $by): int
    {
        self::may($user, $server);

        return Held::as($by, function () use ($server, $user, $want): int {
            [$software, $build] = self::wanted($server, $want);

            return app(Begin::class)->change($server, $user, $software->id, $want['version'], $build, ['world' => self::world($want)])->id;
        });
    }

    /** What going back from that change would mean, in the words of plan(). It has to be the last one of this server. */
    public static function planBack(Server $server, User $user, int $change, string $by): array
    {
        return self::told($user, $server, $by, fn (): array => self::shown(app(Plan::class)->back($server, $user, self::last($server, $change), 'fresh')));
    }

    /**
     * Takes a change back: software, egg, image, start command and variables, and the world it kept. Without a kept world, one that is too new
     * for the older software is put aside, never opened by it.
     *
     * @throws Refused
     * @throws HttpException 403
     */
    public static function back(Server $server, User $user, int $change, string $by): int
    {
        self::may($user, $server);

        return Held::as($by, fn (): int => app(Begin::class)->back($server, $user, self::last($server, $change), ['world' => 'fresh'])->id);
    }

    /**
     * How far a change is. status: running, done, failed (everything is as before) or cancelled. note says why, reason says it in a sentence.
     *
     * @return array{id: int, kind: string, status: string, step: string, percent: int, note: string|null, reason: string|null, from: array<string, mixed>, to: array<string, mixed>}|null
     */
    public static function look(Server $server, int $change): ?array
    {
        $found = Change::query()->where('server_id', $server->id)->find($change);
        if ($found === null) {
            return null;
        }
        $key = "ext-versions::ui.failed.$found->note";
        $values = ['folder' => $found->folder(), 'name' => trim(($found->to['name'] ?? '').' '.($found->to['version'] ?? ''))];

        return array_intersect_key($found->shown(), array_flip(['id', 'kind', 'status', 'step', 'percent', 'note', 'from', 'to']))
            + ['reason' => $found->note !== null && trans()->has($key) ? (string) __($key, $values, request()->user()?->language) : null];
    }

    /** Asks a change to stop. False: it is too late, or it is over. */
    public static function cancel(Server $server, User $user, int $change): bool
    {
        self::may($user, $server);
        $found = Change::query()->where('server_id', $server->id)->where('status', 'running')->find($change);

        return $found !== null && $found->cancellable() && Change::query()->whereKey($found->id)->update(['cancel' => true]) === 1;
    }

    /** Can this change still be taken back? */
    public static function undoable(Server $server, int $change): bool
    {
        return Change::undoable($server)?->id === $change;
    }

    /**
     * Why there is no way to a software that needs an egg: none (no egg has its installer) or closed (an egg has it, but its page does not name the
     * software as one other servers may move for). Null: there is a way, or it needs none.
     *
     * @return 'none'|'closed'|null
     */
    public static function eggMissing(Server $server, string $software): ?string
    {
        $eggs = app(Eggs::class);
        $want = Software::find($software);
        if ($want === null || $eggs->fits($server->egg, $server->startup, $want) || $eggs->forSoftware($want, $server->egg) !== null) {
            return null;
        }

        return $eggs->some($want) ? 'closed' : 'none';
    }

    /** Nobody else changes the software of this server for so long, or until release(). */
    public static function hold(Server $server, string $by, int $minutes = 60): void
    {
        Held::take($server, $by, $minutes);
    }

    public static function release(Server $server, string $by): void
    {
        Held::free($server, $by);
    }

    private static function may(User $user, Server $server): void
    {
        abort_unless($user->can('ext.versions.change', $server) && Allowed::open($server), 403);
    }

    /** @return 'along'|'fresh'|null */
    private static function world(array $want): ?string
    {
        return ['along' => 'along', 'fresh' => 'fresh', 'as_is' => null][$want['world'] ?? 'along'];
    }

    private static function last(Server $server, int $change): Change
    {
        $last = Change::undoable($server);

        return $last?->id === $change ? $last : throw new Refused('nothing');
    }

    /** @return array{Software, string} */
    private static function wanted(Server $server, array $want): array
    {
        $software = Software::find($want['software']) ?? throw new Refused('gone');
        app(Begin::class)->offered($server, $software->id, $want['version']);

        return [$software, app(Sources::class)->fitting($software->id, $want['version'], $want['build'] ?? null)];
    }

    /** A refusal is an answer here, in the same place as everything else that stands in the way. */
    private static function told(User $user, Server $server, string $by, callable $ask): array
    {
        try {
            if (! $user->can('ext.versions.change', $server) || ! Allowed::open($server)) {
                return ['stops' => [], 'rights' => [['right' => 'ext.versions.change', 'text' => self::words('rights.versions_change')]]];
            }

            return Held::as($by, $ask);
        } catch (Refused $problem) {
            return ['stops' => [self::stop($problem->getMessage())], 'rights' => []];
        } catch (SourceDown) {
            return ['stops' => [self::stop('down')], 'rights' => []];
        }
    }

    /** @param array<string, mixed> $plan */
    private static function shown(array $plan): array
    {
        $size = fn (?int $bytes): string => $bytes === null ? '?' : Number::fileSize($bytes, 1);
        $values = ['java' => $plan['java']['needs'] ?? '', 'size' => $size($plan['size'] ?? null), 'need' => $size($plan['space']['need'] ?? null), 'free' => $size($plan['space']['free'] ?? null)];
        $keep = ['to', 'now', 'java', 'reinstall', 'size', 'world', 'worlds', 'held', 'apart', 'space', 'backup', 'running'];

        return [
            'stops' => array_map(fn (string $code): array => self::stop($code, $values), $plan['stops']),
            'rights' => array_map(fn (string $right): array => ['right' => $right, 'text' => self::words('rights.'.strtr($right, '.-', '__'))], $plan['rights']),
            'egg' => ($plan['egg'] ?? null) === null ? null : array_diff_key($plan['egg'], ['id' => 0]),
        ] + array_intersect_key($plan, array_flip($keep));
    }

    /** @return array{code: string, text: string} */
    private static function stop(string $code, array $values = []): array
    {
        return ['code' => $code, 'text' => self::words("stops.$code", $values)];
    }

    private static function words(string $key, array $values = []): string
    {
        return (string) __("ext-versions::ui.$key", $values, request()->user()?->language);
    }
}
