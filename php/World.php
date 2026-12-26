<?php

declare(strict_types=1);

namespace Versions;

use Pterodactyl\Models\Server;
use Throwable;

/**
 * Since Minecraft 26.1 Paper keeps the settings, rules and weather of a world inside each dimension, the others keep them once for the
 * world. Paper reads the others' way and rearranges the files. The others do not read Paper's way: they refuse to start, so five files
 * are moved to where Paper's guide says (https://docs.papermc.io/paper/migration/). In older versions Paper keeps the Nether and the
 * End beside the world (world_nether/DIM-1), where the others do not look: they have them inside of it (world/DIM-1). So the copy they
 * get has them there. Paper itself takes them out of the world again, but only where none lie beside it.
 *
 * The extension Worlds has the same rule in its Fit.php. Neither needs the other: change both.
 */
final class World
{
    public const array SHARED = ['game_rules', 'scheduled_events', 'wandering_trader', 'weather', 'world_gen_settings'];

    private const array PAPER = ['paper', 'purpur', 'folia'];

    private const array PLAIN = ['vanilla', 'fabric', 'quilt', 'neoforge', 'forge'];

    /** Whose Nether and End lie beside the world. */
    private const array BESIDE = [...self::PAPER, 'spigot', 'bukkit'];

    /** The folder beside the world, what of it is the dimension, and where newer versions have it inside the world. */
    private const array DIMENSIONS = ['_nether' => ['DIM-1', 'the_nether'], '_the_end' => ['DIM1', 'the_end']];

    public const string INSIDE = 'dimensions/minecraft/overworld/data/minecraft';

    public const string OUTSIDE = 'data/minecraft';

    /** What the world is called here, whether it is there or not. Null: a name that is none we touch. */
    public static function name(ServerFiles $files): ?string
    {
        $name = 'world';
        if ($files->has('server.properties') && preg_match('/^level-name=(.*?)\s*$/m', $files->text('server.properties'), $found) === 1 && $found[1] !== '') {
            $name = $found[1];
        }

        return preg_match('/^(?!\.)[\w. -]+$/D', $name) === 1 ? $name : null;
    }

    /**
     * name null: there is no world, or its name is none that we touch. join: a Nether and an End beside the world that others need inside of it, as
     * [folder, dimension]. stale: such folders while the world has its own inside by now. apart: such folders of a kind we do not know.
     *
     * @param  string|null  $now  the software that has played this world last: two of a kind can lie there, and it knows only one of them
     * @return array{name: string|null, layout: 'paper'|'plain'|null, join: list<array{string, string}>, stale: list<string>, apart: list<string>}
     */
    public static function look(ServerFiles $files, ?string $now = null): array
    {
        $name = self::name($files);
        if ($name === null || ! $files->has("$name/level.dat")) {
            return ['name' => null, 'layout' => null, 'join' => [], 'stale' => [], 'apart' => []];
        }

        $layout = match (true) {
            $files->has("$name/".self::INSIDE.'/world_gen_settings.dat') => 'paper',
            $files->has("$name/".self::OUTSIDE.'/world_gen_settings.dat') => 'plain',
            default => null,
        };
        $found = ['join' => [], 'stale' => [], 'apart' => []];
        // Since 26.1 Paper has them inside as well; what lies beside such a world is a leftover.
        foreach ($layout === 'paper' ? [] : self::DIMENSIONS as $part => [$dimension, $since]) {
            $beside = $name.$part;
            if (! $files->has($beside)) {
                continue;
            }
            $inside = $files->has("$name/$dimension") || $files->has("$name/dimensions/minecraft/$since");
            if (! $files->has("$beside/$dimension")) {
                if (! $inside && $files->has("$beside/region")) {
                    $found['apart'][] = $beside;
                }
            } elseif ($inside && ($layout === 'plain' || ! in_array($now, self::BESIDE, true))) {
                $found['stale'][] = $beside;
            } else {
                $found['join'][] = [$beside, $dimension];
            }
        }

        return ['name' => $name, 'layout' => $layout] + $found;
    }

    /** Is there surely no world yet? One with a name we do not touch, or half of one, counts as a world. */
    public static function absent(ServerFiles $files): bool
    {
        $name = 'world';
        if ($files->has('server.properties') && preg_match('/^level-name=(.*?)\s*$/m', $files->text('server.properties'), $found) === 1 && $found[1] !== '') {
            $name = $found[1];
        }

        return preg_match('/^(?!\.)[\w. -]+$/D', $name) === 1 && ! $files->has($name);
    }

    /** The game version a world was last opened with, as its level.dat says (since 1.9). Null: no world, or it does not say. */
    public static function version(ServerFiles $files, ?string $name): ?string
    {
        try {
            return $name === null ? null : self::told($files->text("$name/level.dat"));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param string $packed level.dat: a compound "Version" with a string "Name" in it */
    public static function told(string $packed): ?string
    {
        $data = str_starts_with($packed, "\x1f\x8b") ? (string) @gzdecode($packed, 8_000_000) : $packed;
        $at = strpos($data, "\x0a\x00\x07Version");
        $name = $at === false ? false : strpos($data, "\x08\x00\x04Name", $at);
        if ($name === false || $name > $at + 400) {
            return null;
        }
        $said = substr($data, $name + 9, unpack('n', substr($data, $name + 7, 2))[1] ?? 0);

        return preg_match('/^[\w.+ -]{1,40}$/D', $said) === 1 ? $said : null;
    }

    /** The bytes of all files of these folders. Null when there are too many folders to count them while somebody waits. */
    public static function size(Server $server, string ...$folders): ?int
    {
        [$todo, $bytes, $looked, $until] = [$folders, 0, 0, microtime(true) + 8];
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
     * @param  array{name: string|null, layout: 'paper'|'plain'|null, join: list<array{string, string}>, stale: list<string>, apart: list<string>}  $world
     * @param  bool  $new  the version is 26.1 or newer
     * @return 'carry'|'keep'|'apart'|null
     */
    public static function action(array $world, ?string $software, bool $new): ?string
    {
        $plain = in_array($software, self::PLAIN, true);

        return match (true) {
            $world['name'] === null => null,
            $plain && $world['layout'] === 'paper' && $new => 'carry',
            $plain && $world['join'] !== [] => 'carry',
            $plain && $world['apart'] !== [] => 'apart',
            in_array($software, self::PAPER, true) && (($new && $world['layout'] === 'plain') || $world['stale'] !== []) => 'keep',
            default => null,
        };
    }

    /**
     * What else belongs to the copy of a world for this software: folders whose dimension goes into it, and folders that make room for the dimension
     * the new software takes out of it.
     *
     * @return array{join?: list<array{string, string}>, stale?: list<string>}
     */
    public static function extras(array $world, ?string $software): array
    {
        return array_filter([
            'join' => in_array($software, self::PLAIN, true) ? $world['join'] : [],
            'stale' => in_array($software, self::PAPER, true) ? $world['stale'] : [],
        ]);
    }
}
