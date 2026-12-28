<?php

declare(strict_types=1);

namespace Lag;

/**
 * Why a server is slow, in the order of weight. A cause is only what this server itself showed: a number, a line of its log, a look of spark.
 * Everything that is only often a reason stands among the ideas and is called so. Works on plain facts, asks nobody.
 */
final class Causes
{
    /** The largest creatures and plugins named with a cause. */
    private const int NAMED = 3;

    /**
     * @param array{
     *   verdict: string, reading: array<string, mixed>|null, use: array<string, mixed>, heap: int|null, java: int|null, collector: string|null,
     *   software: array<string, mixed>, picture: array<string, mixed>|null, events: list<array<string, mixed>>, values: array<string, mixed>, generating?: bool
     * } $scene
     * @return array{causes: list<array{id: string, weight: int, about: array<string, string|int|float>, to: string|null}>, ideas: list<array{id: string, weight: int, about: array<string, string|int|float>, to: string|null}>}
     */
    public static function of(array $scene): array
    {
        [$causes, $ideas] = [[], []];
        $cause = function (string $id, int $weight, array $about = [], ?string $to = null) use (&$causes): void {
            $causes[] = compact('id', 'weight', 'about', 'to');
        };
        $idea = function (string $id, int $weight, array $about = [], ?string $to = null) use (&$ideas): void {
            $ideas[] = compact('id', 'weight', 'about', 'to');
        };
        $use = $scene['use'];
        $reading = $scene['reading'];
        $picture = $scene['picture'];
        $slow = in_array($scene['verdict'], ['slow', 'sometimes', 'silent'], true);
        $players = $reading['players'] ?? null;
        $value = fn (string $id): int|float|bool|string|null => $scene['values'][$id] ?? null;

        // Trouble of its own, slow or not
        if ($scene['verdict'] === 'frozen') {
            $cause('frozen', 100);
        }
        if ($reading !== null && $reading['rate'] != 20.0 && ! $reading['frozen']) {
            $cause('rate', 95, ['rate' => $reading['rate']]);
        }
        if ($use['disk_limit'] > 0 && $use['disk'] >= $use['disk_limit'] * 0.95) {
            $cause('disk', 90, ['now' => $use['disk'], 'most' => $use['disk_limit']]);
        }
        $out = count(array_filter($scene['events'], fn (array $one): bool => $one['kind'] === 'memory'));
        if ($out > 0) {
            $cause('memory_out', 98, ['count' => $out], 'start');
        }

        // The processor
        if ($slow && $use['cpu_limit'] > 0 && $use['cpu'] >= $use['cpu_limit'] * 0.9) {
            $cause('cpu_full', 92, ['now' => (int) round($use['cpu']), 'most' => $use['cpu_limit']]);
        } elseif ($slow && $use['cpu_limit'] > 0 && $use['cpu_limit'] < 100) {
            $idea('cpu_small', 60, ['most' => $use['cpu_limit']]);
        } elseif ($scene['verdict'] === 'slow' && $use['cpu'] >= 80 && $use['cpu'] < 160) {
            $idea('one_core', 40, ['now' => (int) round($use['cpu'])]);
        }

        // Memory: what the game may take against what the server has
        $room = $scene['heap'] !== null && $use['memory_limit'] > 0 ? $use['memory_limit'] - $scene['heap'] : null;
        if ($slow && $use['memory_limit'] > 0 && $use['memory'] >= $use['memory_limit'] * 0.97) {
            $cause('memory_full', 80, ['now' => $use['memory'], 'most' => $use['memory_limit']], 'start');
        } elseif ($room !== null && $room < max(256, $use['memory_limit'] * 0.08)) {
            // Java needs room beside the heap; without it the node ends the server.
            $idea('heap_tight', 45, ['heap' => $scene['heap'], 'most' => $use['memory_limit'], 'room' => max(0, $room)], 'start');
        }
        if ($scene['heap'] !== null && $scene['heap'] < 2048 && ($slow || $players > 5)) {
            $idea('heap_small', 50, ['heap' => $scene['heap']], 'start');
        }
        if (($picture['heap'] ?? null) !== null && $picture['heap']['max'] >= 16384 && $picture['heap']['used'] < $picture['heap']['max'] * 0.3) {
            $idea('heap_large', 15, ['heap' => $picture['heap']['max'], 'now' => $picture['heap']['used']]);
        }

        // Garbage collection, only from what spark counted
        $collectors = array_column($picture['gc'] ?? [], 'name');
        foreach ($picture['gc'] ?? [] as $gc) {
            // The parts of G1 and ZGC that work beside the game do not stop it.
            if ($gc['times'] < 1 || preg_match('/Concurrent|Cycles/i', $gc['name']) === 1) {
                continue;
            }
            $share = $gc['every'] > 0 ? $gc['ms'] / 1000 / $gc['every'] : 0;
            if ($slow && ($share >= 0.05 || $gc['ms'] >= 200)) {
                $cause('gc', 78, ['ms' => $gc['ms'], 'every' => $gc['every']], 'start');
                break;
            }
        }
        if (in_array($scene['collector'], ['serial', 'parallel'], true) || array_intersect($collectors, ['Copy', 'MarkSweepCompact', 'PS MarkSweep', 'PS Scavenge']) !== []) {
            $idea('collector', 48, [], 'start');
        } elseif ($scene['collector'] === null || $scene['collector'] === 'g1_plain') {
            $idea('flags', 22, [], 'start');
        }
        $wants = Place::java($scene['software']['version']);
        if ($wants !== null && $scene['java'] !== null && $scene['java'] < $wants) {
            $idea('java', 55, ['now' => $scene['java'], 'wants' => $wants]);
        }

        // What fills the tick, as spark saw it
        $shares = self::shares($picture);
        foreach ($picture['parts'] ?? [] as $part) {
            $share = $part['ms'] / max(0.01, $picture['ms']);
            if (! $slow || $part['id'] === 'rest' || ($share < 0.2 && $part['ms'] < ($part['id'] === 'plugin' ? 5 : 15))) {
                continue;
            }
            $about = ['ms' => $part['ms'], 'share' => (int) round($share * 100)];
            $weight = (int) min(89, 45 + $share * 50);
            match ($part['id']) {
                'plugin' => $cause('plugin', $weight, $about + ['name' => $part['name']]),
                'entities' => $cause($part['of'] === [] ? 'entities' : 'creatures', $weight, $about + ($part['of'] === [] ? [] : ['names' => implode(', ', array_column(array_slice($part['of'], 0, self::NAMED), 'name'))]) + ['count' => (int) $picture['entities']], 'settings'),
                'blocks' => $cause($part['of'] === [] ? 'blocks' : 'blocks_named', $weight, $about + ($part['of'] === [] ? [] : ['names' => implode(', ', array_column(array_slice($part['of'], 0, self::NAMED), 'name'))]), 'settings'),
                default => $cause($part['id'], $weight, $about, $part['id'] === 'functions' ? null : 'settings'),
            };
        }

        // The log
        $behind = array_values(array_filter($scene['events'], fn (array $one): bool => $one['kind'] === 'behind'));
        $near = fn (string $kind, array $one): bool => array_any($scene['events'], fn (array $other): bool => $other['kind'] === $kind && abs($other['at'] - $one['at']) <= 10);
        if ($behind !== []) {
            $about = ['count' => count($behind), 'ms' => max(array_column($behind, 'ms'))];
            $saves = count(array_filter($behind, fn (array $one): bool => $near('save', $one)));
            if (count($behind) >= 2 && $saves >= count($behind) * 0.6) {
                $cause('saves', 70, ['count' => $saves, 'all' => count($behind)], 'settings');
            } else {
                $cause('behind', 52, $about, 'watch');
            }
        }
        $blamed = [];
        foreach ($scene['events'] as $one) {
            foreach ($one['kind'] === 'dump' ? $one['names'] : [] as $name) {
                $blamed[$name] = ($blamed[$name] ?? 0) + 1;
            }
        }
        arsort($blamed);
        if ($blamed !== []) {
            $cause('stuck_plugin', 85, ['name' => (string) array_key_first($blamed), 'count' => reset($blamed)]);
        } elseif (($stuck = count(array_filter($scene['events'], fn (array $one): bool => $one['kind'] === 'dump'))) > 0) {
            $cause('stuck', 72, ['count' => $stuck]);
        }
        if (array_any($scene['events'], fn (array $one): bool => $one['kind'] === 'pregen')) {
            $slow ? $cause('pregen', 74) : $idea('pregen', 20);
        }

        // Often a reason, not shown to be one here
        $view = $value('view');
        if (is_int($view) && $view > 8 && $slow && ($shares['chunks'] ?? null) === null) {
            $idea('view', 42, ['now' => $view, 'chunks' => (2 * $view + 1) ** 2], 'settings');
        }
        $far = $value('simulation');
        if (is_int($far) && $far > 8 && $slow && ($shares['entities'] ?? null) === null) {
            $idea('simulation', 41, ['now' => $far], 'settings');
        }
        if (is_int($value('save_every')) && $value('save_every') < 3000) {
            $idea('save_often', 35, ['now' => (int) round($value('save_every') / 20)], 'settings');
        }
        if (($scene['software']['worlds'] ?? 0) >= 6) {
            $idea('worlds', 25, ['count' => $scene['software']['worlds']]);
        }
        if ($slow && $use['up'] < 300) {
            $idea('warming', 58, ['minutes' => intdiv($use['up'], 60)]);
        }
        if ($slow && ! array_any($scene['events'], fn (array $one): bool => $one['kind'] === 'pregen') && ($shares['chunks'] ?? 0) >= 0.2) {
            $idea('generate', 57);
        }
        if ($scene['software']['id'] === 'vanilla' && $slow) {
            $idea('vanilla', 30);
        }

        $order = fn (array $one, array $other): int => $other['weight'] <=> $one['weight'];
        usort($causes, $order);
        usort($ideas, $order);

        return ['causes' => $causes, 'ideas' => array_slice($ideas, 0, 6)];
    }

    /** @param array<string, mixed>|null $picture @return array<string, float> part => how much of the tick it takes, 0 to 1 */
    public static function shares(?array $picture): array
    {
        if ($picture === null || $picture['ms'] <= 0) {
            return [];
        }
        $all = array_fill_keys(['entities', 'blocks', 'chunks', 'redstone', 'spawning', 'saving', 'players'], 0.0);
        foreach ($picture['parts'] as $part) {
            $all[$part['id']] = ($all[$part['id']] ?? 0) + $part['ms'] / $picture['ms'];
        }

        return $all;
    }
}
