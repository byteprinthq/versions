<?php

declare(strict_types=1);

namespace Versions;

use RuntimeException;

/**
 * Where the software comes from: always the people who make it, never a copy of ours.
 *
 * A version is {id, stable, java}. A build is {id, at, channel, changes}; changes is null when the source tells them only for one build at a time.
 * A file is {url, name, size, algo, hash, push}; push means the panel fetches it and hands it on, because the node cannot.
 */
final class Sources
{
    /** The only places a jar may come from, also after being sent on. */
    private const array HOSTS = ['fill-data.papermc.io', 'api.purpurmc.org', 'meta.fabricmc.net', 'piston-data.mojang.com', 'launcher.mojang.com', 'api.mohistmc.com', 'mohistmc.com'];

    private const string FILL = 'https://fill.papermc.io/v3/projects/';

    private const string PURPUR = 'https://api.purpurmc.org/v2/purpur';

    private const string FABRIC = 'https://meta.fabricmc.net/v2/versions/';

    private const string FABRIC_FILES = 'https://maven.fabricmc.net/net/fabricmc/fabric-installer/';

    private const string MOHIST = 'https://api.mohistmc.com/project/mohist/';

    private const string MOJANG = 'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json';

    private const string NEOFORGE = 'https://maven.neoforged.net/releases/net/neoforged/neoforge/maven-metadata.xml';

    private const string FORGE = 'https://maven.minecraftforge.net/net/minecraftforge/forge/maven-metadata.xml';

    private const int BUILDS = 60;

    public function __construct(private readonly Shelf $shelf) {}

    public function oldSince(): ?string
    {
        return $this->shelf->oldSince();
    }

    /** @return list<array{id: string, stable: bool, java: int|null}> newest first */
    public function versions(string $software): array
    {
        return $this->shelf->get("$software.versions", fn (): array => match ($software) {
            'paper', 'folia', 'velocity', 'waterfall' => $this->fillVersions($software),
            'purpur' => self::plain(array_reverse(Outside::json(self::PURPUR)['versions'])),
            'fabric' => array_map(fn (array $v): array => ['id' => $v['version'], 'stable' => (bool) $v['stable'], 'java' => null], Outside::json(self::FABRIC.'game')),
            'quilt' => array_map(fn (array $v): array => ['id' => $v['version'], 'stable' => (bool) $v['stable'], 'java' => null], Outside::json('https://meta.quiltmc.org/v3/versions/game')),
            'vanilla' => $this->vanillaVersions(),
            'forge' => self::plain(array_keys($this->forge())),
            'neoforge' => self::plain(array_keys($this->neoforge())),
            'mohist' => $this->mohistVersions(),
        });
    }

    /** The version to offer first: the newest finished one that has a build its makers call ready. */
    public function suggest(string $software): ?string
    {
        $stable = array_column(array_filter($this->versions($software), fn (array $v): bool => $v['stable']), 'id');
        if ($software === 'mohist') {
            // Several versions are cared for side by side, and the newest number is not the one with the newest work.
            $last = array_map(fn (string $version): string => (string) $this->builds('mohist', $version)[0]['at'], $stable);
            arsort($last);

            return $stable[array_key_first($last)] ?? null;
        }
        if (in_array($software, ['paper', 'folia', 'velocity', 'neoforge', 'forge'], true)) {
            foreach (array_slice($stable, 0, 4) as $version) {
                if (in_array('stable', array_column($this->builds($software, $version), 'channel'), true)) {
                    return $version;
                }
            }
        }
        if ($software === 'purpur') {
            $current = $this->shelf->get('purpur.current', fn (): string => (string) Outside::json(self::PURPUR)['metadata']['current']);

            return in_array($current, $stable, true) ? $current : ($stable[0] ?? null);
        }

        return $stable[0] ?? $this->versions($software)[0]['id'] ?? null;
    }

    /** @return list<array{id: string, at: string|null, channel: 'stable'|'beta'|'alpha', changes: list<string>|null}> newest first */
    public function builds(string $software, string $version): array
    {
        $this->known($software, $version);

        return match ($software) {
            'paper', 'folia', 'velocity', 'waterfall' => array_map(fn (array $b): array => array_diff_key($b, ['file' => 0]), $this->fill($software, $version)),
            'purpur' => $this->shelf->get("purpur.$version", fn (): array => array_map(
                fn (mixed $id): array => ['id' => (string) $id, 'at' => null, 'channel' => 'stable', 'changes' => null],
                array_slice(array_reverse(Outside::json(self::PURPUR."/$version")['builds']['all']), 0, self::BUILDS),
            )),
            'fabric' => $this->shelf->get('fabric.loader', fn (): array => array_map(
                fn (array $l): array => ['id' => (string) $l['version'], 'at' => null, 'channel' => $l['stable'] ? 'stable' : 'beta', 'changes' => []],
                array_slice(self::loaders(Outside::json(self::FABRIC.'loader')), 0, self::BUILDS),
            )),
            'forge' => $this->forge()[$version],
            'neoforge' => $this->neoforge()[$version],
            'mohist' => array_map(fn (array $b): array => array_diff_key($b, ['file' => 0]), $this->mohist($version)),
            // One jar for each version, and an installer that picks for itself.
            'vanilla', 'quilt' => [['id' => $version, 'at' => null, 'channel' => 'stable', 'changes' => []]],
        };
    }

    /**
     * One build with its changes.
     *
     * @return array{id: string, at: string|null, channel: string, changes: list<string>}
     */
    public function build(string $software, string $version, string $id): array
    {
        foreach ($this->builds($software, $version) as $build) {
            if ($build['id'] === $id) {
                return $software === 'purpur' ? $this->purpurBuild($version, $id)['build'] : $build;
            }
        }
        // The list shows the newest ones. A pack names exactly the one it was made with, and its makers still have it.
        if (in_array($id, $this->every($software, $version), true)) {
            return ['id' => $id, 'at' => null, 'channel' => preg_match('/alpha|beta/i', $id) ? 'beta' : 'stable', 'changes' => []];
        }

        throw new Refused('gone');
    }

    /** Every build of a mod loader for a version, also those that are too old for the list. @return list<string> */
    private function every(string $software, string $version): array
    {
        return match ($software) {
            'fabric' => $this->shelf->get('fabric.every', fn (): array => array_map(strval(...), array_column(Outside::json(self::FABRIC.'loader'), 'version'))),
            'forge' => array_values(array_filter($this->shelf->get('forge.every', fn (): array => self::listed(self::FORGE)), fn (string $id): bool => str_starts_with($id, "$version-"))),
            'neoforge' => array_values(array_filter($this->shelf->get('neoforge.every', fn (): array => self::listed(self::NEOFORGE)), fn (string $id): bool => self::neoforgeGame($id) === $version)),
            default => [],
        };
    }

    /** @return list<string> */
    private static function listed(string $url): array
    {
        preg_match_all('~<version>([^<]+)</version>~', Outside::read($url), $found);

        return $found[1];
    }

    /** The build for somebody who wants at least $want: that one if it can be had, otherwise a newer one of the same game version. Null: the one to recommend. */
    public function fitting(string $software, string $version, ?string $want): string
    {
        $known = $this->builds($software, $version);
        $best = array_find($known, fn (array $build): bool => $build['channel'] === 'stable') ?? $known[0] ?? throw new Refused('gone');
        if ($want === null || $want === '' || $software === 'quilt') {
            return $best['id'];
        }
        $want = $software === 'forge' && ! str_starts_with($want, "$version-") ? "$version-$want" : $want;
        if (in_array($want, [...array_column($known, 'id'), ...$this->every($software, $version)], true)) {
            return $want;
        }
        throw_if(version_compare($best['id'], $want) < 0, Refused::class, 'gone');

        return $best['id'];
    }

    /** @return array{url: string, name: string, size: int|null, algo: string|null, hash: string|null, push: bool} */
    public function file(string $software, string $version, string $id): array
    {
        $this->build($software, $version, $id);
        $file = match ($software) {
            'paper', 'folia', 'velocity', 'waterfall' => array_column($this->fill($software, $version), 'file', 'id')[$id],
            'mohist' => array_column($this->mohist($version), 'file', 'id')[$id],
            'purpur' => $this->purpurBuild($version, $id)['file'],
            'vanilla' => $this->mojang($version)['file'],
            'fabric' => [
                'url' => self::FABRIC.'loader/'.rawurlencode($version).'/'.rawurlencode($id).'/'.rawurlencode($this->fabricInstaller()).'/server/jar',
                'size' => null, 'algo' => null, 'hash' => null,
            ],
            default => throw new RuntimeException("$software has no jar of its own."),
        };
        self::allowed($file['url']);

        return $file + ['name' => "$software-$version-$id.jar", 'push' => $software === 'fabric'];
    }

    /** The oldest Java this version starts on. */
    public function java(string $software, string $version): int
    {
        foreach ($this->versions($software) as $known) {
            if ($known['id'] === $version && $known['java'] !== null) {
                return $known['java'];
            }
        }
        try {
            return $this->mojang($version)['java'];
        } catch (Refused|SourceDown) {
            return Minecraft::guessJava($version);
        }
    }

    /** Below zero when a is the older Minecraft. Mojang's list knows the place of every snapshot. */
    public function compare(string $a, string $b): ?int
    {
        try {
            $places = array_flip(array_column($this->versions('vanilla'), 'id'));
        } catch (SourceDown) {
            $places = [];
        }

        return isset($places[$a], $places[$b]) ? $places[$b] <=> $places[$a] : Minecraft::compare($a, $b);
    }

    /**
     * The address a file really comes from and its size. The node needs both, and follows nothing we have not looked at.
     *
     * @return array{url: string, size: int}
     */
    public function locate(string $url): array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            self::allowed($url);
            $answer = Outside::to($url)->head($url);
            if ($answer->redirect()) {
                $url = $answer->header('Location');

                continue;
            }
            $size = (int) $answer->throw()->header('Content-Length');
            throw_if($size < 1, RuntimeException::class, 'The source does not say how large the file is.');

            return ['url' => $url, 'size' => $size];
        }

        throw new RuntimeException('Sent on too often.');
    }

    /**
     * The small starter of Fabric. It is put together for every version, so there is no sum for it. But Fabric publishes the same
     * starter without a version, with a sum: apart from the one file that names the version, both have to be the same inside.
     */
    public function starter(string $version, string $loader): string
    {
        $installer = $this->fabricInstaller();
        $published = self::FABRIC_FILES."$installer/fabric-installer-$installer-server.jar";
        $body = Outside::read(self::FABRIC.'loader/'.rawurlencode($version).'/'.rawurlencode($loader).'/'.rawurlencode($installer).'/server/jar', 20);
        $known = Outside::read($published, 20);
        throw_unless(hash_equals(strtolower(substr(trim(Outside::read("$published.sha256")), 0, 64)), hash('sha256', $known)), Refused::class, 'check');
        throw_unless(Jar::isStarter($body, $known, $version, $loader), Refused::class, 'check');

        return $body;
    }

    public function size(string $url): int
    {
        return $this->shelf->get('size.'.hash('sha256', $url), fn (): int => $this->locate($url)['size'], 30 * 86400);
    }

    private static function allowed(string $url): void
    {
        $parts = parse_url($url);
        throw_unless(($parts['scheme'] ?? '') === 'https' && in_array($parts['host'] ?? '', self::HOSTS, true) && ! isset($parts['port'], $parts['user']), RuntimeException::class, 'This file does not come from where it should.');
    }

    private function known(string $software, string $version): void
    {
        throw_unless(in_array($version, array_column($this->versions($software), 'id'), true), Refused::class, 'gone');
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<array{id: string, stable: bool, java: null}>
     */
    private static function plain(array $ids): array
    {
        return array_map(fn (mixed $id): array => ['id' => (string) $id, 'stable' => Minecraft::isStable((string) $id), 'java' => null], array_values($ids));
    }

    /** The first line of a change, without the names of people and robots. @return list<string> */
    public static function changes(string $text): array
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $text))));
        // "PaperMC/Paper@26e0e634 Update ASM": the list of what came in from the project it is built on.
        $inner = array_values(array_filter(array_map(
            fn (string $line): ?string => preg_match('~^[\w.-]+/[\w.-]+@[0-9a-f]{6,40}\s+(.+)$~', $line, $found) ? $found[1] : null,
            $lines,
        )));

        // "(#14534)" and "PaperMC/Paper#14493" lead nowhere here.
        $plain = array_map(fn (string $line): string => trim((string) preg_replace('~\s*(\((?:[\w.-]+/[\w.-]+)?#\d+\)|(?:[\w.-]+/[\w.-]+)?#\d+\b)~', '', $line)), $inner ?: array_slice($lines, 0, 1));

        return array_map(fn (string $line): string => mb_strimwidth($line, 0, 200, '…'), array_slice(array_values(array_filter($plain)), 0, 30));
    }

    /** @return list<array{id: string, stable: bool, java: int|null}> */
    private function fillVersions(string $project): array
    {
        return array_map(fn (array $v): array => [
            'id' => $v['version']['id'],
            'stable' => Minecraft::isStable($v['version']['id']),
            'java' => $v['version']['java']['version']['minimum'] ?? null,
        ], Outside::json(self::FILL."$project/versions")['versions']);
    }

    /** @return list<array<string, mixed>> */
    private function fill(string $project, string $version): array
    {
        return $this->shelf->get("$project.$version", function () use ($project, $version): array {
            $builds = [];
            foreach (array_slice(Outside::json(self::FILL."$project/versions/".rawurlencode($version).'/builds'), 0, self::BUILDS) as $build) {
                // Other entries here are modules, not the server.
                $file = $build['downloads']['server:default'] ?? null;
                if ($file === null) {
                    continue;
                }
                $builds[] = [
                    'id' => (string) $build['id'],
                    'at' => $build['time'],
                    'channel' => match ($build['channel']) {
                        'STABLE', 'RECOMMENDED' => 'stable', 'BETA' => 'beta', default => 'alpha'
                    },
                    'changes' => array_merge(...array_map(fn (array $c): array => self::changes($c['message']), $build['commits'])),
                    'file' => ['url' => $file['url'], 'size' => (int) $file['size'], 'algo' => 'sha256', 'hash' => $file['checksums']['sha256']],
                ];
            }

            return $builds;
        });
    }

    /** @return array{build: array<string, mixed>, file: array<string, mixed>} */
    private function purpurBuild(string $version, string $id): array
    {
        return $this->shelf->get("purpur.$version.$id", function () use ($version, $id): array {
            $url = self::PURPUR.'/'.rawurlencode($version).'/'.rawurlencode($id);
            $build = Outside::json($url);
            throw_unless($build['result'] === 'SUCCESS', RuntimeException::class, 'This build failed.');

            return [
                'build' => [
                    'id' => $id,
                    'at' => date(DATE_ATOM, intdiv((int) $build['timestamp'], 1000)),
                    'channel' => 'stable',
                    'changes' => array_merge(...array_map(fn (array $c): array => self::changes($c['description']), $build['commits'])),
                ],
                'file' => ['url' => "$url/download", 'size' => null, 'algo' => 'md5', 'hash' => $build['md5']],
            ];
        }, 30 * 86400);
    }

    private function fabricInstaller(): string
    {
        return $this->shelf->get('fabric.installer', function (): string {
            foreach (Outside::json(self::FABRIC.'installer') as $installer) {
                if ($installer['stable']) {
                    return $installer['version'];
                }
            }
            throw new RuntimeException('No finished installer.');
        });
    }

    /** The one Fabric recommends, then the others by age. @param array<mixed> $all @return list<array<string, mixed>> */
    private static function loaders(array $all): array
    {
        usort($all, fn (array $a, array $b): int => $b['stable'] <=> $a['stable']);

        return $all;
    }

    /** @return list<array{id: string, stable: bool, java: null}> */
    private function vanillaVersions(): array
    {
        $versions = [];
        foreach ($this->manifest() as $id => $version) {
            $versions[] = ['id' => (string) $id, 'stable' => $version['type'] === 'release', 'java' => null];
        }

        return $versions;
    }

    /** @return array<string, array{type: string, url: string}> everything Mojang offers a server for, newest first */
    private function manifest(): array
    {
        return $this->shelf->get('mojang', function (): array {
            $versions = [];
            foreach (Outside::json(self::MOJANG)['versions'] as $version) {
                // Before 1.2.5 there is no server to download.
                if (in_array($version['type'], ['release', 'snapshot'], true) && $version['releaseTime'] >= '2012-03-29') {
                    $versions[$version['id']] = ['type' => $version['type'], 'url' => $version['url']];
                }
            }

            return $versions;
        });
    }

    /** @return array{java: int, file: array{url: string, size: int, algo: string, hash: string}} */
    private function mojang(string $version): array
    {
        $known = $this->manifest()[$version] ?? throw new Refused('gone');

        return $this->shelf->get("mojang.$version", function () use ($known): array {
            throw_unless(parse_url($known['url'], PHP_URL_HOST) === 'piston-meta.mojang.com', RuntimeException::class, 'Not an address of Mojang.');
            $data = Outside::json($known['url']);
            $server = $data['downloads']['server'];

            return ['java' => (int) ($data['javaVersion']['majorVersion'] ?? 8), 'file' => ['url' => $server['url'], 'size' => (int) $server['size'], 'algo' => 'sha1', 'hash' => $server['sha1']]];
        }, 30 * 86400);
    }

    /** @return array<string, list<array<string, mixed>>> Minecraft version => builds. The id is what the install script of an egg calls FORGE_VERSION. */
    private function forge(): array
    {
        return $this->shelf->get('forge', function (): array {
            $all = [];
            foreach (Outside::json('https://files.minecraftforge.net/net/minecraftforge/forge/promotions_slim.json')['promos'] as $key => $build) {
                [$version, $kind] = array_pad(explode('-', $key, 2), 2, '');
                // Older ones have other file names, which the install script does not know.
                if (! Minecraft::isStable($version) || Minecraft::compare($version, '1.12.2') < 0) {
                    continue;
                }
                $all[$version]["$version-$build"] = ['id' => "$version-$build", 'at' => null, 'channel' => $kind === 'recommended' ? 'stable' : ($all[$version]["$version-$build"]['channel'] ?? 'beta'), 'changes' => []];
            }
            uksort($all, fn (string|int|float $a, string|int|float $b): int => version_compare((string) $b, (string) $a));

            return array_map(function (array $builds): array {
                usort($builds, fn (array $a, array $b): int => version_compare($b['id'], $a['id']));

                return $builds;
            }, $all);
        });
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function neoforge(): array
    {
        return $this->shelf->get('neoforge', function (): array {
            $all = [];
            foreach (array_reverse(self::listed(self::NEOFORGE)) as $id) {
                $version = self::neoforgeGame($id);
                if ($version !== null && count($all[$version] ?? []) < self::BUILDS) {
                    $all[$version][] = ['id' => $id, 'at' => null, 'channel' => str_contains($id, '-') ? 'beta' : 'stable', 'changes' => []];
                }
            }
            uksort($all, fn (string|int|float $a, string|int|float $b): int => version_compare((string) $b, (string) $a));

            return $all;
        });
    }

    /** 21.1.100 is for 1.21.1, 21.0.5 for 1.21, 26.4.1.5-beta for 26.4.1, 26.4.0.34 for 26.4. Null: for a snapshot. */
    public static function neoforgeGame(string $id): ?string
    {
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)\.\d+(-beta)?$/', $id, $p) && (int) $p[1] >= 26) {
            return "$p[1].$p[2]".($p[3] === '0' ? '' : ".$p[3]");
        }
        if (preg_match('/^(2[01])\.(\d+)\.\d+(-beta)?$/', $id, $p)) {
            return "1.$p[1]".($p[2] === '0' ? '' : ".$p[2]");
        }

        return null;
    }

    /** @return list<array{id: string, stable: bool, java: null}> */
    private function mohistVersions(): array
    {
        $ids = array_column(Outside::json(self::MOHIST.'versions'), 'name');
        usort($ids, fn (string $a, string $b): int => version_compare($b, $a));

        // Versions still being worked on are listed without a single build.
        return self::plain(array_filter($ids, fn (string $id): bool => preg_match('/^[\d.]+$/', $id) === 1 && $this->mohist($id) !== []));
    }

    /** @return list<array<string, mixed>> */
    private function mohist(string $version): array
    {
        return $this->shelf->get("mohist.$version", fn (): array => array_map(fn (array $b): array => [
            'id' => (string) $b['id'],
            'at' => $b['build_date'],
            'channel' => 'stable',
            'changes' => self::changes($b['commit']['changelog'] ?? ''),
            'file' => ['url' => self::MOHIST."$version/builds/{$b['id']}/download", 'size' => null, 'algo' => 'sha256', 'hash' => $b['file_sha256']],
        ], array_slice(Outside::json(self::MOHIST."$version/builds"), 0, self::BUILDS)));
    }
}
