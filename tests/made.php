<?php

// What several tests need: settings files as Paper writes them, shortened, with lines nobody knows, and a profile as spark saves it, made up here.
declare(strict_types=1);

function properties(array $more = []): string
{
    $text = "#Minecraft server properties\n#Mon Dec 28 11:23:05 UTC 2026\n";
    foreach ($more + ['difficulty' => 'easy', 'entity-broadcast-range-percentage' => '100', 'level-name' => 'world', 'management-server-secret' => 'TOP-SECRET-1', 'motd' => 'My\: server', 'rcon.password' => 'TOP-SECRET-2', 'simulation-distance' => '10', 'sync-chunk-writes' => 'true', 'view-distance' => '10'] as $name => $value) {
        $text .= "$name=$value\n";
    }

    return $text;
}

/** The newer Paper keeps all of it here. */
function world(): string
{
    return <<<'YAML'
        # This is the world defaults configuration file for Paper.
        _version: 32
        chunks:
          auto-save-interval: 6000   # as before
          delay-chunk-unloads-by: 10s
          max-auto-save-chunks-per-tick: 24
          prevent-moving-into-unloaded-chunks: false
        collisions:
          max-entity-collisions: 8
        entities:
          activation-range:
            animals: 32
            misc: 16
            monsters: 32
            tick-inactive-villagers: true
            villagers: 32
          armor-stands:
            tick: true
          behavior:
            merge-radius:
              experience: -1.0
              item: 0.5
          spawning:
            alt-item-despawn-rate:
              enabled: false
              items:
                cobblestone: 300
            item-despawn-rate: 6000
            mob-spawn-range: 8
            spawn-limits:
              ambient: 15
              creature: 10
              monster: 70
              water_ambient: 20
            spawner-mobs:
              nerf: false
            ticks-per-spawn:
              monster: 1
        environment:
          optimize-explosions: false
        hopper:
          disable-move-event: false
        misc:
          redstone-implementation: VANILLA
        somebody-elses:
          - a line: "of # their own"
          - two
        tick-rates:
          hopper-transfer: 8
          mob-spawner: 1

        YAML;
}

function overall(): string
{
    return "_version: 31\nchunk-loading-basic:\n  autoconfig-send-distance: true\n  player-max-chunk-generate-rate: -1.0\n  player-max-chunk-load-rate: 100.0\n";
}

/** The older Paper sends some of it to two older files. */
function older(): array
{
    return [
        'world' => str_replace(['auto-save-interval: 6000   # as before', 'ambient: 15', 'creature: 10', 'monster: 70', 'water_ambient: 20', 'monster: 1'], ['auto-save-interval: default', 'ambient: -1', 'creature: -1', 'monster: -1', 'water_ambient: -1', 'monster: -1'],
            (string) preg_replace('/^  activation-range:\n(?:    .*\n)+|^      mob-spawn-range: 8\n|^    item-despawn-rate: 6000\n|^    mob-spawn-range: 8\n|^    merge-radius:\n(?:      .*\n)+/m', '', world())),
        'spigot' => "settings:\n  timeout-time: 60\nworld-settings:\n  default:\n    mob-spawn-range: 8\n    item-despawn-rate: 6000\n    entity-activation-range:\n      animals: 32\n      monsters: 32\n      villagers: 32\n      misc: 16\n      tick-inactive-villagers: true\n    merge-radius:\n      item: 0.5\n    nerf-spawner-mobs: false\n    ticks-per:\n      hopper-transfer: 8\n",
        'bukkit' => "# bukkit\nspawn-limits:\n  monsters: 70\n  animals: 10\n  water-ambient: 20\n  ambient: 15\nticks-per:\n  monster-spawns: 1\n  autosave: 6000\n",
    ];
}

function wire(int $field, string|int|float $value): string
{
    $number = function (int $n): string {
        for ($out = ''; $n > 127; $n >>= 7) {
            $out .= chr($n & 127 | 128);
        }

        return $out.chr($n);
    };

    return match (true) {
        is_int($value) => $number($field << 3).$number($value),
        is_float($value) => $number($field << 3 | 1).pack('e', $value),
        default => $number($field << 3 | 2).$number(strlen($value)).$value,
    };
}

/**
 * Two minutes of a slow server: 10 ticks a second, 40 ms of villagers, 20 of a plugin, 10 of hoppers, 10 of land read inside the villagers' thinking.
 *
 * @param int|null $minute the last minute since 1970
 */
function profile(?int $minute = null, int $ticks = 600): string
{
    $minute ??= intdiv(time(), 60);
    // Each: class, method, milliseconds of one tick in the first and the second minute, and the numbers of those under it.
    $nodes = [
        ['net.minecraft.world.entity.npc.villager.Villager', 'customServerAiStep', [40, 50], [1]],
        ['net.minecraft.server.level.ServerChunkCache', 'syncLoad', [10, 10], []],
        ['net.minecraft.world.level.entity.EntityTickList', 'forEach', [40, 50], [0]],
        ['net.minecraft.world.level.block.entity.HopperBlockEntity', 'pushItemsTick', [10, 10], []],
        ['net.minecraft.server.level.ServerLevel', 'tickBlockEntities', [10, 10], [3]],
        ['example.shop.Prices', 'work', [20, 20], []],
        ['net.minecraft.server.MinecraftServer', 'waitUntilNextTick', [20, 10], []],
        ['net.minecraft.server.MinecraftServer', 'runServer', [120, 120], [2, 4, 5, 6, 8]],
        ['net.minecraft.server.dedicated.DedicatedServer', 'initServer', [30, 30], []],
    ];
    $thread = wire(1, 'Server thread');
    foreach ($nodes as [$class, $method, $ms, $under]) {
        $thread .= wire(3, wire(3, $class).wire(4, $method).wire(8, pack('e*', $ms[0] * $ticks, $ms[1] * $ticks)).($under === [] ? '' : wire(9, implode('', array_map(chr(...), $under)))));
    }
    $thread .= wire(5, chr(7));
    $heap = wire(1, wire(1, 900 << 20).wire(4, 1000 << 20));
    $about = wire(8, wire(1, $heap).wire(2, wire(1, 'G1 Young Generation').wire(2, wire(1, 12).wire(2, 260.0).wire(3, 4000))).wire(8, wire(1, 912).wire(2, wire(1, 'villager').wire(2, 700)).wire(2, wire(1, 'iron_golem').wire(2, 12))))
        .wire(9, wire(6, wire(2, '21'))).wire(13, wire(1, 'slowshop').wire(2, wire(1, 'SlowShop')));
    $window = fn (int $id, float $max): string => wire(7, wire(1, $id).wire(2, wire(1, $ticks).wire(4, $ticks / 60).wire(6, $max).wire(7, 7).wire(10, 441).wire(11, $id * 60000).wire(12, $id * 60000 + 60000).wire(13, 60000)));
    $number = substr(wire(1, $minute - 1), 1).substr(wire(1, $minute), 1);

    return wire(1, $about).wire(2, $thread).wire(3, wire(1, 'example.shop.Prices').wire(2, 'slowshop')).wire(6, $number).$window($minute - 1, 300.0).$window($minute, 900.0);
}
