<?php

declare(strict_types=1);

namespace Versions;

/** Version numbers and the Java they need, as far as it can be said without asking anybody. */
final class Minecraft
{
    public static function isStable(string $version): bool
    {
        return preg_match('/^\d+(\.\d+)+$/', $version) === 1;
    }

    /** Below zero when a is older. Snapshots like 24w14a have no order here: null. */
    public static function compare(string $a, string $b): ?int
    {
        if (! preg_match('/^\d+\.\d+/', $a) || ! preg_match('/^\d+\.\d+/', $b)) {
            return $a === $b ? 0 : null;
        }
        // 1.21-pre1 and 26.4-snapshot-3 come before 1.21 and 26.4. PHP knows "alpha", "beta" and "rc" but not these words.
        $tidy = static fn (string $v): string => preg_replace(['/-?snapshot-?/i', '/-?pre-?/i', '/-?rc-?/i'], ['-alpha', '-beta', '-rc'], $v);

        return version_compare($tidy($a), $tidy($b));
    }

    /** Only for the time Mojang's own list cannot be reached. */
    public static function guessJava(string $version): int
    {
        foreach (['26.1' => 25, '1.20.5' => 21, '1.18' => 17, '1.17' => 16] as $from => $java) {
            if ((self::compare($version, (string) $from) ?? -1) >= 0) {
                return $java;
            }
        }

        return 8;
    }

    /** Old software stops on a Java that is too new. Null: no known limit. */
    public static function newestJava(string $software, string $version): ?int
    {
        // Forge and what is made of it reads the classes of Java itself, so a much newer Java than they knew stops it.
        if (in_array($software, ['forge', 'neoforge', 'mohist'], true) && (self::compare($version, '1.17') ?? -1) >= 0 && (self::compare($version, '1.20.5') ?? 1) < 0) {
            return 21;
        }
        if ((Software::find($software)?->kind ?? 'game') !== 'game' || (self::compare($version, '1.17') ?? 1) >= 0) {
            return null;
        }

        return $software === 'forge' ? 8 : 16;
    }

    /** The Java inside an image, read from its name: yolks:java_21, eclipse-temurin:17-jre, "Java 8". */
    public static function javaOf(string $image, string $label = ''): ?int
    {
        foreach ([$image, $label] as $text) {
            if (preg_match('/(?:java|jdk|jre)[_\-: ]?(\d{1,2})(?!\d)/i', $text, $found) || preg_match('/(?:temurin|openjdk|corretto|zulu|liberica[\w-]*|graalvm[\w-]*):(\d{1,2})(?!\d)/i', $text, $found)) {
                return (int) $found[1];
            }
        }

        return null;
    }

    /**
     * The image of an egg that fits best: the oldest Java that is new enough.
     *
     * @param  array<string, string>  $images  name shown => image
     * @return array{image: string, label: string, java: int}|null
     */
    public static function imageFor(array $images, int $least, ?int $most): ?array
    {
        $best = null;
        foreach ($images as $label => $image) {
            $java = self::javaOf($image, (string) $label);
            if ($java !== null && $java >= $least && ($most === null || $java <= $most) && ($best === null || $java < $best['java'])) {
                $best = ['image' => $image, 'label' => (string) $label, 'java' => $java];
            }
        }

        return $best;
    }
}
