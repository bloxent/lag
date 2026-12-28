<?php

declare(strict_types=1);

namespace Lag;

/** Some minutes before and some minutes after: is the difference more than chance? */
final class Compare
{
    /** @param array<string, mixed>|false|null $reading false: the server is off; null: no answer this minute */
    public static function add(Measure $measure, array|false|null $reading, array $use): void
    {
        $data = $measure->data;
        $data['samples'] ??= [];
        $late = time() > $measure->at + $measure->minutes * 60 + 180;
        if ($reading === false) {
            $measure->update(['status' => 'failed', 'data' => ['note' => 'offline'] + $data]);

            return;
        }
        $last = end($data['samples']);
        if ($reading !== null && ! ($reading['silent'] ?? false) && ($last === false || $reading['at'] - $last['at'] >= 40)) {
            $data['samples'][] = Scene::short($reading, $use);
        }
        $done = count($data['samples']) >= $measure->minutes || $late;
        $good = count($data['samples']) >= max(2, intdiv($measure->minutes, 2));
        $measure->update(['data' => $done && ! $good ? ['note' => 'few'] + $data : $data, 'status' => $done ? ($good ? 'done' : 'failed') : 'running']);
    }

    /** @param list<array<string, mixed>> $samples @return array{tps: float|null, ms: float|null, p95: float|null, players: float|null, memory: float|null, cpu: float|null, count: int} */
    public static function middle(array $samples): array
    {
        $all = ['count' => count($samples)];
        foreach (['tps', 'ms', 'p95', 'players', 'memory', 'cpu'] as $key) {
            $some = array_values(array_filter(array_column($samples, $key), fn (mixed $one): bool => $one !== null));
            $all[$key] = $some === [] ? null : round(array_sum($some) / count($some), 2);
        }

        return $all;
    }

    /**
     * better, worse, same (the difference is no larger than what the minutes differ among themselves), or few.
     *
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return array{result: string, by: string|null, crowd: bool} crowd: the number of players was another, so it says little
     */
    public static function of(array $before, array $after): array
    {
        [$one, $two] = [self::middle($before), self::middle($after)];
        $crowd = $one['players'] !== null && $two['players'] !== null && abs($one['players'] - $two['players']) > max(1, 0.2 * max($one['players'], $two['players']));
        if ($one['count'] < 2 || $two['count'] < 2) {
            return ['result' => 'few', 'by' => null, 'crowd' => $crowd];
        }
        // Ticks per second only tell something while they are not all kept.
        $by = $one['ms'] !== null && $two['ms'] !== null ? 'ms' : 'tps';
        $off = $two[$by] - $one[$by];
        // Twice the uncertainty of the difference of both averages, and never less than what nobody could feel.
        $noise = max(2 * sqrt(self::spread($before, $by) + self::spread($after, $by)), $by === 'ms' ? max(0.5, 0.05 * $one['ms']) : 0.3);
        $better = $by === 'ms' ? $off < 0 : $off > 0;

        return ['result' => abs($off) <= $noise ? 'same' : ($better ? 'better' : 'worse'), 'by' => $by, 'crowd' => $crowd];
    }

    /** The square of the uncertainty of the average. @param list<array<string, mixed>> $samples */
    private static function spread(array $samples, string $key): float
    {
        $some = array_values(array_filter(array_column($samples, $key), fn (mixed $one): bool => $one !== null));
        $n = count($some);
        if ($n < 2) {
            return INF;
        }
        $middle = array_sum($some) / $n;

        return array_sum(array_map(fn (float|int $one): float => ($one - $middle) ** 2, $some)) / ($n - 1) / $n;
    }
}
