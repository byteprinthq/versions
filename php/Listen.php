<?php

declare(strict_types=1);

namespace Versions;

use ZipArchive;

/**
 * Makes a new proxy listen on the server's main port. The panel writes config files only as the egg says, and an egg of one proxy
 * knows nothing of the file of another: a server changed to Velocity would listen on Velocity's own port, where nobody gets in.
 * Only the port is touched. What a person wrote stays.
 */
final class Listen
{
    public const array FILES = ['velocity' => 'velocity.toml', 'waterfall' => 'config.yml'];

    /** The config file a Velocity jar writes on its first start. Null when it has none. */
    public static function bundled(string $jar): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($jar, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            return $zip->getFromName('default-velocity.toml', 100_000) ?: null;
        } finally {
            $zip->close();
        }
    }

    /** @return list<array{0: string, 1: string|null}> the lines on() wrote, each with the one it replaced; null: it was added */
    public static function changed(string $old, string $new): array
    {
        [$before, $after] = [explode("\n", $old), explode("\n", $new)];
        if (count($before) !== count($after)) {
            return [[$after[0], null]];
        }
        $lines = [];
        foreach ($after as $at => $line) {
            if ($line !== $before[$at]) {
                $lines[] = [rtrim($line, "\r"), rtrim($before[$at], "\r")];
            }
        }

        return $lines;
    }

    /** @param list<array{0: string, 1: string|null}> $lines what changed() said */
    public static function undone(string $text, array $lines): string
    {
        $all = explode("\n", $text);
        foreach ($lines as [$wrote, $was]) {
            foreach ($all as $at => $line) {
                if (rtrim($line, "\r") === $wrote) {
                    if ($was === null) {
                        unset($all[$at]);
                    } else {
                        $all[$at] = $was.(str_ends_with($line, "\r") ? "\r" : '');
                    }
                    break;
                }
            }
        }

        return implode("\n", $all);
    }

    /**
     * What the config file has to say. Null: nothing can be written.
     *
     * @param  string|null  $text  the file that is there
     * @param  string|null  $bundled  the file the new jar would write itself
     */
    public static function on(string $software, ?string $text, ?string $bundled, int $port): ?string
    {
        if ($software === 'waterfall') {
            // Waterfall fills in all that is missing.
            return $text === null ? "listeners:\n- host: 0.0.0.0:$port\n  query_port: $port\n"
                : (string) preg_replace(['/^([ \t-]*host:[ \t]*[\'"]?[^\s\'"]*:)\d+/m', '/^([ \t-]*query_port:[ \t]*)\d+/m'], '${1}'.$port, $text, 1);
        }
        $text ??= $bundled;
        if ($text === null) {
            return null;
        }
        // The line counts only before the first table.
        $parts = preg_split('/^(?=[ \t]*\[)/m', $text, 2);
        if (preg_match('/^[ \t]*bind[ \t]*=/m', $parts[0]) !== 1) {
            return "bind = \"0.0.0.0:$port\"\n$text";
        }
        $parts[0] = (string) preg_replace('/^([ \t]*bind[ \t]*=[ \t]*["\'][^"\'\r\n]*:)\d+/m', '${1}'.$port, $parts[0], 1);

        return implode('', $parts);
    }
}
