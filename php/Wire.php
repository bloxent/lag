<?php

declare(strict_types=1);

namespace Lag;

/** Reads the binary form spark saves its profiles in (Protocol Buffers), without copying the file and without a library. */
final class Wire
{
    /**
     * The fields between two places. Numbers come as they are, everything with a length as [from, to].
     *
     * @return \Generator<int, int|float|array{int, int}> number of the field => value
     */
    public static function fields(string $bytes, int $at, int $end): \Generator
    {
        while ($at < $end) {
            $key = self::number($bytes, $at, $end);
            switch ($key & 7) {
                case 0:
                    yield $key >> 3 => self::number($bytes, $at, $end);
                    break;
                case 1:
                    $at + 8 <= $end || throw new Refused('profile_unread');
                    yield $key >> 3 => unpack('e', $bytes, $at)[1];
                    $at += 8;
                    break;
                case 2:
                    $long = self::number($bytes, $at, $end);
                    $long >= 0 && $at + $long <= $end || throw new Refused('profile_unread');
                    yield $key >> 3 => [$at, $at + $long];
                    $at += $long;
                    break;
                case 5:
                    $at + 4 <= $end || throw new Refused('profile_unread');
                    yield $key >> 3 => unpack('g', $bytes, $at)[1];
                    $at += 4;
                    break;
                default:
                    throw new Refused('profile_unread');
            }
        }
    }

    public static function number(string $bytes, int &$at, int $end): int
    {
        for ($number = $shift = 0; $shift < 64; $shift += 7) {
            $at < $end || throw new Refused('profile_unread');
            $one = ord($bytes[$at++]);
            $number |= ($one & 127) << $shift;
            if ($one < 128) {
                return $number;
            }
        }
        throw new Refused('profile_unread');
    }

    /** @param array{int, int} $span */
    public static function text(string $bytes, array $span, int $most = 300): string
    {
        return mb_scrub(substr($bytes, $span[0], min($most, $span[1] - $span[0])));
    }

    /** @param array{int, int} $span @return list<int> */
    public static function numbers(string $bytes, array $span): array
    {
        [$at, $end] = $span;
        for ($all = []; $at < $end;) {
            $all[] = self::number($bytes, $at, $end);
        }

        return $all;
    }

    /** @param array{int, int} $span @return list<float> */
    public static function reals(string $bytes, array $span): array
    {
        $many = intdiv($span[1] - $span[0], 8);

        return $many === 0 ? [] : array_values(unpack("e$many", $bytes, $span[0]));
    }

    /** One entry of a map with words for keys. @param array{int, int} $span @return array{string, int|float|array{int, int}|null} */
    public static function pair(string $bytes, array $span): array
    {
        [$key, $value] = ['', null];
        foreach (self::fields($bytes, ...$span) as $field => $one) {
            if ($field === 1) {
                $key = is_array($one) ? self::text($bytes, $one) : (string) $one;
            } elseif ($field === 2) {
                $value = $one;
            }
        }

        return [$key, $value];
    }
}
