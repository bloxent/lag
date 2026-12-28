<?php

// The extension on a real panel and node with a pretended game (game.py): tests/run.sh <panel>
declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Lag\Change;
use Lag\Closer;
use Lag\Measure;
use Lag\Moment;
use Lag\NodeLook;
use Lag\Place;
use Lag\ServerLook;
use Lag\Watch;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Services\Extensions\ExtensionSettings;

require __DIR__.'/setup.php';
const WORLD = 'config/paper-world-defaults.yml';
const OVERALL = 'config/paper-global.yml';
$text = fn (string $path): string => (string) rescue(fn () => $files->getContent('/'.$path), '', false);
$put = fn (string $path, string $bytes) => $files->putContent('/'.$path, $bytes);
$log = fn (string $event): bool => ActivityLog::query()->where('event', "server:lag.$event")->whereHas('subjects', fn ($some) => $some->where('subject_id', $server->id))->exists();
// Only the memory of this extension about this server; the cache of the panel belongs to everybody.
$forget = function () use (&$server): void {
    foreach (['ticks', 'software', 'events', 'values', 'ring', 'spark', 'ahead', 'hot'] as $what) {
        Cache::forget("lag:$what:$server->id");
    }
    foreach (['spark', 'paper', 'tps', 'folia', 'query', 'forge', 'neoforge'] as $way) {
        Cache::forget("lag:noway:$server->id:$way");
    }
    Cache::forget("lag:silent:$server->node_id");
};
$mode = function (string $word) use ($put, $forget): void {
    $put('mode', $word);
    $forget();
};
$row = fn (string $id): array => collect($json('rows'))->firstWhere('id', $id) ?? [];
$ids = fn (string $key): array => array_column($json($key) ?? [], 'id');
// What the node answers can be bent: $bend gets every question to it and gives an answer of its own, or null for the real one.
$bend = null;
Http::fake(function ($question) use (&$bend) {
    return $bend === null ? null : $bend($question);
});
$first = function (array $older = []) use ($put, $files, $forget): void {
    foreach (['config', 'logs', 'world'] as $name) {
        rescue(fn () => $files->createDirectory($name, '/'), report: false);
    }
    $put('server.properties', properties());
    $put(WORLD, $older['world'] ?? world());
    $put(OVERALL, overall());
    $put('world/level.dat', 'x');
    $put('version_history.json', '{"currentVersion": "26.4.1-12-0abc123 (MC: 26.4.1)"}');
    foreach (['spigot', 'bukkit'] as $name) {
        isset($older[$name]) ? $put("$name.yml", $older[$name]) : rescue(fn () => $files->deleteFiles('/', ["$name.yml"]), report: false);
    }
    $forget();
};
try {
    $put('sample.bin', profile());
    $first();

    // Who gets in, on every route. A viewer has only "view".
    $routes = [['GET', '/here', [], 200], ['GET', '/now', [], 200], ['GET', '/closer', [], 200], ['GET', '/compare', [], 200], ['GET', '/watch', [], 200], ['GET', '/watch/1', [], 404], ['GET', '/settings', [], 403],
        ['POST', '/closer', [], 403], ['POST', '/settings', ['values' => ['view' => 8], 'marks' => []], 403], ['POST', '/start', ['set' => 'g1', 'saw' => ''], 403], ['POST', '/changes/1/back', [], 404], ['POST', '/compare', ['minutes' => 3], 403], ['DELETE', '/compare/1', [], 403],
        ['PUT', '/watch', ['on' => true], 403], ['DELETE', '/watch', [], 403]];
    foreach ($routes as [$method, $path, $body, $want]) {
        $is("viewer $method $path", $want, $ask($viewer, $method, $path, $body));
        $is("stranger $method $path", 404, $ask($stranger, $method, $path, $body));
        $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
        if ($path !== '/here') {
            \Plans\Plans::$open = false;
            $is("closed $method $path", 403, $ask($full, $method, $path, $body));
            \Plans\Plans::$open = true;
        }
    }
    $is('not the admin page', 403, (function () use ($app, $kernel, $full): int {
        $request = Illuminate\Http\Request::create('/api/admin/extensions/lag', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        $app['auth']->guard('web')->setUser($full->fresh());

        return $kernel->handle($request)->getStatusCode();
    })());
    // Each right opens its own doors and no other; the panel's rights are asked too.
    $helper = Subuser::query()->where('user_id', $some->id)->where('server_id', $server->id)->first();
    $mine = $helper->permissions;
    $with = function (array $rights) use ($helper): void {
        $helper->update(['permissions' => ['websocket.connect', ...$rights]]);
    };
    $with(['ext.lag.measure', 'ext.lag.settings', 'ext.lag.start']);
    $is('nothing without "view"', [403, 403, 403], [$ask($some, 'GET', '/now'), $ask($some, 'GET', '/settings'), $ask($some, 'PUT', '/watch', ['on' => true])]);
    $with(['ext.lag.view', 'ext.lag.settings']);
    $is('settings need the right to read files', 403, $ask($some, 'GET', '/settings'));
    $with(['ext.lag.view', 'ext.lag.settings', 'file.read', 'file.read-content']);
    $is('reads', [200, false, null, []], [$ask($some, 'GET', '/settings'), $json('writes'), $json('start.flags'), $json('start.sets')]);
    $is('and does not write', 403, $ask($some, 'POST', '/settings', ['values' => ['view' => 8], 'marks' => $json('marks')]));
    $with(['ext.lag.view', 'ext.lag.start', 'startup.read']);
    $is('the start needs the right of the panel', [403, 'start_closed'], [$ask($some, 'POST', '/start', ['set' => 'g1', 'saw' => '']), $json('stop')]);
    $with($mine);
    \Plans\Plans::$limits = ['watch' => false, 'closer' => false];
    $is('the plan without the watch', [403, 'plan'], [$ask($full, 'PUT', '/watch', ['on' => true]), $json('stop')]);
    $is('the plan without the closer look', [403, 'plan'], [$ask($full, 'POST', '/closer'), $json('stop')]);
    \Plans\Plans::$limits = [];

    // The menu, and a server of another game
    $is('here', [200, true], [$ask($viewer, 'GET', '/here'), $json('fits')]);
    new ExtensionSettings('lag')->set('eggs', ['Something else']);
    $is('not here', [200, false, 404], [$ask($viewer, 'GET', '/here'), $json('fits'), $ask($full, 'GET', '/now')]);
    new ExtensionSettings('lag')->set('eggs', ['LAG TEST EGG']);
    $is('here by name', [200, true], [$ask($viewer, 'GET', '/here'), $json('fits')]);
    new ExtensionSettings('lag')->set('eggs', []);

    // Off
    $is('off', [200, 'off', null, []], [$ask($viewer, 'GET', '/now'), $json('verdict'), $json('reading'), $json('causes')]);
    $is('cannot be measured while off', [409, 'offline'], [$ask($full, 'POST', '/compare', ['minutes' => 3]), $json('stop')]);

    // On, and fine
    $mode('fine');
    $power('start');
    $is('runs', 'running', $state());
    $until(fn (): bool => $ask($viewer, 'GET', '/now') === 200 && $json('reading') !== null, 20);
    $is('fine', ['fine', 'spark', 20.0, 6.5, 3, 20, 'paper'], [$json('verdict'), $json('reading.way'), (float) $json('reading.tps'), $json('usual'), $json('reading.players'), $json('reading.most'), $json('software.id')]);
    $is('no cause without trouble', [], $json('causes'));
    $is('without a look no split', null, $json('picture.data'));
    $is('the heap from the start', (int) ($json('use.memory_limit') * 0.95), $json('heap'));
    $before = count($told());
    foreach (range(1, 5) as $_) {
        $ask($viewer, 'GET', '/now');
    }
    $is('five looks, no more questions', $before, count($told()));
    $is('only harmless words were said', [], array_values(array_diff(array_unique($told()), ['spark tps', 'list'])));

    // What is told only by smaller programs
    $mode('plain');
    $is('plain: tick query', [200, 'query', true], [$ask($viewer, 'GET', '/now'), $json('reading.way'), $json('reading.counted')]);
    $mode('frozen');
    $is('frozen', [200, 'frozen', 'frozen'], [$ask($viewer, 'GET', '/now'), $json('verdict'), $ids('causes')[0] ?? '']);
    $mode('none');
    $is('no numbers', [200, 'unknown', null], [$ask($viewer, 'GET', '/now'), $json('verdict'), $json('reading')]);
    $is('nothing to measure', [200, 'none'], [$ask($viewer, 'GET', '/closer'), $json('status')]);
    $mode('silent');
    $is('silent', [200, 'silent', null], [$ask($viewer, 'GET', '/now'), $json('verdict'), $json('reading')]);

    // Slow, with what the log says
    $mode('slow');
    $ask($viewer, 'GET', '/now');
    $put('print.txt', "Can't keep up! Is the server overloaded? Running 5023ms or 100 ticks behind");
    // The first minute after a start does not count.
    $until(fn (): bool => ($ask($viewer, 'GET', '/now') === 200 ? $json('use.up') : 0) > 62, 80);
    $put('print.txt', "Can't keep up! Is the server overloaded? Running 6023ms or 120 ticks behind\nTom joined the game");
    sleep(1);
    $forget();
    $ask($viewer, 'GET', '/now');
    Cache::forget("lag:events:$server->id");
    $is('slow', [200, 'slow', 11.2], [$ask($viewer, 'GET', '/now'), $json('verdict'), $json('reading.tps')]);
    $is('behind, by the log', ['count' => 1, 'ms' => 6023], collect($json('causes'))->firstWhere('id', 'behind')['about'] ?? null);

    // The closer look
    $is('begins', [200, 'running'], [$ask($full, 'POST', '/closer'), $json('status')]);
    $is('once only', [409, 'looking'], [$ask($full, 'POST', '/closer'), $json('stop')]);
    (new Closer($server->id))->handle();
    $is('done', [200, 'done'], [$ask($viewer, 'GET', '/closer'), $json('status')]);
    $ask($viewer, 'GET', '/now');
    // The pretended server has only just started, so its picture counts from then on.
    $is('the split', [['entities', 'plugin', 'blocks', 'chunks'], 80], [array_column($json('picture.data.parts') ?? [], 'id'), (int) $json('picture.data.ms')]);
    $is('its causes', [], array_values(array_diff(['creatures', 'plugin', 'gc'], $ids('causes'))));
    $is('no more about the start than needed', false, str_contains((string) $last->getContent(), 'G1 Young'));
    $is('the file was taken away', [], array_filter(array_column($files->getDirectory('/plugins/spark'), 'name'), fn (string $name): bool => str_ends_with($name, '.sparkprofile')));
    $is('nothing was uploaded', [], array_values(array_filter($told(), fn (string $one): bool => str_starts_with($one, 'spark') && ! in_array($one, ['spark', 'spark tps', 'spark profiler info', 'spark profiler stop --save-to-file'], true))));
    foreach ([['busy', '1.10.191', 'profiling'], ['slow', '1.5.2', 'spark_old'], ['none', '1.10.191', 'no_spark']] as [$how, $version, $why]) {
        $put('spark', $version);
        $mode($how);
        $ask($full, 'POST', '/closer');
        (new Closer($server->id))->handle();
        $is("closer: $why", [200, 'failed', $why], [$ask($viewer, 'GET', '/closer'), $json('status'), $json('note')]);
    }
    $put('spark', '1.10.191');
    $put('sample.bin', 'rubbish');
    $mode('slow');
    $ask($full, 'POST', '/closer');
    (new Closer($server->id))->handle();
    $is('closer: rubbish', [200, 'failed', 'profile_unread'], [$ask($viewer, 'GET', '/closer'), $json('status'), $json('note')]);
    $put('sample.bin', profile());
    DB::table('lag_profiles')->where('server_id', $server->id)->update(['status' => 'running', 'until' => time() - 100]);
    $is('a look whose worker died', [200, 'failed', 'closer_lost'], [$ask($viewer, 'GET', '/closer'), $json('status'), $json('note')]);

    // The settings: what is there, and nothing secret
    $is('settings', 200, $ask($full, 'GET', '/settings'));
    $is('no secret on the page', false, str_contains((string) $last->getContent(), 'TOP-SECRET'));
    $is('view', [10, 'server.properties', 7], [$row('view')['value'], $row('view')['file'], $row('view')['advice']]);
    $is('monsters from the new place', [70, WORLD], [$row('monsters')['value'], $row('monsters')['file']]);
    $is('not for Paper', [], $row('write_wait'));
    $is('without Purpur not there', [], $row('villagers_stuck'));
    $is('three sets', ['careful', 'balanced', 'fast'], array_keys($json('sets')));
    $is('a set only makes lighter', [7, null, 'ALTERNATE_CURRENT'], [$json('sets.balanced.view'), $json('sets.balanced.save_every'), $json('sets.balanced.redstone')]);
    $marks = $json('marks');
    $set = $json('sets.balanced');

    // Bad input
    foreach ([[], ['values' => 'x', 'marks' => []], ['values' => [], 'marks' => []], ['values' => ['view' => 8]], ['values' => ['nothing' => 8], 'marks' => $marks], ['values' => ['view' => 200], 'marks' => $marks], ['values' => ['view' => "8\nrcon.password=x"], 'marks' => $marks], ['values' => ['redstone' => 'x'], 'marks' => $marks], ['values' => ['view' => null], 'marks' => $marks], ['values' => ['view' => ['a']], 'marks' => $marks]] as $n => $body) {
        $is("bad settings $n", 422, $ask($full, 'POST', '/settings', $body));
    }
    $is('a setting that is not there', [409, 'not_there'], [$ask($full, 'POST', '/settings', ['values' => ['villagers_stuck' => true], 'marks' => $marks]), $json('stop')]);
    $is('without a mark', [409, 'changed'], [$ask($full, 'POST', '/settings', ['values' => ['view' => 8], 'marks' => ['a' => 'b']]), $json('stop')]);
    $is('nothing was written', [properties(), world(), overall()], [$text('server.properties'), $text(WORLD), $text(OVERALL)]);
    $is('the same value is no change', [200, null], [$ask($full, 'POST', '/settings', ['values' => ['view' => 10], 'marks' => $marks]), $json('id')]);

    // A whole set, in three files at once
    $is('written', [200, true], [$ask($full, 'POST', '/settings', ['values' => $set, 'marks' => $marks]), $json('running')]);
    $change = $json('id');
    $is('one line in each', [true, true, true], [str_contains($text('server.properties'), "\nview-distance=7\n"), str_contains($text(WORLD), '      monster: 40'), str_contains($text(OVERALL), 'player-max-chunk-generate-rate: 20.0')]);
    $is('the rest stays', [true, true, true], [str_contains($text('server.properties'), 'rcon.password=TOP-SECRET-2'), str_contains($text(WORLD), 'auto-save-interval: 6000   # as before'), str_contains($text(WORLD), '- a line: "of # their own"')]);
    $is('no leftovers', [], array_values(array_filter(array_column([...$files->getDirectory('/'), ...$files->getDirectory('/config')], 'name'), fn (string $name): bool => str_contains($name, '.lag-'))));
    $is('noted', true, $log('settings'));
    $is('no secret in our tables', false, str_contains((string) json_encode(Change::query()->where('server_id', $server->id)->get()), 'SECRET'));
    $is('the marks from before are old now', [409, 'changed'], [$ask($full, 'POST', '/settings', ['values' => ['view' => 9], 'marks' => $marks]), $json('stop')]);

    // Back, but what somebody else set since then stays
    $put('server.properties', str_replace('view-distance=7', 'view-distance=5', $text('server.properties')));
    $is('who may not write brings nothing back', 403, $ask($some, 'POST', "/changes/$change/back"));
    $is('back', [200, ['view']], [$ask($full, 'POST', "/changes/$change/back"), $json('left')]);
    $is('as it was', [str_replace('view-distance=10', 'view-distance=5', properties()), world(), overall()], [$text('server.properties'), $text(WORLD), $text(OVERALL)]);
    $is('only once', [409, 'nothing_back'], [$ask($full, 'POST', "/changes/$change/back"), $json('stop')]);
    $is('not of another server', 404, $ask($full, 'POST', '/changes/999999/back'));

    // The older place of the same settings
    $first(older());
    $ask($full, 'GET', '/settings');
    $is('older places', [['bukkit.yml', 70], ['spigot.yml', 32], ['bukkit.yml', 6000], ['spigot.yml', 0.5]], array_map(fn (string $id): array => [$row($id)['file'] ?? '', $row($id)['value'] ?? ''], ['monsters', 'awake_monsters', 'save_every', 'merge']));
    $is('written there', 200, $ask($full, 'POST', '/settings', ['values' => ['monsters' => 40, 'awake_monsters' => 24], 'marks' => $json('marks')]));
    $is('both files', [true, true], [str_contains($text('bukkit.yml'), 'monsters: 40'), str_contains($text('spigot.yml'), 'monsters: 24')]);
    $is('-1 stays', true, str_contains($text(WORLD), 'monster: -1'));

    // Files that are not what they seem
    $first();
    $put('config/paper-world-defaults.yml', "chunks:\n\tx: [1\n");
    $forget();
    $is('a broken file is closed', [200, 'broken', []], [$ask($full, 'GET', '/settings'), $json('closed')[WORLD] ?? null, $row('monsters')]);
    $is('the others are open', 10, $row('view')['value'] ?? null);
    $first();
    // A link is made the way a program on the server could make one: by the game itself.
    $put('link.txt', 'server.properties');
    $until(fn (): bool => collect($files->getDirectory('/'))->contains(fn (array $one): bool => $one['name'] === 'server.properties' && $one['symlink']), 10);
    $forget();
    $is('a link is left alone', [200, 'link', []], [$ask($full, 'GET', '/settings'), $json('closed')['server.properties'] ?? null, $row('view')]);
    $files->deleteFiles('/', ['server.properties']);
    $first();

    // The node has too much to do, or answers with an error, in the middle of two files
    foreach ([429, 500] as $status) {
        $ask($full, 'GET', '/settings');
        $marks = $json('marks');
        $renames = 0;
        $bend = function ($question) use (&$renames, $status) {
            // The second file cannot take its place.
            return str_contains($question->url(), '/files/rename') && ++$renames === 3 ? Http::response('{"error":"no"}', $status) : null;
        };
        $code = $ask($full, 'POST', '/settings', ['values' => ['view' => 7, 'monsters' => 40], 'marks' => $marks]);
        $bend = null;
        $is("$status in the middle is said", true, $code >= 400);
        $is("$status in the middle leaves both as they were", [properties(), world()], [$text('server.properties'), $text(WORLD)]);
        $is("$status leaves no change behind", 0, Change::query()->where('server_id', $server->id)->where('status', 'writing')->count());
        $bend = fn ($question) => str_contains($question->url(), '/files/write') ? Http::response('{"error":"no"}', $status) : null;
        $is("$status at the first write", true, $ask($full, 'POST', '/settings', ['values' => ['view' => 7], 'marks' => $marks]) >= 400);
        $bend = fn ($question) => str_contains($question->url(), '/api/servers') ? Http::response('{"error":"no"}', $status) : null;
        $is("$status everywhere", [true, true, true], [$ask($viewer, 'GET', '/now') >= 400, $ask($full, 'GET', '/settings') >= 400, $ask($full, 'POST', '/compare', ['minutes' => 3]) >= 400]);
        $bend = null;
        $is("after $status all is well", [200, 200], [$ask($viewer, 'GET', '/now'), $ask($full, 'GET', '/settings')]);
        $is("after $status nothing was written", properties(), $text('server.properties'));
    }
    // Between looking and writing somebody else saves: theirs stays.
    $ask($full, 'GET', '/settings');
    $marks = $json('marks');
    $bend = function ($question) use (&$bend, $put) {
        if (str_contains($question->url(), '/files/write') && str_contains(urldecode($question->url()), '.lag-new')) {
            $bend = null;
            $put('server.properties', str_replace('view-distance=10', 'view-distance=3', properties()));
        }

        return null;
    };
    $is('someone was faster', [409, 'changed'], [$ask($full, 'POST', '/settings', ['values' => ['view' => 7], 'marks' => $marks]), $json('stop')]);
    $bend = null;
    $is('and theirs is there', true, str_contains($text('server.properties'), 'view-distance=3'));
    $first();
    // The panel was ended between the two steps of a write: the file from before comes back by itself.
    $files->renameFiles('/', [['from' => 'server.properties', 'to' => 'server.properties.lag-old']]);
    $forget();
    $is('healed', [200, 10, properties()], [$ask($full, 'GET', '/settings'), $row('view')['value'] ?? null, $text('server.properties')]);

    // The start of Java
    $ask($full, 'GET', '/settings');
    $is('start by a variable', ['variable', true, '', ['g1']], [$json('start.way'), $json('start.open'), $json('start.flags'), array_keys($json('start.sets'))]);
    // The owner of the panel hid the variable: its value is not told here either, not even inside a set.
    ServerVariable::query()->where('server_id', $server->id)->update(['variable_value' => '-Dtoken=HIDDEN-1']);
    $variable = Pterodactyl\Models\EggVariable::query()->where('egg_id', $server->egg_id)->where('env_variable', 'JVM_FLAGS')->firstOrFail();
    $variable->forceFill(['user_viewable' => false])->save();
    $server = $server->fresh();
    $is('a hidden variable stays hidden', [200, null, false, false], [$ask($full, 'GET', '/settings'), $json('start.flags'), $json('start.open'), str_contains((string) $last->getContent(), 'HIDDEN-1')]);
    $is('and closed', [403, 'start_closed'], [$ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => '']), $json('stop')]);
    $variable->forceFill(['user_viewable' => true])->save();
    ServerVariable::query()->where('server_id', $server->id)->update(['variable_value' => '']);
    $server = $server->fresh();
    $ask($full, 'GET', '/settings');
    $flags = $json('start.sets.g1');
    foreach ([[], ['set' => 'x', 'saw' => ''], ['set' => ['g1'], 'saw' => ''], ['set' => 'g1', 'saw' => ['a']]] as $n => $body) {
        $is("bad start $n", 422, $ask($full, 'POST', '/start', $body));
    }
    $is('not enough memory for ZGC', [422, 'value'], [$ask($full, 'POST', '/start', ['set' => 'zgc', 'saw' => '']), $json('stop')]);
    $is('someone changed it', [409, 'changed'], [$ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => '-Dx=1']), $json('stop')]);
    $is('without the panel\'s right', 403, $ask($some, 'POST', '/start', ['set' => 'g1', 'saw' => '']));
    $is('start changed', 200, $ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => '']));
    $kept = fn (): string => (string) ServerVariable::query()->where('server_id', $server->id)->value('variable_value');
    $is('in the variable', $flags, $kept());
    $start = $json('id');
    $is('the same again', [409, 'same'], [$ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => $flags]), $json('stop')]);
    $is('start back', [200, ''], [$ask($full, 'POST', "/changes/$start/back"), $kept()]);
    // Flags of their own stay; those about memory make room.
    ServerVariable::query()->where('server_id', $server->id)->update(['variable_value' => '-Dmy.flag=1 -XX:+UseSerialGC']);
    $server = $server->fresh();
    $ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => '-Dmy.flag=1 -XX:+UseSerialGC']);
    $is('their own flags stay', "-Dmy.flag=1 $flags", $kept());
    ServerVariable::query()->where('server_id', $server->id)->update(['variable_value' => '']);
    $was = $server->startup;
    $server->forceFill(['startup' => 'python game.py java @user_jvm_args.txt @libraries/x.txt'])->save();
    $put('user_jvm_args.txt', "# My notes\n# -Xmx4G\n-Xmx200M\n");
    $ask($full, 'GET', '/settings');
    $is('start by a file', ['file', '-Xmx200M', 200], [$json('start.way'), $json('start.flags'), $json('start.heap')]);
    $is('into the file', 200, $ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => '-Xmx200M']));
    $is('notes stay', true, str_starts_with($text('user_jvm_args.txt'), "# My notes\n# -Xmx4G\n-Xmx200M\n-XX:"));
    $server->forceFill(['startup' => 'python game.py java -Xmx128M -jar server.jar'])->save();
    $ask($full, 'GET', '/settings');
    $is('a closed start', ['closed', false, 128], [$json('start.way'), $json('start.open'), $json('start.heap')]);
    $is('stays closed', [403, 'start_closed'], [$ask($full, 'POST', '/start', ['set' => 'g1', 'saw' => '']), $json('stop')]);
    $server->forceFill(['startup' => $was])->save();

    // Before and after
    $mode('slow');
    foreach ([[], ['minutes' => 4], ['minutes' => 'x'], ['minutes' => 100000]] as $n => $body) {
        $is("bad measurement $n", 422, $ask($full, 'POST', '/compare', $body));
    }
    $measure = function () use ($ask, $full, $json, $server): int {
        $ask($full, 'POST', '/compare', ['minutes' => 3]);
        $id = (int) $json('id');
        foreach (range(1, 3) as $n) {
            Cache::forget("lag:ticks:$server->id");
            // The minutes in between are only written, not waited for.
            $one = Measure::query()->find($id);
            $data = $one->data;
            $data['samples'] = array_map(fn (array $s): array => ['at' => $s['at'] - 60] + $s, $data['samples'] ?? []);
            $one->update(['data' => $data]);
            (new ServerLook($server->id))->handle();
        }

        return $id;
    };
    $one = $measure();
    $is('measured', ['done', 3], [Measure::query()->find($one)->status, count(Measure::query()->find($one)->data['samples'])]);
    $ask($full, 'GET', '/settings');
    $ask($full, 'POST', '/settings', ['values' => ['view' => 7], 'marks' => $json('marks')]);
    $mode('fine');
    $two = $measure();
    $is('side by side', [200, 'better', 'ms', $one, $two], [$ask($viewer, 'GET', '/compare'), $json('pair.result'), $json('pair.by'), $json('pair.before'), $json('pair.after')]);
    $is('what was changed between', ['was' => 10, 'to' => 7], collect($json('pair.changes'))->last()['values']['view'] ?? null);
    $is('chosen the other way round', $one, $ask($viewer, 'GET', '/compare', ['before' => $two, 'after' => $one]) === 200 ? $json('pair.before') : null);
    $is('begin', 200, $ask($full, 'POST', '/compare', ['minutes' => 5]));
    $third = $json('id');
    $is('one at a time', [409, 'measuring'], [$ask($full, 'POST', '/compare', ['minutes' => 3]), $json('stop')]);
    $is('call it off', [200, 0], [$ask($full, 'DELETE', "/compare/$third"), Measure::query()->where('server_id', $server->id)->where('status', 'running')->count()]);
    $is('gone', 404, $ask($full, 'DELETE', "/compare/$third"));

    // The watch
    $is('bad watch', [422, 422, 422], [$ask($full, 'PUT', '/watch', []), $ask($full, 'PUT', '/watch', ['on' => 'yes']), $ask($full, 'PUT', '/watch', ['on' => true, 'closer' => 'x'])]);
    $is('no watch yet', 0, DB::table('lag_watches')->where('server_id', $server->id)->count());
    $is('watch on', [200, true, true], [$ask($full, 'PUT', '/watch', ['on' => true, 'closer' => true]), Watch::waits(), $log('watch')]);
    new ExtensionSettings('lag')->set('watch', false);
    $is('the owner switched it off', [false, 403, 'watch_closed'], [Watch::on(), $ask($full, 'PUT', '/watch', ['on' => true]), $json('stop')]);
    new ExtensionSettings('lag')->forget('watch');
    $mode('fine');
    (new ServerLook($server->id))->handle();
    $is('a point', 1, DB::table('lag_points')->where('server_id', $server->id)->count());
    $is('no moment', 0, Moment::query()->where('server_id', $server->id)->count());
    \ZrzurBot\Hand::$told = [];
    $until(fn (): bool => ($ask($viewer, 'GET', '/now') === 200 ? $json('use.up') : 0) > 182, 200);
    // Not due, nothing in the log: the server hears nothing.
    $before = count($told());
    (new NodeLook($server->node_id))->handle();
    $is('a watched server that is fine hears nothing', $before, count($told()));
    foreach ([0, 1, 2] as $n) {
        $mode('slow');
        $put('people', (string) (12 + $n));
        $ask($viewer, 'GET', '/now');
        $put('print.txt', "Saving the game (this may take a moment!)\nCan't keep up! Is the server overloaded? Running ".(4000 + $n)."ms or 80 ticks behind\n[Shop] saved 912 prices\nAnn[/203.0.113.77:51234] logged in with entity id 5");
        sleep(2);
        (new ServerLook($server->id))->handle();
        // Hours later, for the next one.
        DB::table('lag_moments')->where('server_id', $server->id)->update(['at' => DB::raw('at - 20000')]);
        foreach (Moment::query()->where('server_id', $server->id)->get() as $old) {
            $old->update(['data' => ['until' => $old->at] + $old->data]);
        }
        DB::table('lag_watches')->where('server_id', $server->id)->update(['asked_at' => 0]);
    }
    $is('three moments', 3, Moment::query()->where('server_id', $server->id)->count());
    $is('told once', ['person slow', 'event slow'], \ZrzurBot\Hand::$told);
    $is('watch', [200, 3, 1], [$ask($viewer, 'GET', '/watch'), count($json('moments')), count($json('line'))]);
    $is('the same each time', true, in_array('save', array_column($json('same'), 'tag'), true) && in_array('writer:Shop', array_column($json('same'), 'tag'), true));
    $id = $json('moments.2.id');
    $is('that moment', [200, 4002, 14, null], [$ask($viewer, 'GET', "/watch/$id"), $json('behind'), $json('players'), $json('lines')]);
    $is('its lines need a right', [200, true], [$ask($full, 'GET', "/watch/$id"), in_array('[Shop] saved 912 prices', array_column($json('lines') ?? [], 'text'), true)]);
    $is('no address of a player', false, str_contains((string) $last->getContent(), '203.0.113'));
    $is('nor our own questions', false, str_contains((string) $last->getContent(), 'TPS from last'));
    // The closer look of a slow moment hangs its picture on it, but only one of its own minute.
    foreach ([[intdiv(time(), 60) - 5, null, 'a minute long before tells nothing of it'], [null, 'entities', 'with what filled the tick']] as [$minute, $first, $what]) {
        $put('sample.bin', profile($minute));
        DB::table('lag_moments')->where('id', $id)->update(['at' => time()]);
        DB::table('lag_profiles')->where('server_id', $server->id)->update(['status' => 'running', 'until' => time() + 30]);
        (new Closer($server->id, 'begin', $id))->handle();
        $is($what, [200, $first, 'done'], [$ask($viewer, 'GET', "/watch/$id"), $json('picture.parts.0.id'), DB::table('lag_profiles')->where('server_id', $server->id)->value('status')]);
    }
    $mode('none');
    (new ServerLook($server->id))->handle();
    $is('no numbers, no invented point', 1, DB::table('lag_points')->where('server_id', $server->id)->count());
    $bend = fn ($question) => Http::response('{"error":"no"}', 500);
    (new NodeLook($server->node_id))->handle();
    (new ServerLook($server->id))->handle();
    $bend = null;
    $is('an error of the node ends nothing', false, Cache::has("lag:silent:$server->node_id"));
    $bend = fn ($question) => throw new Illuminate\Http\Client\ConnectionException('no way');
    (new NodeLook($server->node_id))->handle();
    $bend = null;
    $is('a node that is away is left alone', true, Cache::pull("lag:silent:$server->node_id") === true);
    // Whoever switched the watch on lost the right to: it ends, and the server hears nothing more.
    $with = fn (array $rights) => Subuser::query()->where('user_id', $full->id)->where('server_id', $server->id)->first()->update(['permissions' => $rights]);
    $rights = Subuser::query()->where('user_id', $full->id)->where('server_id', $server->id)->first()->permissions;
    $with(array_values(array_diff($rights, ['ext.lag.measure'])));
    $before = count($told());
    (new NodeLook($server->node_id))->handle();
    $is('a watch ends with the right of its author', [0, $before], [DB::table('lag_watches')->where('server_id', $server->id)->count(), count($told())]);
    DB::table('lag_watches')->insert(['server_id' => $server->id, 'user_id' => $full->id, 'closer' => true]);
    (new ServerLook($server->id))->handle();
    $is('also when it was already on its way', [0, $before], [DB::table('lag_watches')->where('server_id', $server->id)->count(), count($told())]);
    $with($rights);
    $ask($full, 'PUT', '/watch', ['on' => true]);
    // More points than are read at once: the newest count, not the oldest.
    DB::table('lag_points')->where('server_id', $server->id)->delete();
    foreach (array_chunk(range(1, 12_050), 1000) as $some_of) {
        DB::table('lag_points')->insert(array_map(fn (int $n): array => ['server_id' => $server->id, 'at' => time() - 60 - $n * 30, 'data' => json_encode(['at' => time() - 60 - $n * 30, 'ms' => 5, 'tps' => 20])], $some_of));
    }
    $all_points = Lag\Moments::known($server)[1];
    $is('the newest points are the ones shown', [12_000, true, true], [count($all_points), end($all_points)['at'] > time() - 200, $all_points[0]['at'] < end($all_points)['at']]);
    $mode('fine');

    // For administrators
    $board = function () use ($app, $kernel, $admin, &$last): int {
        $app->forgetScopedInstances();
        $request = Illuminate\Http\Request::create('/api/admin/extensions/lag', 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        $app->instance('request', $request);
        $app['auth']->forgetGuards();
        $app['auth']->guard('web')->setUser($admin->fresh());
        $last = $kernel->handle($request);

        return $last->getStatusCode();
    };
    DB::table('lag_seen')->where('server_id', $server->id)->update(['verdict' => 'slow', 'at' => time()]);
    Cache::forget("lag:node:$server->node_id");
    $is('board', [200, true, false], [$board(), in_array('Lag test', array_column($json('servers'), 'name'), true), $json('nodes.0.silent')]);
    $is('the machine', true, $json('nodes.0.threads') > 0 && $json('nodes.0.memory_all') > 0 && $json('nodes.0.running') >= 1);
    Cache::forget("lag:node:$server->node_id");
    $bend = fn ($question) => Http::response('{"error":"no"}', 500);
    $is('board while a node fails', [200, true], [$board(), $json('nodes.0.silent')]);
    $bend = null;
    Cache::forget("lag:node:$server->node_id");

    // Forgetting, switching off, and a server that is deleted
    $is('forget', [200, 0, 0, 1], [$ask($full, 'DELETE', '/watch'), Moment::query()->where('server_id', $server->id)->count(), DB::table('lag_points')->where('server_id', $server->id)->count(), DB::table('lag_watches')->where('server_id', $server->id)->count()]);
    $is('watch off', [200, 0], [$ask($full, 'PUT', '/watch', ['on' => false]), DB::table('lag_watches')->where('server_id', $server->id)->count()]);
    $power('stop');
    $gone = $server->id;
    app(Pterodactyl\Contracts\Servers\DeletesServers::class)->withForce()->delete($server);
    $rest = 0;
    foreach (['seen', 'watches', 'points', 'moments', 'profiles', 'changes', 'measures'] as $table) {
        $rest += DB::table("lag_$table")->where('server_id', $gone)->count();
    }
    $is('nothing stays of a deleted server', 0, $rest);
} catch (Throwable $problem) {
    $wrong++;
    echo $problem, "\n";
}
$clean();
echo $wrong ? "$asked asked, $wrong wrong\n" : "$asked asked, 0 wrong\n";
exit($wrong ? 1 : 0);
