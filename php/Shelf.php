<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Throwable;

/** Keeps the lists of the sources. When a source is down, the copy from last time is used and its age is told. */
final class Shelf
{
    private const int KEEP = 60 * 86400;

    /** When the oldest copy used in this request was fetched, because its source did not answer. */
    private ?int $old = null;

    /**
     * @template T
     *
     * @param  callable(): T  $ask
     * @return T
     */
    public function get(string $key, callable $ask, ?int $seconds = null): mixed
    {
        $key = 'versions:list2:'.$key;
        // Read fresh: the queue worker would keep the settings of its start for its whole life.
        $seconds ??= 3600 * max(1, (int) (new ExtensionSettings('versions'))->get('hours', 6));
        $kept = Cache::get($key);
        if (is_array($kept) && $kept['at'] > time() - $seconds) {
            return $kept['data'];
        }
        // A source that is down is not asked again by everybody who opens the page.
        if (! Cache::has("$key:down")) {
            try {
                $data = $ask();
                Cache::put($key, ['at' => time(), 'data' => $data], self::KEEP);

                return $data;
            } catch (Throwable $problem) {
                Cache::put("$key:down", true, 60);
                logger()->warning("Versions: $key could not be fetched: ".$problem->getMessage());
            }
        }
        if (! is_array($kept)) {
            throw new SourceDown($key);
        }
        $this->old = min($this->old ?? PHP_INT_MAX, $kept['at']);

        return $kept['data'];
    }

    public function oldSince(): ?string
    {
        return $this->old === null ? null : date(DATE_ATOM, $this->old);
    }
}
