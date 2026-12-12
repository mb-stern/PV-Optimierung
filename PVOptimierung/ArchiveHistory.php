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

    public static function enableLogging(int $archive, array $ids, ?int $excludedOwner = null, bool $allowBoolean = false): bool
    {
        if ($archive <= 0) {
            return false;
        }
        $types = $excludedOwner === null || $allowBoolean ? [0, 1, 2] : [1, 2];
        $success = true;
        foreach (array_unique($ids) as $id) {
            try {
                if ($id > 0 && IPS_VariableExists($id) && !@AC_GetLoggingStatus($archive, $id)
                    && ($excludedOwner === null || IPS_GetParent($id) !== $excludedOwner)
                    && in_array(IPS_GetVariable($id)['VariableType'], $types, true)
                    && !@AC_SetLoggingStatus($archive, $id, true)) {
                    $success = false;
                }
            } catch (\Throwable) {
                $success = false;
            }
        }
        return $success;
    }

    public static function recentReadings(int $archive, int $id, int $from, int $to): array
    {
        if ($archive <= 0 || $id <= 0 || !IPS_VariableExists($id) || !@AC_GetLoggingStatus($archive, $id)) {
            return [];
        }
        return self::rows($archive, $id, $from, $to, false);
    }

    /** Stream the high-frequency meter in bounded chunks, skipping days without SoC data. */
    public static function chargingReadings(int $archive, int $id, int $from, int $to, array $socRows): \Generator
    {
        if ($archive <= 0 || $id <= 0 || !IPS_VariableExists($id) || !@AC_GetLoggingStatus($archive, $id)) {
            return;
        }
        $end = $from - 1;
        foreach ($socRows as $row) {
            $time = (int) $row['TimeStamp'];
            if ($time + 900 <= $end || $end >= $to) {
                continue;
            }
            // Include neighbouring samples for interpolation and the power-only fallback.
            $start = max($end + 1, $time - 3600);
            $end = min($to, $start + 43200 - 1);
            yield from self::rows($archive, $id, $start, $end, false);
        }
    }

    public static function read(int $archive, array $ids, int $now, array &$cache): array
    {
        $slot = intdiv($now, self::STEP) * self::STEP;
        $oldest = $slot - self::WINDOW;
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        sort($ids);
        $key = implode(',', $ids);
        $sameArchive = ($cache['archive'] ?? null) === $archive;
        if ($sameArchive && ($cache['slot'] ?? null) === $slot && ($cache['key'] ?? null) === $key) {
            return $cache['series'];
        }

        $previousSlot = $sameArchive ? $cache['slot'] : null;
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

    private static function rows(int $archive, int $id, int $from, int $to, bool $carryForward = true): array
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
            $next = ($page[array_key_last($page)]['TimeStamp'] ?? $from) - 1;
            if ($next >= $end) {
                throw new \RuntimeException('Archive pagination did not advance');
            }
            $end = $next;
        } while (count($page) === self::PAGE_SIZE && $from <= $end);
        $rows = array_reverse($rows);
        if ($carryForward && ($rows[0]['TimeStamp'] ?? null) !== $from) {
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
                $value = is_bool($raw) || ((is_int($raw) || is_float($raw)) && is_finite($raw)) ? (float) $raw : null;
            }
            if ($value !== null) {
                $values[$time] = $value;
            }
        }
        return $values;
    }

    public static function production(int $archive, array $meters, int $midnight, int $now, array &$cache): array
    {
        $slot = $midnight + (int) floor(($now - $midnight) / self::STEP) * self::STEP;
        $key = json_encode([$archive, $midnight, $meters], JSON_THROW_ON_ERROR);
        $sameDay = isset($cache['data']['power']) && array_key_exists('startedAt', $cache['data'])
            && ($cache['key'] ?? null) === $key && $cache['until'] <= $slot;
        if ($sameDay && $cache['until'] === $slot) {
            return $cache['data'];
        }
        $resume = $sameDay && $cache['data']['total'] !== null;
        $from = $resume ? $cache['until'] : $midnight;
        $measurements = self::productionPower($archive, $meters, $from, $slot);
        $power = $measurements['power'] ?? [];
        $startedAt = $measurements['startedAt'] ?? null;
        if ($resume && $measurements !== null) {
            $power = $cache['data']['power'] + $power;
            $startedAt = $cache['data']['startedAt'] ?? $startedAt;
        }
        $hours = [];
        foreach ($power as $start => $kilowatts) {
            $hour = $midnight + intdiv($start - $midnight, 3600) * 3600;
            $hours[$hour] = ($hours[$hour] ?? 0.0) + $kilowatts * self::STEP / 3600;
        }
        $data = ['total' => $measurements === null ? null : array_sum($hours), 'hours' => $hours, 'startedAt' => $startedAt, 'power' => $power];
        $cache = ['key' => $key, 'until' => $slot, 'data' => $data];
        return $data;
    }

    private static function productionPower(int $archive, array $meters, int $from, int $to): ?array
    {
        if ($archive <= 0 || $meters === [] || $to < $from) {
            return null;
        }
        $power = [];
        $startedAt = null;
        try {
            foreach ($meters as $id => $unit) {
                if (!IPS_VariableExists($id) || !@AC_GetLoggingStatus($archive, $id)) {
                    return null;
                }
                $rows = self::rows($archive, $id, $from, $to);
                if (($rows[0]['TimeStamp'] ?? null) !== $from) {
                    return null;
                }
                $divisor = self::STEP * ($unit === 'w' ? 1000 : 1);
                foreach ($rows as $index => $row) {
                    $value = $row['Value'];
                    if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                        return null;
                    }
                    $time = $row['TimeStamp'];
                    if ($value > 0) {
                        $startedAt = min($startedAt ?? $time, $time);
                    }
                    $end = $rows[$index + 1]['TimeStamp'] ?? $to;
                    while ($time < $end) {
                        $start = $from + intdiv($time - $from, self::STEP) * self::STEP;
                        $next = min($end, $start + self::STEP);
                        $power[$start] = ($power[$start] ?? 0.0) + max(0, $value) * ($next - $time) / $divisor;
                        $time = $next;
                    }
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return ['power' => $power, 'startedAt' => $startedAt];
    }

    public static function points(array $meters, array $series): array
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
        $points = [];
        foreach ($sum ?? [] as $time => $value) {
            $points[] = ['time' => $time, 'value' => $value];
        }
        return $points;
    }
}
