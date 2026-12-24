<?php

declare(strict_types=1);

namespace Versions;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Services\Extensions\ExtensionRepository;

final class VersionsController
{
    public function __construct(
        private readonly Sources $sources,
        private readonly Eggs $eggs,
        private readonly ExtensionRepository $extensions,
    ) {}

    /** What the page starts with. Quick: nothing here asks the outside or reads a jar. */
    public function page(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $last = Change::undoable($server);
        $offered = $this->eggs->allowed($server);

        return new JsonResponse([
            'can_change' => $request->user()->can('ext.versions.change', $server),
            // Without a start command that runs a jar there is nothing to swap, except where the egg brings its own installer.
            'fits' => $this->eggs->jar($server->startup, $server->egg, $server) !== null || Software::find($this->eggs->installs($server->egg))?->way === 'egg',
            'software' => array_map(fn (string $id): array => [
                'id' => $id, 'name' => Software::find($id)->name, 'kind' => Software::find($id)->kind,
                'reachable' => $this->eggs->fits($server->egg, $server->startup, Software::find($id)) || $this->eggs->forSoftware(Software::find($id), $server->egg) !== null,
            ], $offered),
            'snapshots' => $this->snapshots($server),
            // What this server may not be given although its egg offers it: shown, with the reason, never left out in silence.
            'barred' => array_map(fn (string $id): array => ['id' => $id, 'name' => Software::find($id)->name], array_values(array_diff($this->eggs->offered($server->egg), $offered))),
            'experimental' => (bool) Allowed::limit($server, 'experimental', true),
            'backup' => (bool) $this->setting('backup', true),
            'running' => Change::runningOn($server)?->shown(),
            'back' => $last === null ? null : $last->shown()['from'],
            'history' => Change::query()->where('server_id', $server->id)->where('status', '!=', 'running')->latest('id')->limit(30)->get()->map(fn (Change $c): array => $c->shown()),
        ]);
    }

    public function now(Request $request, Server $server, Running $running): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($server, $running): array {
            $now = $running->known($server) ?? ['state' => 'reading', 'jar' => null] + Jar::is(null);
            $java = Minecraft::javaOf($server->image, (string) (array_search($server->image, (array) $server->egg->docker_images, true) ?: ''));

            return array_diff_key($now, ['sha' => 0]) + ['java' => $java];
        });
    }

    public function versions(Request $request, Server $server, string $software): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($server, $software): array {
            $this->offered($server, $software);
            $oldest = $this->setting('oldest', '');
            $versions = array_values(array_filter($this->sources->versions($software), fn (array $v): bool => ($v['stable'] || $this->snapshots($server)) && $this->newEnough($software, $v['id'], $oldest)));
            $suggest = $this->sources->suggest($software);

            return [
                'versions' => array_map(fn (array $v): array => ['id' => $v['id'], 'stable' => $v['stable']], $versions),
                'suggest' => in_array($suggest, array_column($versions, 'id'), true) ? $suggest : ($versions[0]['id'] ?? null),
                'old_since' => $this->sources->oldSince(),
            ];
        });
    }

    public function builds(Request $request, Server $server, string $software, string $version): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($server, $software, $version): array {
            $this->offered($server, $software, $version);

            $builds = $this->sources->builds($software, $version);
            if (! Allowed::limit($server, 'experimental', true)) {
                $builds = array_values(array_filter($builds, fn (array $b): bool => $b['channel'] === 'stable'));
            }

            return ['builds' => $builds, 'old_since' => $this->sources->oldSince()];
        });
    }

    public function build(Request $request, Server $server, string $software, string $version, string $build): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($server, $software, $version, $build): array {
            $this->offered($server, $software, $version);

            $found = $this->sources->build($software, $version, $build);
            throw_if($found['channel'] !== 'stable' && ! Allowed::limit($server, 'experimental', true), Refused::class, 'experimental');

            return $found;
        });
    }

    public function plan(Request $request, Server $server, Plan $plan): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $this->input($request);

        return $this->answer(function () use ($request, $server, $plan, $input): array {
            $this->offered($server, $input['software'], $input['version']);
            $found = $plan->change($server, $request->user(), Software::find($input['software']), $input['version'], $input['build'], $input['egg'] ?? true);

            return array_diff_key($found, ['sha' => 0, 'variables' => 0, 'needs' => 0]) + ['old_since' => $this->sources->oldSince()];
        });
    }

    public function start(Request $request, Server $server, Plan $plan): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $this->input($request);

        return $this->answer(function () use ($request, $server, $plan, $input): array {
            $this->offered($server, $input['software'], $input['version']);
            $software = Software::find($input['software']);
            $found = $plan->change($server, $request->user(), $software, $input['version'], $input['build'], $input['egg'] ?? true);
            $to = $found['to'] + [
                'egg_id' => ($found['egg']['move'] ?? false) ? $found['egg']['id'] : null,
                'image' => $found['java']['image'],
                'variables' => $found['variables'],
            ];
            $steps = $software->way === 'jar' ? ['fetch', 'check', 'stop', 'backup', 'swap', 'start', 'watch'] : ['stop', 'backup', 'swap', 'install', 'start', 'watch'];

            // A new world only where the old one cannot come along whole, and only when asked for.
            $world = $found['world'] === 'apart' ? ($request->boolean('fresh') ? 'fresh' : null) : $found['world'];
            $data = ['jar' => $software->way === 'jar'];
            if ($world !== null) {
                $data['world'] = ['action' => $world, 'name' => World::look(new ServerFiles($server))['name']];
                array_splice($steps, array_search('swap', $steps, true), 0, 'world');
            }

            return $this->begin($request, $server, 'change', $found, $to, $steps, $data);
        });
    }

    public function planBack(Request $request, Server $server, Plan $plan): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->answer(fn (): array => array_diff_key($plan->back($server, $request->user(), Change::undoable($server) ?? throw new Refused('nothing')), ['sha' => 0, 'needs' => 0, 'folders' => 0]));
    }

    public function back(Request $request, Server $server, Plan $plan): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->answer(function () use ($request, $server, $plan): array {
            $last = Change::undoable($server) ?? throw new Refused('nothing');
            $found = $plan->back($server, $request->user(), $last);
            $files = new ServerFiles($server);
            throw_if($files->in('/'.$last->folder().'/old') === [], Refused::class, 'nothing');

            $steps = ['stop', 'backup', 'swap', 'start', 'watch'];
            $data = ['of' => $last->id];
            if (in_array($found['world'], ['restore', 'carry', 'keep'], true)) {
                $data['world'] = $found['world'] === 'restore' ? ['action' => 'restore', 'folders' => $found['folders']] : ['action' => $found['world'], 'name' => World::look($files)['name']];
                array_splice($steps, 2, 0, 'world');
            }

            return $this->begin($request, $server, 'back', $found, $last->from, $steps, $data);
        });
    }

    public function cancel(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->answer(function () use ($server): array {
            $change = Change::runningOn($server) ?? throw new Refused('nothing');
            throw_unless($change->cancellable(), Refused::class, 'late');
            // Only a wish: the step that is running now reads it before it does the next thing.
            Change::query()->whereKey($change->id)->update(['cancel' => true]);

            return ['cancelling' => true];
        });
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $to
     * @param  list<string>  $steps
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function begin(Request $request, Server $server, string $kind, array $plan, array $to, array $steps, array $data): array
    {
        $input = $request->validate(['backup' => 'boolean', 'older' => 'boolean', 'fresh' => 'boolean']);
        throw_if($plan['stops'] !== [], Refused::class, $plan['stops'][0] ?? '');
        abort_if($plan['rights'] !== [], 403);
        throw_if($plan['worlds'] === 'older' && ! ($input['older'] ?? false), Refused::class, 'older');
        throw_if(($input['backup'] ?? false) && ! $plan['backup']['possible'], Refused::class, 'backup');

        $without = array_filter(['backup' => ! ($input['backup'] ?? false), 'start' => ! $plan['running'], 'watch' => ! $plan['running']]);
        $change = DB::transaction(function () use ($request, $server, $kind, $plan, $to, $steps, $data, $without): Change {
            // Two people pressing at the same time: the second one sees the change of the first.
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            throw_if(Change::runningOn($server) !== null, Refused::class, 'busy');

            return Change::query()->create([
                'server_id' => $server->id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username,
                'kind' => $kind, 'status' => 'running',
                'steps' => $steps = array_values(array_diff($steps, array_keys($without))), 'step' => $steps[0],
                'from' => $plan['now'] + [
                    'sha' => $plan['sha'], 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup,
                    'variables' => ServerVariable::query()->where('server_id', $server->id)->with('variable')->get()
                        ->filter(fn (ServerVariable $v): bool => $v->variable !== null)
                        ->mapWithKeys(fn (ServerVariable $v): array => [$v->variable->env_variable => (string) $v->variable_value])->all(),
                ],
                'to' => array_filter($to, fn (mixed $x): bool => $x !== null),
                'data' => $data + ['was_running' => $plan['running'], 'needs' => $plan['needs']],
            ]);
        });
        Work::next($change, 0);

        return ['running' => $change->shown()];
    }

    /** @return array{software: string, version: string, build: string, egg?: bool} */
    private function input(Request $request): array
    {
        return $request->validate([
            'software' => ['required', 'string', 'in:'.implode(',', Software::ids())],
            'version' => ['required', 'string', 'max:60'],
            'build' => ['required', 'string', 'max:60'],
            'egg' => ['boolean'],
        ]);
    }

    private function may(Request $request, Server $server, string $what): void
    {
        abort_unless($request->user()->can("ext.versions.$what", $server), 403);
    }

    /** What the owner does not offer cannot be asked for by its address either. */
    private function offered(Server $server, string $software, ?string $version = null): void
    {
        throw_unless(in_array($software, $this->eggs->allowed($server), true), Refused::class, 'gone');
        if ($version !== null) {
            $stable = array_column($this->sources->versions($software), 'stable', 'id')[$version] ?? null;
            throw_if($stable === null || (! $stable && ! $this->snapshots($server)) || ! $this->newEnough($software, $version, $this->setting('oldest', '')), Refused::class, 'gone');
        }
    }

    /** Unfinished versions: the setting of the panel and the plan of this server both have to allow them. */
    private function snapshots(Server $server): bool
    {
        return $this->setting('snapshots', true) && Allowed::limit($server, 'experimental', true);
    }

    private function newEnough(string $software, string $version, string $oldest): bool
    {
        return $oldest === '' || Software::find($software)->kind === 'proxy' || ($this->sources->compare($version, $oldest) ?? 0) >= 0;
    }

    private function setting(string $key, mixed $default): mixed
    {
        return $this->extensions->settings('versions')->get($key, $default) ?? $default;
    }

    /** @param Closure(): array<string, mixed> $do */
    private function answer(Closure $do): JsonResponse
    {
        try {
            return new JsonResponse($do());
        } catch (Refused $problem) {
            return new JsonResponse(['stop' => $problem->getMessage()], $problem->getMessage() === 'gone' ? 404 : 409);
        } catch (SourceDown) {
            return new JsonResponse(['stop' => 'down'], 503);
        }
    }
}
