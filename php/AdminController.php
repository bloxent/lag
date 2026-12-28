<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node;
use Throwable;

/** For administrators: which servers are slow, and whether the machine under them is full. Nothing here asks a game server anything. */
final class AdminController
{
    /** What was seen longer ago is not "now". */
    private const int NOW = 1800;

    public function index(): JsonResponse
    {
        $seen = DB::table('lag_seen')->join('servers', 'servers.id', '=', 'lag_seen.server_id')->join('nodes', 'nodes.id', '=', 'servers.node_id')->where('lag_seen.at', '>', time() - self::NOW);
        $rows = (clone $seen)->whereIn('verdict', ['slow', 'sometimes', 'frozen'])->orderByRaw("CASE verdict WHEN 'slow' THEN 0 WHEN 'frozen' THEN 1 ELSE 2 END")->orderByDesc('lag_seen.at')->limit(100)
            ->get(['servers.name', 'servers.uuidShort', 'servers.node_id', 'nodes.name as node', 'lag_seen.verdict', 'lag_seen.at', 'lag_seen.data']);
        $counts = (clone $seen)->groupBy('verdict')->selectRaw('verdict, COUNT(*) as many')->pluck('many', 'verdict');
        $slow = (clone $seen)->where('verdict', 'slow')->groupBy('servers.node_id')->selectRaw('servers.node_id, COUNT(*) as many')->pluck('many', 'node_id');
        $end = microtime(true) + 12;
        $nodes = [];
        foreach (Node::query()->orderBy('name')->limit(50)->get() as $node) {
            // A machine that does not answer must not hold up the page; it is said that it did not.
            $nodes[] = ['id' => $node->id, 'name' => $node->name, 'slow' => (int) ($slow[$node->id] ?? 0)] + (microtime(true) > $end || Nodes::leftOut($node->id) ? ['silent' => true] : self::machine($node));
        }

        return new JsonResponse(['servers' => $rows->map(fn (object $one): array => ['name' => $one->name, 'id' => $one->uuidShort, 'node' => $one->node, 'verdict' => $one->verdict, 'at' => (int) $one->at] + array_intersect_key((array) json_decode($one->data, true), ['tps' => 0, 'ms' => 0, 'players' => 0, 'memory' => 0, 'cpu' => 0]))->all(),
            'counts' => ['slow' => (int) ($counts['slow'] ?? 0), 'sometimes' => (int) ($counts['sometimes'] ?? 0), 'fine' => (int) ($counts['fine'] ?? 0)],
            'watched' => DB::table('lag_watches')->count(), 'watch' => Watch::on(), 'every' => Watch::every(), 'days' => Watch::days(), 'nodes' => $nodes]);
    }

    /** @return array<string, mixed> */
    private static function machine(Node $node): array
    {
        try {
            return Cache::remember("lag:node:$node->id", 45, function () use ($node): array {
                $has = Nodes::machine($node);
                $all = Nodes::servers($node);
                $running = array_filter($all, fn (array $one): bool => $one['state'] === 'running');
                $cpu = array_sum(array_map(fn (array $one): float => (float) ($one['use']['cpu_absolute'] ?? 0), $running));
                $memory = intdiv((int) array_sum(array_map(fn (array $one): int => (int) ($one['use']['memory_bytes'] ?? 0), $running)), 1_048_576);

                return ['silent' => false, 'running' => count($running), 'cpu' => (int) round($cpu), 'threads' => $has['threads'], 'memory' => $memory, 'memory_all' => $has['memory'],
                    // Only the servers of the panel are counted: something else on the machine is not seen from here.
                    'full' => array_values(array_filter([$has['threads'] > 0 && $cpu >= $has['threads'] * 85 ? 'cpu' : null, $has['memory'] > 0 && $memory >= $has['memory'] * 0.9 ? 'memory' : null]))];
            });
        } catch (Throwable $problem) {
            Nodes::noAnswer($problem) && Nodes::leaveOut($node->id);

            return ['silent' => true];
        }
    }
}
