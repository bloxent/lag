<?php

declare(strict_types=1);

namespace Lag;

/**
 * The settings that matter for speed. For each: where it stands (newer and older programs keep it in other places, the first that is there counts),
 * its limits, the value it comes with, whether less or more is faster, which part of the tick it touches, and what our three sets make of it.
 * Places, limits and usual values: docs.papermc.io, purpurmc.org/docs, and the files Paper 1.21.11 and 26.4.1 write themselves. The sets are our own choice.
 */
final class Dials
{
    public const string PROPERTIES = 'server.properties';

    private const string WORLD = 'config/paper-world-defaults.yml';

    private const string GLOBAL = 'config/paper-global.yml';

    private const string SPIGOT = 'spigot.yml';

    private const string BUKKIT = 'bukkit.yml';

    private const string PURPUR = 'purpur.yml';

    public const array FILES = [self::PROPERTIES, self::BUKKIT, self::SPIGOT, self::WORLD, self::GLOBAL, self::PURPUR];

    public const array SETS = ['careful', 'balanced', 'fast'];

    public const array GROUPS = ['distance', 'creatures', 'spawning', 'things', 'chunks'];

    /** @return array<string, array{group: string, part: string, at: list<array{string, string}>, type: string, min?: int|float, max?: int|float, choices?: list<string>, usual: int|float|bool|string, less: bool, sets: list<int|float|bool|string|null>}> */
    public static function all(): array
    {
        $whole = fn (string $group, string $part, array $at, int $min, int $max, int $usual, bool $less, array $sets): array => compact('group', 'part', 'at', 'min', 'max', 'usual', 'less', 'sets') + ['type' => 'whole'];
        $switch = fn (string $group, string $part, array $at, bool $usual, array $sets): array => compact('group', 'part', 'at', 'usual', 'sets') + ['type' => 'switch', 'less' => $usual];
        $s = 'world-settings.default.';

        return [
            'view' => $whole('distance', 'chunks', [[self::PROPERTIES, 'view-distance']], 3, 32, 10, true, [8, 7, 6]),
            'simulation' => $whole('distance', 'entities', [[self::PROPERTIES, 'simulation-distance']], 3, 32, 10, true, [8, 6, 5]),
            'broadcast' => $whole('distance', 'players', [[self::PROPERTIES, 'entity-broadcast-range-percentage']], 10, 1000, 100, true, [null, 80, 60]),

            'awake_monsters' => $whole('creatures', 'entities', [[self::WORLD, 'entities.activation-range.monsters'], [self::SPIGOT, "{$s}entity-activation-range.monsters"]], 1, 128, 32, true, [28, 24, 16]),
            'awake_animals' => $whole('creatures', 'entities', [[self::WORLD, 'entities.activation-range.animals'], [self::SPIGOT, "{$s}entity-activation-range.animals"]], 1, 128, 32, true, [28, 20, 12]),
            'awake_villagers' => $whole('creatures', 'entities', [[self::WORLD, 'entities.activation-range.villagers'], [self::SPIGOT, "{$s}entity-activation-range.villagers"]], 1, 128, 32, true, [28, 20, 16]),
            'awake_misc' => $whole('creatures', 'entities', [[self::WORLD, 'entities.activation-range.misc'], [self::SPIGOT, "{$s}entity-activation-range.misc"]], 1, 128, 16, true, [12, 8, 6]),
            'villagers_far' => $switch('creatures', 'entities', [[self::WORLD, 'entities.activation-range.tick-inactive-villagers'], [self::SPIGOT, "{$s}entity-activation-range.tick-inactive-villagers"]], true, [null, null, false]),
            'villagers_stuck' => $switch('creatures', 'entities', [[self::PURPUR, "{$s}mobs.villager.lobotomize.enabled"]], false, [null, true, true]),
            'crowd' => $whole('creatures', 'entities', [[self::WORLD, 'collisions.max-entity-collisions']], 0, 100, 8, true, [6, 4, 2]),
            'stands' => $switch('creatures', 'entities', [[self::WORLD, 'entities.armor-stands.tick']], true, [null, null, false]),

            'monsters' => $whole('spawning', 'entities', [[self::WORLD, 'entities.spawning.spawn-limits.monster'], [self::BUKKIT, 'spawn-limits.monsters']], 0, 500, 70, true, [56, 40, 25]),
            'animals' => $whole('spawning', 'entities', [[self::WORLD, 'entities.spawning.spawn-limits.creature'], [self::BUKKIT, 'spawn-limits.animals']], 0, 500, 10, true, [8, 7, 5]),
            'bats' => $whole('spawning', 'spawning', [[self::WORLD, 'entities.spawning.spawn-limits.ambient'], [self::BUKKIT, 'spawn-limits.ambient']], 0, 500, 15, true, [10, 5, 1]),
            'fish' => $whole('spawning', 'spawning', [[self::WORLD, 'entities.spawning.spawn-limits.water_ambient'], [self::BUKKIT, 'spawn-limits.water-ambient']], 0, 500, 20, true, [15, 10, 5]),
            'monsters_every' => $whole('spawning', 'spawning', [[self::WORLD, 'entities.spawning.ticks-per-spawn.monster'], [self::BUKKIT, 'ticks-per.monster-spawns']], 1, 1200, 1, false, [2, 4, 8]),
            'spawn_range' => $whole('spawning', 'spawning', [[self::WORLD, 'entities.spawning.mob-spawn-range'], [self::SPIGOT, "{$s}mob-spawn-range"]], 1, 32, 8, true, [7, 6, 4]),
            'spawners_every' => $whole('spawning', 'blocks', [[self::WORLD, 'tick-rates.mob-spawner']], 1, 100, 1, false, [null, 2, 3]),
            'spawners_calm' => $switch('spawning', 'entities', [[self::WORLD, 'entities.spawning.spawner-mobs.nerf'], [self::SPIGOT, "{$s}nerf-spawner-mobs"]], false, [null, null, null]),

            'merge' => ['group' => 'things', 'part' => 'entities', 'at' => [[self::WORLD, 'entities.behavior.merge-radius.item'], [self::SPIGOT, "{$s}merge-radius.item"]], 'type' => 'real', 'min' => 0.0, 'max' => 16.0, 'usual' => 0.5, 'less' => false, 'sets' => [1.0, 2.0, 3.0]],
            'items_stay' => $whole('things', 'entities', [[self::WORLD, 'entities.spawning.item-despawn-rate'], [self::SPIGOT, "{$s}item-despawn-rate"]], 200, 1_000_000, 6000, true, [null, null, 3600]),
            'redstone' => ['group' => 'things', 'part' => 'redstone', 'at' => [[self::WORLD, 'misc.redstone-implementation']], 'type' => 'choice', 'choices' => ['VANILLA', 'EIGENCRAFT', 'ALTERNATE_CURRENT'], 'usual' => 'VANILLA', 'less' => false, 'sets' => [null, 'ALTERNATE_CURRENT', 'ALTERNATE_CURRENT']],
            'explosions' => $switch('things', 'entities', [[self::WORLD, 'environment.optimize-explosions']], false, [true, true, true]),
            'hoppers' => $whole('things', 'blocks', [[self::WORLD, 'tick-rates.hopper-transfer'], [self::SPIGOT, "{$s}ticks-per.hopper-transfer"]], 1, 1200, 8, false, [null, null, null]),
            'hopper_event' => $switch('things', 'blocks', [[self::WORLD, 'hopper.disable-move-event']], false, [null, null, null]),

            'unloaded' => $switch('chunks', 'chunks', [[self::WORLD, 'chunks.prevent-moving-into-unloaded-chunks']], false, [true, true, true]),
            'generate' => ['group' => 'chunks', 'part' => 'chunks', 'at' => [[self::GLOBAL, 'chunk-loading-basic.player-max-chunk-generate-rate']], 'type' => 'real', 'min' => -1.0, 'max' => 1000.0, 'usual' => -1.0, 'less' => true, 'sets' => [null, 20.0, 10.0]],
            'save_every' => $whole('chunks', 'saving', [[self::WORLD, 'chunks.auto-save-interval'], [self::BUKKIT, 'ticks-per.autosave']], 200, 1_000_000, 6000, false, [6000, 6000, 6000]),
            'save_many' => $whole('chunks', 'saving', [[self::WORLD, 'chunks.max-auto-save-chunks-per-tick']], 1, 200, 24, true, [12, 10, 8]),
            'write_wait' => $switch('chunks', 'saving', [[self::PROPERTIES, 'sync-chunk-writes']], true, [null, null, null]),
        ];
    }

    /** Is the one easier on the server than the other? "No limit" (-1) is the heaviest there is. */
    public static function lighter(array $dial, int|float|bool|string $one, int|float|bool|string $than): bool
    {
        if ($dial['type'] === 'switch' || $dial['type'] === 'choice') {
            return $one !== $than && $one !== $dial['usual'];
        }
        [$one, $than] = [$one < 0 ? INF : $one, $than < 0 ? INF : $than];

        return $dial['less'] ? $one < $than : $one > $than;
    }

    /** A value as a person may give it, in the kind the file has. */
    public static function checked(array $dial, mixed $value): int|float|bool|string
    {
        $good = match ($dial['type']) {
            'switch' => is_bool($value),
            'choice' => in_array($value, $dial['choices'], true),
            'whole' => is_int($value) && $value >= $dial['min'] && $value <= $dial['max'],
            default => (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $dial['min'] && $value <= $dial['max'],
        };
        throw_unless($good, new Refused('value', 422));

        return $dial['type'] === 'real' ? round((float) $value, 2) : $value;
    }

    /** Whether what stands in the file is a value of this kind at all: "default" and -1 send the program to the next place. */
    public static function known(array $dial, mixed $value): bool
    {
        return match ($dial['type']) {
            'switch' => is_bool($value),
            'choice' => is_string($value) && in_array(strtoupper($value), $dial['choices'], true),
            'whole' => is_int($value) && $value >= 0,
            default => is_int($value) || is_float($value),
        };
    }
}
