<?php
// 20,000 files in one folder, with the 128 MB the panel and its worker have. On a test panel with this extension, a server of its own:
// bash tests/run.sh <panel> (part "big"), or: php -d memory_limit=128M tests/big.php
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Contracts\Servers\{CreatesServers, DeletesServers};
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\{Allocation, Egg, Node, Server, User};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
ini_set('memory_limit', '128M');
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
config(['cache.limiter' => 'array']);

const MANY = 20000;
$name = 'versions big';
$clean = function () use ($name): void {
    foreach (Server::query()->where('name', $name)->get() as $old) {
        app(DeletesServers::class)->withForce()->delete($old);
    }
    Egg::query()->where('name', $name)->get()->each->delete();
    Allocation::query()->where('ip_alias', 'versionsbig')->delete();
};
$clean();
$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $what: wanted ".json_encode($want).', got '.substr((string) json_encode($got), 0, 300)."\n"; }
};
$end = function () use (&$asked, &$wrong, $clean): never {
    $clean();
    echo "$asked asked, $wrong wrong, peak ".round(memory_get_peak_usage(true) / 1048576)." MB\n";
    exit($wrong ? 1 : 0);
};
set_exception_handler(function (Throwable $problem) use (&$wrong, $end): void {
    echo $problem::class, ': ', substr($problem->getMessage(), 0, 500), "\n";
    $wrong++;
    $end();
});

$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
$egg->forceFill(['uuid' => (string) Illuminate\Support\Str::uuid(), 'name' => $name, 'docker_images' => ['Test' => '~byteprint-game:1'], 'script_install' => "#!/bin/bash\n", 'startup' => 'java -jar server.jar',
    'config_startup' => '{"done": "Done ("}', 'config_stop' => 'stop', 'config_files' => '{"server.properties": {"parser": "properties", "find": {}}}', 'features' => ['eula']])->save();
$place = Allocation::query()->forceCreate(['node_id' => Node::query()->orderBy('id')->value('id'), 'ip' => '0.0.0.0', 'ip_alias' => 'versionsbig', 'port' => 47862]);
$server = app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => $egg->startup, 'environment' => [],
    'memory' => 512, 'swap' => 0, 'disk' => 2000, 'io' => 500, 'cpu' => 200, 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 3, 'allocation_id' => $place->id, 'skip_scripts' => true]);
$until = function (callable $good, int $seconds = 180): bool {
    for ($stop = time() + $seconds; time() < $stop; usleep(500_000)) {
        if ($good()) { return true; }
    }

    return false;
};
$until(fn (): bool => $server->fresh()->status === null) || throw new RuntimeException('not installed by the node');
$server = $server->fresh();
$files = Daemon::server($server)->files();

$last = null;
$ask = function (string $how, string $path, array $body = []) use ($app, $kernel, $admin, &$server, &$last): int {
    $app->forgetScopedInstances();
    // "!/files/delete" is a route of the panel itself.
    $path = str_starts_with($path, '!') ? substr($path, 1) : "/extensions/versions$path";
    $r = Request::create("/api/client/servers/$server->uuid$path", $how, $how === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    foreach ($app['router']->getRoutes() as $route) { $route->flushController(); }
    $app['auth']->guard('web')->setUser($admin->fresh());
    $a = $kernel->handle($r);
    $last = json_decode((string) $a->getContent(), true);
    if ($a->getStatusCode() >= 400) { echo "$how $path: ", $a->getStatusCode(), ' ', substr((string) $a->getContent(), 0, 400), "\n"; }

    return $a->getStatusCode();
};
/** The queue's worker: one that died of its memory is another process afterwards. */
$worker = function (): string {
    foreach (glob('/proc/[0-9]*/cmdline') as $file) {
        if (str_contains(str_replace("\0", ' ', (string) @file_get_contents($file)), 'artisan queue:work')) { return basename(dirname($file)); }
    }

    return '';
};
$before = $worker();
/** 20,000 empty files below $folder, and what else is given, unpacked by the node from one zip. */
$fill = function (string $folder, array $more = []) use ($files, $is, $until): void {
    $path = tempnam('/tmp', 'big');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    for ($i = 0; $i < MANY; $i++) { $zip->addFromString(ltrim("$folder/f$i.dat", '/'), ''); }
    foreach ($more as $one => $content) { $zip->addFromString($one, $content); }
    $zip->close();
    $files->putContent('/fill.zip', (string) file_get_contents($path));
    unlink($path);
    try { $files->decompressFile('/', 'fill.zip'); } catch (Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException) {}
    sleep(3);
    $files->deleteFiles('/', ['fill.zip']);
};
$timed = function (string $what, callable $do): mixed {
    memory_reset_peak_usage();
    $at = microtime(true);
    $got = $do();
    printf("%s: %.1f s, peak %d MB\n", $what, microtime(true) - $at, memory_get_peak_usage(true) / 1048576);

    return $got;
};

$jar = tempnam('/tmp', 'jar');
$zip = new ZipArchive;
$zip->open($jar, ZipArchive::OVERWRITE);
$zip->addFromString('META-INF/MANIFEST.MF', "Main-Class: net.minecraft.bundler.Main\n");
$zip->addFromString('version.json', '{"id":"1.21.4"}');
$zip->close();
$fill('', ['server.jar' => (string) file_get_contents($jar)]);
unlink($jar);
$is('listed', true, $timed('20,000 files listed', fn (): bool => count((new Versions\ServerFiles($server))->in('')) > MANY));
$is('the page asks the queue', 200, $ask('GET', '/now'));
$timed('read by the queue', function () use ($until, $ask, &$last, $server): bool { return $until(function () use ($ask, &$last): bool { $ask('GET', '/now'); return ($last['state'] ?? '') !== 'reading'; }, 300); });
$is('known', 'known', $last['state'] ?? null);
$is('the worker of the queue is the same as before', $before, $worker());
$end();
