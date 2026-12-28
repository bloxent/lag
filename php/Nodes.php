<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Node;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\NodeClient;
use Throwable;

/** Questions about a whole machine, and leaving a machine alone that does not answer. */
final class Nodes
{
    private const int REST = 300;

    /** One question for all servers of a node. @return array<string, array{state: string, use: array<string, mixed>}> by uuid */
    public static function servers(Node $node): array
    {
        $all = [];
        foreach ((array) DaemonConnection::forNode($node)->request('GET', '/api/servers')->json() as $one) {
            if (is_array($one) && is_string($one['configuration']['uuid'] ?? null)) {
                $all[$one['configuration']['uuid']] = ['state' => (string) ($one['state'] ?? ''), 'use' => (array) ($one['utilization'] ?? [])];
            }
        }

        return $all;
    }

    /** @return array{threads: int, memory: int} what the machine has, memory in MiB */
    public static function machine(Node $node): array
    {
        return Cache::remember("lag:machine:$node->id", 3600, function () use ($node): array {
            $system = NodeClient::forNode($node)->systemInformation(2)['system'] ?? [];

            return ['threads' => (int) ($system['cpu_threads'] ?? 0), 'memory' => intdiv((int) ($system['memory_bytes'] ?? 0), 1_048_576)];
        });
    }

    /** Only a node that could not be reached at all, or not in time, is left alone. An error it answers with says nothing about its other servers. */
    public static function noAnswer(Throwable $problem): bool
    {
        for ($one = $problem; $one !== null; $one = $one->getPrevious()) {
            if ($one instanceof DaemonConnectionException && $one->getPrevious() instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    public static function leaveOut(int $node): void
    {
        Cache::put("lag:silent:$node", true, self::REST);
    }

    public static function leftOut(int $node): bool
    {
        return Cache::has("lag:silent:$node");
    }
}
