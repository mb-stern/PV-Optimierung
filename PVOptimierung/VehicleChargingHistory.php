<?php

declare(strict_types=1);

namespace PVOptimization;

final class VehicleChargingHistory
{
    private const METER_GAP = 900;
    private const LAST_READING_GRACE = 90;
    private const SOC_GAP = 2700;
    private const MINIMUM_SOC_GAIN = 10.0;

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

    public static function energyFromPower(array $powerRows, int $now): array
    {
        $energy = 0.0;
        $meter = [];
        foreach ($powerRows as $index => $row) {
            $watts = $row['Value'];
            if (!is_numeric($watts) || !is_finite((float) $watts) || $watts <= 50) {
                continue;
            }
            $start = (int) $row['TimeStamp'];
            $end = min($powerRows[$index + 1]['TimeStamp'] ?? $now, $start + self::SOC_GAP);
            $meter[] = $rowAt = ['TimeStamp' => $start, 'Value' => $energy];
            while ($rowAt['TimeStamp'] < $end) {
                $time = min($end, $rowAt['TimeStamp'] + 300);
                $energy += $watts * ($time - $rowAt['TimeStamp']) / 3_600_000;
                $meter[] = $rowAt = ['TimeStamp' => $time, 'Value' => $energy];
            }
        }
        return $meter;
    }

    public static function sessions(array $socRows, array $energyRows, array $plugRows): array
    {
        $meter = self::chargingSessions($energyRows, $plugRows);
        $index = 0;
        $previous = null;
        $totals = [];
        $rejected = [];
        foreach ($socRows as $row) {
            $soc = $row['Value'];
            $time = (int) $row['TimeStamp'];
            $reading = self::energyAt($meter, $index, $time);
            if ($reading === null || !is_numeric($soc) || !is_finite((float) $soc) || $soc < 0 || $soc > 100) {
                $previous = null;
                continue;
            }
            $session = $reading['session'];
            if ($previous !== null && $previous['session'] === $session && $time - $previous['time'] <= self::SOC_GAP) {
                $gain = (float) $soc - $previous['soc'];
                $kwh = $reading['value'] - $previous['value'];
                if ($gain < 0) {
                    $rejected[$session] = true;
                } elseif ($gain > 0 && $kwh / $gain >= 0.025 && $kwh / $gain <= 3.0) {
                    $totals[$session] ??= ['points' => 0.0, 'energy' => 0.0, 'start' => $previous['time']];
                    $totals[$session]['points'] += $gain;
                    $totals[$session]['energy'] += $kwh;
                    $totals[$session]['time'] = $time;
                    $totals[$session]['soc'] = (float) $soc;
                }
            }
            $previous = $reading + ['soc' => (float) $soc, 'time' => $time];
        }
        $sessions = [];
        foreach ($totals as $id => $total) {
            if (!isset($rejected[$id]) && $total['points'] >= self::MINIMUM_SOC_GAIN) {
                $sessions[] = ['start' => $total['start'], 'last' => $total['time'], 'soc' => $total['soc'],
                    'capacity' => 100 * $total['energy'] / $total['points']];
            }
        }
        return $sessions;
    }

    public static function profiles(array $sessions, ?array $active): array
    {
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
            $profiles[] = ['fullChargeKWh' => round($median, 1), 'sessions' => $count, 'active' => in_array($active, $group, true)];
        }
        return $profiles;
    }

    private static function chargingSessions(array $rows, array $plugRows): array
    {
        $meter = [];
        $session = 0;
        $previous = null;
        $plugIndex = 0;
        $plugStamp = null;
        $plugged = null;
        foreach ($rows as $row) {
            $time = (int) $row['TimeStamp'];
            while (isset($plugRows[$plugIndex]) && $plugRows[$plugIndex]['TimeStamp'] <= $time) {
                $plug = $plugRows[$plugIndex++];
                $status = (bool) $plug['Value'];
                if ($status !== $plugged) {
                    $plugStamp = (int) $plug['TimeStamp'];
                    $plugged = $status;
                }
            }
            if ($plugged === false) {
                $previous = null;
                continue;
            }
            if (!is_numeric($row['Value']) || !is_finite((float) $row['Value'])) {
                $previous = null;
                continue;
            }
            $value = (float) $row['Value'];
            $sameConnection = $previous !== null && $previous['plug'] === $plugStamp;
            if (!$sameConnection || $time - $previous['time'] > self::METER_GAP || $value < $previous['value']) {
                ++$session;
            }
            $meter[] = $previous = ['session' => $session, 'time' => $time, 'value' => $value, 'plug' => $plugStamp];
        }
        return $meter;
    }

    private static function energyAt(array $meter, int &$index, int $time): ?array
    {
        while (isset($meter[$index + 1]) && $meter[$index + 1]['time'] <= $time) {
            ++$index;
        }
        $row = $meter[$index] ?? null;
        if ($row === null || $time < $row['time']) {
            return null;
        }
        $next = $meter[$index + 1] ?? null;
        if ($next === null || $next['session'] !== $row['session']) {
            return $time - $row['time'] <= self::LAST_READING_GRACE
                ? ['session' => $row['session'], 'value' => $row['value']] : null;
        }
        $span = $next['time'] - $row['time'];
        $fraction = $span > 0 ? ($time - $row['time']) / $span : 0;
        return ['session' => $row['session'], 'value' => $row['value'] + $fraction * ($next['value'] - $row['value'])];
    }
}
