<?php
// A change to proxy software ends with the proxy listening on the server's main port, with real files on the node: the steps from the
// check of the new jar to the swap. Nothing is downloaded and nothing is started. Usage: php proxy.php <name of a server that is off>
use Illuminate\Contracts\Console\Kernel;
use Pterodactyl\Models\{Server, User};
use Versions\{Change, ServerFiles, Steps};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->firstOrFail();
$files = new ServerFiles($server);
$port = $server->allocation->port;
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};

$default = "# written by Velocity\nconfig-version = \"2.7\"\nbind = \"0.0.0.0:25565\"\nmotd = \"<#09add3>A Velocity Server\"\n\n[servers]\nlobby = \"127.0.0.1:30066\"\n\n[query]\nport = 25565\n";
$jar = function (string $main, string $made, array $more = []): string {
    $path = tempnam('/tmp', 'jar');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('META-INF/MANIFEST.MF', "Main-Class: $main\nImplementation-Version: $made\n");
    foreach ($more as $name => $text) { $zip->addFromString($name, $text); }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
};
$jars = [
    'velocity' => [$jar('com.velocitypowered.proxy.Velocity', '3.4.0 (git-x-b1)', ['default-velocity.toml' => $default]), '3.4.0'],
    'waterfall' => [$jar('net.md_5.bungee.Bootstrap', 'git:Waterfall-Bootstrap:1.21-R0.1-SNAPSHOT:x:1'), '1.21'],
];
// Moves the server from one software to another, as the queue does it after the download.
$change = function (?string $from, string $to) use ($server, $admin, $files, $jars, $app): Change {
    [$bytes, $version] = $jars[$to];
    $change = Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => 'change', 'status' => 'running',
        'steps' => ['check', 'stop', 'swap'], 'step' => 'check',
        'from' => ['software' => $from, 'name' => $from, 'jar' => 'server.jar', 'version' => null, 'egg_id' => $server->egg_id, 'image' => $server->image, 'startup' => $server->startup, 'variables' => []],
        'to' => ['software' => $to, 'name' => $to, 'version' => $version, 'build' => '1'],
        'data' => ['jar' => true, 'algo' => 'sha256', 'hash' => hash('sha256', $bytes), 'was_running' => false, 'needs' => []]]);
    $files->folder('.versions');
    $files->folder($change->folder());
    $files->write($change->folder().'/new.jar', $bytes);
    for ($i = 0; $i < 6 && $change->status === 'running'; $i++) { $app->make(Steps::class)->run($change); $change->save(); }
    $change = $change->fresh();

    return $change;
};
$read = fn (string $file): ?string => $files->has($file) ? $files->text($file) : null;
$clear = fn () => rescue(fn () => $files->remove(...array_values(array_filter(['velocity.toml', 'config.yml', '.versions'], $files->has(...)))), report: false);
$made = [];
$run = function (?string $from, string $to) use ($change, &$made, $is): void {
    $made[] = $done = $change($from, $to);
    $is("$from to $to is done", ['done', null], [$done->status, $done->note]);
};

try {
    $clear();
    $run('waterfall', 'velocity');
    $is('a new Velocity: its own file with the port of the server', str_replace('0.0.0.0:25565', "0.0.0.0:$port", $default), $read('velocity.toml'));

    $own = "# mine\nbind = '127.0.0.1:25599' # keep\nmotd = \"mine\"\n[servers]\nbind = \"1.2.3.4:1\"\n";
    $files->write('velocity.toml', $own);
    $run('waterfall', 'velocity');
    $is('a file a person wrote keeps all but the port', str_replace('25599', (string) $port, $own), $read('velocity.toml'));

    $files->write('velocity.toml', "motd = \"mine\"\n[servers]\n");
    $run('paper', 'velocity');
    $is('a file without the line gets it on top', "bind = \"0.0.0.0:$port\"\nmotd = \"mine\"\n[servers]\n", $read('velocity.toml'));

    $files->write('velocity.toml', $own);
    $run('velocity', 'velocity');
    $is('another version of the same proxy changes nothing', $own, $read('velocity.toml'));

    $clear();
    $run('velocity', 'waterfall');
    $is('a new Waterfall', "listeners:\n- host: 0.0.0.0:$port\n  query_port: $port\n", $read('config.yml'));

    $yaml = "# mine\nlisteners:\n- motd: 'host: a:1'\n  query_port: 25577\n  host: 0.0.0.0:25577\nservers:\n  lobby:\n    address: localhost:25565\n";
    $files->write('config.yml', $yaml);
    $run('velocity', 'waterfall');
    $is('config.yml keeps all but the two ports', strtr($yaml, ['0.0.0.0:25577' => "0.0.0.0:$port", 'query_port: 25577' => "query_port: $port"]), $read('config.yml'));

    // Going back gives the address of before, also when the proxy has written its file anew since; what else changed stays.
    $back = function (Change $of) use ($server, $admin, $files, $app, &$made): void {
        $files->folder($of->folder().'/old');
        $files->write($of->folder().'/old/server.jar', 'old');
        $made[] = $change = Change::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => $admin->username, 'kind' => 'back', 'status' => 'running',
            'steps' => ['swap'], 'step' => 'swap', 'from' => ['software' => $of->to['software'], 'jar' => 'server.jar'] + $of->from, 'to' => ['software' => $of->from['software']] + $of->from,
            'data' => ['of' => $of->id, 'was_running' => false, 'needs' => []]]);
        $app->make(Steps::class)->run($change);
        $change->save();
    };
    foreach ([['velocity.toml', 'velocity', $own], ['velocity.toml', 'velocity', "motd = \"mine\"\n[servers]\n"], ['config.yml', 'waterfall', $yaml]] as $i => [$file, $to, $was]) {
        $clear();
        $files->write($file, $was);
        $made[] = $done = $change($to === 'velocity' ? 'waterfall' : 'velocity', $to);
        $back($done);
        $is("back after $to, case $i", $was, $read($file));
    }
    $clear();
    $files->write('velocity.toml', $own);
    $made[] = $done = $change('waterfall', 'velocity');
    $files->write('velocity.toml', $read('velocity.toml')."added = 1\n");
    $back($done);
    $is('what was written since stays', $own."added = 1\n", $read('velocity.toml'));
} finally {
    $clear();
    foreach ($made as $one) { $one->delete(); }
}
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
