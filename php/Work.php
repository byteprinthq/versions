<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** One short step of a change; the next one follows by itself. */
final class Work implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    /** Steps catch their own problems. A step that runs twice sees by its number that it is not its turn any more. */
    public int $tries = 5;

    /**
     * A jar is read back in one go, because the node cannot give a part of it; at 0.6 MB a second 140 MB take four minutes. The number of a
     * job goes before that of the panel's worker (60 seconds). When the queue hands the same step out again after 90 seconds, the lock below stops it.
     */
    public const int LONGEST = 300;

    /** A large world is packed and unpacked while the node is asked and waits, fifteen minutes each at most. */
    public const int WORLD = 1900;

    public int $timeout = self::LONGEST;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $change, private readonly int $tick) {}

    public function handle(Steps $steps): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $lock = Cache::lock('versions:work:'.$this->change, $this->timeout + 20);
        if (! $lock->get()) {
            return;
        }
        try {
            $change = Change::query()->find($this->change);
            if ($change === null || $change->status !== 'running' || $change->tick !== $this->tick) {
                return;
            }
            // A worker that dies runs no catch: the try is counted before the work, so that this step is not tried for ever.
            $tried = "versions:tried:$change->id:$change->step";
            Cache::add($tried, 0, 86400);
            if (Cache::increment($tried) > 3) {
                $change->forceFill(['status' => 'failed', 'note' => 'stuck', 'finished_at' => now()])->save();

                return;
            }
            $wait = $steps->run($change);
            Cache::forget($tried);
            $change->tick++;
            $change->save();
        } finally {
            $lock->release();
        }
        if ($change->status === 'running') {
            self::next($change, $wait);
        }
    }

    public static function next(Change $change, int $seconds): void
    {
        $job = new self($change->id, $change->tick);
        $job->delay = $seconds > 0 ? $seconds : null;
        $job->timeout = $change->step === 'world' ? self::WORLD : self::LONGEST;
        dispatch($job);
    }

    /** Changes whose step got lost, because the worker was restarted. */
    private static function lost(): Builder
    {
        return Change::query()->where('status', 'running')->where('updated_at', '<', now()->subMinutes(6));
    }

    /** One small question every minute, so that nothing runs where nothing waits. False while the table is missing. */
    public static function waits(): bool
    {
        try {
            return self::lost()->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /** They go on. */
    public static function wake(): void
    {
        foreach (self::lost()->get() as $change) {
            $change->tick++;
            $change->updated_at = now();
            $change->save();
            self::next($change, 0);
        }
    }
}
