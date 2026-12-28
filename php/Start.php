<?php

declare(strict_types=1);

namespace Lag;

use Illuminate\Support\Facades\Validator;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** How Java is started: how much memory the game may have, which garbage collector, and whether a person here may change that. */
final class Start
{
    /** The flags PaperMC names for the version, without -Xms and -Xmx. Source: docs.papermc.io, "Aikar's Flags", and what its download service names for 1.21.11 and 26.4.1. */
    private const array G1 = ['-XX:+AlwaysPreTouch', '-XX:+DisableExplicitGC', '-XX:+ParallelRefProcEnabled', '-XX:+PerfDisableSharedMem', '-XX:+UnlockExperimentalVMOptions', '-XX:+UseG1GC', '-XX:G1HeapRegionSize=8M', '-XX:G1HeapWastePercent=5',
        '-XX:G1MaxNewSizePercent=40', '-XX:G1MixedGCCountTarget=4', '-XX:G1MixedGCLiveThresholdPercent=90', '-XX:G1NewSizePercent=30', '-XX:G1RSetUpdatingPauseTimePercent=5', '-XX:G1ReservePercent=20', '-XX:InitiatingHeapOccupancyPercent=15',
        '-XX:MaxGCPauseMillis=200', '-XX:MaxTenuringThreshold=1', '-XX:SurvivorRatio=32'];

    private const array G1_25 = ['-XX:+UseCompactObjectHeaders', '-XX:+AlwaysPreTouch', '-XX:+DisableExplicitGC', '-XX:+PerfDisableSharedMem', '-XX:+UnlockExperimentalVMOptions', '-XX:+UseG1GC', '-XX:G1HeapRegionSize=8M', '-XX:G1MaxNewSizePercent=40',
        '-XX:G1MixedGCCountTarget=4', '-XX:G1MixedGCLiveThresholdPercent=90', '-XX:G1NewSizePercent=30', '-XX:G1RSetUpdatingPauseTimePercent=5', '-XX:G1ReservePercent=20', '-XX:InitiatingHeapOccupancyPercent=15', '-XX:MaxTenuringThreshold=1', '-XX:SurvivorRatio=32'];

    /** Everything about collecting garbage: this goes when one of the sets comes. Whatever else stands there stays. */
    private const string OURS = '/^-XX:(?:[+-](?:Use(?:G1|Z|Shenandoah|Serial|Parallel|ConcMarkSweep|ParNew)\w*GC|ZGenerational|UseCompactObjectHeaders|AlwaysPreTouch|DisableExplicitGC|ParallelRefProcEnabled|PerfDisableSharedMem|UnlockExperimentalVMOptions)|G1\w+=\S+|InitiatingHeapOccupancyPercent=\S+|MaxGCPauseMillis=\S+|MaxTenuringThreshold=\S+|SurvivorRatio=\S+)$/';

    private const string FILE = 'user_jvm_args.txt';

    /** From this much memory on ZGC is offered. Our own limit: it trades memory and processor for short pauses. */
    private const int ZGC_FROM = 8192;

    private function __construct(private readonly Server $server, private readonly ServerFiles $files, private readonly ?EggVariable $variable, public readonly string $way, public readonly string $flags, public readonly string $whole, private readonly ?string $text) {}

    public static function of(Server $server, ServerFiles $files): self
    {
        $values = [];
        $variables = [];
        foreach ($server->resolvedVariables() as $one) {
            $values[$one->env_variable] = (string) ($one->server_value ?? $one->default_value);
            $variables[$one->env_variable] = $one;
        }
        $values += ['SERVER_MEMORY' => (string) $server->memory];
        $startup = (string) $server->startup;
        $fill = fn (string $text): string => (string) preg_replace_callback('/\{\{\s*(\w+)\s*\}\}|\$\{?(\w+)\}?/', fn (array $part): string => $values[$part[1] ?: $part[2]] ?? '', $text);
        // A variable that stands alone between "java" and the program can hold flags.
        $front = preg_match('/^(.*?\bjava\b)(.*?)(?=\s(?:-jar|@libraries|@unix_args|-cp|-classpath)\b|$)/s', $startup, $part) === 1 ? $part[2] : '';
        $own = null;
        preg_match_all('/(?<=\s)(?:\{\{\s*(\w+)\s*\}\}|\$\{?(\w+)\}?)(?=\s|$)/', $front, $alone, PREG_SET_ORDER);
        foreach ($alone as $one) {
            $name = $one[1] ?: $one[2];
            if (isset($variables[$name]) && (preg_match('/FLAG|JVM|JAVA|ARG|OPT/', $name) === 1 || str_starts_with(trim($values[$name]), '-'))) {
                $own = $variables[$name];
                break;
            }
        }
        $text = str_contains($startup, '@'.self::FILE) ? $files->text(self::FILE, 50_000) : null;
        [$way, $flags] = match (true) {
            $own !== null => ['variable', $values[$own->env_variable]],
            $text !== null => ['file', implode(' ', self::lines($text))],
            default => ['closed', ''],
        };

        return new self($server, $files, $own, $way, trim($flags), trim($fill($front).' '.($text === null ? '' : implode(' ', self::lines($text)))), $text);
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $text)), fn (string $line): bool => $line !== '' && $line[0] !== '#'));
    }

    /** The most the game may use, in MiB. $limit is what the container has. Null: Java decides, or it cannot be read. */
    public function heap(int $limit): ?int
    {
        if (preg_match_all('/(?<=\s|^)-Xmx(\d+)([kKmMgG]?)(?=\s|$)/', $this->whole, $all, PREG_SET_ORDER) > 0) {
            [, $many, $unit] = end($all);

            return match (strtolower($unit)) {
                'g' => (int) $many * 1024,
                'm' => (int) $many,
                'k' => intdiv((int) $many, 1024),
                default => intdiv((int) $many, 1_048_576),
            } ?: null;
        }

        return $limit > 0 && preg_match('/(?<=\s|^)-XX:MaxRAMPercentage=(\d+(?:\.\d+)?)(?=\s|$)/', $this->whole, $part) === 1 ? (int) ($limit * min(100, (float) $part[1]) / 100) : null;
    }

    /** g1 (with the known flags), g1_plain, zgc, serial, parallel, shenandoah, or null where nothing is said. */
    public function collector(): ?string
    {
        return match (true) {
            preg_match('/-XX:\+UseZGC\b/', $this->whole) === 1 => 'zgc',
            preg_match('/-XX:\+UseSerialGC\b/', $this->whole) === 1 => 'serial',
            preg_match('/-XX:\+UseParallelGC\b/', $this->whole) === 1 => 'parallel',
            preg_match('/-XX:\+UseShenandoahGC\b/', $this->whole) === 1 => 'shenandoah',
            preg_match('/-XX:G1NewSizePercent=/', $this->whole) === 1 => 'g1',
            preg_match('/-XX:\+UseG1GC\b/', $this->whole) === 1 => 'g1_plain',
            default => null,
        };
    }

    /** The number in the name of the image, as the panel's eggs have it: "yolks:java_21". */
    public static function java(Server $server): ?int
    {
        return preg_match('/java[_-]?(\d{1,2})\b/i', (string) $server->image, $part) === 1 ? (int) $part[1] : null;
    }

    /** @return array<string, string> the sets that fit this Java and this much memory */
    public function sets(?int $java): array
    {
        if ($java === null || $java < 11) {
            return [];
        }
        $keep = array_filter(preg_split('/\s+/', $this->flags, -1, PREG_SPLIT_NO_EMPTY), fn (string $flag): bool => preg_match(self::OURS, $flag) !== 1);
        $all = ['g1' => $java >= 25 ? self::G1_25 : self::G1];
        if ($java >= 21 && $this->server->memory >= self::ZGC_FROM) {
            // From Java 23 on ZGC works by generations without being asked.
            $all['zgc'] = ['-XX:+UseZGC', ...($java < 23 ? ['-XX:+ZGenerational'] : []), '-XX:+AlwaysPreTouch', '-XX:+DisableExplicitGC', '-XX:+PerfDisableSharedMem'];
        }

        return array_map(fn (array $flags): string => implode(' ', [...$keep, ...$flags]), $all);
    }

    /** The panel hides the value of a variable whose owner said so; then it is not told here either. */
    public function shows(User $user): bool
    {
        return $user->can('startup.read', $this->server) && ($this->way !== 'variable' || $this->variable->user_viewable);
    }

    public function open(?User $user): bool
    {
        if ($user === null || ! $user->can('ext.lag.start', $this->server)) {
            return false;
        }

        return match ($this->way) {
            'variable' => $this->variable->user_viewable && $this->variable->user_editable && $user->can('startup.update', $this->server),
            'file' => $user->can('file.update', $this->server),
            default => false,
        };
    }

    /** @param string $saw the flags the person had before their eyes */
    public function save(User $user, string $set, string $saw, ?int $java): Change
    {
        throw_unless($this->open($user), new Refused('start_closed', 403));
        throw_if($saw !== $this->flags, new Refused('changed', 409, ['file' => $this->way === 'file' ? self::FILE : $this->variable->env_variable]));
        $to = $this->sets($java)[$set] ?? throw new Refused('value', 422);
        throw_if($to === $this->flags, new Refused('same'));
        $this->put($to);

        $change = Change::query()->create(['server_id' => $this->server->id, 'by' => $user->username, 'kind' => 'start', 'status' => 'done', 'data' => ['was' => $this->flags, 'to' => $to, 'set' => $set]]);
        Activity::event('server:lag.start')->subject($this->server)->property('name', $set)->log();

        return $change;
    }

    public function back(User $user, Change $change): void
    {
        throw_unless($this->open($user), new Refused('start_closed', 403));
        throw_if($this->flags !== $change->data['to'], new Refused('nothing_back'));
        $this->put($change->data['was']);
        $change->update(['status' => 'back']);
        Activity::event('server:lag.start')->subject($this->server)->property('name', 'back')->log();
    }

    private function put(string $flags): void
    {
        if ($this->way === 'variable') {
            throw_if(Validator::make(['value' => $flags], ['value' => $this->variable->rules])->fails(), new Refused('start_rules', 422));
            app(UpdatesServerVariable::class)->update($this->server, $this->variable->id, $flags);

            return;
        }
        // Comments stay on top, the flags follow one to a line.
        $kept = array_filter(explode("\n", str_replace("\r", '', (string) $this->text)), fn (string $line): bool => str_starts_with(ltrim($line), '#'));
        $this->files->write(self::FILE, implode("\n", [...$kept, ...preg_split('/\s+/', $flags, -1, PREG_SPLIT_NO_EMPTY)])."\n", (string) $this->text);
    }
}
