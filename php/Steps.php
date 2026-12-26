<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Servers\ChangesServerEgg;
use Pterodactyl\Contracts\Servers\ReinstallsServers;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Contracts\Servers\UpdatesServerDockerImage;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\ServerVariable;
use RuntimeException;
use Throwable;

/**
 * The work of a change, step by step. Every step can run again without harm: it looks at what is there and does only what is missing.
 * The new file is fetched and checked while the server still runs, so that it stands still only for the backup and the swap.
 */
final class Steps
{
    /** What belongs to the software besides its jar. Kept with it, so that the way back is complete. */
    private const array PARTS = [Running::ARGUMENTS, 'libraries/net/minecraftforge', 'libraries/net/neoforged', 'quilt-server-launcher.properties'];

    /** The installer of Quilt moves its own libraries here and stops when a folder of that name is there already, as every Paper has one. */
    private const string LIBRARIES = 'libraries';

    private const int NEXT = 0;

    private const int WAIT = 3;

    /** Seconds until a server that does not stop, a download that stands still or a start without an end is given up. */
    private const int STOP = 180;

    private const int STALL = 90;

    private const int START = 300;

    private const int INSTALL = 3600;

    private const int BACKUP = 4 * 3600;

    private Server $server;

    private ServerFiles $files;

    public function __construct(
        private readonly Sources $sources,
        private readonly Eggs $eggs,
        private readonly SendsServerPower $power,
        private readonly ReinstallsServers $reinstall,
        private readonly ChangesServerEgg $changeEgg,
        private readonly UpdatesServerDockerImage $changeImage,
        private readonly UpdatesServerVariable $changeVariable,
        private readonly InitiatesBackups $backups,
    ) {}

    /** @return int seconds to wait before the next step */
    public function run(Change $change): int
    {
        $server = $change->server();
        if ($server === null) {
            return self::NEXT;
        }
        $this->server = $server;
        $this->files = new ServerFiles($server);
        // What is written down on the way belongs to the person who asked for it.
        if (($user = $change->user()) !== null) {
            Auth::setUser($user);
        }
        try {
            // Asked for during the last step before the swap: it still counts, because nothing is swapped yet.
            if ($change->cancel && ($change->cancellable() || ($change->step === 'swap' && ! ($change->data['swapping'] ?? false)))) {
                $this->undo($change, 'cancelled', 'cancelled');

                return self::NEXT;
            }
            throw_if($server->isSuspended() || $server->transfer !== null, Refused::class, 'busy');
            // Rights can be taken away while a change runs. Until the files are swapped it then ends; after that it is brought to an end,
            // because half a change is worse for the server than a whole one.
            throw_unless(($change->data['swapping'] ?? false) || $change->allowed($server), Refused::class, 'rights');

            return $this->{$change->step}($change);
        } catch (Refused $problem) {
            $this->undo($change, 'failed', $problem->getMessage());
        } catch (Throwable $problem) {
            // The node or a source may be away for a moment.
            $again = ($change->data['again'] ?? 0) + 1;
            if ($again <= 5) {
                $this->remember($change, ['again' => $again]);

                return self::WAIT * $again;
            }
            report($problem);
            $this->undo($change, 'failed', $change->step);
        } finally {
            Auth::forgetGuards();
        }

        return self::NEXT;
    }

    private function fetch(Change $change): int
    {
        $want = $change->to;
        $new = $change->folder().'/new.jar';
        if (! isset($change->data['size'])) {
            $file = $this->sources->file($want['software'], $want['version'], $want['build']);
            $this->files->folder('.versions');
            $this->files->folder($change->folder());
            if ($file['push']) {
                $body = $this->sources->starter($want['version'], $want['build']);
                $this->files->write($new, $body);
                $this->remember($change, ['size' => strlen($body), 'algo' => 'sha256', 'hash' => hash('sha256', $body)]);

                return $this->forward($change);
            }
            $found = $this->sources->locate($file['url']);
            throw_if($file['size'] !== null && $file['size'] !== $found['size'], RuntimeException::class, 'The file has another size than announced.');
            $this->remember($change, ['size' => $found['size'], 'algo' => $file['algo'], 'hash' => $file['hash'], 'got' => 0, 'moved' => time()]);
            try {
                $this->remember($change, ['pull' => $this->files->pull($found['url'], $change->folder(), 'new.jar')]);
            } catch (DaemonConnectionException $problem) {
                // The owner of the node can switch off downloads (api.disable_remote_download).
                throw str_contains($problem->getMessage(), 'not currently enabled') ? new Refused('pull') : $problem;
            }

            return self::WAIT;
        }
        $got = $this->files->in('/'.$change->folder())['new.jar']['size'] ?? 0;
        $size = $change->data['size'];
        if ($got >= $size) {
            return $this->forward($change);
        }
        if ($got > ($change->data['got'] ?? 0)) {
            $this->remember($change, ['got' => $got, 'moved' => time()]);
        } elseif (time() - ($change->data['moved'] ?? 0) > self::STALL) {
            throw new Refused('fetch');
        }
        $change->percent = max($change->percent, min(40, (int) (40 * $got / $size)));

        return self::WAIT;
    }

    /** The file is read back from the node: what counts is what really lies there. */
    private function check(Change $change): int
    {
        $data = $change->data;
        $found = $this->files->borrow($change->folder().'/new.jar', fn (string $path): array => Running::read($path) + ['hash' => hash_file($data['algo'], $path), 'config' => Listen::bundled($path)]);
        if (! hash_equals($data['hash'], $found['hash'])) {
            throw new Refused('check');
        }
        // And it has to be what was asked for, whatever its hash is.
        $want = $change->to;
        $same = $found['software'] === $want['software'] || ($found['software'] === 'paper' && in_array($want['software'], ['purpur', 'folia'], true));
        // Waterfall is numbered by what it lets in, and snapshots of Mojang call themselves by other names.
        $version = $found['version'] === null || in_array($want['software'], ['vanilla', 'waterfall'], true) || $found['version'] === $want['version'];
        if (! $same || ! $version) {
            throw new Refused('check');
        }
        $change->to = ['sha' => $found['sha']] + $want;
        $this->remember($change, ['config' => $found['config']]);

        return $this->forward($change);
    }

    private function stop(Change $change): int
    {
        if ($this->state() === 'offline') {
            return $this->forward($change);
        }
        if (! isset($change->data['stopping'])) {
            $this->power->send($this->server, 'stop');
            $this->remember($change, ['stopping' => time()]);
        } elseif (time() - $change->data['stopping'] > self::STOP) {
            // Nobody is thrown out by force here: that can damage a world.
            throw new Refused('stop');
        }

        return self::WAIT;
    }

    private function backup(Change $change): int
    {
        if (! isset($change->data['backup'])) {
            $name = $this->server->name.': '.trim(($change->from['name'] ?? '').' '.($change->from['version'] ?? ''));
            try {
                $backup = $this->backups->initiate($this->server, mb_strimwidth($name, 0, 190));
            } catch (Throwable $problem) {
                report($problem);
                throw new Refused('backup');
            }
            $this->remember($change, ['backup' => $backup->uuid, 'backup_name' => $backup->name, 'since' => time()]);

            return self::WAIT;
        }
        $backup = Backup::query()->where('uuid', $change->data['backup'])->first();
        if ($backup?->completed_at !== null && $backup->is_successful) {
            return $this->forward($change);
        }
        if ($backup === null || $backup->completed_at !== null || time() - $change->data['since'] > self::BACKUP) {
            throw new Refused('backup');
        }

        return self::WAIT * 2;
    }

    private function swap(Change $change): int
    {
        // Somebody may have started it again during a long backup.
        if ($this->state() !== 'offline') {
            throw_if(($change->data['restarted'] ?? 0) > 0, Refused::class, 'started');
            $this->remember($change, ['restarted' => 1, 'stopping' => null]);
            $change->step = 'stop';

            return self::NEXT;
        }
        $folder = $change->folder();
        if (! isset($change->data['swapping'])) {
            $this->remember($change, ['swapping' => true]);
            $change->save();
        }
        $this->files->folder('.versions');
        $this->files->folder($folder);
        $this->files->folder("$folder/old");

        $this->settings($change);
        $jar = $this->eggs->jar($this->server->startup, $this->server->egg, $this->server);

        // First everything of the old software goes away, then the new comes in.
        $kept = $this->files->in("/$folder/old");
        $source = $change->kind === 'back' ? '.versions/'.$change->data['of'].'/old' : null;
        if (! ($change->data['cleared'] ?? false)) {
            if (! isset($change->data['whole'])) {
                $this->remember($change, ['whole' => $source === null ? ($change->to['software'] ?? null) === 'quilt' : $this->files->has("$source/".self::LIBRARIES)]);
                $change->save();
            }
            foreach (array_unique(array_filter([$change->from['jar'], $jar, ...self::parts($change)])) as $part) {
                $name = str_replace('/', '__', $part);
                if (! isset($kept[$name]) && $this->files->has($part)) {
                    $this->files->move($part, "$folder/old/$name");
                }
            }
            $this->remember($change, ['cleared' => true]);
            $change->save();
        }
        if ($source !== null) {
            foreach (array_keys($this->files->in('/'.$source)) as $name) {
                $this->files->move("$source/$name", self::place((string) $name));
            }
            throw_if($this->files->in('/'.$source) !== [], Refused::class, 'swap');
        } elseif ($change->data['jar'] ?? true) {
            throw_if($jar === null, Refused::class, 'swap');
            if (isset($this->files->in('/'.$folder)['new.jar'])) {
                $this->files->move("$folder/new.jar", $jar);
            }
            throw_unless($this->files->has($jar), Refused::class, 'swap');
        }
        $this->listen($change);
        if ($change->kind === 'back') {
            $this->unlisten(Change::query()->find($change->data['of'])?->data['listened'] ?? null);
        }

        return $this->forward($change);
    }

    /** Another proxy than before listens on the server's main port. */
    private function listen(Change $change): void
    {
        $software = $change->to['software'] ?? '';
        $file = Listen::FILES[$software] ?? null;
        $port = $this->server->allocation?->port;
        if ($file === null || $port === null || $software === ($change->from['software'] ?? null)) {
            return;
        }
        $old = $this->files->has($file) ? $this->files->text($file) : null;
        $new = Listen::on($software, $old, $change->data['config'] ?? null, $port);
        if ($new !== null && $new !== $old) {
            $this->files->write($file, $new);
            if ($old !== null) {
                $this->remember($change, ['listened' => ['file' => $file, 'lines' => Listen::changed($old, $new)]]);
            }
        }
    }

    /** @return list<string> */
    private static function parts(Change $change): array
    {
        $whole = $change->data['whole'] ?? false;

        return $whole ? [self::LIBRARIES, ...array_values(array_filter(self::PARTS, fn (string $part): bool => ! str_starts_with($part, self::LIBRARIES.'/')))] : self::PARTS;
    }

    /** Folders are kept under a flat name: libraries__net__neoforged. */
    private static function place(string $kept): string
    {
        foreach (self::PARTS as $part) {
            if (str_replace('/', '__', $part) === $kept) {
                return $part;
            }
        }

        return $kept;
    }

    /** Egg, image, start command and variables. */
    private function settings(Change $change): void
    {
        $to = $change->to;
        $server = $this->server;
        if ($change->kind === 'back') {
            self::settle($server, $to, $this->changeEgg);
            $this->server = Server::query()->findOrFail($server->id);

            return;
        }
        if (isset($to['egg_id']) && $to['egg_id'] !== $server->egg_id) {
            $server = $this->changeEgg->change($server, Egg::query()->findOrFail($to['egg_id']), true);
            Activity::event('server:versions.egg')->subject($server)->property(['egg' => $server->egg->name])->log();
        }
        if (isset($to['image']) && $to['image'] !== $server->image) {
            $server = $this->changeImage->update($server, $to['image']);
        }
        foreach ($server->egg->variables as $variable) {
            $value = $to['variables'][$variable->env_variable] ?? null;
            if ($value !== null && $server->resolvedVariables()->firstWhere('id', $variable->id)?->server_value !== $value) {
                $this->changeVariable->update($server, $variable->id, $value);
            }
        }
        $this->server = Server::query()->findOrFail($server->id);
    }

    /** Runs the install script of the egg in the container the node makes for it. The panel never runs an installer. */
    private function install(Change $change): int
    {
        if (! isset($change->data['installing'])) {
            $this->beginInstalling();
            $this->remember($change, ['installing' => time()]);
            $change->save();

            return self::WAIT * 2;
        }
        if ($this->server->status === Server::STATUS_INSTALLING) {
            throw_if(time() - $change->data['installing'] > self::INSTALL, Refused::class, 'install');

            return self::WAIT * 2;
        }
        throw_if($this->server->status !== null, Refused::class, 'install');

        return $this->forward($change);
    }

    /** Whoever suspends the server at this very moment is not written over: the row is held from the look until the panel's own writing is done. */
    private function beginInstalling(): void
    {
        $this->server = DB::transaction(function (): Server {
            $server = Server::query()->lockForUpdate()->findOrFail($this->server->id);
            throw_if($server->isSuspended() || $server->transfer !== null, Refused::class, 'busy');

            return $this->reinstall->reinstall($server);
        });
    }

    private function start(Change $change): int
    {
        $software = Software::find($change->to['software'] ?? null);
        if ($software?->eula && ! $this->eulaAccepted()) {
            // The yes to Mojang's licence belongs to the person. The panel asks for it in the console.
            return $this->finish($change, 'eula');
        }
        if ($this->state() === 'offline') {
            $this->power->send($this->server, 'start');
        }
        $this->remember($change, ['starting' => time()]);

        return $this->forward($change);
    }

    /** Whether it really comes up. If not, nothing is turned back by itself: the console says more than we know. */
    private function watch(Change $change): int
    {
        $state = $this->state();
        $since = time() - $change->data['starting'];
        if ($state === 'running') {
            return $this->finish($change, null);
        }
        if ($state === 'offline' && ($since > 45 || ($change->data['seen'] ?? false))) {
            return $this->finish($change, 'crashed');
        }
        if ($state !== 'offline') {
            $this->remember($change, ['seen' => true]);
        }

        return $since > self::START ? $this->finish($change, 'slow') : self::WAIT;
    }

    private function forward(Change $change): int
    {
        $this->remember($change, ['again' => 0]);
        $place = array_search($change->step, $change->steps, true);
        $next = $change->steps[$place + 1] ?? null;
        if ($next === null) {
            return $this->finish($change, null);
        }
        $change->step = $next;
        $change->percent = max($change->percent, ['check' => 42, 'stop' => 48, 'backup' => 55, 'swap' => 70, 'install' => 75, 'start' => 90, 'watch' => 94][$next] ?? 0);

        return self::NEXT;
    }

    private function finish(Change $change, ?string $note): int
    {
        // Without an old file, on a server that had none, there is nothing to go back to.
        $kept = $this->files->in('/'.$change->folder().'/old') !== [] || isset($change->data['shifted']);
        $change->forceFill(['status' => 'done', 'percent' => 100, 'note' => $note, 'kept' => $kept, 'finished_at' => now()]);
        $about = fn (array $x): string => implode(' ', array_unique(array_filter([$x['name'] ?? '?', $x['version'] ?? null, $x['build'] ?? null])));
        Activity::event('server:versions.'.$change->kind)->subject($this->server)->property(['from' => $about($change->from), 'to' => $about($change->to)])->log();
        // One way back is kept. Older files would only fill the disk.
        rescue(function () use ($change): void {
            $old = array_filter(array_keys($this->files->in('/.versions')), fn (string|int $name): bool => (string) $name !== (string) $change->id);
            if ($old !== []) {
                $this->files->remove(...array_map(fn (string|int $name): string => ".versions/$name", $old));
            }
        });
        Change::query()->where('server_id', $change->server_id)->whereKeyNot($change->id)->update(['kept' => false]);

        return self::NEXT;
    }

    /** Puts everything back as it was and says why. */
    private function undo(Change $change, string $status, string $note): void
    {
        try {
            if (isset($change->data['pull'])) {
                rescue(fn () => $this->files->stopPull($change->data['pull']), report: false);
            }
            if ($change->data['swapping'] ?? false) {
                $this->restore($change);
            }
            $this->worldBack($change);
            $this->clean($change);
            if (($change->data['was_running'] ?? false) && isset($change->data['stopping']) && $this->state() === 'offline') {
                $this->power->send($this->server, 'start');
            }
        } catch (Throwable $problem) {
            report($problem);
            // The old files are still in the folder of this change; the page says where.
            $note = ($change->data['swapping'] ?? false) ? 'stuck' : $note;
        }
        $change->forceFill(['status' => $status, 'note' => $note, 'finished_at' => now()]);
        if ($status === 'failed') {
            Activity::event('server:versions.failed')->subject($this->server)->property(['to' => trim(($change->to['name'] ?? '').' '.($change->to['version'] ?? ''))])->log();
        }
    }

    /**
     * The world, after the server was stopped and before any file is swapped. The one from before is never written into: it gets
     * another name, and what the new software gets is a copy, or nothing.
     */
    private function world(Change $change): int
    {
        if ($this->state() !== 'offline') {
            $change->step = 'stop';

            return self::NEXT;
        }
        $want = $change->data['world'];
        if ($want['action'] === 'restore') {
            foreach ($want['folders'] as $kept => $name) {
                if ($this->files->has($kept)) {
                    $this->shift($change, $name, "{$name}_after_{$change->id}");
                    $this->shift($change, $kept, $name);
                }
            }
        } elseif ($want['action'] === 'fresh') {
            foreach (['', '_nether', '_the_end'] as $part) {
                $this->shift($change, $want['name'].$part, "{$want['name']}{$part}_before_{$change->id}");
            }
        } elseif (! ($change->data['copied'] ?? false)) {
            $this->copy($change, $want['name']);
        }
        if (in_array($want['action'], ['carry', 'keep'], true)) {
            foreach ($want['stale'] ?? [] as $folder) {
                $this->shift($change, $folder, "{$folder}_before_{$change->id}");
            }
            // Each one in a turn of its own: large ones take minutes.
            if ($this->join($change, $want['name'], $want['join'] ?? [])) {
                return self::NEXT;
            }
        }
        if ($want['action'] === 'carry' && $this->files->has("{$want['name']}/".World::INSIDE.'/world_gen_settings.dat')) {
            $this->arrange($want['name']);
        }

        return $this->forward($change);
    }

    /**
     * Copies one dimension that lies beside the world into the copy of the world. The one beside it is only read.
     *
     * @param  list<array{string, string}>  $all
     * @return bool whether there was one to do
     */
    private function join(Change $change, string $name, array $all): bool
    {
        [$folder, $dimension] = array_find($all, fn (array $one): bool => ! in_array($one[0], $change->data['joined'] ?? [], true)) ?? [null, null];
        if ($folder === null) {
            return false;
        }
        if ($this->files->has("$folder/$dimension")) {
            $archive = $this->pack($change, $dimension, $folder);
            $this->remember($change, ['joining' => ["$folder/$archive", "$name/$archive"]]);
            $change->save();
            if ($this->files->has("$name/$dimension")) {
                $this->files->remove("$name/$dimension");
            }
            $this->files->move("$folder/$archive", "$name/$archive");
            $this->files->decompress($archive, "/$name");
            throw_unless($this->files->has("$name/$dimension"), Refused::class, 'world');
            $this->files->remove("$name/$archive");
        }
        $this->remember($change, ['joined' => [...$change->data['joined'] ?? [], $folder], 'joining' => null, 'again' => 0]);

        return true;
    }

    private function copy(Change $change, string $name): void
    {
        $kept = "{$name}_before_{$change->id}";
        if (! in_array([$name, $kept], $change->data['shifted'] ?? [], true)) {
            // Somebody's own folder of that name is not ours to replace.
            throw_if($this->files->has($kept), Refused::class, 'world');
            $this->remember($change, ['archive' => $this->pack($change, $name)]);
            $this->shift($change, $name, $kept);
        }
        // Half a copy from a try before. The whole world is under the other name.
        if ($this->files->has($name) && $this->files->has($kept)) {
            $this->files->remove($name);
        }
        $this->files->decompress($change->data['archive']);
        $this->remember($change, ['copied' => true]);
        $change->save();
        $this->files->remove($change->data['archive']);
    }

    /** Packs a folder. A worker that dies while the node packs never learns the name: what is new since then is thrown away before the next try. */
    private function pack(Change $change, string $name, string $in = ''): string
    {
        $this->unpacked($change);
        $this->remember($change, ['packing' => ['in' => $in, 'there' => $this->archives($in)]]);
        $change->save();
        $archive = $this->files->compress($name, "/$in");
        $this->remember($change, ['packing' => null]);

        return $archive;
    }

    private function unpacked(Change $change): void
    {
        $was = $change->data['packing'] ?? null;
        $left = $was === null ? [] : array_diff($this->archives($was['in']), $was['there']);
        if ($left !== []) {
            $this->files->remove(...array_map(fn (string $one): string => ltrim("{$was['in']}/$one", '/'), array_values($left)));
        }
    }

    /** @return list<string> */
    private function archives(string $in): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys($this->files->in("/$in"))), fn (string $name): bool => preg_match('/^archive-.+\.tar\.gz$/', $name) === 1));
    }

    private function arrange(string $name): void
    {
        $this->files->folder("$name/data");
        $this->files->folder("$name/".World::OUTSIDE);
        foreach (World::SHARED as $file) {
            $from = "$name/".World::INSIDE."/$file.dat";
            $to = "$name/".World::OUTSIDE."/$file.dat";
            if ($this->files->has($from)) {
                if ($this->files->has($to)) {
                    $this->files->remove($to);
                }
                $this->files->move($from, $to);
            }
        }
    }

    /** Renames a folder. Written down first, so that it can be taken back wherever the change stops. */
    private function shift(Change $change, string $from, string $to): void
    {
        $moved = $change->data['shifted'] ?? [];
        if (! $this->files->has($from) && ! in_array([$from, $to], $moved, true)) {
            return;
        }
        if (! in_array([$from, $to], $moved, true)) {
            $this->remember($change, ['shifted' => [...$moved, [$from, $to]]]);
            $change->save();
        }
        if ($this->files->has($from) && ! $this->files->has($to)) {
            $this->files->move($from, $to);
        }
    }

    private function worldBack(Change $change): void
    {
        $moved = $change->data['shifted'] ?? [];
        $want = $change->data['world'] ?? [];
        $this->unpacked($change);
        foreach ($change->data['joining'] ?? [] as $archive) {
            if ($this->files->has($archive)) {
                $this->files->remove($archive);
            }
        }
        // The copy goes, because the whole world is still there under the other name. One that was started on stays, aside.
        if (in_array($want['action'] ?? null, ['carry', 'keep'], true) && $moved !== [] && $this->files->has($want['name']) && $this->files->has($moved[0][1])) {
            isset($change->data['starting']) ? $this->files->move($want['name'], "{$want['name']}_after_{$change->id}") : $this->files->remove($want['name']);
        }
        foreach (array_reverse($moved) as [$from, $to]) {
            if ($this->files->has($to) && ! $this->files->has($from)) {
                $this->files->move($to, $from);
            }
        }
        if (isset($change->data['archive']) && $this->files->has($change->data['archive'])) {
            $this->files->remove($change->data['archive']);
        }
    }

    /** The address a change wrote goes back to what it was, wherever it still stands as written. @param array<string, mixed>|null $listened */
    private function unlisten(?array $listened): void
    {
        if ($listened !== null && $this->files->has($listened['file'])) {
            $now = $this->files->text($listened['file']);
            $was = Listen::undone($now, $listened['lines']);
            if ($was !== $now) {
                $this->files->write($listened['file'], $was);
            }
        }
    }

    private function restore(Change $change): void
    {
        $this->unlisten($change->data['listened'] ?? null);
        $folder = $change->folder();
        $server = $this->server;
        // A failed install script would lock the server, though it is whole again after this.
        if (in_array($server->status, [Server::STATUS_REINSTALL_FAILED, Server::STATUS_INSTALL_FAILED], true) && isset($change->data['installing'])) {
            $server->forceFill(['status' => null])->save();
        }
        $jar = $this->eggs->jar($server->startup, $server->egg, $server);
        $kept = array_map(strval(...), array_keys($this->files->in("/$folder/old")));
        $cleared = $change->data['cleared'] ?? false;
        foreach (array_unique(array_filter([$jar, $change->from['jar'], ...self::parts($change)])) as $part) {
            $name = str_replace('/', '__', $part);
            // Only what the change itself brought goes away: something old that was never moved stays.
            if (($cleared || in_array($name, $kept, true)) && $this->files->has($part)) {
                if ($change->kind === 'back') {
                    $this->files->move($part, ".versions/{$change->data['of']}/old/$name");
                } else {
                    $this->files->remove($part);
                }
            }
            if (in_array($name, $kept, true)) {
                $this->files->move("$folder/old/$name", $part);
            }
        }
        self::settle($server, $change->from, $this->changeEgg);
    }

    /** Egg, start command, image and stored values exactly as they were. @param array<string, mixed> $was */
    private static function settle(Server $server, array $was, ChangesServerEgg $changeEgg): void
    {
        if ($was['egg_id'] !== $server->egg_id && ($egg = Egg::query()->find($was['egg_id'])) !== null) {
            $server = $changeEgg->change($server, $egg);
        }
        $server->forceFill(['startup' => $was['startup'], 'image' => $was['image']])->save();
        foreach ($server->egg->variables as $variable) {
            $value = $was['variables'][$variable->env_variable] ?? null;
            $stored = ServerVariable::query()->where('server_id', $server->id)->where('variable_id', $variable->id);
            $value === null ? $stored->delete() : $stored->updateOrCreate(['server_id' => $server->id, 'variable_id' => $variable->id], ['variable_value' => $value]);
        }
    }

    private function clean(Change $change): void
    {
        $all = array_map(strval(...), array_keys($this->files->in('/.versions')));
        if (in_array((string) $change->id, $all, true)) {
            $this->files->remove(count($all) === 1 ? '.versions' : $change->folder());
        }
    }

    private function eulaAccepted(): bool
    {
        return $this->files->has('eula.txt') && preg_match('/^\s*eula\s*=\s*true\s*$/mi', $this->files->text('eula.txt')) === 1;
    }

    private function state(): string
    {
        return (string) (json_decode((string) json_encode(Daemon::server($this->server)->details()), true)['state'] ?? 'offline');
    }

    /** @param array<string, mixed> $facts */
    private function remember(Change $change, array $facts): void
    {
        $change->data = array_filter($facts + $change->data, fn (mixed $x): bool => $x !== null);
    }
}
