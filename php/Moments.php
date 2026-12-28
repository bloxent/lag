<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Models\Server;

/** The slow moments of a server, and what they have in common. */
final class Moments
{
    /** So close together it is one moment that goes on. */
    private const int TOGETHER = 600;

    private const int LINES = 40;

    /** @param array<string, mixed> $data */
    public static function keep(Server $server, int $at, array $data): Moment
    {
        $last = Moment::query()->where('server_id', $server->id)->latest('at')->first();
        if ($last !== null && $at - ($last->data['until'] ?? $last->at) < self::TOGETHER) {
            $worse = ($data['behind'] ?? 0) > ($last->data['behind'] ?? 0) || (($last->data['behind'] ?? null) === null && ($data['tps'] ?? 0) < ($last->data['tps'] ?? 20));
            // The worst of it is shown; the time says how long it went on.
            $last->data = ['until' => max($at, $last->data['until'] ?? $last->at), 'times' => ($last->data['times'] ?? 1) + 1, 'tags' => array_values(array_unique([...$last->data['tags'], ...$data['tags']]))] + ($worse ? $data + ['picture' => $last->data['picture'] ?? null] : $last->data);
            $last->save();

            return $last;
        }

        return Moment::query()->create(['server_id' => $server->id, 'at' => $at, 'data' => $data + ['times' => 1, 'until' => $at]]);
    }

    /** The lines from a little before to a little after. @param list<string> $lines @return list<array{at: int, text: string}> */
    public static function around(array $lines, int $ahead, int $now, int $from, int $to): array
    {
        $all = [];
        $at = null;
        foreach ($lines as $line) {
            $clock = Log::clock($line);
            $at = $clock === null ? $at : Log::at($clock, $ahead, $now);
            if ($at === null || $at < $from - 30 || $at > $to + 20 || trim($line) === '' || self::ours($line)) {
                continue;
            }
            $all[] = ['at' => $at, 'text' => Log::shown(Log::message($line))];
        }

        return array_slice($all, -self::LINES);
    }

    /** Our own questions and their answers are not what happened on the server. */
    private static function ours(string $line): bool
    {
        return preg_match('~^(?:spark(?: tps| profiler [\w -]+)?|tps|mspt|list|tick query|(?:neo)?forge tps)$|\[⚡\]|^There are \d+ (?:of a max|out of)|TPS from last|Server tick times|^◴|Average time per tick|^Percentiles:|Target tick rate|^The game is running~u', trim(Log::message($line))) === 1;
    }

    /**
     * What went on at that time, in words that can be compared: save, join, pregen, memory_full, cpu_full, backup, "schedule:name", "writer:name".
     *
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $use
     * @return list<string>
     */
    public static function tags(Server $server, array $lines, int $ahead, int $at, int $long, array $use): array
    {
        $now = time();
        $tags = [];
        $in = fn (int $one): bool => $one >= $at - 20 && $one <= $at + $long;
        foreach (Log::events($lines, $ahead, $now) as $event) {
            if (in_array($event['kind'], ['save', 'join', 'pregen'], true) && $in($event['at'])) {
                $tags[$event['kind']] = true;
            }
        }
        foreach ($lines as $line) {
            $clock = Log::clock($line);
            $name = $clock !== null && $in(Log::at($clock, $ahead, $now)) && ! self::ours($line) ? Log::writer($line) : null;
            if ($name !== null && ! in_array(strtolower($name), ['spark', 'chunky'], true) && count($tags) < 20) {
                $tags["writer:$name"] = true;
            }
        }
        if ($use['memory_limit'] > 0 && $use['memory'] >= $use['memory_limit'] * 0.95) {
            $tags['memory_full'] = true;
        }
        if ($use['cpu_limit'] > 0 && $use['cpu'] >= $use['cpu_limit'] * 0.9) {
            $tags['cpu_full'] = true;
        }
        [$from, $to] = [now()->setTimestamp($at - 60), now()->setTimestamp($at + $long)];
        if (Backup::query()->where('server_id', $server->id)->where('created_at', '<=', $to)->where(fn ($some) => $some->whereNull('completed_at')->orWhere('completed_at', '>=', $from))->where('created_at', '>', $from->copy()->subHours(6))->exists()) {
            $tags['backup'] = true;
        }
        foreach (Schedule::query()->where('server_id', $server->id)->whereBetween('last_run_at', [$from, $to])->limit(5)->pluck('name') as $name) {
            $tags['schedule:'.mb_substr((string) $name, 0, 80)] = true;
        }

        return array_map(strval(...), array_keys($tags));
    }

    /**
     * What most slow moments have and the other times do not: only that says something.
     *
     * @param  list<array<string, mixed>>  $slow  at and data of each moment
     * @param  list<array<string, mixed>>  $fine  the points in between
     * @return list<array{tag: string, slow: int, all: int, fine: int, others: int, more?: array<string, int|string>}>
     */
    public static function same(array $slow, array $fine, int $ahead = 0): array
    {
        $all = count($slow);
        if ($all < 3) {
            return [];
        }
        $found = [];
        $count = function (array $some): array {
            $many = [];
            foreach ($some as $one) {
                foreach ($one['tags'] ?? [] as $tag) {
                    $many[$tag] = ($many[$tag] ?? 0) + 1;
                }
            }

            return $many;
        };
        [$in, $out, $others] = [$count($slow), $count($fine), count($fine)];
        foreach ($in as $tag => $many) {
            $share = $many / $all;
            $usual = $others === 0 ? 0 : ($out[$tag] ?? 0) / $others;
            if ($many >= 3 && $share >= 0.6 && $usual <= $share / 2) {
                $found[] = ['tag' => (string) $tag, 'slow' => $many, 'all' => $all, 'fine' => $out[$tag] ?? 0, 'others' => $others];
            }
        }
        // More players than at other times
        $players = fn (array $some): array => array_values(array_filter(array_column($some, 'players'), is_int(...)));
        [$here, $there] = [$players($slow), $players($fine)];
        if (count($here) >= 3 && count($there) >= 10) {
            [$one, $other] = [self::middle($here), self::middle($there)];
            if ($one >= $other * 1.5 + 1) {
                $found[] = ['tag' => 'many', 'slow' => count(array_filter($here, fn (int $n): bool => $n > $other)), 'all' => $all, 'fine' => 0, 'others' => $others, 'more' => ['now' => $one, 'usual' => $other]];
            }
        }
        // The same time of day, on different days
        foreach ($slow as $middle) {
            $clock = ($middle['at'] + $ahead) % 86400;
            $near = array_filter($slow, fn (array $one): bool => min($off = abs(($one['at'] + $ahead) % 86400 - $clock), 86400 - $off) <= 600);
            if (count($near) >= 3 && count($near) >= $all * 0.6 && count(array_unique(array_map(fn (array $one): int => intdiv($one['at'] + $ahead, 86400), $near))) >= 3) {
                $found[] = ['tag' => 'clock', 'slow' => count($near), 'all' => $all, 'fine' => 0, 'others' => $others, 'more' => ['at' => (int) $middle['at']]];
                break;
            }
        }
        usort($found, fn (array $one, array $other): int => $other['slow'] <=> $one['slow']);

        return array_slice($found, 0, 6);
    }

    /** @param non-empty-list<int> $some */
    private static function middle(array $some): int
    {
        sort($some);

        return $some[intdiv(count($some), 2)];
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>} the slow moments and the points in between, the oldest first; when there are too many, the oldest are left out */
    public static function known(Server $server): array
    {
        $since = time() - Watch::days() * 86400;

        return [
            Moment::query()->where('server_id', $server->id)->where('at', '>=', $since)->latest('at')->limit(500)->get()->reverse()->values()->map(fn (Moment $one): array => ['id' => $one->id, 'at' => $one->at] + $one->data)->all(),
            DB::table('lag_points')->where('server_id', $server->id)->where('at', '>=', $since)->orderByDesc('at')->limit(12_000)->pluck('data')->reverse()->values()->map(fn (string $one): array => (array) json_decode($one, true))->all(),
        ];
    }
}
