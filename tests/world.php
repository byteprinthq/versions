<?php
// The world goes along when software that keeps it elsewhere comes, the old one stays in its folder byte for byte, and going back brings it.
// With real files on the node; nothing is downloaded or started. Usage, inside a panel: php world.php <name of a server that is off>
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Queue};
use Pterodactyl\Models\{Server, User};
use Versions\{Change, Running, ServerFiles, Steps};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->firstOrFail();
Queue::fake();
Cache::setDefaultDriver('array');
config(['cache.limiter' => 'array']);
$files = new ServerFiles($server);
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$last = null;
$ask = function (string $how, string $path, array $body = []) use ($app, $kernel, $server, $admin, &$last): int {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/versions$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin->fresh());
    $a = $kernel->handle($r);
    $last = json_decode($a->getContent(), true);

    return $a->getStatusCode();
};
$write = function (array $all) use ($files): void {
    foreach ($all as $path => $text) {
        $above = '';
        foreach (array_slice(explode('/', $path), 0, -1) as $folder) { $above = ltrim("$above/$folder", '/'); $files->folder($above); }
        $files->write($path, $text);
    }
};
// Every file below a folder with its content, to compare byte for byte.
$tree = function (string $folder) use (&$tree, $server, $files): array {
    $all = [];
    Versions\Listing::each($server, '/'.$folder, function (array $one) use (&$all, &$tree, $folder, $files): void {
        $path = "$folder/{$one['name']}";
        $all += ($one['directory'] ?? false) ? $tree($path) : [$path => $files->text($path)];
    });
    ksort($all);

    return $all;
};
$moved = fn (array $all, string $to): array => array_combine(array_map(fn (string $p): string => $to.substr($p, strpos($p, '/')), array_keys($all)), $all);
$root = fn (): array => array_values(array_filter(array_keys($files->in('/')), fn (string|int $name): bool => str_starts_with((string) $name, 'world')));
$clear = function () use ($files, $root): void {
    foreach ([...$root(), '.versions', 'server.properties'] as $name) { if ($files->has($name)) { $files->remove($name); } }
    $files->write('server.properties', "level-name=world\n");
};
$shared = 'dimensions/minecraft/overworld/data/minecraft';
$paper = ['world/level.dat' => 'level', 'world/session.lock' => 'x', "world/$shared/world_gen_settings.dat" => 'seed', "world/$shared/game_rules.dat" => 'rules',
    "world/$shared/weather.dat" => 'rain', "world/$shared/raids.dat" => 'raids', 'world/dimensions/minecraft/the_nether/region/r.0.0.mca' => 'nether'];
$plain = ['world/level.dat' => 'level', 'world/data/minecraft/world_gen_settings.dat' => 'seed', 'world/dimensions/minecraft/the_nether/region/r.0.0.mca' => 'nether'];
$app->make(Running::class)->learn($server);
$ask('GET', '/software/vanilla');
$versions = array_column($last['versions'], 'id');
$new = in_array('26.4.1', $versions, true) ? '26.4.1' : $last['suggest'];
$plan = function (string $software, string $version) use ($ask, &$last): mixed {
    $ask('GET', "/software/$software/$version");
    $ask('POST', '/plan', ['software' => $software, 'version' => $version, 'build' => $last['builds'][0]['id']]);

    return $last['world'] ?? null;
};
// Runs one change of only the step for the world, as the queue does.
$change = function (string $kind, array $world, array $from = []) use ($server, $admin, $app): Change {
    $change = Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => $kind, 'status' => 'running', 'steps' => ['world'], 'step' => 'world',
        'from' => $from + ['software' => 'paper', 'name' => 'Paper', 'jar' => 'server.jar', 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup, 'variables' => []],
        'to' => ['software' => 'fabric', 'name' => 'Fabric', 'version' => '26.4.1'], 'data' => ['world' => $world, 'was_running' => false, 'needs' => [], 'moved' => time()]]); // moved: when the download last went on
    for ($i = 0; $i < 8 && $change->status === 'running'; $i++) { $app->make(Steps::class)->run($change); $change->save(); }

    return $change->fresh();
};
$made = [];
try {
    $clear();
    $write($paper);
    $is('Paper to Vanilla is told', 'carry', $plan('vanilla', $new));
    $is('Paper to Paper is nothing', null, $plan('paper', '26.4.1'));
    // Room for the copy, and for the archive while it exists, beside the world that lies there already.
    $files->write('world/big.bin', str_repeat('a', 700_000));
    $disk = $server->disk;
    foreach ([[1, true], [4, false], [0, false]] as [$limit, $stopped]) {
        $server->forceFill(['disk' => $limit])->save();
        $plan('vanilla', $new);
        $is("a copy does not fit into $limit MB", $stopped, in_array('space', $last['stops'], true));
        $is('and the numbers are told', true, ($last['space']['size'] ?? 0) > 700_000 && ($limit === 0 ? $last['space']['free'] === null : $last['space']['free'] <= $limit * 1048576));
    }
    $server->forceFill(['disk' => $disk])->save();
    $files->remove('world/big.bin');
    $before = $tree('world');
    $made[] = $one = $change('change', ['action' => 'carry', 'name' => 'world']);
    $is('carried', ['done', null], [$one->status, $one->note]);
    $kept = "world_before_$one->id";
    $is('the old world is as it was, byte for byte', $moved($before, $kept), $tree($kept));
    $now = $tree('world');
    $is('the new one has the shared files where the game looks', ['seed', 'rules', 'rain'], [$now['world/data/minecraft/world_gen_settings.dat'] ?? null, $now['world/data/minecraft/game_rules.dat'] ?? null, $now['world/data/minecraft/weather.dat'] ?? null]);
    $is('and not twice', false, isset($now["world/$shared/world_gen_settings.dat"]));
    $is('the rest is the same', ['raids', 'nether'], [$now["world/$shared/raids.dat"] ?? null, $now['world/dimensions/minecraft/the_nether/region/r.0.0.mca'] ?? null]);
    $is('the page learns where it is kept', ['action' => 'carry', 'folder' => $kept], $one->shown()['world'] ?? null);
    $is('no archive stays', [], array_values(array_filter(array_keys($files->in('/')), fn (string|int $n): bool => str_starts_with((string) $n, 'archive'))));

    // Played on, then back.
    $files->write('world/level.dat', 'played');
    $played = $tree('world');
    $made[] = $two = $change('back', ['action' => 'restore', 'folders' => [$kept => 'world']]);
    $is('brought back', ['done', null], [$two->status, $two->note]);
    $is('going back gives the old world byte for byte', $before, $tree('world'));
    $is('and the one played since is kept', $moved($played, "world_after_$two->id"), $tree("world_after_$two->id"));

    $clear();
    $write($plain);
    $is('Vanilla to Paper is told', 'keep', $plan('paper', '26.4.1'));
    $before = $tree('world');
    $made[] = $three = $change('change', ['action' => 'keep', 'name' => 'world']);
    $is('a copy is kept', [$moved($before, "world_before_$three->id"), $before], [$tree("world_before_$three->id"), $tree('world')]);

    // An older Paper: the Nether and the End lie beside the world and go into the copy. The folders themselves are only read.
    $clear();
    $old = ['world/level.dat' => 'old', 'world/region/r.0.0.mca' => 'o', 'world_nether/level.dat' => 'x', 'world_nether/DIM-1/region/r.0.0.mca' => 'n', 'world_nether/DIM-1/data/raids.dat' => 'raid', 'world_the_end/DIM1/region/r.0.0.mca' => 'e'];
    $write($old);
    $before = $tree('world') + $tree('world_nether') + $tree('world_the_end');
    $is('an older Paper: Nether and End are taken along', 'carry', $plan('vanilla', '1.21.4'));
    $is('and none is said to stay behind', [], $last['apart']);
    $ask('GET', '/software/vanilla/1.21.4');
    $wish = ['software' => 'vanilla', 'version' => '1.21.4', 'build' => $last['builds'][0]['id'], 'older' => true];
    $ask('POST', '/changes', $wish);
    $made[] = $asked3 = Change::runningOn($server);
    $is('the change knows both', ['action' => 'carry', 'name' => 'world', 'join' => [['world_nether', 'DIM-1'], ['world_the_end', 'DIM1']]], $asked3?->data['world'] ?? null);
    $asked3?->delete();
    $made[] = $joined = $change('change', $asked3->data['world']);
    $is('done', ['done', null], [$joined->status, $joined->note]);
    $now = $tree('world');
    ksort($now);
    $is('both are in the copy, nothing else is', ['world/DIM-1/data/raids.dat' => 'raid', 'world/DIM-1/region/r.0.0.mca' => 'n', 'world/DIM1/region/r.0.0.mca' => 'e', 'world/level.dat' => 'old', 'world/region/r.0.0.mca' => 'o'], $now);
    $is('the ones beside it are as they were', $before, $moved($tree("world_before_$joined->id"), 'world') + $tree('world_nether') + $tree('world_the_end'));
    $is('no archive stays in them', [], array_values(array_filter([...array_keys($files->in('/')), ...array_keys($files->in('/world')), ...array_keys($files->in('/world_nether'))], fn (string|int $n): bool => str_starts_with((string) $n, 'archive'))));
    $files->write('world/DIM-1/region/r.0.0.mca', 'played');
    // To Paper with the world that was played since: Paper takes the dimension out of the world only where none lies beside it.
    $look = Versions\World::look($files, 'fabric');
    $is('played since: the ones beside are old', [[], ['world_nether', 'world_the_end'], 'keep'], [$look['join'], $look['stale'], Versions\World::action($look, 'paper', false)]);
    $made[] = $over = $change('change', ['action' => 'keep', 'name' => 'world', 'stale' => $look['stale']]);
    $is('they make room and are kept', ['done', ["world", "world_before_$joined->id", "world_before_$over->id", "world_nether_before_$over->id", "world_the_end_before_$over->id"]], [$over->status, $root()]);
    $is('and what was played goes on', 'played', $files->text('world/DIM-1/region/r.0.0.mca'));
    $made[] = $home = $change('back', ['action' => 'restore', 'folders' => ["world_before_$over->id" => 'world', "world_nether_before_$over->id" => 'world_nether', "world_the_end_before_$over->id" => 'world_the_end']]);
    $is('back again', ['n', 'played'], [$files->text('world_nether/DIM-1/region/r.0.0.mca'), $files->text('world/DIM-1/region/r.0.0.mca')]);

    // Broken off in the middle of it, with an archive nobody knows the name of.
    $clear();
    $write($old);
    $made[] = $half = Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => 'change', 'status' => 'running', 'steps' => ['world', 'swap'], 'step' => 'world',
        'from' => ['software' => 'paper', 'name' => 'Paper', 'jar' => 'server.jar', 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup, 'variables' => []],
        'to' => ['software' => 'fabric', 'name' => 'Fabric', 'version' => '1.21.4'], 'data' => ['world' => $asked3->data['world'], 'was_running' => false, 'needs' => [], 'packing' => ['in' => 'world_nether', 'there' => []]]]);
    $files->write('world_nether/archive-2026-12-26T010101Z.tar.gz', 'half');
    $app->make(Steps::class)->run($half);
    $is('the first of the two is done, and the half archive is gone', [['world_nether'], false], [$half->data['joined'] ?? null, $files->has('world_nether/archive-2026-12-26T010101Z.tar.gz')]);
    foreach ([1, 2] as $_) { $app->make(Steps::class)->run($half); }
    $half->cancel = true;
    $app->make(Steps::class)->run($half);
    $half->save();
    $is('all as before', ['cancelled', $before, ['world', 'world_nether', 'world_the_end']], [$half->status, $tree('world') + $tree('world_nether') + $tree('world_the_end'), $root()]);

    // Paper has both, because the world came from Vanilla once: Paper plays the one beside it.
    $is('Paper plays the ones beside the world', ['join', 'stale'], (function () use ($write, $files): array {
        $write(['world/DIM-1/region/r.0.0.mca' => 'left']);

        return array_map(fn (string $now): string => array_find_key(array_slice(Versions\World::look($files, $now), 2, 2), fn (array $x): bool => in_array('world_nether', array_merge([], ...array_map(fn ($y): array => (array) $y, $x)), true)), ['paper', 'fabric']);
    })());

    // No room for the copy: the world still opens, without these two, and that is said.
    $clear();
    $write($old);
    $files->write('world/big.bin', random_bytes(700_000));
    $disk = $server->disk;
    $server->forceFill(['disk' => 1])->save();
    $is('no room: they stay behind, and it is said', ['apart', ['world_nether', 'world_the_end'], false], [$plan('vanilla', '1.21.4'), $last['apart'], in_array('space', $last['stops'], true)]);
    $server->forceFill(['disk' => $disk])->save();

    // Folders that hold no dimension the way Paper keeps it are not guessed at.
    $clear();
    $write(['world/level.dat' => 'old', 'world_nether/region/r.0.0.mca' => 'n', 'world_the_end/region/r.0.0.mca' => 'e']);
    $is('of another kind: they stay behind, and it is said', ['apart', ['world_nether', 'world_the_end']], [$plan('vanilla', '1.21.4'), $last['apart']]);
    foreach ([[false, null], [true, ['action' => 'fresh', 'name' => 'world']]] as [$fresh, $want]) {
        $ask('POST', '/changes', $wish + ['fresh' => $fresh]);
        $made[] = $asked4 = Change::runningOn($server);
        $is('a new world only when asked for, fresh '.json_encode($fresh), [$want, $fresh], [$asked4?->data['world'] ?? null, in_array('world', $asked4?->steps ?? [], true)]);
        $asked4?->delete();
    }
    $before = $tree('world') + $tree('world_nether') + $tree('world_the_end');
    $made[] = $four = $change('change', ['action' => 'fresh', 'name' => 'world']);
    $is('a new world: the old folders only get another name', ["world_before_$four->id", "world_nether_before_$four->id", "world_the_end_before_$four->id"], $root());
    $is('and hold what they held', array_values($before), array_values($tree("world_before_$four->id") + $tree("world_nether_before_$four->id") + $tree("world_the_end_before_$four->id")));

    // The page tells how large they are, and deletes only what a change has put aside.
    $files->folder('world_backup_1');
    $files->write('world_backup_1/level.dat', 'mine');
    $ask('GET', '/kept');
    $kept = array_column($last['kept'], null, 'name');
    ksort($kept);
    $is('kept worlds and their size', ["world_before_$four->id" => 3, "world_nether_before_$four->id" => 1, "world_the_end_before_$four->id" => 1], array_map(fn (array $one): mixed => $one['size'], $kept));
    foreach (['world', 'world_backup_1', "../world_before_$four->id", "world_before_$four->id/level.dat", 'server.properties'] as $name) {
        $is("not one of them: $name", 404, $ask('DELETE', '/kept', ['name' => $name]));
    }
    $is('without a name', 422, $ask('DELETE', '/kept'));
    Versions\Versions::hold($server, 'market');
    $is('not while another extension works here', 409, $ask('DELETE', '/kept', ['name' => "world_nether_before_$four->id"]));
    Versions\Versions::release($server, 'market');
    $is('deleted', 200, $ask('DELETE', '/kept', ['name' => "world_nether_before_$four->id"]));
    $is('and only that one', [false, true, true], [$files->has("world_nether_before_$four->id"), $files->has("world_before_$four->id"), $files->has('world_backup_1')]);
    $files->remove('world_backup_1');

    // Quilt's installer cannot move its libraries over those of Paper: the whole folder goes aside, and comes back.
    foreach (['quilt' => [false, false, true], 'forge' => [true, false, true]] as $software => $want) {
        $files->write('libraries/org/own.jar', 'paper');
        $files->write('libraries/net/neoforged/one.jar', 'neo');
        $made[] = $lib = Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => 'change', 'status' => 'running', 'steps' => ['swap', 'install'], 'step' => 'swap',
            'from' => ['software' => 'paper', 'name' => 'Paper', 'jar' => 'none.jar', 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup, 'variables' => []],
            'to' => ['software' => $software, 'name' => $software, 'version' => '1.20.1'], 'data' => ['jar' => false, 'installing' => time(), 'was_running' => false, 'needs' => []]]);
        $app->make(Steps::class)->run($lib);
        $is("libraries for $software", ['install', ...$want], [$lib->step, $files->has('libraries/org/own.jar'), $files->has('libraries/net/neoforged/one.jar'), $files->has(".versions/$lib->id/old")]);
        $files->write('libraries/org/new.jar', 'new');
        $server->fresh()->forceFill(['status' => 'reinstall_failed'])->save(); // the installer fails
        $app->make(Steps::class)->run($lib);
        $is("and back from $software", ['failed', null, 'paper', 'neo', $software !== 'quilt'], [$lib->status, $server->fresh()->status, $files->text('libraries/org/own.jar'), $files->text('libraries/net/neoforged/one.jar'), $files->has('libraries/org/new.jar')]);
        $files->remove('libraries');
    }

    // Something fails half way: all is as before.
    $clear();
    $write($paper);
    $before = $tree('world');
    $broken = Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => 'change', 'status' => 'running', 'steps' => ['world', 'swap'], 'step' => 'world',
        'from' => ['software' => 'paper', 'name' => 'Paper', 'jar' => 'server.jar', 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup, 'variables' => []],
        'to' => ['software' => 'fabric', 'name' => 'Fabric', 'version' => '26.4.1'], 'data' => ['world' => ['action' => 'carry', 'name' => 'world'], 'was_running' => false, 'needs' => []]]);
    $made[] = $broken;
    $app->make(Steps::class)->run($broken);
    $is('at the next step', 'swap', $broken->step);
    $broken->cancel = true;
    $app->make(Steps::class)->run($broken);
    $broken->save();
    $is('ended there', 'cancelled', $broken->status);
    $is('the world is the old one again, nothing else is left', [$before, ['world']], [$tree('world'), $root()]);
} finally {
    rescue($clear, report: false);
    foreach (array_filter($made) as $one) { $one->delete(); }
}
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
