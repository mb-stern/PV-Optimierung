<?php

declare(strict_types=1);

namespace PVOptimization;

final class EnergyPlan
{
    public static function wallboxPause(
        array $wallbox, array $view, array $hourly, array $energy, ?float $pv, float $chargeWatts, int $now
    ): ?array {
        $window = $view['windows'][0] ?? null;
        $remaining = $view['energyToFullForControl'] ?? null;
        $minimum = $wallbox['minimumPower'];
        if ($window === null || $window['start'] <= max($now, $wallbox['lockedUntil']) || $remaining === null || $remaining <= 0
            || $pv === null || $energy['import'] === null || $energy['export'] === null || $wallbox['power'] === null
            || $minimum <= 0 || $chargeWatts < $minimum) {
            return null;
        }
        $houseWatts = $pv * 1000 + $energy['import'] - $energy['export'] - $wallbox['power'];
        $batteryRoom = 0.0;
        foreach ($energy['batteries'] as $battery) {
            if ($battery['soc'] === null || $battery['power'] === null
                || ($battery['soc'] < 100 && (!is_finite($battery['capacity']) || $battery['capacity'] <= 0))) {
                return null;
            }
            $houseWatts -= $battery['power'];
            if ($battery['soc'] < 100) {
                $batteryRoom += ($battery['capacity'] * (100 - $battery['soc']) / 100) / 0.9;
            }
        }

        $cursor = $window['start'];
        $available = 0.0;
        foreach ($hourly as $row) {
            $start = max($cursor, $row['start']);
            $end = min($window['end'], $row['end']);
            if ($end <= $start) {
                continue;
            }
            if ($start !== $cursor || $row['value'] === null) {
                return null;
            }
            $forecastWatts = 0.8 * $row['value'] * 3_600_000 / ($row['end'] - $row['start']);
            $surplus = min($chargeWatts, $forecastWatts - max(0.0, $houseWatts) - 200.0);
            if ($surplus >= $minimum) {
                $available += $surplus * ($end - $start) / 3_600_000;
            }
            $cursor = $end;
        }
        $available -= $batteryRoom;
        if ($cursor !== $window['end'] || $available < $remaining) {
            return null;
        }
        return $window + ['available' => $available, 'required' => $remaining, 'chargeWatts' => $chargeWatts];
    }
}
