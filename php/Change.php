<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One change of a server, running or done.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $kind change or back
 * @property string $status running, done, failed or cancelled
 * @property string $step
 * @property list<string> $steps
 * @property int $percent
 * @property int $tick
 * @property array<string, mixed> $from
 * @property array<string, mixed> $to
 * @property array<string, mixed> $data
 * @property string|null $note
 * @property bool $kept
 * @property bool $cancel somebody wants it stopped; a column of its own, so that a running step does not write over it
 */
final class Change extends Model
{
    protected $table = 'versions_changes';

    protected $guarded = [];

    protected $attributes = ['percent' => 0, 'tick' => 0, 'kept' => false, 'cancel' => false, 'data' => '{}'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'from' => 'array', 'to' => 'array', 'data' => 'array', 'kept' => 'boolean', 'cancel' => 'boolean', 'finished_at' => 'datetime'];
    }

    public static function runningOn(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->where('status', 'running')->first();
    }

    /** The last thing that was changed, when its files are still there. */
    public static function undoable(Server $server): ?self
    {
        $last = self::query()->where('server_id', $server->id)->where('status', 'done')->latest('id')->first();

        return $last?->kept ? $last : null;
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    /** Whether the person who asked for this may still do all of it. */
    public function allowed(Server $server): bool
    {
        $user = $this->user();
        $needs = ['ext.versions.change', ...($this->data['needs'] ?? []), ...(in_array('backup', $this->steps, true) ? ['backup.create'] : [])];

        return $user !== null && array_filter($needs, fn (string $right): bool => ! $user->can($right, $server)) === [];
    }

    /** Where the files of this change are kept on the server. */
    public function folder(): string
    {
        return '.versions/'.$this->id;
    }

    /** What the page shows. Nothing in it that only the owner of the panel should know. */
    public function shown(): array
    {
        $about = fn (array $x): array => array_intersect_key($x, array_flip(['software', 'name', 'version', 'build']));

        return [
            'id' => $this->id, 'kind' => $this->kind, 'status' => $this->status, 'step' => $this->step, 'steps' => $this->steps, 'percent' => $this->percent,
            'note' => $this->note, 'from' => $about($this->from), 'to' => $about($this->to), 'by' => $this->user_name, 'first' => ($this->from['state'] ?? null) === 'none',
            'at' => $this->created_at?->toAtomString(), 'finished' => $this->finished_at?->toAtomString(),
            'world' => $this->keptWorld(), 'backup' => isset($this->data['backup']), 'cancel' => $this->status === 'running' && $this->cancellable(), 'cancelling' => $this->cancel,
        ];
    }

    /** Where the world that was there before this change is now. Null: the change did not move it. @return array{action: string, folder: string}|null */
    private function keptWorld(): ?array
    {
        $folder = array_find(array_column($this->data['shifted'] ?? [], 1), fn (string $name): bool => preg_match('/_(before|after)_\d+$/', $name) === 1);

        return $this->status === 'done' && $folder !== null ? ['action' => $this->data['world']['action'], 'folder' => $folder] : null;
    }

    /** Until the files are moved nothing has happened yet that would have to be undone. */
    public function cancellable(): bool
    {
        return in_array($this->step, ['fetch', 'check', 'stop', 'backup'], true);
    }
}
