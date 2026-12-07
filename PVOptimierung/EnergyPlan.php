<?php

declare(strict_types=1);

namespace PVOptimization;

final class EnergyPlan
{
    /**
     * Positive watts charge the battery; negative watts discharge it.
     */
    public static function battery(array $data, array $prices, ?float $sellPrice, array $options, int $now, bool $owned): array
    {
        $battery = $data['battery'];
        if (!$options['enabled']) {
            return [0, 'Batterie-Preisregelung aus'];
        }
        if ($battery === null || $battery['soc'] === null || !is_finite($battery['capacity']) || $battery['capacity'] <= 0
            || $battery['chargeMax'] === null || $battery['dischargeMax'] === null || $battery['power'] === null) {
            return [0, 'Speicher, Ladezustand, Kapazität und Leistungsgrenzen prüfen'];
        }
        if ($battery['direct']) {
            return [0, 'Der Energie Manager steuert den Speicher bereits direkt'];
        }
        if (!$battery['ready']) {
            return [0, 'Schaltbare Speicher-Stellvariablen fehlen'];
        }
        if ($options['cost'] === null || $options['cost'] <= 0 || $options['efficiency'] <= 0 || $options['target'] <= $options['reserve']) {
            return [0, 'Bezugspreis, Wirkungsgrad, Ziel und Speicherreserve prüfen'];
        }
        if ($sellPrice === null) {
            return [0, 'Aktuelle Einspeisevergütung fehlt'];
        }

        $minimumSale = self::minimumSalePrice($options['cost'], $options);
        $dischargeSale = self::minimumSalePrice($options['saleCost'], $options) ?? $minimumSale;
        $recent = $options['recentCharge'] ?? null;
        $recentFloor = max($options['reserve'], $recent['startSoc'] ?? 100);
        $recentPrice = $recent === null ? INF : (self::minimumSalePrice($recent['price'], $options) ?? INF);
        $useRecent = $recent !== null && $sellPrice >= $recentPrice && min($battery['soc'], $recent['chargedUpTo']) > $recentFloor;
        if (($sellPrice >= $dischargeSale && $battery['soc'] > $options['reserve']) || $useRecent) {
            $watts = self::roundPower(min($options['maxDischarge'], $battery['dischargeMax']));
            if ($sellPrice < $dischargeSale) {
                $energyRemaining = (min($battery['soc'], $recent['chargedUpTo']) - $recentFloor) / 100 * $battery['capacity'] * 1000;
                $watts = min($watts, self::roundPower($energyRemaining * 3600 / 30));
            }
            return [-$watts, $watts > 0 ? 'Hohe Einspeisevergütung · Entladen' : 'Batterie meldet keine verfügbare Entladeleistung'];
        }
        if ($sellPrice >= $minimumSale) {
            return [0, 'Hochpreisfenster läuft · Speicherreserve erreicht'];
        }

        $peak = null;
        $highPrice = self::highPriceThreshold($options['cost'], $options['highPriceDifference']) - $options['hkn'];
        $highPriceSeen = $sellPrice >= $highPrice;
        foreach ($prices as $slot) {
            if ($slot['value'] === null || $slot['start'] <= $now || $slot['start'] > $now + $options['lookahead'] * 3600) {
                continue;
            }
            if ($slot['value'] >= $minimumSale) {
                $peak = $slot['start'];
                break;
            }
            $highPriceSeen = $highPriceSeen || $slot['value'] >= $highPrice;
        }
        if ($peak === null) {
            return [0, $highPriceSeen ? 'Bereit · Hochpreis erkannt, Vorladen braucht eine höhere Basisvergütung'
                : 'Bereit · Kein geeignetes Hochpreisfenster in den verfügbaren Preisen'];
        }
        if ($battery['soc'] >= $options['target']) {
            return [0, 'Ladeziel erreicht · Hochpreisfenster steht bevor', true];
        }

        $maximum = min($options['maxCharge'], $battery['chargeMax']);
        if ($maximum <= 0) {
            return [0, 'Batterie meldet keine verfügbare Ladeleistung', true];
        }
        $available = $maximum;
        if ($options['importLimit'] !== null) {
            if ($data['import'] === null || $data['export'] === null) {
                return [0, 'Netzzähler fehlt für die Begrenzung des Netzbezugs'];
            }
            $currentCharge = $owned ? max(0, $battery['power']) : 0;
            $baseImport = ($data['import'] > 0 ? $data['import'] : -$data['export']) - $currentCharge;
            $available = min($available, $options['importLimit'] - $options['headroom'] - $baseImport);
        }
        $secondsToCharge = $battery['capacity'] * 1000 * ($options['target'] - $battery['soc']) / 100
            / (max(100, $available) * $options['efficiency']) * 3600;
        if ($options['nextCheaper'] !== null && $options['nextCheaper'] + $secondsToCharge + 15 * 60 < $peak) {
            return [0, 'Niedertarif vor dem Hochpreisfenster abwarten', true];
        }
        if ($peak - $now > $secondsToCharge + 15 * 60) {
            return [0, 'Hochpreisfenster steht bevor · Vorladen beginnt später', true];
        }
        $watts = self::roundPower($available);
        return [$watts, $watts > 0 ? 'Vor einem Hochpreisfenster laden' : 'Netzbezugsgrenze lässt keine Ladeleistung frei'];
    }

    public static function highPriceThreshold(?float $buyPrice, float $difference): ?float
    {
        return $buyPrice !== null && $buyPrice > 0 ? $buyPrice + $difference : null;
    }

    public static function minimumSalePrice(?float $buyPrice, array $options): ?float
    {
        $highPrice = self::highPriceThreshold($buyPrice, $options['highPriceDifference']);
        if ($highPrice === null || $options['efficiency'] <= 0) {
            return null;
        }
        return max($options['minimumSale'], $buyPrice / $options['efficiency'], $highPrice - $options['hkn']);
    }

    public static function projectedStorageProfit(array $data, array $prices, array $options, ?array $window, int $now): ?float
    {
        $battery = $data['battery'];
        $cost = $options['cost'];
        $efficiency = $options['efficiency'];
        if ($battery === null || $battery['direct'] || $battery['soc'] === null || !is_finite($battery['capacity'])
            || $battery['capacity'] <= 0 || $battery['chargeMax'] === null || $battery['dischargeMax'] === null
            || $cost === null || !is_finite($cost) || $cost <= 0 || $efficiency <= 0 || $options['target'] <= $options['reserve']) {
            return null;
        }
        if ($window === null) {
            return 0.0;
        }
        $chargePower = min($options['maxCharge'], $battery['chargeMax']);
        if ($options['importLimit'] !== null) {
            if ($data['import'] === null) {
                return null;
            }
            $chargePower = min($chargePower, $options['importLimit'] - $options['headroom'] - $data['import']);
        }
        $chargePower = self::roundPower($chargePower);
        $dischargePower = self::roundPower(min($options['maxDischarge'], $battery['dischargeMax']));
        $capacity = $battery['capacity'];
        $stored = $capacity * $battery['soc'] / 100;
        $reserve = $capacity * $options['reserve'] / 100;
        $target = $capacity * $options['target'] / 100;
        $charge = min(max(0, $target - $stored), $chargePower * ($window['start'] - $now) / 3600000 * $efficiency);
        $existing = max(0, $stored - $reserve);
        $additional = max(0, $stored + $charge - $reserve) - $existing;
        $profit = 0.0;
        $sold = 0.0;
        foreach ($prices as $slot) {
            if ($slot['start'] < $window['start'] || $slot['start'] >= $window['end'] || $slot['value'] === null) {
                continue;
            }
            $slotEnergy = $dischargePower * ($slot['end'] - $slot['start']) / 3600000;
            $fromExisting = min($existing, $slotEnergy);
            $existing -= $fromExisting;
            $fromCharge = min($additional, $slotEnergy - $fromExisting);
            $additional -= $fromCharge;
            $sold += $fromCharge;
            $profit += $fromCharge * ($slot['value'] - $cost / $efficiency);
        }
        // Charging up to the reserve is required before the new energy can be sold.
        if ($sold > 0) {
            $profit -= max(0, $reserve - $stored) * $cost / $efficiency;
        }
        return round(max(0, $profit), 2);
    }

    public static function manualBattery(array $data, array $options, int $requested, bool $owned): array
    {
        $battery = $data['battery'];
        if ($battery === null || $battery['direct'] || !$battery['ready'] || $battery['soc'] === null) {
            return [0, 'Manueller Speichertest wartet auf einen steuerbaren Speicher'];
        }
        if ($requested < 0 && $battery['soc'] <= $options['reserve']) {
            return [0, 'Manueller Speichertest · Speicherreserve erreicht'];
        }
        if ($requested > 0 && $battery['soc'] >= 100) {
            return [0, 'Manueller Speichertest · Speicher voll'];
        }
        $maximum = $requested > 0 ? min($options['maxCharge'], $battery['chargeMax'] ?? 0)
            : min($options['maxDischarge'], $battery['dischargeMax'] ?? 0);
        if ($requested > 0 && $options['importLimit'] !== null) {
            if ($data['import'] === null || $data['export'] === null || $battery['power'] === null) {
                return [0, 'Manueller Speichertest · Netzmessung für die Bezugsgrenze fehlt'];
            }
            $baseImport = $data['import'] - $data['export'] - ($owned ? max(0, $battery['power']) : 0);
            $maximum = min($maximum, $options['importLimit'] - $options['headroom'] - $baseImport);
        }
        $watts = (int) floor(max(0, min(abs($requested), $maximum)));
        if ($watts === 0) {
            return [0, 'Manueller Speichertest · Batterie- oder Bezugsgrenze gibt keine Leistung frei'];
        }
        $label = $requested > 0 ? 'Manuell laden' : 'Manuell entladen';
        return [$requested > 0 ? $watts : -$watts, $label . ($watts === abs($requested) ? '' : ' · auf ' . $watts . ' W begrenzt')];
    }

    public static function loads(array $data, array $selection, array $owned, array $options, ?float $price): array
    {
        $import = $data['import'];
        $export = $data['export'];
        $limit = $options['limit'];
        $headroom = $options['headroom'];
        $over = $import !== null && $limit !== null && $import > $limit;
        $surplus = $options['surplus'] && $price !== null && $price < 0 && $import !== null && $export !== null
            && !$over && $import <= $headroom;

        foreach ($owned as $id => $previous) {
            $load = $data['loads'][$id] ?? null;
            if ($load === null || !$load['controllable'] || $load['mode'] !== $previous['set']) {
                continue;
            }
            $selected = $selection[$id] ?? [];
            if ($previous['set'] === EnergyManager::LOAD_INACTIVE) {
                $spare = $import !== null && $limit !== null && $import + max($previous['watts'], $selected['watts'] ?? 0)
                    <= $limit - $headroom;
                if ($limit === null || !($selected['shed'] ?? false) || $spare) {
                    return ['id' => $id, 'mode' => EnergyManager::LOAD_AUTOMATIC, 'reason' => 'Netzbezugssperre beendet · zurück auf Automatisch', 'restore' => true];
                }
            } elseif ($previous['set'] === EnergyManager::LOAD_ACTIVE
                && (!$surplus || !($selected['surplus'] ?? false) || !$load['condition'])) {
                return ['id' => $id, 'mode' => EnergyManager::LOAD_AUTOMATIC, 'reason' => 'Überschussnutzung beendet · zurück auf Automatisch', 'restore' => true];
            }
        }

        foreach ($selection as $id => $choice) {
            $load = $data['loads'][$id] ?? null;
            if ($load === null || !$load['controllable'] || $load['mode'] === null || isset($owned[$id])) {
                continue;
            }
            if ($over && $choice['shed'] && $load['mode'] !== EnergyManager::LOAD_INACTIVE && ($load['power'] ?? 0) > 50) {
                return ['id' => $id, 'mode' => EnergyManager::LOAD_INACTIVE, 'reason' => 'Netzbezugsgrenze überschritten · auf Inaktiv gesetzt', 'restore' => false];
            }
            if ($surplus && !($options['settling'] ?? false) && $choice['surplus'] && $load['mode'] === EnergyManager::LOAD_AUTOMATIC
                && $load['condition'] && !$load['locked'] && ($load['power'] ?? 0) <= 50 && $choice['watts'] > 0
                && $choice['watts'] <= $export - $import - $headroom) {
                return ['id' => $id, 'mode' => EnergyManager::LOAD_ACTIVE, 'reason' => 'PV-Überschuss bei negativer Vergütung · auf Aktiv gesetzt', 'restore' => false];
            }
        }
        return [];
    }

    private static function roundPower(float $power): int
    {
        return (int) (floor(max(0, $power) / 100) * 100);
    }
}
