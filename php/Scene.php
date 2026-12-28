<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

/** Everything that is known about one server now, gathered once and used by every page. */
final class Scene
{
    /** A log larger than this is not read: only what the console still shows counts then. */
    private const int LOG = 2_000_000;

    /** How long back the log is looked at for causes. */
    private const int BACK = 3600;

    /** A closer look older than this says little about now. */
    public const int OLD = 1800;

    /** @return array<string, mixed> */
    public static function of(Server $server): array
    {
        $console = new Console($server);
        $use = $console->use();
        $files = new ServerFiles($server);
        $software = Place::software($server, $files);
        $running = $use['state'] === 'running';
        // A server that has just come up answers nobody yet.
        $reading = $running && $use['up'] >= 5 ? Ticks::of($server, $software, $console) : null;
        $events = $running ? self::events($server, $files, $console, $use['up']) : [];
        $behind = count(array_filter($events, fn (array $one): bool => $one['kind'] === 'behind' && $one['at'] > time() - 900));
        $verdict = ! $running ? 'off' : ($reading === null ? ($behind > 0 ? 'slow' : 'unknown') : Ticks::verdict($reading, $behind));
        $picture = Closer::state($server);
        $started = time() - $use['up'];
        $good = $picture['data'] !== null && $picture['at'] > max(time() - self::OLD, $started) ? $picture['data'] : null;
        $start = Start::of($server, $files);
        $settings = Cache::remember("lag:values:$server->id", 60, function () use ($server, $files, $software): array {
            return array_map(fn (array $one): int|float|bool|string => $one['value'], (new Settings($server, $files, $software))->found);
        });
        $scene = ['verdict' => $verdict, 'reading' => ($reading['silent'] ?? false) ? null : $reading, 'use' => $use, 'heap' => $good['heap']['max'] ?? $start->heap($use['memory_limit']), 'java' => $good['java'] ?? Start::java($server),
            'collector' => $start->collector(), 'software' => $software, 'picture' => $good, 'events' => $events, 'values' => $settings];
        if ($reading !== null && ! ($reading['silent'] ?? false)) {
            self::remember($server, $verdict, $reading, $use);
        }

        return $scene;
    }

    /** @return list<array<string, mixed>> what the log says about the last hour, but not about the time before the start */
    private static function events(Server $server, ServerFiles $files, Console $console, int $up): array
    {
        $all = Cache::remember("lag:events:$server->id", 45, function () use ($server, $files, $console): array {
            $ahead = Cache::get("lag:ahead:$server->id");
            if ($ahead === null) {
                return [];
            }
            $text = rescue(fn (): ?string => $files->text('logs/latest.log', self::LOG), null, false);

            // Redis hands numbers back as text.
            return Log::events($text === null ? $console->lines() : array_map(Console::plain(...), explode("\n", $text)), (int) $ahead, time());
        });
        // The first minute after a start is busy on every server.
        $from = max(time() - self::BACK, time() - $up + 60);

        return array_values(array_filter($all, fn (array $one): bool => $one['at'] >= $from));
    }

    /** @param array<string, mixed> $reading @param array<string, mixed> $use */
    public static function remember(Server $server, string $verdict, array $reading, array $use): void
    {
        $short = self::short($reading, $use);
        DB::table('lag_seen')->updateOrInsert(['server_id' => $server->id], ['at' => $reading['at'], 'verdict' => $verdict, 'data' => json_encode($short)]);
        // The last hours for the small chart, also without the watch.
        $key = "lag:ring:$server->id";
        $ring = (array) Cache::get($key, []);
        if (($ring === [] ? 0 : end($ring)['at']) < $reading['at']) {
            $ring[] = $short;
            Cache::put($key, array_slice($ring, -120), 10800);
        }
    }

    /** @return array{at: int, tps: float, ms: float|null, p95: float|null, players: int|null, memory: int, cpu: float} */
    public static function short(array $reading, array $use): array
    {
        return ['at' => $reading['at'], 'tps' => $reading['tps'], 'ms' => Ticks::usual($reading), 'p95' => $reading['p95'], 'players' => $reading['players'], 'memory' => $use['memory'], 'cpu' => $use['cpu']];
    }

    /** @return list<array<string, mixed>> the last two hours */
    public static function ring(Server $server): array
    {
        return array_values(array_filter((array) Cache::get("lag:ring:$server->id", []), fn (array $one): bool => $one['at'] > time() - 7200));
    }
}
