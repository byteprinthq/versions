<?php

// Copied from ext/versions/share, the same file in every extension that has it: change it there, not here.

declare(strict_types=1);

namespace __NAMESPACE__;

use Pterodactyl\Services\Extensions\ExtensionRepository;

/** Is the extension Versions there, and new enough to be asked? Only when this says yes may \Versions\Versions be used. */
final class Versioned
{
    /** @return 'yes'|'old'|'none' old: installed, but from before it could be asked by others */
    public static function there(int $contract = 1): string
    {
        if (! app(ExtensionRepository::class)->enabled()->has('versions') || ! class_exists(\Versions\Change::class)) {
            return 'none';
        }

        return class_exists(\Versions\Versions::class) && \Versions\Versions::CONTRACT >= $contract ? 'yes' : 'old';
    }
}
