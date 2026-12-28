<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Throwable;

/** Every minute, inside the scheduler of the panel: only asks our own tables what there is to do and hands it to the queue. */
final class Watch
{
    public static function on(): bool
    {
        return (bool) (new ExtensionSettings('lag')->get('watch') ?? true);
    }

    /** Minutes between two questions to a server that is fine. */
    public static function every(): int
    {
        return max(2, min(60, (int) (new ExtensionSettings('lag')->get('every') ?? 5)));
    }

    public static function days(): int
    {
        return max(1, min(30, (int) (new ExtensionSettings('lag')->get('days') ?? 7)));
    }

    /** Whether the person who switched the watch on may still do so. If not, or if they are gone, the watch ends. */
    public static function stands(object $watch, Server $server): bool
    {
        $user = User::query()->find($watch->user_id);
        if ($user !== null && $user->can('ext.lag.view', $server) && $user->can('ext.lag.measure', $server)) {
            return true;
        }
        DB::table('lag_watches')->where('server_id', $server->id)->where('user_id', $watch->user_id)->delete();

        return false;
    }

    /** Asked before anything runs. Without a watch, a measurement or something old to forget, nothing does. */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => Measure::query()->where('status', 'running')->exists() || (self::on() && DB::table('lag_watches')->exists()) || (self::cleans() && (DB::table('lag_points')->exists() || DB::table('lag_moments')->exists())), false, false);
    }

    private static function cleans(): bool
    {
        // A minute of our own, not the full hour where everybody works.
        return (int) date('i') === 23;
    }

    public static function tick(): void
    {
        try {
            foreach (Measure::query()->where('status', 'running')->limit(200)->pluck('server_id') as $server) {
                ServerLook::dispatch((int) $server);
            }
            if (self::on()) {
                foreach (DB::table('lag_watches')->join('servers', 'servers.id', '=', 'lag_watches.server_id')->distinct()->pluck('servers.node_id') as $node) {
                    Nodes::leftOut((int) $node) || NodeLook::dispatch((int) $node);
                }
            }
            if (self::cleans()) {
                foreach (['lag_points', 'lag_moments'] as $table) {
                    DB::table($table)->where('at', '<', time() - self::days() * 86400)->limit(20_000)->delete();
                }
            }
        } catch (Throwable $problem) {
            // During an update or a removal the tables can be missing.
            logger()->warning('lag: the minute could not be looked at', ['problem' => $problem->getMessage()]);
        }
    }

    /** Whatever we know about a server that is deleted goes with it. */
    public static function forget(int $server): void
    {
        foreach (['seen', 'watches', 'points', 'moments', 'profiles', 'changes', 'measures'] as $table) {
            DB::table("lag_$table")->where('server_id', $server)->delete();
        }
    }
}
