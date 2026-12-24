<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Server;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** For the owner who removes the extension for good: takes away what it kept. The servers go on with what they run now. */
#[AsCommand('versions:forget')]
final class ForgetCommand extends Command
{
    protected $signature = 'versions:forget {--force : Do not ask}';

    protected $description = 'Delete the old files kept for the way back and the history. Do this right before you remove Versions.';

    public function handle(): int
    {
        if (Change::query()->where('status', 'running')->exists()) {
            $this->error('A change is running. Wait until it is done.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Nobody can go back to an earlier version after this. Go on?')) {
            return self::FAILURE;
        }
        $left = 0;
        foreach (Server::query()->whereIn('id', Change::query()->where('kept', true)->select('server_id'))->get() as $server) {
            try {
                (new ServerFiles($server))->remove('.versions');
            } catch (Throwable) {
                $left++;
                $this->warn("$server->name: the node did not answer. The folder .versions is still there.");
            }
        }
        Schema::dropIfExists('versions_changes');
        DB::table('migrations')->where('migration', '2026_12_23_000000_create_versions_changes_table')->delete();
        $this->info($left === 0 ? 'Done. Now remove the extension.' : 'Done, except for the servers above.');

        return self::SUCCESS;
    }
}
