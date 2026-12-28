<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** Says something to the server and listens for what it prints. One question at a time for a server. */
final readonly class Console
{
    public function __construct(private Server $server) {}

    /**
     * How the server is and what it uses, as the node measures it. Limits of 0 mean none.
     *
     * @return array{state: string, up: int, memory: int, memory_limit: int, cpu: float, cpu_limit: int, disk: int, disk_limit: int}
     */
    public function use(): array
    {
        $details = Daemon::server($this->server)->details();
        throw_unless(is_string($details['state'] ?? null) && $details['state'] !== '', \RuntimeException::class, 'The node did not say how the server is.');

        return self::shape($this->server, $details['state'], $details['utilization'] ?? []);
    }

    /** @param array<string, mixed> $use */
    public static function shape(Server $server, string $state, array $use): array
    {
        return ['state' => $state, 'up' => intdiv((int) ($use['uptime'] ?? 0), 1000),
            'memory' => intdiv((int) ($use['memory_bytes'] ?? 0), 1_048_576), 'memory_limit' => $server->memory > 0 ? (intdiv((int) ($use['memory_limit_bytes'] ?? 0), 1_048_576) ?: $server->memory) : 0,
            'cpu' => round((float) ($use['cpu_absolute'] ?? 0), 1), 'cpu_limit' => (int) $server->cpu,
            'disk' => intdiv((int) ($use['disk_bytes'] ?? 0), 1_048_576), 'disk_limit' => (int) $server->disk];
    }

    /**
     * Sends commands and waits until what $read finds in the new lines is there. Only commands written in this extension come here.
     *
     * @template T
     *
     * @param  list<string>  $commands
     * @param  \Closure(list<string>): (T|null)  $read
     * @return T|null null: the answer did not come or was not understood
     */
    public function ask(array $commands, \Closure $read, int $seconds = 7): mixed
    {
        return Refused::locked('lag:console:'.$this->server->id, 60, 12, function () use ($commands, $read, $seconds): mixed {
            $before = $this->lines();
            try {
                Daemon::server($this->server)->commands($commands);
            } catch (DaemonConnectionException $problem) {
                throw $problem->getStatusCode() === 502 ? new Refused('offline') : $problem;
            }
            $until = microtime(true) + $seconds;
            do {
                usleep(350_000);
                $found = $read(self::fresh($before, $this->lines()));
            } while ($found === null && microtime(true) < $until);

            return $found;
        });
    }

    /** What the console shows now, the oldest line first. @return list<string> */
    public function lines(): array
    {
        return array_values(array_map(self::plain(...), Daemon::server($this->server)->logs(100)));
    }

    /** Without colours and signs nobody sees. */
    public static function plain(string $line): string
    {
        return mb_scrub((string) preg_replace('/\e\][^\x07\e]*(?:\x07|\e\\\\)|\e\[[0-9;?]*[A-Za-z]|§[0-9a-fk-or]|[\x00-\x08\x0b-\x1f]/u', '', mb_scrub($line)));
    }

    /**
     * The lines of the second look that were not in the first.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<string>
     */
    public static function fresh(array $before, array $after): array
    {
        for ($shift = 0; $shift < count($before); $shift++) {
            $kept = count($before) - $shift;
            if ($kept <= count($after) && array_slice($before, $shift) === array_slice($after, 0, $kept)) {
                return array_slice($after, $kept);
            }
        }

        return $after;
    }
}
