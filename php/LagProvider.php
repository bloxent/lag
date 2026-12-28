<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class LagProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-lag::settings.$key");
        $this->registerPermissions($say('rights'), array_combine(
            $all = ['view', 'measure', 'settings', 'start'],
            array_map(fn (string $right): string => $say("right_$right"), $all),
        ));
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('watch', 'watch', true, ['boolean'])->field('toggle')->label($say('watch'))->help($say('watch_help')),
            Setting::make('every', 'every', 5, ['integer', 'between:2,60'])->field('number')->label($say('every'))->help($say('every_help')),
            Setting::make('days', 'days', 7, ['integer', 'between:1,30'])->field('number')->label($say('days'))->help($say('days_help')),
            Setting::make('eggs', 'eggs', [])->list(['max:191'], 100)->label($say('eggs'))->help($say('eggs_help')),
        ]));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['fits' => $user->can('ext.lag.view', $server) && Place::fits($server)]);
        $this->registerSchedule(function (Schedule $schedule): void {
            // Only when there is something: a panel that does not use it runs nothing.
            $schedule->call(Watch::tick(...))->everyMinute()->name('lag:watch')->withoutOverlapping(5)->when(Watch::waits(...));
        });
        Server::deleted(static function (Server $server): void {
            rescue(fn () => Watch::forget($server->id), report: false);
        });
        // The panel deletes our files before it says "removed": what clears up must need none of our classes.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier !== 'lag') {
                return;
            }
            foreach (['seen', 'watches', 'points', 'moments', 'profiles', 'changes', 'measures'] as $table) {
                Schema::dropIfExists("lag_$table");
            }
            DB::table('migrations')->where('migration', '2026_12_28_030000_create_lag_tables')->delete();
        });
    }
}
