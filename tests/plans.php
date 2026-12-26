<?php
// With Plans: what this extension does with a stand-in for \Plans\Plans. Writes nothing, needs no node.
// Run in a panel container, from a copy of this folder: php tests/plans.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Versions\\') && is_file($f = dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($c, 9)).'.php') ? require $f : null);
// The stand-in stands before the panel starts, so that an installed Plans is never asked. Without Plans = not enabled.
eval('namespace Plans; class Plans { public static function open($e, $s): bool { return $GLOBALS["open"]; } public static function limit($e, $s, $k): mixed { return $GLOBALS["wire"][$k] ?? null; } }');
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$GLOBALS['enabled'] = [];
$app->instance(Pterodactyl\Services\Extensions\ExtensionRepository::class, new class extends Pterodactyl\Services\Extensions\ExtensionRepository
{
    public function __construct() {}
    public function enabled(): Illuminate\Support\Collection { return collect($GLOBALS['enabled']); }
    // The settings of the owner are not under test: every setting has its default.
    public function settings(string $id): Pterodactyl\Services\Extensions\ExtensionSettings { return new Pterodactyl\Services\Extensions\ExtensionSettings('wire-none'); }
});

$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$server = new Pterodactyl\Models\Server;
$server->forceFill(['id' => 987654321, 'uuid' => '00000000-0000-4000-8000-00000000wire', 'egg_id' => 1]);
/** Plans is installed from here on, saying what is given here. */
$plans = function (array $plan = [], bool $open = true): void {
    $GLOBALS['enabled'] = ['plans' => true];
    $GLOBALS['wire'] = $plan;
    $GLOBALS['open'] = $open;
};
$defaults = json_decode((string) file_get_contents(dirname(__DIR__).'/plans.json'), true)['limits'];
use Versions\{Allowed, Eggs, Plan, Refused, Software, VersionsController};

// A stand-in for the lists from outside.
eval('namespace Versions; final class Sources {
    public function versions(string $s): array { return [["id" => "1.21", "stable" => true, "java" => null], ["id" => "1.22-pre1", "stable" => false, "java" => null]]; }
    public function builds(string $s, string $v): array { return [["id" => "9", "at" => null, "channel" => "beta", "changes" => []], ["id" => "8", "at" => null, "channel" => "stable", "changes" => []]]; }
    public function build(string $s, string $v, string $b): array { return $this->builds($s, $v)[$b === "9" ? 0 : 1]; }
    public function suggest(string $s): ?string { return "1.21"; }
    public function compare(string $a, string $b): int { return version_compare($a, $b); }
    public function oldSince(): ?string { return null; } }');
$server->setRelation('egg', (new Pterodactyl\Models\Egg)->forceFill(['id' => 987654321, 'docker_images' => [], 'startup' => '']));
$server->egg->exists = true; // the settings of an egg are only read for one that is stored; none is stored under this number
$user = (new Pterodactyl\Models\User)->forceFill(['id' => 1, 'root_admin' => true]);
$request = new Illuminate\Http\Request;
$request->setUserResolver(fn () => $user);
$eggs = new Eggs;
$controller = (new ReflectionClass(VersionsController::class))->newInstanceWithoutConstructor();
$says = function (callable $do): string {
    try { $do(); return 'ok'; } catch (Refused $no) { return $no->getMessage(); }
};
$begin = (new ReflectionClass(Versions\Begin::class))->newInstanceWithoutConstructor();
(function (): void { $this->sources = new Versions\Sources; $this->eggs = new Versions\Eggs; })->call($begin);
(function () use ($begin): void { $this->sources = new Versions\Sources; $this->eggs = new Versions\Eggs; $this->begin = $begin; })->call($controller);
$offer = fn (string $software, ?string $version = null): string => $says(fn () => $begin->offered($server, $software, $version));
$builds = fn (): array => array_column($controller->builds($request, $server, 'paper', '1.21')->getData(true)['builds'], 'id');
$plan = (new ReflectionClass(Plan::class))->newInstanceWithoutConstructor();
(function () use ($eggs): void { $this->sources = new Versions\Sources; $this->eggs = $eggs; })->call($plan);
$change = fn (string $build): string => $says(fn () => $plan->change($server, $user, Software::find('paper'), '1.21', $build));

// Suspended between the look at the server and the moment the installation begins: the suspension stays.
Illuminate\Support\Facades\DB::beginTransaction();
$old = Pterodactyl\Models\Server::query()->orderBy('id')->firstOrFail();
Pterodactyl\Models\Server::query()->whereKey($old->id)->toBase()->update(['status' => 'suspended']);
$steps = (new ReflectionClass(Versions\Steps::class))->newInstanceWithoutConstructor();
$said = null;
try {
    (function () use ($old): void {
        $this->server = $old;
        $this->reinstall = new class implements Pterodactyl\Contracts\Servers\ReinstallsServers
        {
            public function reinstall(Pterodactyl\Models\Server $server): Pterodactyl\Models\Server
            {
                $server->fill(['status' => 'installing'])->save();

                return $server;
            }
        };
        method_exists($this, 'beginInstalling') ? $this->beginInstalling() : $this->reinstall->reinstall($this->server);
    })->call($steps);
} catch (Versions\Refused $no) {
    $said = $no->getMessage();
}
$is('a suspension of this very moment stays', ['busy', 'suspended'], [$said, Pterodactyl\Models\Server::query()->whereKey($old->id)->value('status')]);
Illuminate\Support\Facades\DB::rollBack();

$all = $eggs->offered($server->egg);
$is('without Plans: what the egg offers', $all, $eggs->allowed($server));
$is('without Plans: snapshot', 'ok', $offer('paper', '1.22-pre1'));
$is('without Plans: beta builds listed', ['9', '8'], $builds());
foreach ($defaults as $key => $one) { $is("without Plans the default of plans.json: $key", $one['default'], Allowed::limit($server, $key, $one['default'])); }

$plans(['software' => ['paper', 'vanilla'], 'experimental' => false]);
$is('only the ticked software', array_values(array_intersect($all, ['paper', 'vanilla'])), $eggs->allowed($server));
$is('other software refused', 'gone', $offer('fabric'));
$is('other software refused in the plan of a change', 'gone', $says(fn () => $plan->change($server, $user, Software::find('fabric'), '1.21', '8')));
$is('finished version', 'ok', $offer('paper', '1.21'));
$is('snapshot refused', 'gone', $offer('paper', '1.22-pre1'));
$is('only finished builds listed', ['8'], $builds());
$is('a beta build asked for by its address', 'experimental', $change('9'));
$is('one build by its address', 409, $controller->build($request, $server, 'paper', '1.21', '9')->getStatusCode());
$plans(['software' => [], 'experimental' => true]);
$is('nothing ticked: nothing offered', [], $eggs->allowed($server));

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
