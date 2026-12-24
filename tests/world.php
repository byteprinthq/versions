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

    $clear();
    $write(['world/level.dat' => 'old', 'world_nether/DIM-1/region/r.0.0.mca' => 'n', 'world_the_end/DIM1/region/r.0.0.mca' => 'e']);
    $is('an older Paper: Nether and End stay behind', 'apart', $plan('vanilla', '1.21.4'));
    $ask('GET', '/software/vanilla/1.21.4');
    $wish = ['software' => 'vanilla', 'version' => '1.21.4', 'build' => $last['builds'][0]['id'], 'older' => true];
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
