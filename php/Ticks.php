<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * The numbers a server gives about its ticks, asked with the commands its program has. A reading:
 * way, tps (last minute), tps5, tps15, mean, median, p95, max (milliseconds of a tick, last minute), rate (ticks per second it aims at), frozen, players, most, at.
 * What the program does not say is null; nothing is worked out except where "counted" says so.
 */
final class Ticks
{
    private const array ASKS = ['spark' => ['spark tps'], 'paper' => ['tps', 'mspt'], 'tps' => ['tps'], 'folia' => ['tps'], 'query' => ['tick query'], 'forge' => ['forge tps'], 'neoforge' => ['neoforge tps']];

    public const array NONE = ['tps' => null, 'tps5' => null, 'tps15' => null, 'mean' => null, 'median' => null, 'p95' => null, 'max' => null, 'rate' => 20.0, 'frozen' => false, 'counted' => false, 'players' => null, 'most' => null];

    /** @param array{id: string, version: string|null, spark: bool, ...} $software @return list<string> */
    public static function ways(array $software): array
    {
        $query = Place::from($software['version'], '1.20.3') ? ['query'] : [];

        return match ($software['id']) {
            'paper', 'purpur' => ['spark', 'paper', ...$query],
            'folia' => ['folia'],
            'spigot' => $software['spark'] ? ['spark', 'tps', ...$query] : ['tps', ...$query],
            'forge' => $software['spark'] ? ['spark', 'forge', ...$query] : ['forge', ...$query],
            'neoforge' => $software['spark'] ? ['spark', 'neoforge', ...$query] : ['neoforge', ...$query],
            'fabric', 'quilt' => $software['spark'] ? ['spark', ...$query] : $query,
            default => $query,
        };
    }

    /** What the program could give more: the page says it where there is only a total. */
    public static function more(array $software): ?string
    {
        return match (true) {
            in_array($software['id'], ['paper', 'purpur'], true), $software['spark'] => null,
            in_array($software['id'], ['spigot', 'forge', 'neoforge', 'fabric', 'quilt'], true) => 'spark',
            $software['id'] === 'vanilla' => 'paper',
            default => null,
        };
    }

    /**
     * Asks once and remembers the answer for a moment, whoever asks. Null: this program gives no numbers. With "silent": it did not answer in time.
     *
     * @return array<string, mixed>|null
     */
    public static function of(Server $server, array $software, Console $console, int $old = 25): ?array
    {
        $key = "lag:ticks:$server->id";
        $have = Cache::get($key);
        if (is_array($have) && time() - $have['at'] < $old) {
            return isset($have['none']) ? null : $have;
        }
        // Two people looking at once ask once: whoever waited finds the answer of the other.
        return Refused::locked("lag:asking:$server->id", 60, 20, function () use ($server, $software, $console, $old, $key): ?array {
            $have = Cache::get($key);
            if (is_array($have) && time() - $have['at'] < $old) {
                return isset($have['none']) ? null : $have;
            }
            $found = self::ask($server, $software, $console);
            Cache::put($key, $found ?? ['none' => true, 'at' => time()], 300);

            return $found;
        });
    }

    private static function ask(Server $server, array $software, Console $console): ?array
    {
        foreach (self::ways($software) as $way) {
            $closed = "lag:noway:$server->id:$way";
            if (Cache::has($closed)) {
                continue;
            }
            $extra = 0;
            $lines = [];
            $found = $console->ask([...self::ASKS[$way], 'list'], function (array $new) use ($way, &$extra, &$lines): ?array {
                $lines = $new;
                $said = self::read($way, $new);
                if ($said !== null) {
                    // The answer about the players comes right behind; without it the numbers stand alone.
                    return $said['players'] !== null || ++$extra > 3 ? $said : null;
                }

                return self::unknown($new) ? ['unknown' => true] : null;
            });
            $now = time();
            foreach (array_reverse($lines) as $line) {
                if (($clock = Log::clock($line)) !== null) {
                    Cache::put("lag:ahead:$server->id", Log::ahead($clock, $now), 86400);
                    break;
                }
            }
            if ($found === null) {
                // It knows the command or it hangs: both are no reason to ask the next one.
                return ['silent' => true, 'at' => $now] + self::NONE + ['way' => $way];
            }
            if (isset($found['unknown'])) {
                Cache::put($closed, true, 3600);

                continue;
            }

            return $found + ['at' => $now];
        }
        // No numbers from this program. What the log says can still be placed in time once the clock of the server is known.
        if (! Cache::has("lag:ahead:$server->id")) {
            $clock = $console->ask(['list'], fn (array $new): ?int => $new === [] ? null : Log::clock(end($new)));
            $clock === null || Cache::put("lag:ahead:$server->id", Log::ahead($clock, time()), 86400);
        }

        return null;
    }

    /** @param list<string> $lines */
    private static function unknown(array $lines): bool
    {
        return array_any($lines, fn (string $line): bool => preg_match('/Unknown (?:or incomplete )?command|Incorrect argument for command|^Unknown command/i', Log::message($line)) === 1);
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, mixed>|null
     */
    public static function read(string $way, array $lines): ?array
    {
        $all = array_map(Log::message(...), $lines);
        // spark answers from a thread of its own: the answer to "list", or whatever else happens, can stand in the middle of it.
        $own = array_filter($all, fn (string $line): bool => $way === 'spark' ? str_contains($line, '[⚡]') : preg_match('/\bThere are \d+ (?:of a max|out of)/', $line) !== 1);
        $text = implode("\n", array_map(fn (string $line): string => trim((string) preg_replace('/^\[⚡\]\s*/u', '', $line)), $own));
        $n = '\*?(\d+(?:\.\d+)?)';
        $one = [];
        if ($way === 'spark') {
            if (preg_match("/TPS from last 5s, 10s, 1m, 5m, 15m:\s+$n, $n, $n, $n, $n/", $text, $part) !== 1) {
                return null;
            }
            $one = ['tps' => (float) $part[3], 'tps5' => (float) $part[4], 'tps15' => (float) $part[5]];
            // It writes three blocks; the last says how busy the processor is.
            if (! str_contains($text, '(process)')) {
                return null;
            }
            if (preg_match("~Tick durations[^:\n]*:\s+$n/$n/$n/$n;\s+$n/$n/$n/$n~", $text, $part) === 1) {
                $one += ['median' => (float) $part[6], 'p95' => (float) $part[7], 'max' => (float) $part[8]];
            }
        } elseif ($way === 'paper' || $way === 'tps') {
            if (preg_match("/TPS from last 1m, 5m, 15m: $n, $n, $n/", $text, $part) !== 1) {
                return null;
            }
            $one = ['tps' => (float) $part[1], 'tps5' => (float) $part[2], 'tps15' => (float) $part[3]];
            if ($way === 'paper') {
                if (preg_match("~Server tick times[^:]*:\s+\S?\s*$n/$n/$n, $n/$n/$n, $n/$n/$n~u", $text, $part) !== 1) {
                    return null;
                }
                $one += ['mean' => (float) $part[7], 'max' => (float) $part[9]];
            }
        } elseif ($way === 'folia') {
            // Every region has ticks of its own; the slowest one is what people feel.
            if (preg_match("/Lowest Region TPS: $n/", $text, $part) !== 1) {
                return null;
            }
            $one = ['tps' => (float) $part[1]];
        } elseif ($way === 'query') {
            if (preg_match("/Average time per tick: $n ?ms/", $text, $part) !== 1) {
                return null;
            }
            $one = ['mean' => (float) $part[1]];
            $one['rate'] = preg_match("/Target tick rate: $n/", $text, $part) === 1 ? (float) $part[1] : 20.0;
            if (preg_match("/P50: $n ?ms\s+P95: $n ?ms\s+P99: $n ?ms/", $text, $part) === 1) {
                $one += ['median' => (float) $part[1], 'p95' => (float) $part[2]];
            }
            $one['frozen'] = preg_match('/^The game is frozen/m', $text) === 1;
            // The game does not say how many ticks it managed. That follows from how long one takes.
            $one += ['tps' => round(min($one['rate'], 1000 / max(0.1, $one['mean'])), 1), 'counted' => true];
        } else {
            if (preg_match("/Overall: Mean tick time: $n ms\. Mean TPS: $n/", $text, $part) === 1) {
                $one = ['mean' => (float) $part[1], 'tps' => (float) $part[2]];
            } elseif (preg_match("~Overall: $n TPS \($n ms/tick\)~", $text, $part) === 1) {
                $one = ['mean' => (float) $part[2], 'tps' => (float) $part[1]];
            } else {
                return null;
            }
        }
        if (preg_match('/^(?:System chat: )?There are (\d+)\D+(\d+)/m', implode("\n", $all), $part) === 1) {
            $one += ['players' => (int) $part[1], 'most' => (int) $part[2]];
        }
        $one['tps'] = min($one['tps'], $one['rate'] ?? 20.0);

        return $one + ['way' => $way] + self::NONE;
    }

    /** How long a usual tick takes: the middle one where it is known, else the average. */
    public static function usual(array $reading): ?float
    {
        return $reading['median'] ?? $reading['mean'];
    }

    /** fine, sometimes, slow, frozen, silent. @param array<string, mixed> $reading */
    public static function verdict(array $reading, int $behind = 0): string
    {
        if ($reading['silent'] ?? false) {
            return 'silent';
        }
        if ($reading['frozen']) {
            return 'frozen';
        }
        $room = 1000 / max(0.1, $reading['rate']);
        $part = fn (string $key): float => ($reading[$key] ?? $reading['rate']) / max(0.1, $reading['rate']);

        return match (true) {
            $part('tps') < 0.9, (self::usual($reading) ?? 0) > $room => 'slow',
            $part('tps') < 0.975, $part('tps5') < 0.975, ($reading['p95'] ?? 0) > $room, $behind > 0 => 'sometimes',
            default => 'fine',
        };
    }
}
