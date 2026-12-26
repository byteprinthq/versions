<?php
// Asks every route as administrator, as a person with and without the rights, as a stranger, as nobody, and with wrong input.
// Nothing is left behind: the database is rolled back and no work is started. Usage, inside a panel with the extension: php ask.php <name of a Minecraft server that has a jar and is off>
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Queue};
use Pterodactyl\Models\{Backup, Egg, Server, Subuser, User};
use Versions\{Change, ReadJar, Running, Steps};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->firstOrFail();
$person = User::query()->where('root_admin', false)->firstOrFail();
DB::beginTransaction();
Subuser::query()->where(['user_id' => $person->id, 'server_id' => $server->id])->delete();
Queue::fake();
// A cache of its own: nothing is known yet, and nothing of this stays.
Cache::setDefaultDriver('array');
config(['cache.limiter' => 'array']);

$last = null;
$ask = function (?User $user, string $how, string $path, array $body = []) use ($app, $kernel, $server, &$last): string {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/versions$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    if ($user) { $app['auth']->guard('web')->setUser($user->fresh()); }
    $a = $kernel->handle($r);
    $last = json_decode($a->getContent(), true);

    return $a->getStatusCode().' '.substr($a->getContent(), 0, 300);
};
$wrong = $asked = 0;
$see = function (string $name, string $want, string $got) use (&$wrong, &$asked): void {
    $asked++;
    if (! str_starts_with($got, $want)) { $wrong++; echo "WRONG $name: wanted $want, got $got\n"; }
};
$fact = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
// No page waits for a jar: the queue reads it.
$see('a jar nobody has read', '200 {"state":"reading"', $ask($admin, 'GET', '/now'));
$ask($admin, 'GET', '/now');
$fact('is read once', 1, Queue::pushed(ReadJar::class)->count());
$app->make(Running::class)->learn($server);
$see('and once it is read', '200 {"state":"known"', $ask($admin, 'GET', '/now'));
$ask($admin, 'GET', '/software/paper');
$version = $last['suggest'];
$ask($admin, 'GET', "/software/paper/$version");
$wish = ['software' => 'paper', 'version' => $version, 'build' => $last['builds'][0]['id']];
// The panel remembers for 20 seconds what a server did. That it was running a moment ago is not what counts here, and the other way round.
Cache::put("resources:$server->uuid", ['state' => 'running'], 20);
$ask($admin, 'POST', '/plan', $wish);
$fact('the node says whether it runs, not the memory of the panel', false, $last['running'] ?? $last);
$reads = ['/', '/now', '/software/paper', "/software/paper/$version", "/software/paper/$version/{$wish['build']}"];
$writes = [['POST', '/plan', $wish], ['POST', '/changes', $wish], ['GET', '/back', []], ['POST', '/back', []], ['POST', '/cancel', []]];

foreach ($reads as $path) { $see("nobody $path", '401', $ask(null, 'GET', $path)); $see("stranger $path", '404', $ask($person, 'GET', $path)); $see("admin $path", '200', $ask($admin, 'GET', $path)); }
foreach ($writes as [$how, $path, $body]) { $see("nobody $how $path", '401', $ask(null, $how, $path, $body)); $see("stranger $how $path", '404', $ask($person, $how, $path, $body)); }

$sub = Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect']]);
$with = function (string ...$rights) use ($sub): void { $sub->forceFill(['permissions' => ['websocket.connect', ...$rights]])->save(); };
foreach ($reads as $path) { $see("without the right $path", '403', $ask($person, 'GET', $path)); }
$with('ext.versions.view');
foreach ($reads as $path) { $see("may look $path", '200', $ask($person, 'GET', $path)); }
$ask($person, 'GET', '/'); $fact('is told so', false, $last['can_change']);
foreach ($writes as [$how, $path, $body]) { $see("may only look $how $path", '403', $ask($person, $how, $path, $body)); }

$with('ext.versions.view', 'ext.versions.change');
$see('plan without file rights', '200', $ask($person, 'POST', '/plan', $wish));
$fact('missing rights', true, in_array('file.create', $last['rights'], true));
$see('start without file rights', '403', $ask($person, 'POST', '/changes', $wish));
$fact('nothing started', 0, Change::query()->where('server_id', $server->id)->where('status', 'running')->count());

// Cancelled during the last step before the swap: that still counts.
$see('start to cancel', '200', $ask($admin, 'POST', '/changes', $wish + ['older' => true]));
$change = Change::runningOn($server);
$change->step = 'swap';
$change->cancel = true;
$app->make(Steps::class)->run($change);
$fact('cancelled before the swap', ['cancelled', false], [$change->status, isset($change->data['swapping'])]);
$change->forceFill(['from' => ['state' => 'none']])->save();
$fact('the first file of a server', true, $change->shown()['first']);

// The panel allows two backups in ten minutes: the summary says so before anything is stopped.
$server->backups()->withTrashed()->update(['created_at' => now()->subDay()]);
Server::query()->whereKey($server->id)->update(['backup_limit' => 20]);
$backup = function () use ($ask, $admin, $wish, &$last): array { $ask($admin, 'POST', '/plan', $wish); return $last['backup'] ?? $last; };
$fact('a backup is possible', ['possible' => true, 'why' => null], $backup());
foreach ([1, 2] as $i) { Backup::query()->forceCreate(['server_id' => $server->id, 'uuid' => (string) Illuminate\Support\Str::uuid(), 'name' => "b$i", 'ignored_files' => [], 'disk' => 'wings', 'is_successful' => true, 'completed_at' => now()]); }
$fact('too many in a short time', ['possible' => false, 'why' => 'soon'], $backup());
Backup::query()->where('server_id', $server->id)->whereIn('name', ['b1', 'b2'])->forceDelete();

// A right that is taken away while a change runs ends it, as long as nothing is swapped.
$with('ext.versions.view', 'ext.versions.change', 'file.create', 'file.update', 'file.delete', 'startup.update', 'startup.docker-image');
$see('start with all rights', '200', $ask($person, 'POST', '/changes', $wish + ['older' => true]));
$change = Change::runningOn($server);
$fact('allowed', true, $change->allowed($server));
foreach (['file.delete' => ['ext.versions.view', 'ext.versions.change', 'file.create', 'file.update', 'startup.update', 'startup.docker-image'], 'ext.versions.change' => ['file.create', 'file.update', 'file.delete', 'startup.update', 'startup.docker-image']] as $gone => $rights) {
    $with(...$rights);
    $fact("without $gone", false, $change->fresh()->allowed($server->fresh()));
}
$change = $change->fresh();
$change->step = 'swap';
$app->make(Steps::class)->run($change);
$fact('ended before the swap', ['failed', 'rights', false], [$change->status, $change->note, isset($change->data['swapping'])]);
$change->save();
Subuser::query()->whereKey($sub->id)->update(['permissions' => []]);
$fact('without any right', false, $change->allowed($server->fresh()));
$with('ext.versions.view');
$change->forceFill(['note' => 'stuck'])->save();
$ask($admin, 'GET', '/');
$fact('the page learns that not everything is back', 'stuck', $last['history'][0]['note']);

$bad = ['no software' => ['software' => null], 'other software' => ['software' => 'sponge'], 'list' => ['software' => ['paper']], 'no version' => ['version' => ''], 'long version' => ['version' => str_repeat('9', 61)], 'egg word' => ['egg' => 'maybe']];
foreach ($bad as $name => $x) { $see("plan, $name", '422', $ask($admin, 'POST', '/plan', $x + $wish)); $see("start, $name", '422', $ask($admin, 'POST', '/changes', $x + $wish)); }
$see('start, backup word', '422', $ask($admin, 'POST', '/changes', ['backup' => 'perhaps'] + $wish));
foreach (['version' => ['version' => '99.9'], 'path as version' => ['version' => '../../projects'], 'build' => ['build' => '999999'], 'path as build' => ['build' => '../1']] as $name => $x) { $see("not offered, $name", '404 {"stop":"gone"}', $ask($admin, 'POST', '/plan', $x + $wish)); }
$see('software in the address', '404', $ask($admin, 'GET', '/software/sponge'));
$see('version in the address', '404', $ask($admin, 'GET', '/software/paper/0.1'));
$see('climbing address', '404', $ask($admin, 'GET', '/software/paper/..%2F..'));
$see('nothing to cancel', '409 {"stop":"nothing"}', $ask($admin, 'POST', '/cancel'));

// What the owner says about an egg.
$settings = $app->make(Pterodactyl\Services\Extensions\ExtensionRepository::class);
$say = function (Egg $egg, array $software, array $target) use ($settings): void {
    foreach (['software' => $software, 'target' => $target] as $key => $value) { $settings->settings('versions')->fields($egg)->set($key, $value); }
    (fn () => $this->settings = [])->call($settings);
};
foreach (Egg::query()->get() as $egg) { $say($egg, [], []); }
$say($server->egg, ['vanilla'], []);
$ask($admin, 'GET', '/'); $fact('only what the egg offers', ['vanilla'], array_column($last['software'], 'id'));
$see('not offered for the egg', '404 {"stop":"gone"}', $ask($admin, 'POST', '/plan', $wish));
$see('nor its list', '404', $ask($admin, 'GET', '/software/paper'));
$say($server->egg, [], []);
$see('proxy without an egg', '200', $ask($admin, 'POST', '/plan', ['software' => 'velocity', 'version' => '4.4.1', 'build' => '1']));
$fact('proxy needs an egg', true, in_array('egg', $last['stops'], true));
$see('and is not started', '409 {"stop":"egg"}', $ask($admin, 'POST', '/changes', ['software' => 'velocity', 'version' => '4.4.1', 'build' => '1']));

// What the owner sets for the whole panel.
$own = function (array $values) use ($settings): void {
    $settings->settings('versions')->setMany($values);
    (fn () => $this->settings = [])->call($settings);
};
$own(['oldest' => '1.21', 'snapshots' => false, 'software' => ['paper', 'velocity']]);
$ask($admin, 'GET', '/');
$fact('only the software of the owner', ['paper', 'velocity'], array_column($last['software'], 'id'));
$ask($admin, 'GET', '/software/paper');
$fact('nothing older', false, in_array('1.20.6', array_column($last['versions'], 'id'), true));
$fact('the oldest itself', true, in_array('1.21', array_column($last['versions'], 'id'), true));
$fact('nothing unfinished', [], array_values(array_filter($last['versions'], fn (array $v): bool => ! $v['stable'])));
$see('older is refused, not only hidden', '404 {"stop":"gone"}', $ask($admin, 'POST', '/plan', ['software' => 'paper', 'version' => '1.20.6', 'build' => '151']));
$see('switched off software is refused', '404 {"stop":"gone"}', $ask($admin, 'POST', '/plan', ['software' => 'purpur', 'version' => $version, 'build' => '1']));
$own(['oldest' => '', 'snapshots' => true, 'software' => Versions\Software::ids()]);

// Not once for every egg and every software: a panel may have a hundred eggs.
DB::flushQueryLog(); DB::enableQueryLog(); $ask($admin, 'GET', '/'); DB::disableQueryLog();
$fact('eggs are read once', 1, count(array_filter(DB::getQueryLog(), fn (array $one): bool => str_starts_with(str_replace(['`', '"'], '', $one['query']), 'select * from eggs order by'))));

// Start, one at a time, and what is written down.
$see('start', '200', $ask($admin, 'POST', '/changes', $wish + ['older' => true]));
$change = Change::runningOn($server);
$fact('steps when off, without a backup', ['fetch', 'check', 'stop', 'swap'], $change->steps);
$fact('the image fits the Java', true, ! isset($change->to['image']) || str_ends_with($change->to['image'], 'java_25'));
$see('second start', '409 {"stop":"busy"}', $ask($admin, 'POST', '/changes', $wish + ['older' => true]));
$ask($admin, 'GET', '/'); $fact('seen on the page', 'fetch', $last['running']['step']);
$fact('no inner facts on the page', false, str_contains(json_encode($last), 'ghcr.io') || str_contains(json_encode($last), 'egg_id'));
$see('cancel', '200', $ask($admin, 'POST', '/cancel'));
$fact('wish to cancel is kept', true, $change->fresh()->cancel);
$change->fresh()->forceFill(['step' => 'swap'])->save();
$see('too late', '409 {"stop":"late"}', $ask($admin, 'POST', '/cancel'));

DB::rollBack();
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
