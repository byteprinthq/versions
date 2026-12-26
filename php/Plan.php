<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What a change would do to one server, worked out before anything is touched. The start uses the same plan the person saw. */
final class Plan
{
    public function __construct(
        private readonly Sources $sources,
        private readonly Eggs $eggs,
        private readonly Running $running,
        private readonly ReadsServerState $state,
    ) {}

    /**
     * @param  'along'|'fresh'|null  $wish  what somebody else than our own page wants for the world: along keeps it as it is now and gives the new
     *                                      software a copy, always; fresh puts it aside. Null: only what the software makes necessary.
     * @return array<string, mixed>
     */
    public function change(Server $server, User $user, Software $software, string $version, string $build, bool $moveEgg = true, ?string $wish = null): array
    {
        throw_unless(in_array($software->id, $this->eggs->allowed($server), true), Refused::class, 'gone');
        $facts = $this->sources->build($software->id, $version, $build);
        throw_if($facts['channel'] !== 'stable' && ! Allowed::limit($server, 'experimental', true), Refused::class, 'experimental');
        $now = $this->running->known($server) ?? throw new Refused('reading');
        $stops = [];

        $fits = $this->eggs->fits($server->egg, $server->startup, $software);
        $egg = $this->eggs->forSoftware($software, $server->egg);
        if (! $fits && $egg === null) {
            $stops[] = 'egg';
        }
        $offered = $egg;
        if ($fits && ! $moveEgg) {
            $egg = null;
        }
        $target = $egg ?? $server->egg;

        $java = $this->java($server, $target, $egg !== null, $software->id, $version);
        if ($java['state'] === 'missing') {
            $stops[] = 'java';
        }
        if ($software->way === 'egg' && $server->skip_scripts) {
            $stops[] = 'scripts';
        }

        // Installers fetch more than one file; nobody tells how much before.
        $size = $software->way === 'jar' ? $this->size($software->id, $version, $build) : null;
        $live = $this->live($server);
        if ($server->disk > 0 && $size !== null && $live['disk'] + $size > $server->disk * 1024 * 1024) {
            $stops[] = 'disk';
        }

        $variables = $user->can('startup.update', $server) || $egg !== null ? $this->eggs->versionVariables($target, $software, $version, $build) : [];
        $needs = ['file.create', 'file.update', 'file.delete'];
        if ($egg !== null || ($software->way === 'egg' && $variables !== [])) {
            $needs[] = 'startup.update';
        }
        if ($java['state'] === 'change' && $egg === null) {
            $needs[] = 'startup.docker-image';
        }
        if ($software->way === 'egg') {
            $needs[] = 'settings.reinstall';
        }

        $files = new ServerFiles($server);
        $seen = $software->kind === 'game' ? World::look($files, $now['software'] ?? null) : ['name' => null, 'layout' => null, 'join' => [], 'stale' => [], 'apart' => []];
        $world = World::action($seen, $software->id, $this->modern($version));
        $extras = World::extras($seen, $software->id);
        $apart = $extras['join'] ?? [] ? [] : $seen['apart'];
        if ($seen['name'] !== null && $wish !== null) {
            $world = $wish === 'fresh' ? 'fresh' : (in_array($world, ['carry', 'keep'], true) ? $world : 'keep');
        }
        $space = null;
        if (in_array($world, ['carry', 'keep'], true)) {
            $space = $this->space($server, $live, $seen['name'], $extras['join'] ?? []);
            if ($space['short'] && $wish === null && $seen['layout'] === null && ($extras['join'] ?? []) !== []) {
                // No room for the copy: the world itself can still be opened, only without these two.
                [$world, $space, $apart, $extras] = ['apart', null, array_column($extras['join'], 0), []];
            } else {
                $needs[] = 'file.archive';
                $space['short'] && $stops[] = 'space';
            }
        }

        $held = World::version($files, $seen['name']);
        $plan = $this->finish($server, $user, $now, $software, $version, $stops, $needs, $live, $held);
        // A new world cannot be too new for anything, and neither can one that does not exist yet.
        if ($world === 'fresh' || ($wish !== null && $seen['name'] === null && World::absent($files))) {
            $plan['worlds'] = 'fine';
        }

        return $plan + [
            'space' => $space,
            'world' => $world,
            'extras' => $extras,
            'apart' => $world === 'fresh' ? [] : $apart,
            'held' => $held,
            'to' => ['software' => $software->id, 'name' => $software->name, 'version' => $version, 'build' => $build],
            'channel' => $facts['channel'],
            'java' => $java,
            'egg' => $offered === null ? null : ['id' => $offered->id, 'name' => $offered->name, 'needed' => ! $fits, 'move' => $egg !== null],
            'reinstall' => $software->way === 'egg',
            // A later reinstall runs the script of the egg, and that may fetch something else.
            'script' => ($installs = $this->eggs->installs($target)) !== null && $installs !== $software->id ? Software::find($installs)->name : null,
            'size' => $size,
            'variables' => $variables,
        ];
    }

    /**
     * @param  'fresh'|null  $wish  fresh: a world the older software cannot read is put aside instead of asking
     * @return array<string, mixed>
     */
    public function back(Server $server, User $user, Change $last, ?string $wish = null): array
    {
        $software = Software::find($last->from['software'] ?? null);
        $needs = ['file.create', 'file.update', 'file.delete'];
        if ($last->from['egg_id'] !== $server->egg_id || ($last->to['variables'] ?? []) !== []) {
            $needs[] = 'startup.update';
        }
        if ($last->from['image'] !== $server->image) {
            $needs[] = 'startup.docker-image';
        }
        $now = $this->running->known($server) ?? throw new Refused('reading');
        $stops = $last->from['egg_id'] !== $server->egg_id && ! Egg::query()->whereKey($last->from['egg_id'])->exists() ? ['egg'] : [];

        $files = new ServerFiles($server);
        // What the change to be taken back has moved, and is still there, goes back to its old name.
        $folders = [];
        foreach ($last->data['shifted'] ?? [] as [$name, $kept]) {
            if (preg_match('/_(before|after)_\d+$/', $kept) === 1 && $files->has($kept)) {
                $folders[$kept] = $name;
            }
        }
        $seen = World::look($files, $now['software'] ?? null);
        $world = $folders !== [] ? 'restore' : ($software?->kind === 'game' ? World::action($seen, $software->id, $this->modern($last->from['version'] ?? null)) : null);
        $extras = World::extras($seen, $software?->id);
        $space = null;
        if (in_array($world, ['carry', 'keep'], true)) {
            $needs[] = 'file.archive';
            $space = $this->space($server, $this->live($server), $seen['name'], $extras['join'] ?? []);
            if ($space['short']) {
                $stops[] = 'space';
            }
        }

        $held = $software?->kind === 'game' ? World::version($files, $seen['name']) : null;
        $plan = $this->finish($server, $user, $now, $software, $last->from['version'] ?? null, $stops, $needs, $this->live($server), $held);
        if ($wish === 'fresh' && $world !== 'restore' && $plan['worlds'] === 'older') {
            [$world, $plan['worlds'], $space] = ['fresh', 'fine', null];
            $plan['stops'] = array_values(array_diff($plan['stops'], ['space']));
        }
        // The world comes back with the software, so nothing is said or asked about an older version.
        if ($world === 'restore') {
            $plan['worlds'] = 'fine';
        }

        return $plan + [
            'space' => $space,
            'world' => $world,
            'folders' => $folders,
            'extras' => $extras,
            'to' => array_intersect_key($last->from, array_flip(['software', 'name', 'version', 'build'])),
            'saved' => $last->data['backup_name'] ?? null,
        ];
    }

    /**
     * The copy of the world takes as much as the world, and the archive it is made from lies beside it until then. A world is packed
     * already, so the archive is about as large again.
     *
     * @param  array{running: bool, disk: int}  $live
     * @param  list<array{string, string}>  $join
     * @return array{size: int|null, need: int|null, free: int|null, short: bool} bytes; free null: the disk has no limit
     */
    private function space(Server $server, array $live, string $name, array $join): array
    {
        $size = World::size($server, $name, ...array_map(fn (array $one): string => implode('/', $one), $join));
        $free = $server->disk > 0 ? max(0, $server->disk * 1024 * 1024 - $live['disk']) : null;
        $need = $size === null ? null : 2 * $size;

        return ['size' => $size, 'need' => $need, 'free' => $free, 'short' => $need !== null && $free !== null && $need > $free];
    }

    private function modern(?string $version): bool
    {
        return $version !== null && ($this->sources->compare($version, '26.1') ?? -1) >= 0;
    }

    /**
     * @param  array<string, mixed>  $now
     * @param  list<string>  $stops
     * @param  list<string>  $needs
     * @param  array{running: bool, disk: int}  $live
     * @return array<string, mixed>
     */
    private function finish(Server $server, User $user, array $now, ?Software $software, ?string $version, array $stops, array $needs, array $live, ?string $held = null): array
    {
        if ($server->status !== null || $server->transfer !== null || Change::runningOn($server) !== null || Held::stops($server)) {
            $stops[] = 'busy';
        }
        if ($live['running']) {
            $needs = [...$needs, 'control.stop', 'control.start'];
        }

        return [
            'now' => array_intersect_key($now, array_flip(['state', 'software', 'name', 'version', 'build', 'jar'])),
            'sha' => $now['sha'],
            'running' => $live['running'],
            'worlds' => $this->worlds($now, $software, $version, $held),
            'addons' => $software === null ? [] : $this->addons($server, Software::find($now['software']), $software),
            'backup' => $this->backup($server, $user),
            'stops' => $stops,
            'needs' => $needs,
            'rights' => array_values(array_filter($needs, fn (string $right): bool => ! $user->can($right, $server))),
        ];
    }

    /**
     * Worlds are carried forward by a newer version and cannot be read by an older one afterwards. The world itself knows best from when it is.
     *
     * @return 'fine'|'newer'|'older'|'unknown'
     */
    private function worlds(array $now, ?Software $to, ?string $version, ?string $held): string
    {
        if ($to?->kind === 'proxy' || $now['state'] === 'none' || Software::find($now['software'])?->kind === 'proxy') {
            return 'fine';
        }
        $from = $held ?? $now['version'];
        $order = $from === null || $version === null ? null : $this->sources->compare($version, $from);

        return match (true) {
            $order === null => 'unknown', $order < 0 => 'older', $order > 0 => 'newer', default => 'fine'
        };
    }

    /** @return list<array{folder: string, count: int, keep: string}> */
    private function addons(Server $server, ?Software $from, Software $to): array
    {
        $files = new ServerFiles($server);
        $root = $files->in('/');
        $all = [];
        foreach (['plugins', 'mods'] as $folder) {
            if (! isset($root[$folder])) {
                continue;
            }
            $count = count(array_filter(array_keys($files->in("/$folder")), fn (string|int $name): bool => str_ends_with(strtolower((string) $name), '.jar')));
            if ($count > 0) {
                $all[] = ['folder' => $folder, 'count' => $count, 'keep' => Software::addons($folder, $from, $to)];
            }
        }

        return $all;
    }

    /**
     * fine: the image has it. change: another image of the egg has it. missing: none has it. new: the Java there is newer than this old version likes.
     *
     * @return array{needs: int, most: int|null, has: int|null, state: 'fine'|'change'|'missing'|'new'|'unknown', image: string|null, label: string|null}
     */
    private function java(Server $server, Egg $egg, bool $moves, string $software, string $version): array
    {
        $needs = $this->sources->java($software, $version);
        $most = Minecraft::newestJava($software, $version);
        $images = (array) $egg->docker_images;
        // On another egg the server gets an image of that egg in any case.
        $has = $moves ? null : Minecraft::javaOf($server->image, (string) (array_search($server->image, $images, true) ?: ''));
        $facts = ['needs' => $needs, 'most' => $most, 'has' => $has, 'image' => null, 'label' => null];
        if ($has !== null && $has >= $needs && ($most === null || $has <= $most)) {
            return ['state' => 'fine'] + $facts;
        }
        $best = Minecraft::imageFor($images, $needs, $most);
        if ($moves) {
            $told = array_filter(array_map(Minecraft::javaOf(...), array_values($images), array_map(strval(...), array_keys($images))));

            return match (true) {
                $best !== null => ['state' => 'change', 'image' => $best['image'], 'label' => $best['label']] + $facts,
                default => ['state' => $told === [] ? 'unknown' : 'missing'] + $facts,
            };
        }
        if ($has === null) {
            return ['state' => 'unknown'] + $facts;
        }
        // An image set by hand by an administrator stays, as on the panel's own page.
        if ($best !== null && in_array($server->image, $images, true)) {
            return ['state' => 'change', 'image' => $best['image'], 'label' => $best['label']] + $facts;
        }

        return ['state' => $has < $needs ? 'missing' : 'new'] + $facts;
    }

    /** @return array{possible: bool, why: 'right'|'off'|'full'|'soon'|null} */
    private function backup(Server $server, User $user): array
    {
        $why = match (true) {
            ! $user->can('backup.create', $server) => 'right',
            ! $server->backup_limit => 'off',
            $server->backups()->nonFailed()->count() >= $server->backup_limit => 'full',
            // The panel allows only a few within some minutes, deleted ones included. Better said now than after the server was stopped.
            ($period = (int) config('backups.throttles.period')) > 0 && $server->backups()->withTrashed()->nonFailed()->where('created_at', '>=', now()->subSeconds($period))->count() >= (int) config('backups.throttles.limit') => 'soon',
            default => null,
        };

        return ['possible' => $why === null, 'why' => $why];
    }

    private function size(string $software, string $version, string $build): ?int
    {
        $file = $this->sources->file($software, $version, $build);

        return $file['size'] ?? ($file['push'] ? null : $this->sources->size($file['url']));
    }

    /** @return array{running: bool, disk: int} */
    private function live(Server $server): array
    {
        // The panel remembers it for 20 seconds. What is decided here needs what is true now.
        Cache::forget("resources:$server->uuid");
        $state = $this->state->read($server);

        return ['running' => $state->state !== 'offline' && $state->state !== 'stopped', 'disk' => $state->diskBytes];
    }
}
