<?php

declare(strict_types=1);

namespace Lag;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * A settings file, seen as single values at places like "chunks.auto-save-interval". Only the value itself is ever replaced, so comments, order and
 * lines nobody knows stay as they are. Afterwards the whole file is read again: if anything else than the asked became different, nothing is given back.
 */
final class Sheet
{
    /** @var array<string, array{at: int, long: int, raw: string}> */
    private array $values = [];

    /** @var array<string, true> places that are there twice: which one counts is not ours to say */
    private array $twice = [];

    public readonly string $mark;

    public function __construct(private readonly string $path, public readonly string $text)
    {
        $this->mark = hash('sha256', $text);
        str_ends_with($path, '.properties') ? $this->properties() : $this->yaml();
    }

    private function add(string $place, int $at, string $raw): void
    {
        if (isset($this->values[$place])) {
            $this->twice[$place] = true;
        }
        $this->values[$place] = ['at' => $at, 'long' => strlen($raw), 'raw' => $raw];
    }

    private function properties(): void
    {
        $at = 0;
        $goes = false;
        foreach (preg_split('/(?<=\n)/', $this->text) as $line) {
            // A line that ends with one backslash goes on in the next.
            if (! $goes && preg_match('/^([ \t]*)([A-Za-z0-9._-]+)([ \t]*[=:][ \t]*)([^\r\n]*?)[ \t]*(?:\r?\n)?$/D', $line, $part) === 1) {
                $this->add($part[2], $at + strlen($part[1].$part[2].$part[3]), $part[4]);
            }
            $goes = preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\\r?\n$/', $line) === 1;
            $at += strlen($line);
        }
    }

    private function yaml(): void
    {
        $at = 0;
        /** @var list<array{int, string}> $open how far in, and its name */
        $open = [];
        $block = null;
        foreach (preg_split('/(?<=\n)/', $this->text) as $line) {
            $start = $at;
            $at += strlen($line);
            $bare = rtrim($line, "\r\n");
            if (trim($bare) === '' || ltrim($bare)[0] === '#') {
                continue;
            }
            $in = strspn($bare, ' ');
            if ($block !== null) {
                if ($in > $block) {
                    continue;
                }
                $block = null;
            }
            if (preg_match('/^ *("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^\s#\'"\-\[{][^#]*?|-[^\s#][^#]*?):(?:[ \t]+(.*)|)$/', $bare, $part, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            while ($open !== [] && end($open)[0] >= $in) {
                array_pop($open);
            }
            $place = implode('.', [...array_column($open, 1), trim($part[1][0], '"\'')]);
            $rest = $part[2][0] ?? '';
            // Up to a comment, but a # inside quotes or without a space in front of it is part of the value.
            preg_match('/^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|(?:(?![ \t]+#).)*)/', $rest, $value);
            $raw = str_starts_with($rest, '#') ? '' : rtrim($value[0] ?? '');
            if ($raw === '') {
                $open[] = [$in, trim($part[1][0], '"\'')];

                continue;
            }
            if (preg_match('/^[|>][+\-0-9]*$/', $raw) === 1) {
                $block = $in;

                continue;
            }
            $this->add($place, $start + $part[2][1], $raw);
        }
    }

    /** As the program reads it: a word, a number or a switch. Null: not there, or not clear. */
    public function value(string $place): string|int|float|bool|null
    {
        if (! isset($this->values[$place]) || isset($this->twice[$place])) {
            return null;
        }
        $raw = $this->values[$place]['raw'];
        if (preg_match('/^([\'"])(.*)\1$/s', $raw, $part) === 1) {
            return $part[2];
        }

        return match (true) {
            strcasecmp($raw, 'true') === 0 => true,
            strcasecmp($raw, 'false') === 0 => false,
            preg_match('/^-?\d{1,15}$/', $raw) === 1 => (int) $raw,
            preg_match('/^-?\d{1,15}\.\d+$/', $raw) === 1 => (float) $raw,
            default => $raw,
        };
    }

    /** @param array<string, int|float|bool|string> $changes place => value, each of them there already */
    public function with(array $changes): self
    {
        $spans = [];
        foreach ($changes as $place => $value) {
            $here = $this->values[$place] ?? throw new Refused('not_there');
            throw_if(isset($this->twice[$place]), new Refused('not_there'));
            // Words come only from our own lists of choices.
            $spans[$here['at']] = [$here['long'], is_bool($value) ? ($value ? 'true' : 'false') : (is_float($value) ? self::real($value) : (string) $value)];
        }
        krsort($spans);
        $text = $this->text;
        foreach ($spans as $at => [$long, $raw]) {
            $text = substr_replace($text, $raw, $at, $long);
        }
        $after = new self($this->path, $text);
        throw_unless($after->sound(), new Refused('not_clear'));
        foreach ($changes as $place => $value) {
            throw_if($after->value($place) !== $value, new Refused('not_clear'));
        }
        throw_if(self::rest($this->all(), $changes) !== self::rest($after->all(), $changes), new Refused('not_clear'));

        return $after;
    }

    /** Whether the program itself could read it: else a person has to look first. */
    public function sound(): bool
    {
        try {
            return is_array($this->all());
        } catch (Refused) {
            return false;
        }
    }

    /** Everything in the file, read by the reader of the panel and not by ours. @return array<string, mixed> */
    private function all(): array
    {
        if (str_ends_with($this->path, '.properties')) {
            return array_map(fn (array $one): string => $one['raw'], $this->values);
        }
        try {
            $all = Yaml::parse($this->text);
        } catch (ParseException) {
            throw new Refused('broken', 409, ['file' => $this->path]);
        }

        return is_array($all) ? $all : throw new Refused('broken', 409, ['file' => $this->path]);
    }

    /** @param array<string, mixed> $all @param array<string, mixed> $without */
    private static function rest(array $all, array $without): string
    {
        foreach (array_keys($without) as $place) {
            if (array_key_exists($place, $all)) {
                unset($all[$place]);

                continue;
            }
            $spot = &$all;
            $steps = explode('.', $place);
            $last = array_pop($steps);
            foreach ($steps as $step) {
                if (! is_array($spot[$step] ?? null)) {
                    unset($spot);

                    continue 2;
                }
                $spot = &$spot[$step];
            }
            unset($spot[$last], $spot);
        }

        return serialize($all);
    }

    private static function real(float $value): string
    {
        $text = rtrim(number_format($value, 4, '.', ''), '0');

        return str_ends_with($text, '.') ? $text.'0' : $text;
    }
}
