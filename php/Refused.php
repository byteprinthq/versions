<?php

declare(strict_types=1);

namespace Versions;

use RuntimeException;

/** Something cannot be done. The message is the word the page has a sentence for (resources/lang, "stop"). */
final class Refused extends RuntimeException
{
    /** A "no" to a person is no failure of the extension: the panel writes nothing down. */
    public function report(): bool
    {
        return true;
    }
}
