<?php
// The servers of tests/run.sh, made on the panel and its node, and taken away again with "clean". Everything that begins with "versions run" or "versionsrun-" is ours.
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\{CreatesServers, DeletesServers};
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\{Allocation, Egg, Node, Server, User};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

foreach (Server::query()->where('name', 'like', 'versions run %')->get() as $old) {
    app(DeletesServers::class)->withForce()->delete($old);
}
Egg::query()->where('name', 'like', 'versions run %')->get()->each->delete();
User::query()->where('username', 'like', 'versionsrun-%')->delete();
Allocation::query()->where('ip_alias', 'versionsrun')->delete();
if (($argv[1] ?? '') === 'clean') {
    exit("Cleaned.\n");
}

$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => 'versionsrun-person', 'email' => 'versionsrun-person@example.test', 'name_first' => 'Test', 'name_last' => 'Person', 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
$egg = function (string $name, array $more): Egg {
    $egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
    $egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => "versions run $name", 'docker_images' => ['Test' => '~byteprint-game:1'], 'script_install' => "#!/bin/bash\n",
        'config_startup' => '{"done": "Done ("}', 'config_stop' => 'stop', 'config_files' => '{}', 'features' => [], ...$more])->save();

    return $egg;
};
$place = fn (string $ip, int $port): Allocation => Allocation::query()->forceCreate(['node_id' => Node::query()->orderBy('id')->value('id'), 'ip' => $ip, 'ip_alias' => 'versionsrun', 'port' => $port]);
$make = function (string $name, Egg $egg, Allocation $at, int $disk = 1000) use ($admin): Server {
    $server = app(CreatesServers::class)->create(['name' => "versions run $name", 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => $egg->startup,
        'environment' => [], 'memory' => 512, 'swap' => 0, 'disk' => $disk, 'io' => 500, 'cpu' => 200, 'database_limit' => 0, 'allocation_limit' => 2, 'backup_limit' => 3, 'allocation_id' => $at->id, 'skip_scripts' => true]);
    for ($end = time() + 120; $server->fresh()->status !== null && time() < $end; usleep(500_000)) {
    }
    if ($server->fresh()->status !== null) {
        throw new RuntimeException("$name was not installed by the node: {$server->fresh()->status}");
    }

    return $server->fresh();
};

$server = $make('minecraft', $egg('Minecraft', ['startup' => 'java -jar server.jar', 'features' => ['eula']]), $place('0.0.0.0', 47850));
// Enough of a jar to be read: a vanilla one says its version in version.json.
$jar = tempnam('/tmp', 'jar');
$zip = new ZipArchive;
$zip->open($jar, ZipArchive::OVERWRITE);
$zip->addFromString('META-INF/MANIFEST.MF', "Main-Class: net.minecraft.bundler.Main\n");
$zip->addFromString('version.json', '{"id":"1.21.4"}');
$zip->close();
Daemon::server($server)->files()->putContent('/server.jar', (string) file_get_contents($jar));
unlink($jar);
echo "Made.\n";
