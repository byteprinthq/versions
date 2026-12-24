<?php

declare(strict_types=1);

namespace Versions;

use RuntimeException;

/** A list could not be fetched and there is no older copy of it. */
final class SourceDown extends RuntimeException
{
    /** A list outside being down is no failure of ours: the panel writes nothing down. */
    public function report(): bool
    {
        return true;
    }
}
