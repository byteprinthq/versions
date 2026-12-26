<?php

declare(strict_types=1);

namespace Versions;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

final class VersionsController
{
    public function __construct(
        private readonly Sources $sources,
        private readonly Eggs $eggs,
        private readonly Begin $begin,
    ) {}

    /** What the page starts with. Quick: nothing here asks the outside or reads a jar. */
    public function page(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $last = Change::undoable($server);
        $eggs = Eggs::once();
        $offered = $eggs->allowed($server);

        return new JsonResponse([
            'can_change' => $request->user()->can('ext.versions.change', $server),
            // Without a start command that runs a jar there is nothing to swap, except where the egg brings its own installer.
            'fits' => $eggs->jar($server->startup, $server->egg, $server) !== null || Software::find($eggs->installs($server->egg))?->way === 'egg',
            'software' => array_map(fn (string $id): array => [
                'id' => $id, 'name' => Software::find($id)->name, 'kind' => Software::find($id)->kind,
                'reachable' => $eggs->fits($server->egg, $server->startup, Software::find($id)) || $eggs->forSoftware(Software::find($id), $server->egg) !== null,
            ], $offered),
            'snapshots' => $this->begin->snapshots($server),
            // What this server may not be given although its egg offers it: shown, with the reason, never left out in silence.
            'barred' => array_map(fn (string $id): array => ['id' => $id, 'name' => Software::find($id)->name], array_values(array_diff($eggs->offered($server->egg), $offered))),
            'experimental' => (bool) Allowed::limit($server, 'experimental', true),
            'backup' => (bool) Begin::setting('backup', true),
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
            $this->begin->offered($server, $software);
            $versions = array_values(array_filter($this->sources->versions($software), fn (array $v): bool => ($v['stable'] || $this->begin->snapshots($server)) && $this->begin->newEnough($software, $v['id'])));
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
            $this->begin->offered($server, $software, $version);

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
            $this->begin->offered($server, $software, $version);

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
            $this->begin->offered($server, $input['software'], $input['version']);
            $found = $plan->change($server, $request->user(), Software::find($input['software']), $input['version'], $input['build'], $input['egg'] ?? true);

            return array_diff_key($found, ['sha' => 0, 'variables' => 0, 'needs' => 0, 'extras' => 0]) + ['old_since' => $this->sources->oldSince()];
        });
    }

    public function start(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $this->input($request);
        $wish = $request->validate(['backup' => 'boolean', 'older' => 'boolean', 'fresh' => 'boolean']);

        return $this->answer(fn (): array => ['running' => $this->begin->change($server, $request->user(), $input['software'], $input['version'], $input['build'], $wish + ['egg' => $input['egg'] ?? true])->shown()]);
    }

    public function planBack(Request $request, Server $server, Plan $plan): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->answer(fn (): array => array_diff_key($plan->back($server, $request->user(), Change::undoable($server) ?? throw new Refused('nothing')), ['sha' => 0, 'needs' => 0, 'folders' => 0, 'extras' => 0]));
    }

    public function back(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $wish = $request->validate(['backup' => 'boolean', 'older' => 'boolean']);

        return $this->answer(fn (): array => ['running' => $this->begin->back($server, $request->user(), Change::undoable($server) ?? throw new Refused('nothing'), $wish)->shown()]);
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

    /** Worlds that were put aside, and how much of the disk they take. */
    public function kept(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(fn (): array => ['kept' => (new Kept($server))->all(), 'may' => $this->mayDelete($request, $server)]);
    }

    public function deleteKept(Request $request, Server $server): JsonResponse
    {
        abort_unless($this->mayDelete($request, $server), 403);
        $name = $request->validate(['name' => ['required', 'string', 'max:200']])['name'];

        return $this->answer(function () use ($server, $name): array {
            (new Kept($server))->delete($name);
            Activity::event('server:versions.kept')->subject($server)->property(['name' => $name])->log();

            return ['deleted' => $name];
        });
    }

    private function mayDelete(Request $request, Server $server): bool
    {
        return $request->user()->can('ext.versions.change', $server) && $request->user()->can('file.delete', $server);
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
