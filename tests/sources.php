<?php
// Asks every real source once (without the copy the panel keeps). Usage, inside a panel: php sources.php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! class_exists(Versions\Minecraft::class)) {
    spl_autoload_register(fn (string $c) => str_starts_with($c, 'Versions\\') && is_file($f = dirname(__DIR__).'/php/'.substr($c, 9).'.php') ? require $f : null);
}
config(['cache.default' => 'array']);
Illuminate\Support\Facades\Cache::setDefaultDriver('array');
$wrong = 0;
foreach (Versions\Software::ids() as $id) {
    $sources = new Versions\Sources($app->make(Versions\Shelf::class));
    $at = microtime(true);
    try {
        $versions = $sources->versions($id);
        $version = $sources->suggest($id);
        $builds = $sources->builds($id, $version);
        $build = $sources->build($id, $version, $builds[0]['id']);
        $file = Versions\Software::find($id)->way === 'jar' ? $sources->file($id, $version, $build['id']) : null;
        $size = $file === null ? null : ($file['size'] ?? ($file['push'] ? strlen($sources->starter($version, $build['id'])) : $sources->size($file['url'])));
        printf("%-9s %3d versions, first %s, offered %s, %d builds, newest %s (%s, %d changes), Java %d, %s %s bytes, %.1f s\n", $id, count($versions), $versions[0]['id'], $version, count($builds), $build['id'], $build['channel'], count($build['changes']), $sources->java($id, $version), $file['algo'] ?? 'no sum', $size ?? '?', microtime(true) - $at);
    } catch (Throwable $e) { $wrong++; echo "WRONG $id: ", get_class($e), ' ', $e->getMessage(), ' ', basename($e->getFile()), ':', $e->getLine(), "\n"; }
}
echo $wrong === 0 ? count(Versions\Software::ids())." right\n" : "$wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
