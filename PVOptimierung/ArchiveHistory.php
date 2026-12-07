<?php

declare(strict_types=1);

namespace PVOptimization;

final class ArchiveHistory
{
    private const MODULE_ID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const STEP = 300;
    private const WINDOW = 6 * 3600;
    private const PAGE_SIZE = 10000;

    public static function instance(): int
    {
        return IPS_GetInstanceListByModuleID(self::MODULE_ID)[0] ?? 0;
    }

    public static function read(array $ids, int $now, array &$cache): array
    {
        $slot = intdiv($now, self::STEP) * self::STEP;
        $oldest = $slot - self::WINDOW;
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        sort($ids);
        $key = implode(',', $ids);
        if (($cache['slot'] ?? null) === $slot && ($cache['key'] ?? null) === $key) {
            return $cache['series'];
        }

        $archive = $ids === [] ? 0 : self::instance();
        $previousSlot = ($cache['archive'] ?? null) === $archive ? ($cache['slot'] ?? null) : null;
        $series = [];
        foreach ($ids as $id) {
            try {
                if ($archive <= 0 || !IPS_VariableExists($id) || !@AC_GetLoggingStatus($archive, $id)) {
                    continue;
                }
                $previous = $cache['series'][$id] ?? null;
                $incremental = $previous !== null && $previousSlot !== null && $oldest <= $previousSlot && $previousSlot <= $slot;
                $from = $incremental ? max($oldest, $previousSlot) : $oldest;
                $values = $incremental ? array_filter(
                    $previous,
                    static fn(int $time): bool => $time >= $oldest && $time < $from,
                    ARRAY_FILTER_USE_KEY
                ) : [];
                $series[$id] = $values + self::sample($archive, $id, $from, $slot);
            } catch (\Throwable) {
                // Chart data are optional. An archive error must not interrupt the regulation.
            }
        }
        $cache = ['slot' => $slot, 'key' => $key, 'archive' => $archive, 'series' => $series];
        return $series;
    }

    private static function rows(int $archive, int $id, int $from, int $to): array
    {
        $rows = [];
        $end = $to;
        do {
            $page = @AC_GetLoggedValues($archive, $id, $from, $end, self::PAGE_SIZE);
            if (!is_array($page)) {
                throw new \RuntimeException('Archive history unavailable');
            }
            foreach ($page as $row) {
                $rows[] = $row;
            }
            $end = ($page[array_key_last($page)]['TimeStamp'] ?? $from) - 1;
        } while (count($page) === self::PAGE_SIZE && $from <= $end);
        $rows = array_reverse($rows);
        if (($rows[0]['TimeStamp'] ?? null) !== $from) {
            $previous = @AC_GetLoggedValues($archive, $id, 0, $from - 1, 1);
            if (isset($previous[0]['Value'])) {
                array_unshift($rows, ['TimeStamp' => $from, 'Value' => $previous[0]['Value']]);
            }
        }
        return $rows;
    }

    private static function sample(int $archive, int $id, int $from, int $to): array
    {
        $rows = self::rows($archive, $id, $from, $to);
        $values = [];
        $value = null;
        $index = 0;
        for ($time = $from; $time <= $to; $time += self::STEP) {
            while (isset($rows[$index]) && $rows[$index]['TimeStamp'] <= $time) {
                $raw = $rows[$index++]['Value'];
                $value = (is_int($raw) || is_float($raw)) && is_finite($raw) ? (float) $raw : null;
            }
            if ($value !== null) {
                $values[$time] = $value;
            }
        }
        return $values;
    }

    public static function dailyEnergy(array $meters, int $midnight, int $now, int $archive, array &$cache): ?float
    {
        $slot = intdiv($now, self::STEP) * self::STEP;
        $key = json_encode([$archive, $midnight, $meters], JSON_THROW_ON_ERROR);
        $sameDay = ($cache['key'] ?? null) === $key && $cache['until'] <= $slot;
        if ($sameDay && $cache['until'] === $slot) {
            return $cache['value'];
        }
        $resume = $sameDay && $cache['value'] !== null;
        $from = $resume ? $cache['until'] : $midnight;
        $value = self::energy($archive, $meters, $from, $slot);
        if ($resume && $value !== null) {
            $value += $cache['value'];
        }
        $cache = ['key' => $key, 'until' => $slot, 'value' => $value];
        return $value;
    }

    public static function energy(int $archive, array $meters, int $from, int $to): ?float
    {
        if ($archive <= 0 || $meters === [] || $to < $from) {
            return null;
        }
        $total = 0.0;
        try {
            foreach ($meters as $id => $unit) {
                if (!IPS_VariableExists($id) || !@AC_GetLoggingStatus($archive, $id)) {
                    return null;
                }
                $rows = self::rows($archive, $id, $from, $to);
                if (($rows[0]['TimeStamp'] ?? null) !== $from) {
                    return null;
                }
                $divisor = 3600 * ($unit === 'w' ? 1000 : 1);
                foreach ($rows as $index => $row) {
                    $value = $row['Value'];
                    if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                        return null;
                    }
                    $seconds = ($rows[$index + 1]['TimeStamp'] ?? $to) - $row['TimeStamp'];
                    $total += max(0, $value) * $seconds / $divisor;
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return $total;
    }

    public static function points(array $meters, array $series, ?float $current = null, ?int $now = null): array
    {
        $sum = null;
        foreach ($meters as $id => $factor) {
            $values = $series[$id] ?? [];
            if ($sum === null) {
                $sum = array_map(static fn(float $value): float => $value * $factor, $values);
                continue;
            }
            $sum = array_intersect_key($sum, $values);
            foreach ($sum as $time => $value) {
                $sum[$time] = $value + $values[$time] * $factor;
            }
        }
        if ($sum !== [] && $sum !== null && $current !== null && $now !== null) {
            $sum[$now] = $current;
        }
        $points = [];
        foreach ($sum ?? [] as $time => $value) {
            $points[] = ['time' => $time, 'value' => $value];
        }
        return $points;
    }
}
