<?php

declare(strict_types=1);

namespace Lag;

/** What the lines of a server's log say about slowness. The lines carry only a time of day, in the zone of the server. */
final class Log
{
    /** Everything before the message: "[12:00:00 INFO]: ", "[12:00:00] [Server thread/INFO]: ", "[28Dec2026 12:00:00.123] [Server thread/INFO] [minecraft/X]: " and "System chat: ". */
    private const string FRONT = '/^\[(?:\d{1,2}\w{3}\d{4} )?\d\d:\d\d:\d\d(?:\.\d+)?(?: [A-Z]+)?\](?: ?\[[^\]]{1,80}\]){0,3}: (?:System chat: )?/';

    public static function message(string $line): string
    {
        return (string) preg_replace(self::FRONT, '', $line);
    }

    /** Seconds since midnight, where the line says them. */
    public static function clock(string $line): ?int
    {
        return preg_match('/^\[(?:\d{1,2}\w{3}\d{4} )?(\d\d):(\d\d):(\d\d)/', $line, $part) === 1 ? (int) $part[1] * 3600 + (int) $part[2] * 60 + (int) $part[3] : null;
    }

    /** How far the clock of the server is ahead of ours, in whole quarters of an hour, seen from a line written just now. */
    public static function ahead(int $clock, int $now): int
    {
        $off = ($clock - $now % 86400 + 86400) % 86400;
        $off = (int) round($off / 900) * 900;

        return $off > 50400 ? $off - 86400 : $off;
    }

    /** The moment a line was written: the last one with that time of day. */
    public static function at(int $clock, int $ahead, int $now): int
    {
        $at = intdiv($now + $ahead, 86400) * 86400 + $clock - $ahead;

        return $at > $now + 120 ? $at - 86400 : $at;
    }

    /**
     * What happened, line by line. What a player writes in the chat stands behind a name and is none of it. Kinds: behind (with ms), save, join, dump (a report of a stuck server, with the plugins in it), memory, pregen.
     *
     * @param  list<string>  $lines
     * @return list<array{at: int, kind: string, ms?: int, names?: list<string>}>
     */
    public static function events(array $lines, int $ahead, int $now): array
    {
        $all = [];
        $last = null;
        foreach ($lines as $line) {
            $clock = self::clock($line);
            $last = $clock === null ? $last : self::at($clock, $ahead, $now);
            if ($last === null) {
                continue;
            }
            $text = self::message($line);
            $ms = self::behind($text);
            if ($ms !== null) {
                $all[] = ['at' => $last, 'kind' => 'behind', 'ms' => $ms];
            } elseif (preg_match('/^(?:Saving the game|Saving chunks for level|Saved the game|\[[^\]]+\] Saving)/', $text) === 1) {
                $all[] = ['at' => $last, 'kind' => 'save'];
            } elseif (preg_match('/^[\w.*-]{1,40} joined the game$/', $text) === 1) {
                $all[] = ['at' => $last, 'kind' => 'join'];
            } elseif (preg_match('/^\[Chunky\] Task (?:running|started)/', $text) === 1) {
                $all[] = ['at' => $last, 'kind' => 'pregen'];
            } elseif (preg_match('/^(?:Caused by: |Exception in thread "[^"]+" |Encountered an unexpected exception )?java\.lang\.OutOfMemoryError/', $text) === 1) {
                $all[] = ['at' => $last, 'kind' => 'memory'];
            } elseif (preg_match('/^(?:The server has not responded for \d+ seconds|The server has stopped responding)/', $text) === 1) {
                $all[] = ['at' => $last, 'kind' => 'dump', 'names' => []];
            } elseif (preg_match('/^\s*(?:at )?([\w .+-]{2,60}?)(?:-v?\d[\w.+-]*)?\.jar\/\//', $text, $part) === 1) {
                // Paper writes the file of the plugin in front of each step that is plugin code.
                $at = array_key_last(array_filter($all, fn (array $one): bool => $one['kind'] === 'dump'));
                if ($at !== null && $last - $all[$at]['at'] < 30 && ! in_array(trim($part[1]), $all[$at]['names'], true)) {
                    $all[$at]['names'][] = trim($part[1]);
                }
            }
        }

        return $all;
    }

    /** Milliseconds the game says it is behind, in its newer and older words. */
    public static function behind(string $text): ?int
    {
        return preg_match("/^Can't keep up!.*?Running (\d+) ?ms (?:or \d+ ticks )?behind/", $text, $part) === 1 ? (int) $part[1] : null;
    }

    /** Who wrote a line: the name in brackets a plugin or mod puts in front. */
    public static function writer(string $line): ?string
    {
        return preg_match('/^\[([\w .+-]{2,40})\] /', self::message($line), $part) === 1 ? $part[1] : null;
    }

    /** A line for people to read: without addresses of players, and not endless. */
    public static function shown(string $line): string
    {
        $line = (string) preg_replace('/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?::\d+)?(?![\d.])|\[?(?:[0-9a-f]{1,4}:){3,7}[0-9a-f:]{1,40}\]?/i', '***', $line);

        return mb_substr($line, 0, 300);
    }
}
