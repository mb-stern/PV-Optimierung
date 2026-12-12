<?php

declare(strict_types=1);

namespace PVOptimization;

final class VehicleChargingHistory
{
    private const METER_GAP = 900;
    private const METER_JITTER_KWH = 0.02;
    private const LAST_READING_GRACE = 90;
    private const SOC_GAP = 2700;
    public const MINIMUM_CURRENT_SOC_GAIN = 5.0;
    public const MINIMUM_PROFILE_SOC_GAIN = 10.0;

    public static function negativeWindows(array $prices, array $forecast, int $now): array
    {
        $windows = [];
        foreach ($prices as $row) {
            if ($row['end'] <= max($now, $row['start']) || $row['value'] === null || $row['value'] >= 0) {
                continue;
            }
            $last = array_key_last($windows);
            if ($last !== null && $windows[$last]['end'] === $row['start']) {
                $windows[$last]['end'] = $row['end'];
                $windows[$last]['value'] = min($windows[$last]['value'], $row['value']);
            } else {
                $windows[] = $row;
            }
        }
        foreach ($windows as &$window) {
            $from = max($now, $window['start']);
            $coverage = 0;
            $predicted = 0.0;
            foreach ($forecast as $hour) {
                $overlap = min($window['end'], $hour['end']) - max($from, $hour['start']);
                if ($overlap > 0 && $hour['value'] !== null) {
                    $coverage += $overlap;
                    $predicted += $hour['value'] * $overlap / ($hour['end'] - $hour['start']);
                }
            }
            $window['solar'] = $coverage === $window['end'] - $from ? $predicted : null;
        }
        unset($window);
        return $windows;
    }

    public static function vehicleMeter(iterable $meter, iterable $power, int $now): \Generator
    {
        $count = 0;
        foreach ($meter as $row) {
            if (++$count === 1) {
                $first = $row;
                continue;
            }
            if ($count === 2) {
                yield $first;
            }
            yield $row;
        }
        if ($count < 2) {
            yield from self::energyFromPower($power, $now);
        }
    }

    private static function energyFromPower(iterable $powerRows, int $now): \Generator
    {
        $energy = 0.0;
        $previous = null;
        foreach (self::withEnd($powerRows, $now) as $next) {
            $row = $previous;
            $previous = $next;
            if ($row === null) {
                continue;
            }
            $watts = $row['Value'];
            if (!is_numeric($watts) || !is_finite((float) $watts) || $watts <= 50) {
                continue;
            }
            $start = (int) $row['TimeStamp'];
            $end = min($next['TimeStamp'], $start + self::SOC_GAP);
            yield ['TimeStamp' => $start, 'Value' => $energy];
            while ($start < $end) {
                $time = min($end, $start + 300);
                $energy += $watts * ($time - $start) / 3_600_000;
                yield ['TimeStamp' => $time, 'Value' => $energy];
                $start = $time;
            }
        }
    }

    private static function withEnd(iterable $rows, int $now): \Generator
    {
        yield from $rows;
        yield ['TimeStamp' => $now];
    }

    public static function sessions(array $socRows, iterable $energyRows, array $plugRows): array
    {
        $meter = self::chargingSessions($energyRows, $plugRows);
        $lastMeter = null;
        $previous = null;
        $totals = [];
        $plugIndex = 0;
        $connection = ['since' => null, 'plugged' => null];
        foreach ($socRows as $row) {
            $soc = $row['Value'];
            $time = (int) $row['TimeStamp'];
            self::advanceConnection($plugRows, $time, $plugIndex, $connection);
            $reading = self::energyAt($meter, $lastMeter, $time);
            if ($reading === null || $connection['plugged'] === false || $reading['plug'] !== $connection['since']
                || ($connection['since'] !== null && $time <= $connection['since'])
                || !is_numeric($soc) || !is_finite((float) $soc) || $soc < 0 || $soc > 100) {
                $previous = null;
                continue;
            }
            $session = $reading['session'];
            if ($previous !== null && $previous['session'] === $session) {
                $gain = (float) $soc - $previous['soc'];
                $kwh = $reading['value'] - $previous['value'];
                if ($gain === 0.0) {
                    continue;
                }
                if ($gain < 0) {
                    // A corrected start reading makes earlier gains in this charging session unreliable.
                    unset($totals[$session]);
                } elseif ($time - $previous['time'] <= self::SOC_GAP && $kwh / $gain >= 0.025 && $kwh / $gain <= 3.0) {
                    $totals[$session] ??= ['points' => 0.0, 'energy' => 0.0, 'start' => $previous['time'], 'plug' => $reading['plug']];
                    $totals[$session]['points'] += $gain;
                    $totals[$session]['energy'] += $kwh;
                    $totals[$session]['time'] = $time;
                    $totals[$session]['soc'] = (float) $soc;
                }
            }
            $previous = $reading + ['soc' => (float) $soc, 'time' => $time];
        }
        // Never interpolate through a pause. Combine valid deltas only for the same known connection.
        $connections = [];
        foreach ($totals as $segment => $total) {
            $key = $total['plug'] === null ? 'segment:' . $segment : 'plug:' . $total['plug'];
            if (isset($connections[$key])) {
                $total['start'] = $connections[$key]['start'];
                $total['points'] += $connections[$key]['points'];
                $total['energy'] += $connections[$key]['energy'];
            }
            $connections[$key] = $total;
        }
        $sessions = [];
        foreach ($connections as $total) {
            if ($total['points'] >= self::MINIMUM_CURRENT_SOC_GAIN) {
                $sessions[] = ['start' => $total['start'], 'last' => $total['time'], 'soc' => $total['soc'],
                    'points' => $total['points'], 'capacity' => 100 * $total['energy'] / $total['points']];
            }
        }
        return $sessions;
    }

    public static function profiles(array $sessions, ?int $activeStart = null): array
    {
        $sessions = array_values(array_filter($sessions, static fn(array $session): bool =>
            $session['points'] >= self::MINIMUM_PROFILE_SOC_GAIN));
        usort($sessions, static fn(array $a, array $b): int => $a['capacity'] <=> $b['capacity']);
        $groups = [];
        foreach ($sessions as $session) {
            $index = array_key_last($groups);
            if ($index === null || $session['capacity'] - $groups[$index][0]['capacity'] > max(3.0, 0.20 * $groups[$index][0]['capacity'])) {
                $groups[] = [$session];
            } else {
                $groups[$index][] = $session;
            }
        }
        $profiles = [];
        foreach ($groups as $group) {
            $count = count($group);
            $median = ($group[intdiv($count - 1, 2)]['capacity'] + $group[intdiv($count, 2)]['capacity']) / 2;
            $profiles[] = ['fullChargeKWh' => round($median, 1), 'sessions' => $count,
                'active' => $activeStart !== null && in_array($activeStart, array_column($group, 'start'), true)];
        }
        return $profiles;
    }

    public static function currentEstimate(array $current, array $profiles): array
    {
        $observed = $current['capacity'];
        $points = $current['points'];
        $matching = array_filter($profiles, static fn(array $profile): bool =>
            abs($profile['fullChargeKWh'] - $observed) <= max(3.0, 0.20 * $profile['fullChargeKWh']));
        $ambiguous = count($matching) > 1;
        $match = count($matching) === 1 ? array_key_first($matching) : null;
        $profile = $match === null ? null : $matching[$match];
        $estimated = $profile === null ? $observed
            : ($observed * $points + $profile['fullChargeKWh'] * self::MINIMUM_CURRENT_SOC_GAIN) / ($points + self::MINIMUM_CURRENT_SOC_GAIN);
        $short = $points < self::MINIMUM_PROFILE_SOC_GAIN;
        $planning = null;
        if (!$ambiguous && (!$short || $profile !== null)) {
            $planning = max($observed, $estimated, $profile['fullChargeKWh'] ?? 0);
            if ($short) {
                // An integer SoC change can be rounded by up to one percentage point.
                $planning *= $points / ($points - 1);
            }
        }
        return [
            'capacity' => $estimated, 'planningCapacity' => $planning, 'profile' => $match, 'ambiguous' => $ambiguous,
            'provisional' => $short || $ambiguous || ($profile['sessions'] ?? 0) < 3,
        ];
    }

    private static function chargingSessions(iterable $rows, array $plugRows): \Generator
    {
        $session = 0;
        $previous = null;
        $plugIndex = 0;
        $connection = ['since' => null, 'plugged' => null];
        foreach ($rows as $row) {
            $time = (int) $row['TimeStamp'];
            self::advanceConnection($plugRows, $time, $plugIndex, $connection);
            if ($connection['plugged'] === false) {
                $previous = null;
                continue;
            }
            if (!is_numeric($row['Value']) || !is_finite((float) $row['Value'])) {
                $previous = null;
                continue;
            }
            $value = (float) $row['Value'];
            $sameConnection = $previous !== null && $previous['plug'] === $connection['since'];
            if (!$sameConnection || $time - $previous['time'] > self::METER_GAP || $value < $previous['value'] - self::METER_JITTER_KWH) {
                ++$session;
            } else {
                // Small backwards steps in the cumulative meter must not split a charging session.
                $value = max($value, $previous['value']);
            }
            $previous = ['session' => $session, 'time' => $time, 'value' => $value, 'plug' => $connection['since']];
            yield $previous;
        }
    }

    private static function advanceConnection(array $plugRows, int $time, int &$index, array &$connection): void
    {
        while (isset($plugRows[$index]) && $plugRows[$index]['TimeStamp'] <= $time) {
            $row = $plugRows[$index++];
            $plugged = (bool) $row['Value'];
            if ($plugged !== $connection['plugged']) {
                $connection = ['since' => (int) $row['TimeStamp'], 'plugged' => $plugged];
            }
        }
    }

    private static function energyAt(\Generator $meter, ?array &$row, int $time): ?array
    {
        while ($meter->valid() && $meter->current()['time'] <= $time) {
            $row = $meter->current();
            $meter->next();
        }
        if ($row === null || $time < $row['time']) {
            return null;
        }
        $next = $meter->current();
        if ($next === null || $next['session'] !== $row['session']) {
            return $time - $row['time'] <= self::LAST_READING_GRACE
                ? ['session' => $row['session'], 'value' => $row['value'], 'plug' => $row['plug']] : null;
        }
        $span = $next['time'] - $row['time'];
        $fraction = $span > 0 ? ($time - $row['time']) / $span : 0;
        return ['session' => $row['session'], 'value' => $row['value'] + $fraction * ($next['value'] - $row['value']), 'plug' => $row['plug']];
    }
}
