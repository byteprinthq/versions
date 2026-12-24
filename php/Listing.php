<?php

declare(strict_types=1);

namespace Versions;

use Closure;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use UnexpectedValueException;

/**
 * What is in a folder of a server. The panel's getDirectory() checks every entry and dies with 20,000 files in one folder, and in the
 * queue it takes the worker of the whole panel with it. So the node is asked plainly and its answer is read one entry after the other.
 */
final class Listing
{
    private const int MOST = 50_000;

    private const int LARGEST = 24 * 1024 * 1024;

    /** @param Closure(array<string, mixed>): void $take called once for every entry, which has at least a name */
    public static function each(Server $server, string $folder, Closure $take): void
    {
        $response = DaemonConnection::forNode($server->node)->request('GET', "/api/servers/$server->uuid/files/list-directory", ['query' => ['directory' => $folder]]);
        $body = trim($response->body());
        // A quote inside a name is escaped, so this counts the entries and nothing else.
        if (strlen($body) > self::LARGEST || substr_count($body, '"name":') > self::MOST) {
            throw new Refused('folder_full');
        }
        $no = fn (): DaemonConnectionException => new DaemonConnectionException(new UnexpectedValueException('Wings did not return a list of files.'), response: $response);
        $end = strlen($body) - 1;
        if ($end < 1 || $body[0] !== '[' || $body[$end] !== ']') {
            throw $no();
        }
        for ($at = 1; preg_match('/\G\s*(\{(?:[^{}"]++|"(?:[^"\\\\]++|\\\\.)*+")*+\})\s*(?:,\s*)?/', $body, $found, 0, $at) === 1; $at += strlen($found[0])) {
            $one = json_decode($found[1], true);
            if (! is_array($one) || ! is_string($one['name'] ?? null)) {
                throw $no();
            }
            $take($one);
        }
        if (trim(substr($body, $at, $end - $at)) !== '') {
            throw $no();
        }
    }
}
