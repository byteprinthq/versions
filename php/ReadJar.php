<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/** Carries the jar of a server over and looks into it. That can take a while, so no page waits for it. */
final class ReadJar implements ShouldQueue
{
    use Dispatchable;

    /** The queue hands a job out again after 90 seconds, also when it is still at work; the lock below stops the second one. */
    public int $tries = 3;

    /** Says so itself, because the panel's worker allows 60 seconds and a large jar over a slow line needs more. */
    public int $timeout = Work::LONGEST;

    public string $queue = 'standard';

    public function __construct(private readonly int $server) {}

    public function handle(Running $running): void
    {
        $server = Server::query()->find($this->server);
        $lock = Cache::lock('versions:read:'.$this->server, Work::LONGEST + 20);
        if ($server === null || ! $lock->get()) {
            return;
        }
        try {
            // Counted before the work: a jar that kills the worker is not read for ever.
            $tried = "versions:tried:$server->id";
            Cache::add($tried, 0, 86400);
            if (Cache::increment($tried) <= 3) {
                $running->learn($server);
                Cache::forget($tried);
            }
        } finally {
            $lock->release();
        }
    }
}
