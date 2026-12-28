<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * The watched servers of one node, once a minute: one question says which of them run, then a look at the newest lines of each. Only a server whose
 * lines say that it is behind, or whose turn it is, is asked for its ticks. So a server that is fine hears nothing for minutes.
 */
final class NodeLook implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 120;

    public string $queue = 'low';

    public function __construct(private readonly int $node) {}

    public function uniqueId(): string
    {
        return (string) $this->node;
    }

    public function handle(): void
    {
        $node = Node::query()->find($this->node);
        if ($node === null) {
            return;
        }
        $end = microtime(true) + 40;
        try {
            $states = Nodes::servers($node);
            $rows = DB::table('lag_watches')->join('servers', 'servers.id', '=', 'lag_watches.server_id')->where('servers.node_id', $node->id)->orderBy('looked_at')->limit(1000)->get(['lag_watches.*', 'servers.uuid']);
            foreach ($rows as $row) {
                // Whoever is not reached now is the first the next time.
                if (microtime(true) > $end) {
                    break;
                }
                ($states[$row->uuid]['state'] ?? '') === 'running' && self::one($row);
            }
        } catch (Throwable $problem) {
            Nodes::noAnswer($problem) && Nodes::leaveOut($node->id);
            logger()->info('lag: a node could not be looked at', ['node' => $node->id, 'problem' => $problem->getMessage()]);
        }
    }

    private static function one(object $row): void
    {
        $server = Server::query()->find($row->server_id);
        if ($server === null || $server->isSuspended() || $server->status !== null || $server->transfer !== null || ! Place::fits($server) || ! Allowed::open($server) || ! Allowed::limit($server, 'watch', true) || ! Watch::stands($row, $server)) {
            return;
        }
        $now = time();
        $ahead = Cache::get("lag:ahead:$server->id");
        $behind = false;
        if ($ahead !== null) {
            $lines = (new Console($server))->lines();
            $since = max((int) $row->looked_at, $now - 180);
            $behind = array_any(Log::events($lines, (int) $ahead, $now), fn (array $one): bool => $one['kind'] === 'behind' && $one['at'] >= $since);
        }
        DB::table('lag_watches')->where('server_id', $server->id)->update(['looked_at' => $now]);
        // A server that was slow a moment ago is asked every minute, until it is fine again.
        $wait = Cache::has("lag:hot:$server->id") ? 55 : Watch::every() * 60 - 5;
        if ($behind || $row->asked_at <= $now - $wait) {
            ServerLook::dispatch($server->id);
        }
    }
}
