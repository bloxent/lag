<?php

declare(strict_types=1);

namespace Lag;

use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** The speed settings of one server: read from its files, changed in them, and brought back. */
final class Settings
{
    /** @var array<string, Sheet> */
    private array $sheets = [];

    /** @var array<string, string> files that cannot be used, and why */
    public array $closed = [];

    /** @var array<string, array{file: string, place: string, value: int|float|bool|string}> */
    public array $found = [];

    public function __construct(private readonly Server $server, private readonly ServerFiles $files, private readonly array $software)
    {
        foreach (Dials::FILES as $path) {
            $there = $files->entry($path);
            $text = $files->text($path);
            if ($text === null) {
                $there !== null && $this->closed[$path] = $there['link'] ? 'link' : 'large';

                continue;
            }
            $sheet = new Sheet($path, $text);
            if (! $sheet->sound()) {
                $this->closed[$path] = 'broken';

                continue;
            }
            $this->sheets[$path] = $sheet;
        }
        foreach (Dials::all() as $id => $dial) {
            // Paper writes the world in its own way; there this one does nothing.
            if ($id === 'write_wait' && in_array($software['id'], Place::PAPER, true)) {
                continue;
            }
            foreach ($dial['at'] as [$file, $place]) {
                $value = ($this->sheets[$file] ?? null)?->value($place);
                if ($value !== null && Dials::known($dial, $value)) {
                    $this->found[$id] = ['file' => $file, 'place' => $place, 'value' => $dial['type'] === 'choice' ? strtoupper((string) $value) : $value];
                    break;
                }
            }
        }
    }

    public static function of(Server $server, ?ServerFiles $files = null): self
    {
        $files ??= new ServerFiles($server);

        return new self($server, $files, Place::software($server, $files));
    }

    public function value(string $id): int|float|bool|string|null
    {
        return $this->found[$id]['value'] ?? null;
    }

    /** @return array<string, string> a mark for each file: who changes one shows with it which one they saw */
    public function marks(): array
    {
        return array_map(fn (Sheet $sheet): string => $sheet->mark, $this->sheets);
    }

    /**
     * What we would set on this server, only ever something lighter than what is there. Null: leave it.
     *
     * @param  array<string, float>  $shares  part of the tick => how much of it, 0 to 1
     */
    public function advice(string $id, string $verdict, array $shares): int|float|bool|string|null
    {
        $dial = Dials::all()[$id];
        $share = $shares[$dial['part']] ?? null;
        $set = match ($verdict) {
            'slow' => $share !== null && $share >= 0.35 ? 2 : 1,
            'sometimes' => $share !== null && $share >= 0.25 ? 1 : 0,
            default => null,
        };
        // Where the look closer says that this part takes next to nothing, turning it down helps nobody.
        if ($set === null || ($share !== null && $share < 0.05)) {
            return null;
        }

        return $this->lighter($id, $dial['sets'][$set]);
    }

    /** @return array<string, int|float|bool|string> what one of the three sets would change here */
    public function set(int $number): array
    {
        $all = [];
        foreach (array_keys($this->found) as $id) {
            $to = $this->lighter($id, Dials::all()[$id]['sets'][$number]);
            $to !== null && $all[$id] = $to;
        }

        return $all;
    }

    private function lighter(string $id, int|float|bool|string|null $to): int|float|bool|string|null
    {
        return $to !== null && Dials::lighter(Dials::all()[$id], $to, $this->found[$id]['value']) ? $to : null;
    }

    /**
     * @param  array<string, mixed>  $values  id => what it shall be
     * @param  array<string, mixed>  $marks  file => the mark of the file the person saw
     */
    public function save(User $user, array $values, array $marks): ?Change
    {
        $todo = $was = [];
        foreach ($values as $id => $value) {
            $dial = Dials::all()[$id] ?? throw new Refused('value', 422);
            $here = $this->found[$id] ?? throw new Refused('not_there');
            $value = Dials::checked($dial, $value);
            if ($value === $here['value'] || ((is_int($value) || is_float($value)) && (float) $value === (float) $here['value'])) {
                continue;
            }
            throw_if(($marks[$here['file']] ?? null) !== $this->sheets[$here['file']]->mark, new Refused('changed', 409, ['file' => $here['file']]));
            $todo[$here['file']][$here['place']] = $value;
            $was[$id] = ['file' => $here['file'], 'place' => $here['place'], 'was' => $here['value'], 'to' => $value];
        }
        if ($todo === []) {
            return null;
        }
        $change = Change::query()->create(['server_id' => $this->server->id, 'by' => $user->username, 'kind' => 'settings', 'status' => 'writing', 'data' => ['values' => $was]]);
        try {
            $this->write($todo);
        } catch (Throwable $problem) {
            if ($problem instanceof Refused && $problem->getMessage() === 'half') {
                // What did get written can still be brought back later.
                $wrote = explode(', ', (string) $problem->about['file']);
                $change->update(['status' => 'done', 'data' => ['values' => array_filter($was, fn (array $one): bool => in_array($one['file'], $wrote, true))]]);
            } else {
                $change->delete();
            }
            throw $problem;
        }
        $change->update(['status' => 'done']);
        Activity::event('server:lag.settings')->subject($this->server)->property('name', implode(', ', array_keys($was)))->log();

        return $change;
    }

    /**
     * Brings back what a change made different. What somebody set to something else since then stays as they set it.
     *
     * @return list<string> what was left alone
     */
    public function back(Change $change): array
    {
        $todo = $left = [];
        foreach ($change->data['values'] as $id => $one) {
            $now = ($this->sheets[$one['file']] ?? null)?->value($one['place']);
            $same = is_string($now) && is_string($one['to']) ? strcasecmp($now, $one['to']) === 0 : (is_bool($now) || is_bool($one['to']) ? $now === $one['to'] : $now !== null && (float) $now === (float) $one['to']);
            if (! $same) {
                $left[] = $id;

                continue;
            }
            // JSON keeps no difference between 1 and 1.0, the file does.
            $todo[$one['file']][$one['place']] = Dials::all()[$id]['type'] === 'real' ? (float) $one['was'] : $one['was'];
        }
        throw_if($todo === [], new Refused('nothing_back'));
        $this->write($todo);
        $change->update(['status' => 'back']);
        Activity::event('server:lag.back')->subject($this->server)->property('name', implode(', ', array_diff(array_keys($change->data['values']), $left)))->log();

        return $left;
    }

    /** All files or none. @param array<string, array<string, int|float|bool|string>> $todo */
    private function write(array $todo): void
    {
        // Everything is worked out before the first file is touched.
        $new = [];
        foreach ($todo as $file => $changes) {
            $new[$file] = $this->sheets[$file]->with($changes);
        }
        $done = [];
        try {
            foreach ($new as $file => $sheet) {
                $this->files->write($file, $sheet->text, $this->sheets[$file]->text);
                $done[] = $file;
            }
        } catch (Throwable $problem) {
            foreach ($done as $file) {
                // Tried more than once: a node that has too much to do often has time a moment later.
                try {
                    retry([400, 1200, 3000], fn () => $this->files->write($file, $this->sheets[$file]->text, $new[$file]->text));
                } catch (Throwable) {
                    throw new Refused('half', 409, ['file' => implode(', ', $done)]);
                }
            }
            throw $problem;
        }
    }
}
