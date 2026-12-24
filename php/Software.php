<?php

declare(strict_types=1);

namespace Versions;

/** What can be put on a server, and how it gets there. */
final class Software
{
    /**
     * kind:   "game" is a server with worlds, "proxy" stands in front of several.
     * loads:  the folders it loads add-ons from.
     * way:    "jar" is one file that is swapped. "egg" has an installer that runs code, so only the egg's own install script does it.
     * eula:   asks for a yes to Mojang's licence on its first start.
     */
    private const array ALL = [
        'paper' => ['name' => 'Paper', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'purpur' => ['name' => 'Purpur', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'folia' => ['name' => 'Folia', 'kind' => 'game', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => true],
        'vanilla' => ['name' => 'Vanilla', 'kind' => 'game', 'loads' => [], 'way' => 'jar', 'eula' => true],
        'fabric' => ['name' => 'Fabric', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'jar', 'eula' => true],
        'quilt' => ['name' => 'Quilt', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'egg', 'eula' => true],
        'neoforge' => ['name' => 'NeoForge', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'egg', 'eula' => true],
        'forge' => ['name' => 'Forge', 'kind' => 'game', 'loads' => ['mods'], 'way' => 'egg', 'eula' => true],
        'mohist' => ['name' => 'Mohist', 'kind' => 'game', 'loads' => ['mods', 'plugins'], 'way' => 'jar', 'eula' => true],
        'velocity' => ['name' => 'Velocity', 'kind' => 'proxy', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
        'waterfall' => ['name' => 'Waterfall', 'kind' => 'proxy', 'loads' => ['plugins'], 'way' => 'jar', 'eula' => false],
    ];

    /** Add-ons made for one of a group usually work on the others of it. Purpur and Folia are built on Paper, Quilt on Fabric. */
    private const array GROUPS = [['paper', 'purpur'], ['fabric', 'quilt']];

    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $kind,
        /** @var list<string> */
        public readonly array $loads,
        public readonly string $way,
        public readonly bool $eula,
    ) {}

    public static function find(?string $id): ?self
    {
        return isset(self::ALL[$id ?? '']) ? new self($id, ...self::ALL[$id]) : null;
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::ALL);
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (string $id): array => ['value' => $id, 'label' => self::ALL[$id]['name']], self::ids());
    }

    /**
     * What becomes of the add-ons in one folder when the server moves from one software to another.
     *
     * @return 'same'|'maybe'|'lost'
     */
    public static function addons(string $folder, ?self $from, self $to): string
    {
        if (! in_array($folder, $to->loads, true) || ($from !== null && $from->kind !== $to->kind)) {
            return 'lost';
        }
        if ($from === null) {
            return 'maybe';
        }
        if ($from->id === $to->id) {
            return 'same';
        }
        foreach (self::GROUPS as $group) {
            if (in_array($from->id, $group, true) && in_array($to->id, $group, true)) {
                return 'same';
            }
        }
        // Plugins stay plugins on Folia and Mohist, though many do not run there. Mods and proxy plugins are made for one software.
        if ($folder === 'plugins' && $to->kind === 'game') {
            return 'maybe';
        }

        return $folder === 'mods' && in_array('mohist', [$from->id, $to->id], true) && in_array('forge', [$from->id, $to->id], true) ? 'maybe' : 'lost';
    }
}
