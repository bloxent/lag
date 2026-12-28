<?php

// What can be proven without a server: the files, the numbers, the reasons, the comparison. Run by tests/run.sh inside a panel.
declare(strict_types=1);

use Lag\Causes;
use Lag\Compare;
use Lag\Console;
use Lag\Dials;
use Lag\Log;
use Lag\Moments;
use Lag\Place;
use Lag\Profile;
use Lag\Refused;
use Lag\Sheet;
use Lag\Ticks;

require '/app/vendor/autoload.php';
require __DIR__.'/own.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__.'/made.php';

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};
$stop = function (callable $do): ?string {
    try {
        $do();

        return null;
    } catch (Refused $no) {
        return $no->getMessage();
    }
};

// Files: only the value changes, everything else stays to the letter
$world = 'config/paper-world-defaults.yml';
$sheet = new Sheet($world, world());
$is('yaml sound', true, $sheet->sound());
$is('yaml whole', 6000, $sheet->value('chunks.auto-save-interval'));
$is('yaml real', 0.5, $sheet->value('entities.behavior.merge-radius.item'));
$is('yaml switch', false, $sheet->value('environment.optimize-explosions'));
$is('yaml word', 'VANILLA', $sheet->value('misc.redstone-implementation'));
$is('yaml unknown', null, $sheet->value('misc.nothing'));
$after = $sheet->with(['chunks.auto-save-interval' => 12000, 'entities.behavior.merge-radius.item' => 2.0, 'environment.optimize-explosions' => true, 'misc.redstone-implementation' => 'ALTERNATE_CURRENT']);
$is('only the values changed', str_replace(['interval: 6000 ', 'item: 0.5', 'explosions: false', 'VANILLA'], ['interval: 12000 ', 'item: 2.0', 'explosions: true', 'ALTERNATE_CURRENT'], world()), $after->text);
$is('and back to the letter', world(), $after->with(['chunks.auto-save-interval' => 6000, 'entities.behavior.merge-radius.item' => 0.5, 'environment.optimize-explosions' => false, 'misc.redstone-implementation' => 'VANILLA'])->text);
$is('windows line ends stay', str_replace("\n", "\r\n", str_replace('max-entity-collisions: 8', 'max-entity-collisions: 2', world())), new Sheet($world, str_replace("\n", "\r\n", world()))->with(['collisions.max-entity-collisions' => 2])->text);
$is('quotes and a comment', "a:\n  \"b\": 5 # b: 9\n", new Sheet('x.yml', "a:\n  \"b\": '3' # b: 9\n")->with(['a.b' => 5])->text);
$is('a # inside a word', 'x#y', new Sheet('x.yml', "a: x#y\n")->value('a'));
$is('a long text is no settings', null, new Sheet('x.yml', "a: |\n  b: 3\nc: 4\n")->value('a.b'));
$is('after a long text', 4, new Sheet('x.yml', "a: |\n  b: 3\nc: 4\n")->value('c'));
$is('there twice', null, new Sheet('x.yml', "a:\n  b: 1\na:\n  b: 2\n")->value('a.b'));
$is('there twice is not written', 'not_there', $stop(fn () => new Sheet('x.yml', "a:\n  b: 1\na:\n  b: 2\n")->with(['a.b' => 3])));
$is('not there is not written', 'not_there', $stop(fn () => $sheet->with(['a.b' => 3])));
$is('one line for many', 'not_there', $stop(fn () => new Sheet('x.yml', "a: {b: 1}\n")->with(['a.b' => 3])));
$is('an anchor would change two', 'not_clear', $stop(fn () => new Sheet('x.yml', "a: &x 1\nb: *x\n")->with(['a' => 3])));
$is('a broken file', false, new Sheet('x.yml', "a:\n\tb: [1\n")->sound());
foreach (glob(__DIR__.'/real/*.yml') as $path) {
    // Only on the computer of the maker: the files the programs wrote themselves.
    $is('real '.basename($path), true, new Sheet($path, (string) file_get_contents($path))->sound());
}
$file = new Sheet('server.properties', properties());
$is('properties', 10, $file->value('view-distance'));
$is('properties change', str_replace('view-distance=10', 'view-distance=7', properties()), $file->with(['view-distance' => 7])->text);
$is('a line that goes on', null, new Sheet('server.properties', "motd=a \\\nview-distance=3\n")->value('view-distance'));
$is('two backslashes do not go on', 3, new Sheet('server.properties', "motd=a\\\\\nview-distance=3\n")->value('view-distance'));
$is('spaces around', "view-distance = 6\n", new Sheet('server.properties', "view-distance = 10\n")->with(['view-distance' => 6])->text);
$is('without a last line end', 'view-distance=6', new Sheet('server.properties', 'view-distance=10')->with(['view-distance' => 6])->text);

// The settings: each one whole, and no set ever makes something heavier than the usual
$dials = Dials::all();
foreach ($dials as $id => $dial) {
    $is("$id has three", 3, count($dial['sets']));
    $is("$id usual fits", $dial['usual'], Dials::checked($dial, $dial['usual']));
    foreach ($dial['sets'] as $n => $to) {
        if ($to !== null) {
            $is("$id $n fits", $to, Dials::checked($dial, $to));
            $is("$id $n not heavier", false, Dials::lighter($dial, $dial['usual'], $to));
        }
    }
}
foreach ([['view', 2], ['view', 33], ['view', '8'], ['view', 8.5], ['view', null], ['view', [8]], ['explosions', 1], ['explosions', 'true'], ['redstone', 'x'], ['redstone', "VANILLA\nx: y"], ['merge', INF], ['merge', -1], ['generate', -2]] as [$id, $value]) {
    $is("$id refuses", 'value', $stop(fn () => Dials::checked($dials[$id], $value)));
}
$is('no limit is the heaviest', true, Dials::lighter($dials['generate'], 20.0, -1.0));
$is('no limit is not lighter', false, Dials::lighter($dials['generate'], -1.0, 20.0));
$is('default is no value', false, Dials::known($dials['save_every'], 'default'));
$is('-1 sends on', false, Dials::known($dials['monsters'], -1));

// What the programs say
$b = '[11:23:05 INFO]: [⚡] ';
$spark = [$b.'TPS from last 5s, 10s, 1m, 5m, 15m:', $b.' 20.0, *20.0, 17.9, 19.9, 20.0', $b, $b.'Tick durations (min/med/95%ile/max ms) from last 10s, 1m:', $b.' 0.4/0.7/1.5/16.3;  0.4/12.8/63.1/832.3', $b, $b.'CPU usage from last 10s, 1m, 15m:', $b.' 3%, 10%, 10%  (system)', $b.' 2%, 8%, 8%  (process)'];
$list = '[11:23:05 INFO]: There are 3 of a max of 20 players online: ';
$said = Ticks::read('spark', [...$spark, $list]);
$is('spark', [17.9, 19.9, 12.8, 63.1, 832.3, 3, 20], [$said['tps'], $said['tps5'], $said['median'], $said['p95'], $said['max'], $said['players'], $said['most']]);
$is('spark, with the answer to "list" in the middle', $said, Ticks::read('spark', [$spark[0], $list, ...array_slice($spark, 1)]));
$is('spark, not whole yet', null, Ticks::read('spark', array_slice($spark, 0, 5)));
$said = Ticks::read('paper', ['[11:23:05 INFO]: TPS from last 1m, 5m, 15m: 19.5, 20.0, *20.0', '[11:23:05 INFO]: Server tick times (avg/min/max) from last 5s, 10s, 1m:', '[11:23:05 INFO]: ◴ 1.0/0.5/16.4, 1.1/0.5/16.4, 2.5/0.4/230.1']);
$is('tps and mspt', [19.5, 2.5, 230.1, null], [$said['tps'], $said['mean'], $said['max'], $said['median']]);
$query = ['[11:35:14] [Server thread/INFO]: System chat: The game is running normally', '[11:35:14] [Server thread/INFO]: System chat: Target tick rate: 20.0 per second.', '[11:35:14] [Server thread/INFO]: System chat: Average time per tick: 100.0ms (Target: 50.0ms)', '[11:35:14] [Server thread/INFO]: System chat: Percentiles: P50: 0.6ms P95: 1.2ms P99: 230.8ms. Sample: 100'];
$said = Ticks::read('query', $query);
$is('tick query', [10.0, 100.0, 0.6, 1.2, true, false], [$said['tps'], $said['mean'], $said['median'], $said['p95'], $said['counted'], $said['frozen']]);
$is('frozen', 'frozen', Ticks::verdict(Ticks::read('query', str_replace('running normally', 'frozen', $query))));
$is('folia', 14.5, Ticks::read('folia', ['[11:23:05 INFO]: Lowest Region TPS: 14.50'])['tps']);
$said = Ticks::read('forge', ['[11:23:05] [Server thread/INFO] [minecraft/DedicatedServer]: Overall: Mean tick time: 41.02 ms. Mean TPS: 18.2']);
$is('forge', [18.2, 41.02], [$said['tps'], $said['mean']]);
$is('neoforge', [20.0, 3.5], [Ticks::read('neoforge', ['[11:23:05] [Server thread/INFO]: Overall: 20.000 TPS (3.500 ms/tick)'])['tps'], Ticks::read('neoforge', ['[11:23:05] [Server thread/INFO]: Overall: 20.000 TPS (3.500 ms/tick)'])['mean']]);
$of = fn (array $x): array => $x + Ticks::NONE;
$is('fine', 'fine', Ticks::verdict($of(['tps' => 20.0, 'tps5' => 20.0, 'median' => 8.0, 'p95' => 20.0])));
$is('sometimes by the slowest', 'sometimes', Ticks::verdict($of(['tps' => 20.0, 'median' => 8.0, 'p95' => 71.0])));
$is('sometimes by the log', 'sometimes', Ticks::verdict($of(['tps' => 20.0, 'median' => 8.0]), 2));
$is('slow by ticks', 'slow', Ticks::verdict($of(['tps' => 17.0])));
$is('slow by length', 'slow', Ticks::verdict($of(['tps' => 19.9, 'median' => 51.0])));
$is('another speed is not slow', 'fine', Ticks::verdict($of(['tps' => 10.0, 'rate' => 10.0, 'median' => 60.0])));
$is('vanilla before the command', [], Ticks::ways(['id' => 'vanilla', 'version' => '1.20.2', 'spark' => false]));
$is('vanilla with the command', ['query'], Ticks::ways(['id' => 'vanilla', 'version' => '26.4.1', 'spark' => false]));

// The console and the log
$is('colours go', 'TPS from last', Console::plain("\e[33mTPS\e[m from §alast\x07"));
$is('new lines', ['c'], Console::fresh(['a', 'b'], ['b', 'c']));
$is('nothing new', [], Console::fresh(['a', 'b'], ['a', 'b']));
$noon = 1_798_459_200 - 1_798_459_200 % 86400 + 43200;
$is('two hours ahead', 7200, Log::ahead(50400 + 3, $noon));
$is('five behind', -18000, Log::ahead(25200, $noon));
$is('yesterday', $noon - 43200 - 60, Log::at(86340, 0, $noon - 43200 + 30));
$lines = ['[12:00:00 INFO]: Can\'t keep up! Is the server overloaded? Running 5023ms or 100 ticks behind', '[12:00:03] [Server thread/INFO]: Saving the game (this may take a moment!)', '[12:00:04 INFO]: Tom joined the game', '[12:00:05 ERROR]: The server has not responded for 10 seconds! Creating thread dump', "[12:00:05 ERROR]: \t\tSlowShop-1.2.jar//example.shop.Prices.work(Prices.java:3)", '[12:00:06 WARN]: java.lang.OutOfMemoryError: Java heap space', '[12:00:07 INFO]: [Chunky] Task running for world. Processed: 100 chunks'];
$events = Log::events($lines, 0, $noon + 30);
$is('kinds', ['behind', 'save', 'join', 'dump', 'memory', 'pregen'], array_column($events, 'kind'));
$is('how far behind', 5023, $events[0]['ms']);
$is('who was in it', ['SlowShop'], $events[3]['names']);
$is('chat is no evidence', [], Log::events(["[12:00:00 INFO]: <Tom> Can't keep up! Is it? Running 5ms behind", '[12:00:00 INFO]: <Tom> Ann joined the game', '[12:00:00 INFO]: <Tom> java.lang.OutOfMemoryError'], 0, $noon + 30));
$is('addresses are hidden', 'Tom[/***] logged in, and *** too', Log::shown('Tom[/203.0.113.9:1234] logged in, and 2001:db8:0:1:2:3:4:5 too'));
$is('a version is no address', 'Paper 1.21.11 at 12:00:01', Log::shown('Paper 1.21.11 at 12:00:01'));
$round = Moments::around([...$lines, '[12:00:08 INFO]: TPS from last 1m, 5m, 15m: 20.0, 20.0, 20.0', '[12:00:09 INFO]: [Shop] sold'], 0, $noon + 30, $noon, $noon);
$is('around, without our own', ['[Shop] sold', 8], [end($round)['text'], count($round)]);

// The profile
$one = Profile::read(profile());
$is('numbers', [60, 600, 10.0, 80.0, 900.0, 7, 912, 21], [$one['seconds'], $one['ticks'], $one['tps'], $one['ms'], $one['max'], $one['players'], $one['entities'], $one['java']]);
$is('parts', [['entities', null, 40.0], ['plugin', 'SlowShop', 20.0], ['blocks', null, 10.0], ['chunks', null, 10.0]], array_slice(array_map(fn (array $p): array => [$p['id'], $p['name'], $p['ms']], $one['parts']), 0, 4));
$is('what of it', ['Villager', 'Hopper'], [$one['parts'][0]['of'][0]['name'], $one['parts'][2]['of'][0]['name']]);
$is('the sum is the whole', $one['ms'], round(array_sum(array_column($one['parts'], 'ms')), 2));
$is('creatures', [['name' => 'villager', 'many' => 700], ['name' => 'iron golem', 'many' => 12]], $one['creatures']);
$is('the worst minute', [600, 80.0], [($worst = Profile::read(profile(), time() - 200))['ticks'], $worst['ms']]);
$minute = intdiv(time(), 60);
$is('only the minute asked for', [300.0, 900.0], [Profile::read(profile($minute), $minute * 60 - 50, $minute * 60 - 1)['max'], Profile::read(profile($minute), $minute * 60 + 5, $minute * 60 + 65)['max']]);
$is('no picture of another time', 'profile_short', $stop(fn () => Profile::read(profile($minute), $minute * 60 - 900, $minute * 60 - 600)));
$is('too short', 'profile_short', $stop(fn () => Profile::read(profile(null, 5))));
foreach (['', 'x', str_repeat("\xff", 500), substr(profile(), 0, 300), substr(profile(), 0, -20), random_bytes(4000)] as $n => $bytes) {
    $is("rubbish $n", true, in_array($stop(fn () => Profile::read($bytes)), ['profile_unread', 'profile_short'], true));
}

// Why: only with evidence, the rest is an idea
$scene = fn (array $more = []): array => array_replace_recursive(['verdict' => 'slow', 'reading' => $of(['tps' => 12.0, 'median' => 85.0, 'players' => 7, 'at' => $noon]), 'use' => ['state' => 'running', 'up' => 9000, 'memory' => 1500, 'memory_limit' => 4000, 'cpu' => 60.0, 'cpu_limit' => 200, 'disk' => 10, 'disk_limit' => 1000], 'heap' => 3000, 'java' => 21, 'collector' => 'g1',
    'software' => ['id' => 'paper', 'version' => '1.21.11', 'worlds' => 3, 'spark' => false], 'picture' => null, 'events' => [], 'values' => ['view' => 8, 'simulation' => 6, 'save_every' => 6000]], $more);
$ids = fn (array $s, string $key = 'causes'): array => array_column(Causes::of($s)[$key], 'id');
$is('nothing known, nothing claimed', [], $ids($scene()));
$is('fine is fine', [[], []], [$ids($scene(['verdict' => 'fine'])), $ids($scene(['verdict' => 'fine']), 'ideas')]);
$with = $scene(['picture' => $one]);
$is('from the picture', ['gc', 'creatures', 'plugin'], $ids($with));
$is('a plugin by name', 'SlowShop', (function () use ($scene, $one): string {
    $one['parts'][1]['ms'] = 60.0;

    return array_column(Causes::of($scene(['picture' => ['ms' => 125.0] + $one]))['causes'], null, 'id')['plugin']['about']['name'];
})());
$is('a fine tick has no culprit', [], $ids($scene(['verdict' => 'fine', 'picture' => $one])));
$is('processor at its limit', ['cpu_full'], $ids($scene(['use' => ['cpu' => 195.0]])));
$is('processor without a limit', [], $ids($scene(['use' => ['cpu' => 195.0, 'cpu_limit' => 0]])));
$is('memory full', ['memory_full'], $ids($scene(['use' => ['memory' => 3990]])));
$is('the heap leaves no room', ['heap_tight'], $ids($scene(['heap' => 3900]), 'ideas'));
$is('old java', ['java'], $ids($scene(['java' => 17]), 'ideas'));
$is('java it does not know', [], $ids($scene(['java' => null]), 'ideas'));
$is('one core at its end', ['one_core'], $ids($scene(['use' => ['cpu' => 110.0]]), 'ideas'));
$is('disk, also while fine', ['disk'], $ids($scene(['verdict' => 'fine', 'use' => ['disk' => 990]])));
$at = fn (string $kind, int $off, array $more = []): array => ['at' => $noon + $off, 'kind' => $kind] + $more;
$is('behind', ['behind'], $ids($scene(['events' => [$at('behind', 0, ['ms' => 3000])]])));
$is('behind at each save', ['saves'], $ids($scene(['events' => [$at('save', -2), $at('behind', 0, ['ms' => 3000]), $at('save', 598), $at('behind', 600, ['ms' => 4000])]])));
$is('a plugin in the dump', ['stuck_plugin'], $ids($scene(['events' => [$at('dump', 0, ['names' => ['SlowShop']])]])));
$is('out of memory first', 'memory_out', $ids($scene(['events' => [$at('behind', 0, ['ms' => 3000]), $at('memory', 1)]]))[0]);
$is('far view is an idea only', [[], ['view', 'simulation']], [$ids($scene(['values' => ['view' => 12, 'simulation' => 12]])), $ids($scene(['values' => ['view' => 12, 'simulation' => 12]]), 'ideas')]);
$is('old collector', ['collector'], $ids($scene(['collector' => 'serial']), 'ideas'));

// Before and after
$points = fn (array $ms, int $players = 5): array => array_map(fn (float|int $one): array => ['at' => 0, 'tps' => 20.0, 'ms' => (float) $one, 'p95' => null, 'players' => $players, 'memory' => 1, 'cpu' => 1.0], $ms);
$is('better', ['result' => 'better', 'by' => 'ms', 'crowd' => false], Compare::of($points([40, 42, 41]), $points([20, 21, 22])));
$is('worse', 'worse', Compare::of($points([20, 21, 22]), $points([40, 42, 41]))['result']);
$is('within the noise', 'same', Compare::of($points([40, 20, 60]), $points([30, 50, 25]))['result']);
$is('too small to feel', 'same', Compare::of($points([8.0, 8.0, 8.0]), $points([7.8, 7.8, 7.8]))['result']);
$is('other people', true, Compare::of($points([40, 41, 42]), $points([20, 21, 22], 9))['crowd']);
$is('too few', 'few', Compare::of($points([40]), $points([20, 21]))['result']);

// What slow moments share
$some = fn (int $many, array $tags, int $players = 5, int $step = 7777): array => array_map(fn (int $n): array => ['at' => $noon + $n * $step, 'tags' => $tags, 'players' => $players], range(1, max(1, $many)));
$is('two are too few', [], Moments::same($some(2, ['save']), $some(50, [])));
$is('each time at a save', [['tag' => 'save', 'slow' => 4, 'all' => 4, 'fine' => 0, 'others' => 50]], Moments::same($some(4, ['save']), $some(50, [])));
$is('as often at other times', [], Moments::same($some(4, ['save']), $some(50, ['save'])));
$is('more players', ['many'], array_column(Moments::same($some(4, [], 30), $some(50, [], 5)), 'tag'));
$is('the same hour', ['clock'], array_column(Moments::same($some(4, [], 5, 86400), $some(50, [])), 'tag'));
$is('the same hour of one day says nothing', [], Moments::same($some(4, [], 5, 60), $some(50, [])));

// Versions
$is('java it wants', [17, 21, 25, null], [Place::java('1.18.2'), Place::java('1.21.11'), Place::java('26.4.1'), Place::java(null)]);

echo $wrong === 0 ? "All $asked right.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
