<?php

declare(strict_types=1);

namespace PVOptimization;

final class VehicleChargingHistory
{
    private const METER_GAP = 300;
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

    public static function estimate(array $socRows, array $energyRows): array
    {
        $meter = self::chargingSessions($energyRows);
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
                    $totals[$session] ??= ['points' => 0.0, 'energy' => 0.0, 'time' => 0];
                    $totals[$session]['points'] += $gain;
                    $totals[$session]['energy'] += $kwh;
                    $totals[$session]['time'] = $time;
                }
            }
            $previous = $reading + ['soc' => (float) $soc, 'time' => $time];
        }
        $estimates = [];
        $last = null;
        foreach ($totals as $session => $total) {
            if (!isset($rejected[$session]) && $total['points'] >= self::MINIMUM_SOC_GAIN) {
                $estimates[] = 100 * $total['energy'] / $total['points'];
                $last = $total['time'];
            }
        }
        sort($estimates);
        $count = count($estimates);
        $median = $count === 0 ? null : ($estimates[intdiv($count - 1, 2)] + $estimates[intdiv($count, 2)]) / 2;
        return ['fullChargeKWh' => $median === null ? null : round($median, 1), 'sessions' => $count, 'last' => $last];
    }

    private static function chargingSessions(array $rows): array
    {
        $meter = [];
        $session = 0;
        $previous = null;
        foreach ($rows as $row) {
            if (!is_numeric($row['Value']) || !is_finite((float) $row['Value'])) {
                $previous = null;
                continue;
            }
            $time = (int) $row['TimeStamp'];
            $value = (float) $row['Value'];
            if ($previous !== null && $value === $previous['value']) {
                continue;
            }
            if ($previous === null || $time - $previous['time'] > self::METER_GAP || $value < $previous['value']) {
                ++$session;
            }
            $meter[] = $previous = ['session' => $session, 'time' => $time, 'value' => $value];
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
