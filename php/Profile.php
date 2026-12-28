<?php

declare(strict_types=1);

namespace Lag;

/**
 * What filled the ticks, out of a profile spark saved on the server. Spark looks many times a second at what the server is doing; here each of
 * those looks is given to the plugin whose code it was, or to the part of the game. What cannot be told apart is called the rest.
 */
final class Profile
{
    public const int LARGEST = 6_000_000;

    /** Class and method, as the makers name them. The first that fits counts, from the outside in. */
    private const array PARTS = [
        // None of a tick: waiting for the next one, and starting. On Fabric spark looks from before the first tick on.
        'wait' => '/MinecraftServer\.(?:waitUntilNextTick|recordTaskExecutionTimeWhileWaiting|waitForTasks)$|DedicatedServer\.initServer$/',
        'saving' => '/MinecraftServer\.(?:autoSave|saveEverything|saveAllChunks)$|PlayerList\.saveAll$|ChunkHolderManager\.(?:saveAllChunks|autoSave)$|ServerLevel\.save$/',
        'entities' => '/EntityTickList\.forEach$|ServerLevel\.(?:tickNonPassenger|tickPassenger)$/',
        'blocks' => '/(?:Server)?Level\.tickBlockEntities$/',
        'spawning' => '/NaturalSpawner\.|ServerChunkCache\.tickSpawningChunk$|ServerLevel\.tickCustomSpawners$/',
        'redstone' => '/\.LevelTicks\.tick$|ServerLevel\.(?:tickBlock|tickFluid|runBlockEvents|tickChunk|optimiseRandomTick)$/',
        'players' => '/ServerConnectionListener\.tick$|ChunkMap\.(?:sendEntityChanges|newSendEntityChanges)$|ServerEntity\.sendChanges$|PlayerList\.tick$|PacketProcessor\.|PacketUtils\./',
        'functions' => '/ServerFunctionManager\.tick$|BaseCommandBlock\.performCommand$/',
        'chunks' => '/ServerChunkCache\.(?:tick|tickChunks|runDistanceManagerUpdates|syncLoad|getChunkFallback)$|ChunkHolderManager\.|ChunkTaskScheduler\.|RegionizedPlayerChunkLoader|ChunkMap\.tick$|DistanceManager\./',
    ];

    /** Inside something else only these take over: waiting for a piece of the world, and saving. */
    private const string DEEPER = '/ServerChunkCache\.(?:syncLoad|getChunkFallback)$|MinecraftServer\.(?:autoSave|saveEverything)$/';

    /** Not somebody's plugin or mod. */
    private const array OURS = ['minecraft', 'java', 'paper', 'purpur', 'folia', 'forge', 'neoforge', 'fabricloader', 'fabric-loader', 'quilt_loader', 'mixinextras', 'spark'];

    /** Classes that stand for many creatures at once. */
    private const array ANY = ['Entity', 'LivingEntity', 'Mob', 'PathfinderMob', 'AgeableMob', 'Animal', 'Monster', 'BlockEntity', 'TickingBlockEntity', 'LevelChunk', 'BoundTickingBlockEntity', 'RebindableTickingBlockEntityWrapper'];

    /**
     * @param  int|null  $since  look for the worst minute between then and $until; else the newest ones count
     * @return array<string, mixed> see the end
     */
    public static function read(string $bytes, ?int $since = null, ?int $until = null): array
    {
        try {
            return self::whole($bytes, $since, $until);
        } catch (\TypeError|\ValueError) {
            // A number where a piece should be: not a profile.
            throw new Refused('profile_unread');
        }
    }

    /** @return array<string, mixed> */
    private static function whole(string $bytes, ?int $since, ?int $until): array
    {
        throw_if(strlen($bytes) > self::LARGEST, new Refused('profile_large'));
        $threads = $order = $about = [];
        $sources = $names = $windows = [];
        foreach (Wire::fields($bytes, 0, strlen($bytes)) as $field => $value) {
            if ($field === 1) {
                [$about, $names] = self::about($bytes, $value);
            } elseif ($field === 2) {
                $threads[] = $value;
            } elseif ($field === 3) {
                [$class, $source] = Wire::pair($bytes, $value);
                $sources[$class] = is_array($source) ? Wire::text($bytes, $source, 80) : '';
            } elseif ($field === 6) {
                array_push($order, ...(is_array($value) ? Wire::numbers($bytes, $value) : [$value]));
            } elseif ($field === 7) {
                [$id, $span] = Wire::pair($bytes, $value);
                $windows[(int) $id] = is_array($span) ? iterator_to_array(Wire::fields($bytes, ...$span)) : [];
            }
        }
        $chosen = self::choose($order, $windows, $since, $until);
        $sum = fn (int $field): float => array_sum(array_map(fn (int $id): float => (float) ($windows[$id][$field] ?? 0), $chosen));
        $most = fn (int $field): float => max(array_map(fn (int $id): float => (float) ($windows[$id][$field] ?? 0), $chosen));
        $ticks = (int) $sum(1);
        throw_if($ticks < 20, new Refused('profile_short'));
        $seconds = $sum(13) / 1000;
        $parts = self::split($bytes, self::main($bytes, $threads), array_keys(array_intersect($order, $chosen)), $sources, $names);
        throw_if($parts === [], new Refused('profile_unread'));
        $shown = [];
        foreach ($parts as $key => ['ms' => $ms, 'of' => $of]) {
            arsort($of);
            $of = array_filter(array_map(fn (float $one): float => round($one / $ticks, 2), array_slice($of, 0, 5, true)), fn (float $one): bool => $one >= 0.05);
            [$id, $name] = str_contains((string) $key, ':') ? explode(':', (string) $key, 2) : [(string) $key, null];
            $shown[] = ['id' => $id, 'name' => $name, 'ms' => round($ms / $ticks, 2), 'of' => array_map(fn (string|int $n, float $one): array => ['name' => (string) $n, 'ms' => $one], array_keys($of), $of)];
        }
        // The largest first; what is too small to be seen goes to the rest, which stands last.
        usort($shown, fn (array $one, array $other): int => $other['ms'] <=> $one['ms']);
        $rest = 0.0;
        $kept = [];
        foreach ($shown as $one) {
            if ($one['id'] === 'rest' || $one['ms'] < 0.05 || count($kept) >= 9) {
                $rest += $one['ms'];
            } else {
                $kept[] = $one;
            }
        }
        $rest >= 0.01 && $kept[] = ['id' => 'rest', 'name' => null, 'ms' => round($rest, 2), 'of' => []];
        $last = $windows[end($chosen)];

        return ['seconds' => (int) round($seconds), 'ticks' => $ticks, 'tps' => round(min(20, array_sum(array_map(fn (int $id): float => (float) ($windows[$id][4] ?? 0) * (float) ($windows[$id][13] ?? 0), $chosen)) / max(1, $sum(13))), 1), 'ms' => round(array_sum(array_column($kept, 'ms')), 2), 'max' => round($most(6), 1),
            'players' => (int) ($last[7] ?? 0), 'chunks' => (int) ($last[10] ?? 0), 'from' => intdiv((int) ($windows[$chosen[0]][11] ?? 0), 1000), 'to' => intdiv((int) ($last[12] ?? 0), 1000), 'parts' => $kept] + $about;
    }

    /** @param list<int> $order @param array<int, array<int, mixed>> $windows @return non-empty-list<int> */
    private static function choose(array $order, array $windows, ?int $since, ?int $until): array
    {
        $known = array_values(array_filter($order, fn (int $id): bool => ($windows[$id][1] ?? 0) > 0));
        throw_if($known === [], new Refused('profile_short'));
        if ($since !== null) {
            // A window is a minute, numbered since 1970.
            $near = array_values(array_filter($known, fn (int $id): bool => $id * 60 + 60 > $since && $id * 60 <= ($until ?? PHP_INT_MAX) && $windows[$id][1] >= 20));
            // Another minute would tell of something else.
            throw_if($near === [], new Refused('profile_short'));
            usort($near, fn (int $one, int $other): int => [($windows[$one][4] ?? 20), -($windows[$one][6] ?? 0)] <=> [($windows[$other][4] ?? 20), -($windows[$other][6] ?? 0)]);

            return [$near[0]];
        }
        $some = [];
        for ($seconds = 0; $known !== [] && $seconds < 55 && count($some) < 3;) {
            array_unshift($some, $id = array_pop($known));
            $seconds += ($windows[$id][13] ?? 0) / 1000;
        }

        return $some;
    }

    /** @param list<array{int, int}> $threads @return array{int, int} */
    private static function main(string $bytes, array $threads): array
    {
        foreach ($threads as $span) {
            foreach (Wire::fields($bytes, ...$span) as $field => $value) {
                if ($field === 1 && is_array($value) && Wire::text($bytes, $value) === 'Server thread') {
                    return $span;
                }
            }
        }
        throw new Refused('profile_unread');
    }

    /**
     * @param  array{int, int}  $thread
     * @param  list<int>  $places  which of the times belong to the chosen minutes
     * @param  array<string, string>  $sources
     * @param  array<string, string>  $names
     * @return array<string, array{ms: float, of: array<string, float>}>
     */
    private static function split(string $bytes, array $thread, array $places, array $sources, array $names): array
    {
        $nodes = $roots = [];
        foreach (Wire::fields($bytes, ...$thread) as $field => $value) {
            if ($field === 5) {
                array_push($roots, ...(is_array($value) ? Wire::numbers($bytes, $value) : [$value]));
            } elseif ($field === 3) {
                [$class, $method, $time, $under] = ['', '', 0.0, []];
                foreach (Wire::fields($bytes, ...$value) as $inner => $one) {
                    if ($inner === 3) {
                        $class = Wire::text($bytes, $one);
                    } elseif ($inner === 4) {
                        $method = Wire::text($bytes, $one);
                    } elseif ($inner === 8) {
                        $times = is_array($one) ? Wire::reals($bytes, $one) : [$one];
                        foreach ($places as $place) {
                            $time += $times[$place] ?? 0;
                        }
                    } elseif ($inner === 9) {
                        $under = is_array($one) ? Wire::numbers($bytes, $one) : [$one];
                    }
                }
                $nodes[] = [$class, $method, $time, $under];
            }
        }
        $all = [];
        // [node, its part, what of it]. A list of our own instead of functions calling themselves: a wicked file could be endlessly deep.
        $todo = array_map(fn (int $root): array => [$root, 'rest', ''], $roots);
        $seen = [];
        while ($todo !== []) {
            [$at, $part, $of] = array_pop($todo);
            if (! isset($nodes[$at]) || isset($seen[$at])) {
                continue;
            }
            $seen[$at] = true;
            [$class, $method, $time, $under] = $nodes[$at];
            if ($time <= 0) {
                continue;
            }
            $source = $sources[$class] ?? '';
            $known = "$class.$method";
            if ($source !== '' && ! in_array(strtolower($source), self::OURS, true) && ! str_starts_with(strtolower($source), 'fabric-')) {
                if (! str_starts_with($part, 'plugin:')) {
                    [$part, $of] = ['plugin:'.($names[strtolower($source)] ?? $source), ''];
                }
            } elseif ($part === 'rest') {
                foreach (self::PARTS as $id => $pattern) {
                    if (preg_match($pattern, $known) === 1) {
                        $part = $id;
                        break;
                    }
                }
            } elseif (! str_starts_with($part, 'plugin:') && preg_match(self::DEEPER, $known) === 1) {
                [$part, $of] = [str_contains($known, 'MinecraftServer') ? 'saving' : 'chunks', ''];
            }
            if ($part === 'wait') {
                continue;
            }
            if ($of === '' && ($part === 'entities' || $part === 'blocks')) {
                $of = self::creature($class, $part);
            }
            $own = $time;
            foreach ($under as $child) {
                $own -= $nodes[$child][2] ?? 0;
                $todo[] = [$child, $part, $of];
            }
            $all[$part] ??= ['ms' => 0.0, 'of' => []];
            if ($own > 0) {
                $all[$part]['ms'] += $own;
                $of !== '' && $all[$part]['of'][$of] = ($all[$part]['of'][$of] ?? 0) + $own;
            }
        }

        return $all;
    }

    /** "net.minecraft.world.entity.npc.villager.Villager" becomes "Villager", "...HopperBlockEntity" becomes "Hopper". */
    private static function creature(string $class, string $part): string
    {
        if (preg_match($part === 'entities' ? '/\.world\.entity\.(?!ai\.)(?:.+\.)?(?!Entity)(?:Abstract)?([A-Z]\w+)$/' : '/\.level\.block\.entity\.(?:.+\.)?([A-Z]\w+)$/', $class, $match) !== 1 || in_array($match[1], self::ANY, true)) {
            return '';
        }

        return trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', (string) preg_replace('/(?:Block)?Entity$/', '', $match[1])));
    }

    /**
     * Memory, garbage collector, creatures and the names of the plugins. The start command is in there too; of it only the collector is kept.
     *
     * @param  array{int, int}  $span
     * @return array{array<string, mixed>, array<string, string>}
     */
    private static function about(string $bytes, array $span): array
    {
        $about = ['heap' => null, 'gc' => [], 'entities' => null, 'creatures' => [], 'java' => null];
        $names = [];
        foreach (Wire::fields($bytes, ...$span) as $field => $value) {
            if ($field === 8) {
                foreach (Wire::fields($bytes, ...$value) as $inner => $one) {
                    if ($inner === 1) {
                        foreach (Wire::fields($bytes, ...$one) as $kind => $memory) {
                            if ($kind === 1) {
                                $heap = iterator_to_array(Wire::fields($bytes, ...$memory));
                                $about['heap'] = ['used' => intdiv((int) ($heap[1] ?? 0), 1_048_576), 'max' => intdiv((int) ($heap[4] ?? 0), 1_048_576)];
                            }
                        }
                    } elseif ($inner === 2) {
                        [$name, $gc] = Wire::pair($bytes, $one);
                        $gc = is_array($gc) ? iterator_to_array(Wire::fields($bytes, ...$gc)) : [];
                        $about['gc'][] = ['name' => mb_substr($name, 0, 60), 'times' => (int) ($gc[1] ?? 0), 'ms' => round((float) ($gc[2] ?? 0), 1), 'every' => round((float) ($gc[3] ?? 0) / 1000, 1)];
                    } elseif ($inner === 8) {
                        foreach (Wire::fields($bytes, ...$one) as $kind => $world) {
                            if ($kind === 1) {
                                $about['entities'] = (int) $world;
                            } elseif ($kind === 2) {
                                [$name, $many] = Wire::pair($bytes, $world);
                                $about['creatures'][mb_substr($name, 0, 60)] = (int) $many;
                            }
                        }
                    }
                }
            } elseif ($field === 9) {
                foreach (Wire::fields($bytes, ...$value) as $inner => $one) {
                    if ($inner === 6) {
                        foreach (Wire::fields($bytes, ...$one) as $kind => $word) {
                            $kind === 2 && $about['java'] = (int) Wire::text($bytes, $word, 20);
                        }
                    }
                }
            } elseif ($field === 13) {
                [$key, $source] = Wire::pair($bytes, $value);
                foreach (is_array($source) ? Wire::fields($bytes, ...$source) : [] as $kind => $word) {
                    $kind === 1 && is_array($word) && $names[strtolower($key)] = Wire::text($bytes, $word, 80);
                }
            }
        }
        arsort($about['creatures']);
        $about['creatures'] = array_map(fn (string|int $name, int $many): array => ['name' => str_replace('_', ' ', (string) $name), 'many' => $many], array_keys($some = array_slice($about['creatures'], 0, 6, true)), $some);

        return [$about, $names];
    }
}
