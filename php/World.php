<?php

declare(strict_types=1);

namespace Versions;

use Pterodactyl\Models\Server;
use Throwable;

/**
 * Since Minecraft 26.1 Paper keeps the settings, rules and weather of a world inside each dimension, the others keep them once for the
 * world. Paper reads the others' way and rearranges the files. The others do not read Paper's way: they refuse to start, so five files
 * are moved to where Paper's guide says (https://docs.papermc.io/paper/migration/). Before older versions, Paper kept the Nether and
 * the End beside the world, where the others do not look.
 *
 * The extension Worlds has the same rule in its Fit.php. Neither needs the other: change both.
 */
final class World
{
    public const array SHARED = ['game_rules', 'scheduled_events', 'wandering_trader', 'weather', 'world_gen_settings'];

    private const array PAPER = ['paper', 'purpur', 'folia'];

    private const array PLAIN = ['vanilla', 'fabric', 'quilt', 'neoforge', 'forge'];

    public const string INSIDE = 'dimensions/minecraft/overworld/data/minecraft';

    public const string OUTSIDE = 'data/minecraft';

    /**
     * @return array{name: string|null, layout: 'paper'|'plain'|null, apart: list<string>} name null: there is no world, or its name is
     *                                                                                    none that we touch
     */
    public static function look(ServerFiles $files): array
    {
        $name = 'world';
        if ($files->has('server.properties') && preg_match('/^level-name=(.*?)\s*$/m', $files->text('server.properties'), $found) === 1 && $found[1] !== '') {
            $name = $found[1];
        }
        if (preg_match('/^(?!\.)[\w. -]+$/D', $name) !== 1 || ! $files->has("$name/level.dat")) {
            return ['name' => null, 'layout' => null, 'apart' => []];
        }

        return [
            'name' => $name,
            'layout' => match (true) {
                $files->has("$name/".self::INSIDE.'/world_gen_settings.dat') => 'paper',
                $files->has("$name/".self::OUTSIDE.'/world_gen_settings.dat') => 'plain',
                default => null,
            },
            'apart' => array_values(array_filter(["{$name}_nether", "{$name}_the_end"], $files->has(...))),
        ];
    }

    /** The bytes of all files of a folder. Null when there are too many folders to count them while somebody waits. */
    public static function size(Server $server, string $folder): ?int
    {
        [$todo, $bytes, $looked, $until] = [[$folder], 0, 0, microtime(true) + 8];
        try {
            while ($todo !== []) {
                if (++$looked > 300 || microtime(true) > $until) {
                    return null;
                }
                $at = array_pop($todo);
                Listing::each($server, "/$at", function (array $one) use (&$todo, &$bytes, $at): void {
                    if ($one['symlink'] ?? false) {
                        return;
                    }
                    if ($one['directory'] ?? false) {
                        $todo[] = "$at/{$one['name']}";
                    } else {
                        $bytes += (int) ($one['size'] ?? 0);
                    }
                });
            }
        } catch (Throwable) {
            return null;
        }

        return $bytes;
    }

    /**
     * carry: copied and arranged for the new software. keep: the new software rearranges it itself, so a copy stays. apart: the Nether
     * and the End do not come along. Null: nothing to do.
     *
     * @param  array{name: string|null, layout: 'paper'|'plain'|null, apart: list<string>}  $world
     * @param  bool  $new  the version is 26.1 or newer
     * @return 'carry'|'keep'|'apart'|null
     */
    public static function action(array $world, ?string $software, bool $new): ?string
    {
        $plain = in_array($software, self::PLAIN, true);

        return match (true) {
            $world['name'] === null => null,
            $plain && $world['layout'] === 'paper' && $new => 'carry',
            $plain && $world['layout'] === null && $world['apart'] !== [] => 'apart',
            $new && $world['layout'] === 'plain' && in_array($software, self::PAPER, true) => 'keep',
            default => null,
        };
    }
}
