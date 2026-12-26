<?php

// What other extensions get from Versions (php/Versions.php): the rights of the person count there too. Usage: php interface.php <name of a Minecraft server that has a jar and is off>
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pterodactyl\Models\{Egg, Server, Subuser, User};
use Versions\{Begin, Change, Held, Refused, Running, Sources, Versions};

$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->first();
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.mb_substr((string) json_encode($got, 320), 0, 600)."\n"; }
};
$refused = function (callable $do): string {
    try { $do(); return 'went through'; } catch (Refused $r) { return $r->getMessage(); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { return (string) $e->getStatusCode(); }
};
Queue::fake(); // nothing is really changed here
app(Running::class)->learn($server);
$old = Change::query()->where('server_id', $server->id)->pluck('id')->all();
$server->backups()->withTrashed()->update(['created_at' => now()->subDay()]);
$want = ['software' => 'fabric', 'version' => '1.21.1', 'build' => null, 'world' => 'along'];
$person = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => 'versions-face', 'email' => 'versions-face@example.test', 'name_first' => 'V', 'name_last' => 'F', 'password' => bcrypt(Str::random(30)), 'language' => 'de', 'root_admin' => false]);
register_shutdown_function(function () use ($person, $server, $old): void {
    Subuser::query()->where('user_id', $person->id)->delete(); $person->delete();
    Change::query()->where('server_id', $server->id)->whereNotIn('id', $old)->delete(); Held::free($server, 'market');
});
$rights = fn (array $plan): array => array_column($plan['rights'], 'right');

$plan = Versions::plan($server, $admin, $want, 'market');
$is('the owner', [[], [], 'fabric', '1.21.1'], [$plan['stops'], $plan['rights'], $plan['to']['software'] ?? null, $plan['to']['version'] ?? null]);
$is('no number of an egg is told', false, isset($plan['egg']['id']));
$is('a stranger', [['ext.versions.change'], false], [$rights($plan = Versions::plan($server, $person, $want, 'market')), isset($plan['to'])]);
$is('a stranger begins', '403', $refused(fn () => Versions::begin($server, $person, $want, 'market')));
$is('a stranger goes back', '403', $refused(fn () => Versions::back($server, $person, 1, 'market')));
$sub = Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'ext.versions.view', 'ext.versions.change']]);
$server->refresh(); // the panel keeps who may do what with the server it has loaded
$plan = Versions::plan($server, $person->fresh(), $want, 'market');
$is('a helper without the files', true, in_array('file.create', $rights($plan), true));
$is('begins', true, in_array($refused(fn () => Versions::begin($server, $person->fresh(), $want, 'market')), ['rights', '403'], true));
$is('unknown software', 'gone', Versions::plan($server, $admin, ['software' => 'x'] + $want, 'market')['stops'][0]['code'] ?? null);
$is('unknown version', true, in_array(Versions::plan($server, $admin, ['version' => '9.9.9'] + $want, 'market')['stops'][0]['code'] ?? null, ['gone', 'version'], true));

// Held for one: the others wait, also our own page.
Versions::hold($server, 'market', 5);
$is('held', ['busy', null], [Versions::plan($server, $admin, $want, 'other')['stops'][0]['code'] ?? null, Versions::plan($server, $admin, $want, 'market')['stops'][0]['code'] ?? null]);
$is('nobody else begins', 'busy', $refused(fn () => app(Begin::class)->change($server, $admin, 'fabric', '1.21.1', app(Sources::class)->fitting('fabric', '1.21.1', null), [])));
Versions::release($server, 'other');
$is('only who holds it lets go', true, Held::stops($server));
Versions::release($server, 'market');
$is('let go', false, Held::stops($server));

$is('a server without a world has none that is too new', [[], 'fine'], [($plan = Versions::plan($server, $admin, $want, 'market'))['stops'], $plan['worlds']]);
if (Versions::plan($server, $admin, $want, 'market')['worlds'] === 'older') {
    $is('a newer world is not taken along', 'older', $refused(fn () => Versions::begin($server, $admin, $want, 'market')));
    $want['world'] = 'fresh';
}
$plan = Versions::plan($server, $admin, $want, 'market');
$is('may begin', [[], 'fine'], [$plan['stops'], $plan['worlds']]);
$is('begins at once', 'went through', $refused(function () use (&$id, $server, $admin, $want): void { $id = Versions::begin($server, $admin, $want, 'market'); }));
if (! isset($id)) { exit(1); }
$look = Versions::look($server, $id);
$is('begun', ['change', 'running', 'fabric', null], [$look['kind'], $look['status'], $look['to']['software'], $look['reason']]);
$is('one at a time', 'busy', $refused(fn () => Versions::begin($server, $admin, $want, 'market')));
$is('not undoable yet', false, Versions::undoable($server, $id));
$other = Server::query()->whereKeyNot($server->id)->first();
$is('not of another server', null, Versions::look($other, $id));
$is('cancelled', [true, 1], [Versions::cancel($server, $admin, $id), Change::query()->whereKey($id)->where('cancel', true)->count()]);
Change::query()->whereKey($id)->update(['status' => 'cancelled']);
$is('there is nothing to go back to', 'nothing', $refused(fn () => Versions::back($server, $admin, $id, 'market')));
// A panel may well have the egg of Quilt; without it there is no way there.
$quilt = Pterodactyl\Models\Egg::query()->where('script_install', 'like', '%quiltmc%')->exists();
if (! $quilt) {
    $is('no egg with the installer of Quilt', 'none', Versions::eggMissing($server, 'quilt'));
}
$is('Paper needs none', null, Versions::eggMissing($server, 'paper'));

echo $wrong ? "$wrong of $asked wrong\n" : "$asked asked, 0 wrong\n";
exit($wrong ? 1 : 0);
