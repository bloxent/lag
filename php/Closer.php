<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Looks closer with spark: what fills the ticks. Every command here keeps the profile on the server ("--save-to-file"); without that word spark would
 * send it to its makers' website. On Paper a profile runs all the time: it is saved and goes on. Elsewhere one of 30 seconds is made.
 */
final class Closer implements ShouldQueue
{
    use Dispatchable;

    private const int SECONDS = 30;

    /** From this version on spark can keep a profile on the server. Older ones would send it away. */
    private const string LEAST = '1.6';

    public int $tries = 1;

    public int $timeout = 50;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $server, private readonly string $step = 'begin', private readonly ?int $moment = null) {}

    /** @return array{status: string, note: string|null, until: int, at: int, data: array<string, mixed>|null} */
    public static function state(Server $server): array
    {
        $row = Picture::query()->find($server->id);
        // A worker that died says nothing any more.
        if ($row?->status === 'running' && $row->until < time() - 60) {
            $row->fill(['status' => 'failed', 'note' => 'closer_lost'])->save();
        }

        return ['status' => $row->status ?? 'none', 'note' => $row?->note, 'until' => (int) $row?->until, 'at' => (int) $row?->at, 'data' => $row?->data];
    }

    public static function begin(Server $server, ?int $moment = null): void
    {
        Refused::locked("lag:closer:$server->id", 20, 5, function () use ($server): void {
            throw_if(self::state($server)['status'] === 'running', new Refused('looking'));
            Picture::query()->updateOrCreate(['server_id' => $server->id], ['status' => 'running', 'note' => null, 'until' => time() + 25]);
        });
        self::dispatch($server->id, 'begin', $moment);
    }

    public function handle(): void
    {
        $server = Server::query()->find($this->server);
        $row = Picture::query()->find($this->server);
        if ($server === null || $row?->status !== 'running') {
            return;
        }
        try {
            $this->step === 'begin' ? $this->start($server, $row) : $this->fetch($server, $row, null);
        } catch (Throwable $problem) {
            $row->fill(['status' => 'failed', 'note' => $problem instanceof Refused ? $problem->getMessage() : 'closer_failed'])->save();
            $problem instanceof Refused || logger()->info('lag: the closer look did not work', ['server' => $this->server, 'problem' => $problem->getMessage()]);
        }
    }

    private function start(Server $server, Picture $row): void
    {
        $console = new Console($server);
        throw_if($console->use()['state'] !== 'running', new Refused('offline'));
        $this->old($server, $console);
        $running = $console->ask(['spark profiler info'], function (array $lines): ?string {
            $text = implode("\n", array_map(Log::message(...), $lines));

            return match (true) {
                str_contains($text, "The profiler isn't running!"), str_contains($text, "There isn't an active profiler") => 'no',
                // The word comes a line behind the first one.
                preg_match('/running in the background for/', $text) === 1 => str_contains($text, 'automatically') ? 'always' : 'theirs',
                preg_match('/So far, it has profiled for/', $text) === 1 => 'theirs',
                default => null,
            };
        }) ?? throw new Refused('spark_silent');
        throw_if($running === 'theirs', new Refused('profiling'));
        if ($running === 'always') {
            $path = $console->ask(['spark profiler stop --save-to-file'], self::written(...), 20);
            $this->fetch($server, $row, $path ?? throw new Refused('spark_silent'));

            return;
        }
        $begun = $console->ask(['spark profiler start --timeout '.self::SECONDS.' --save-to-file'], fn (array $lines): ?bool => str_contains(implode("\n", $lines), 'Profiler is now running!') ?: null, 10);
        throw_if($begun === null, new Refused('spark_silent'));
        $row->fill(['until' => time() + self::SECONDS + 25])->save();
        $next = new self($this->server, 'fetch', $this->moment);
        $next->delay = self::SECONDS + 4;
        dispatch($next);
    }

    /** Whether this spark is new enough to keep a profile here. */
    private function old(Server $server, Console $console): void
    {
        $version = Cache::remember("lag:spark:$server->id", 3600, fn (): string => $console->ask(['spark'], function (array $lines): ?string {
            foreach ($lines as $line) {
                if (preg_match('/\bspark v(\d+(?:\.\d+)+)/', Log::message($line), $part) === 1) {
                    return $part[1];
                }
            }

            return array_any($lines, fn (string $line): bool => preg_match('/Unknown (?:or incomplete )?command/i', $line) === 1) ? '0' : null;
        }) ?? '');
        if ($version === '' || $version === '0') {
            Cache::forget("lag:spark:$server->id");
            throw new Refused($version === '0' ? 'no_spark' : 'spark_silent');
        }
        throw_if(version_compare($version, self::LEAST, '<'), new Refused('spark_old'));
    }

    /** @param list<string> $lines */
    private static function written(array $lines): ?string
    {
        foreach (array_reverse($lines) as $line) {
            if (preg_match('~Data has been written to: (?:\./)?((?:plugins|config|mods)/spark/[\w.-]+\.sparkprofile)\s*$~D', $line, $part) === 1 && ! str_contains($part[1], '..')) {
                return $part[1];
            }
        }

        return null;
    }

    private function fetch(Server $server, Picture $row, ?string $path): void
    {
        $path ??= self::written((new Console($server))->lines()) ?? throw new Refused('spark_silent');
        $files = new ServerFiles($server);
        $size = $files->entry($path)['size'] ?? throw new Refused('spark_silent');
        $bytes = $files->text($path, Profile::LARGEST);
        // It was made for this only.
        rescue(fn () => $files->remove($path), report: false);
        throw_if($bytes === null, new Refused($size > Profile::LARGEST ? 'profile_large' : 'spark_silent'));
        $moment = $this->moment === null ? null : Moment::query()->where('server_id', $server->id)->find($this->moment);
        // The newest minutes for the page; for a slow moment its own minute.
        $row->fill(['status' => 'done', 'note' => null, 'at' => time(), 'data' => Profile::read($bytes)])->save();
        if ($moment !== null) {
            // Only the time the moment itself speaks of: another slow minute shortly before had other reasons.
            $that = rescue(fn (): array => Profile::read($bytes, $moment->at - ($moment->data['span'] ?? 0), $moment->at + 60), null, false);
            // A minute that was fine says nothing about the slow one.
            if ($that !== null && ($that['tps'] < 19 || $that['max'] > 100)) {
                $moment->data = ['picture' => $that] + $moment->data;
                $moment->save();
            }
        }
    }
}
