<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

/** The watch: a line of the last days, and each slow moment as it was. */
final class WatchController
{
    use Guards;

    /** Seconds one piece of the line stands for. */
    private const int PIECE = 1800;

    public function index(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server);
        [$slow, $fine] = Moments::known($server);
        $watch = DB::table('lag_watches')->where('server_id', $server->id)->first();
        $line = [];
        foreach ($fine as $one) {
            $at = intdiv($one['at'], self::PIECE) * self::PIECE;
            $line[$at] ??= ['at' => $at, 'ms' => null, 'tps' => 20.0];
            $line[$at]['ms'] = $one['ms'] === null ? $line[$at]['ms'] : max($line[$at]['ms'] ?? 0, $one['ms']);
            $line[$at]['tps'] = min($line[$at]['tps'], $one['tps'] ?? 20);
        }

        return new JsonResponse([
            'on' => $watch !== null, 'closer' => (bool) ($watch->closer ?? true), 'asked' => (int) ($watch->asked_at ?? 0), 'open' => Watch::on(), 'plan' => (bool) Allowed::limit($server, 'watch', true), 'may' => $user->can('ext.lag.measure', $server),
            'days' => Watch::days(), 'every' => Watch::every(), 'now' => time(), 'line' => array_values($line),
            'moments' => array_map(fn (array $one): array => ['id' => $one['id'], 'at' => $one['at'], 'until' => $one['until'] ?? $one['at'], 'times' => $one['times'] ?? 1, 'tps' => $one['tps'], 'behind' => $one['behind'] ?? null, 'picture' => ($one['picture'] ?? null) !== null], $slow),
            'same' => Moments::same($slow, $fine, (int) Cache::get("lag:ahead:$server->id", 0)),
        ]);
    }

    public function moment(Request $request, Server $server, int $moment): JsonResponse
    {
        $user = $this->let($request, $server);
        $one = Moment::query()->where('server_id', $server->id)->find($moment) ?? throw new Refused('gone', 404);
        $data = $one->data;
        // Lines of the console are for those who may see the console or the log.
        $reads = $user->can('control.console', $server) || $user->can('file.read-content', $server);

        return new JsonResponse(['id' => $one->id, 'at' => $one->at, 'lines' => $reads ? $data['lines'] ?? [] : null, 'picture' => NowController::shown($data['picture'] ?? null)] + array_diff_key($data, ['lines' => 0, 'picture' => 0]));
    }

    public function switch(Request $request, Server $server): JsonResponse
    {
        $user = $this->let($request, $server, 'ext.lag.measure');
        $asked = $request->validate(['on' => ['required', 'boolean:strict'], 'closer' => ['sometimes', 'boolean:strict']]);
        if ($asked['on']) {
            throw_unless(Watch::on(), new Refused('watch_closed', 403));
            throw_unless((bool) Allowed::limit($server, 'watch', true), new Refused('plan', 403));
            DB::table('lag_watches')->updateOrInsert(['server_id' => $server->id], ['user_id' => $user->id, 'closer' => $asked['closer'] ?? true, 'updated_at' => now()]);
        } else {
            DB::table('lag_watches')->where('server_id', $server->id)->delete();
        }
        Activity::event($asked['on'] ? 'server:lag.watch' : 'server:lag.watch_off')->subject($server)->log();

        return new JsonResponse(['on' => $asked['on']]);
    }

    /** Everything that was noted goes. The watch itself stays as it is. */
    public function forget(Request $request, Server $server): JsonResponse
    {
        $this->let($request, $server, 'ext.lag.measure');
        DB::table('lag_points')->where('server_id', $server->id)->delete();
        DB::table('lag_moments')->where('server_id', $server->id)->delete();
        Activity::event('server:lag.forget')->subject($server)->log();

        return new JsonResponse(['done' => true]);
    }
}
