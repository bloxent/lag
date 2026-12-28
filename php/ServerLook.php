<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Throwable;

/** Asks one server for its ticks, for the watch and for a measurement that runs: one question for both. */
final class ServerLook implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;

    /** The picture of a slow moment is taken at most this often: it makes spark's own profile begin anew. */
    private const int CLOSER = 1800;

    public int $tries = 1;

    public int $timeout = 45;

    public int $uniqueFor = 90;

    public string $queue = 'standard';

    public function __construct(private readonly int $server) {}

    public function uniqueId(): string
    {
        return (string) $this->server;
    }

    public function handle(): void
    {
        $server = Server::query()->find($this->server);
        $measure = Measure::query()->where('server_id', $this->server)->where('status', 'running')->first();
        $watch = Watch::on() ? DB::table('lag_watches')->where('server_id', $this->server)->first() : null;
        if ($server !== null && $watch !== null && ! Watch::stands($watch, $server)) {
            $watch = null;
        }
        if ($server === null || ($measure === null && $watch === null) || ! Place::fits($server)) {
            $measure?->update(['status' => 'failed', 'data' => ['note' => 'gone'] + $measure->data]);

            return;
        }
        try {
            $console = new Console($server);
            $use = $console->use();
            $files = new ServerFiles($server);
            $reading = $use['state'] === 'running' ? Ticks::of($server, Place::software($server, $files), $console) : null;
            $measure === null || Compare::add($measure, $use['state'] === 'running' ? $reading : false, $use);
            if ($watch !== null && $use['state'] === 'running') {
                DB::table('lag_watches')->where('server_id', $server->id)->update(['asked_at' => time()]);
                $this->watch($server, $watch, $reading, $use, $console->lines());
            }
        } catch (Throwable $problem) {
            Nodes::noAnswer($problem) && Nodes::leaveOut($server->node_id);
            $measure === null || Compare::add($measure, null, []);
            logger()->info('lag: a server could not be asked', ['server' => $server->id, 'problem' => $problem->getMessage()]);
        }
    }

    /** @param array<string, mixed>|null $said null: this program gives no numbers @param array<string, mixed> $use @param list<string> $lines */
    private function watch(Server $server, object $watch, ?array $said, array $use, array $lines): void
    {
        $now = time();
        $ahead = (int) Cache::get("lag:ahead:$server->id", 0);
        $since = max((int) $watch->asked_at, $now - Watch::every() * 60 - 60, $now - $use['up'] + 60);
        $behind = array_values(array_filter(Log::events($lines, $ahead, $now), fn (array $one): bool => $one['kind'] === 'behind' && $one['at'] >= $since));
        $reading = $said ?? Ticks::NONE;
        $silent = $reading['silent'] ?? false;
        $verdict = $said === null ? 'unknown' : Ticks::verdict($reading, count($behind));
        $silent || $said === null || Scene::remember($server, $verdict, $reading, $use);
        // Starting is slow everywhere and no slow moment.
        $slow = $use['up'] > 180 && (in_array($verdict, ['slow', 'silent'], true) || $behind !== [] || (! $silent && $verdict === 'sometimes' && ($reading['tps5'] ?? 20) < 19));
        $slow ? Cache::put("lag:hot:$server->id", true, 330) : null;
        if (! $slow) {
            if ($said === null) {
                return;
            }
            $tags = Moments::tags($server, $lines, $ahead, $now - 60, 60, $use);
            DB::table('lag_points')->insert(['server_id' => $server->id, 'at' => $now, 'data' => json_encode(Scene::short($reading, $use) + ['tags' => $tags])]);

            return;
        }
        // Where the log names the second, that is the moment. Else it lies somewhere in the time the numbers speak of.
        $at = $behind === [] ? $now : $behind[array_search(max(array_column($behind, 'ms')), array_column($behind, 'ms'), true)]['at'];
        $span = $behind === [] ? (($reading['tps'] ?? 20) < 19 || $silent || $said === null ? 60 : 300) : 0;
        $moment = Moments::keep($server, $at, ['span' => $span, 'behind' => $behind === [] ? null : max(array_column($behind, 'ms')), 'silent' => $silent, 'max' => $reading['max'], 'tps5' => $reading['tps5'],
            'memory_limit' => $use['memory_limit'], 'cpu_limit' => $use['cpu_limit'], 'up' => $use['up'], 'tags' => Moments::tags($server, $lines, $ahead, $at - $span, max(20, $span), $use), 'lines' => Moments::around($lines, $ahead, $now, $at - $span, $at)]
            + ($silent || $said === null ? ['tps' => null, 'ms' => null, 'p95' => null, 'players' => null, 'memory' => $use['memory'], 'cpu' => $use['cpu']] : Scene::short($reading, $use)));
        if ($moment->wasRecentlyCreated) {
            if ($watch->closer && ! $silent && $said !== null && Allowed::limit($server, 'closer', true) && Cache::add("lag:closed:$server->id", true, self::CLOSER)) {
                rescue(fn () => Closer::begin($server, $moment->id), report: false);
            }
            if (Cache::add("lag:told:$server->id", true, 21600)) {
                $this->tell($server, $reading);
            }
        }
    }

    /** @param array<string, mixed> $reading */
    private function tell(Server $server, array $reading): void
    {
        $facts = ['server' => $server->name, 'tps' => $reading['tps'] === null ? '?' : (string) round($reading['tps'], 1)];
        $url = url("/server/{$server->uuidShort}/lag#part=watch");
        $server->user === null || Zrzur::person($server->user, 'slow', $facts, $url);
        Zrzur::event('slow', $server, $facts, $url);
    }
}
