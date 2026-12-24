<?php

declare(strict_types=1);

namespace Versions;

use ZipArchive;

/** Looks into a jar and says what it is. */
final class Jar
{
    /** @return array{software: string|null, name: string|null, version: string|null, build: string|null} */
    public static function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return self::is(null);
        }
        try {
            return self::look(fn (string $file): ?string => $zip->getFromName($file, 200_000) ?: null);
        } finally {
            $zip->close();
        }
    }

    /** Whether a starter of Fabric is the published one, with nothing added but the file that names exactly this version. */
    public static function isStarter(string $starter, string $published, string $version, string $loader): bool
    {
        $ours = self::inside($starter);
        $theirs = self::inside($published);
        $names = $ours['install.properties'] ?? '';
        unset($ours['install.properties']);
        ksort($ours);
        ksort($theirs);
        $lines = array_filter(array_map(trim(...), explode("\n", $names)));
        sort($lines);

        return $theirs !== [] && $ours === $theirs && $lines === ["fabric-loader-version=$loader", "game-version=$version"];
    }

    /** @return array<string, string> name => content; empty when it is no jar or a name is in it twice */
    private static function inside(string $jar): array
    {
        $path = tempnam(sys_get_temp_dir(), 'versions');
        $zip = new ZipArchive;
        try {
            file_put_contents($path, $jar);
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                return [];
            }
            $all = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $all[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
            }
            $whole = count($all) === $zip->numFiles;
            $zip->close();

            return $whole ? $all : [];
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  callable(string): ?string  $file
     * @return array{software: string|null, name: string|null, version: string|null, build: string|null}
     */
    private static function look(callable $file): array
    {
        if (preg_match('/^fabric-loader-version=(\S+)/m', $loader = $file('install.properties') ?? '', $build)) {
            return self::is('fabric', self::match('/^game-version=(\S+)/m', $loader), $build[1]);
        }
        // Long lines of a manifest go on after a line break and a space.
        $manifest = preg_replace('/\r?\n /', '', $file('META-INF/MANIFEST.MF') ?? '');
        $main = self::match('/^Main-Class: (\S+)/m', $manifest) ?? '';
        $made = self::match('/^Implementation-Version: (.+?)\r?$/m', $manifest) ?? '';
        if (str_starts_with($main, 'com.velocitypowered.')) {
            return self::is('velocity', strtok($made, ' ') ?: null, self::match('/-b(\d+)\)/', $made));
        }
        if (str_starts_with($main, 'net.md_5.bungee')) {
            $waterfall = str_contains($made, 'Waterfall');

            return self::is($waterfall ? 'waterfall' : null, self::match('/:(\d+\.\d+(?:\.\d+)?)-R/', $made), self::match('/:(\d+)$/', $made), $waterfall ? null : 'BungeeCord');
        }
        if (str_starts_with($main, 'com.mohistmc.')) {
            return self::is('mohist', self::match('/^Git-Branch: ([\d.]+)/m', $manifest));
        }
        if (str_starts_with($main, 'org.quiltmc.')) {
            return self::is('quilt');
        }
        if (str_contains($main, 'minecraftforge')) {
            $forge = preg_match('/net\.minecraftforge:forge:((\d[\d.]*)-[^:\s]+)/', $file('bootstrap-shim.list') ?? '', $found);

            return self::is('forge', $forge ? $found[2] : null, $forge ? $found[1] : null);
        }
        // Since 1.18 the inner file carries the name: 1.21.8/folia-1.21.8.jar. Mojang's own is called "server".
        if (preg_match('~\t(\S+)\t\S*?([a-z]+)-[^/\s]+\.jar\s*$~m', $file('META-INF/versions.list') ?? '', $inner)) {
            $id = $inner[2] === 'server' ? 'vanilla' : $inner[2];

            return Software::find($id) ? self::is($id, $inner[1]) : self::is(null, $inner[1], null, ucfirst($id));
        }
        // Before that, Paper and what is built on it cannot be told apart from outside.
        if (preg_match('/^version=(\S+)/m', $file('patch.properties') ?? '', $old)) {
            return self::is('paper', $old[1]);
        }
        if (str_starts_with($main, 'net.minecraft.')) {
            return self::is('vanilla', self::match('/"id":\s*"([^"]+)"/', $file('version.json') ?? ''));
        }

        return self::is(null);
    }

    private static function match(string $pattern, string $text): ?string
    {
        return preg_match($pattern, $text, $found) ? $found[1] : null;
    }

    /** @return array{software: string|null, name: string|null, version: string|null, build: string|null} */
    public static function is(?string $software, ?string $version = null, ?string $build = null, ?string $name = null): array
    {
        return ['software' => $software, 'name' => $name ?? Software::find($software)?->name, 'version' => $version, 'build' => $build];
    }
}
