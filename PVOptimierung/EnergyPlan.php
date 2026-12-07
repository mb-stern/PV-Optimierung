<?php

declare(strict_types=1);

namespace PVOptimization;

final class EnergyPlan
{
    private const POWER_GUARD_SECONDS = 30;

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
        if ($options['cost'] === null || $options['efficiency'] <= 0 || $options['target'] <= $options['reserve']) {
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
        if (($options['buySlots'] ?? null) !== null && $recent !== null) {
            $dischargeSale = max($dischargeSale, $recentPrice);
        }
        $useRecent = $recent !== null && $sellPrice >= $recentPrice && min($battery['soc'], $recent['chargedUpTo']) > $recentFloor;
        if (($sellPrice >= $dischargeSale && $battery['soc'] > $options['reserve']) || $useRecent) {
            $remainingSoC = $battery['soc'] - $options['reserve'];
            if ($sellPrice < $dischargeSale) {
                $remainingSoC = min($battery['soc'], $recent['chargedUpTo']) - $recentFloor;
            }
            $watts = self::wholeWatts(min($battery['dischargeMax'], self::powerBeforeBoundary($remainingSoC, $battery['capacity']) * $options['efficiency']));
            return [-$watts, $watts > 0 ? 'Hohe Einspeisevergütung · Entladen' : 'Batterie meldet keine verfügbare Entladeleistung'];
        }
        if ($sellPrice >= $minimumSale) {
            return [0, 'Hochpreisfenster läuft · Speicherreserve erreicht'];
        }

        $window = $options['batteryWindow'] ?? self::saleWindow($prices, $options, $now);
        if ($window === null) {
            $highPrice = self::highPriceThreshold($options['cost'], $options['highPriceDifference']) - $options['hkn'];
            $highPriceSeen = $sellPrice >= $highPrice;
            foreach ($prices as $slot) {
                $highPriceSeen = $highPriceSeen || ($slot['value'] !== null && $slot['start'] > $now && $slot['value'] >= $highPrice);
            }
            return [0, $highPriceSeen ? 'Bereit · Hochpreis erkannt, Vorladen braucht eine höhere Basisvergütung'
                : 'Bereit · Kein geeignetes Hochpreisfenster in den verfügbaren Preisen'];
        }
        if ($battery['soc'] >= $options['target']) {
            return [0, 'Ladeziel erreicht · Hochpreisfenster steht bevor', true];
        }
        $remainingSoC = $options['target'] - $battery['soc'] - ($options['solarBeforeWindow'] ?? 0.0) / $battery['capacity'] * 100;
        if ($remainingSoC <= 0.000001) {
            return [0, 'Solarüberschuss vor dem Hochpreisfenster reicht voraussichtlich zum Laden', true];
        }

        $maximum = $battery['chargeMax'];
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
        if ($available <= 0) {
            return [0, 'Netzbezugsgrenze lässt keine Ladeleistung frei'];
        }
        $secondsToCharge = $battery['capacity'] * $remainingSoC / 100 * 3_600_000
            / ($available * $options['efficiency']);
        if (($options['buySlots'] ?? null) !== null) {
            $plan = self::chargeSlots($options, $window, $now, $secondsToCharge);
            if (!$plan['chargeNow']) {
                return [0, 'Hochpreisfenster steht bevor · günstigere Ladezeiten eingeplant', true];
            }
        } elseif (($options['nextCheaper'] ?? null) !== null && $options['nextCheaper'] + $secondsToCharge <= $window['start']) {
            return [0, 'Niedertarif vor dem Hochpreisfenster abwarten', true];
        }
        $watts = self::wholeWatts(min($available, self::powerBeforeBoundary($remainingSoC, $battery['capacity'])));
        $reason = ($options['buySlots'] ?? null) === null ? 'Vor einem Hochpreisfenster laden' : 'Günstiges Bezugsintervall vor dem Hochpreisfenster nutzen';
        return [$watts, $watts > 0 ? $reason : 'Für das verbleibende Ladeziel ist keine Ladeleistung frei'];
    }

    public static function highPriceThreshold(?float $buyPrice, float $difference): ?float
    {
        return $buyPrice !== null && is_finite($buyPrice) ? $buyPrice + $difference : null;
    }

    public static function minimumSalePrice(?float $buyPrice, array $options): ?float
    {
        $highPrice = self::highPriceThreshold($buyPrice, $options['highPriceDifference']);
        if ($highPrice === null || $options['efficiency'] <= 0) {
            return null;
        }
        return max($options['minimumSale'], $buyPrice / $options['efficiency'], $highPrice - $options['hkn']);
    }

    public static function saleWindow(array $prices, array $options, int $now): ?array
    {
        $buySlots = $options['buySlots'] ?? null;
        $buyPrice = $options['cost'];
        $minimum = self::minimumSalePrice($buyPrice, $options);
        $cheapest = null;
        $buyIndex = 0;
        $window = null;
        foreach ($prices as $slot) {
            if ($slot['start'] <= $now) {
                continue;
            }
            if ($window === null && $buySlots !== null) {
                while (isset($buySlots[$buyIndex]) && $buySlots[$buyIndex]['start'] < $slot['start']) {
                    $buy = $buySlots[$buyIndex++];
                    if ($buy['end'] > $now) {
                        $cheapest = min($cheapest ?? $buy['value'], $buy['value']);
                    }
                }
                $minimum = self::minimumSalePrice($cheapest, $options);
            }
            if ($minimum === null || $slot['value'] === null || $slot['value'] < $minimum
                || ($window !== null && $slot['start'] !== $window['end'])) {
                if ($window !== null) {
                    break;
                }
                continue;
            }
            $window = $window === null ? $slot : [
                'start' => $window['start'], 'end' => $slot['end'], 'value' => max($window['value'], $slot['value']),
            ];
        }
        return $window;
    }

    private static function chargeSlots(array $options, array $window, int $now, float $secondsNeeded): array
    {
        $eligible = [];
        foreach ($options['buySlots'] as $slot) {
            $start = max($now, $slot['start']);
            $end = min($window['start'], $slot['end']);
            if ($end > $start && self::minimumSalePrice($slot['value'], $options) <= $window['value']) {
                $eligible[] = ['start' => $start, 'end' => $end, 'value' => $slot['value']];
            }
        }
        usort($eligible, static fn(array $a, array $b): int => $a['value'] <=> $b['value'] ?: $a['start'] <=> $b['start']);
        $seconds = $cost = 0.0;
        $chargeNow = false;
        foreach ($eligible as $slot) {
            $duration = min($secondsNeeded - $seconds, $slot['end'] - $slot['start']);
            if ($duration <= 0) {
                break;
            }
            $seconds += $duration;
            $cost += $duration * $slot['value'];
            $chargeNow = $chargeNow || $slot['start'] === $now;
        }
        return ['chargeNow' => $chargeNow, 'seconds' => $seconds, 'cost' => $seconds > 0 ? $cost / $seconds : null];
    }

    public static function solarBeforeWindow(array $hourly, int $now, int $windowStart, float $loadKW, float $batteryWatts, float $efficiency): float
    {
        $stored = 0.0;
        foreach ($hourly as $hour) {
            $duration = $hour['end'] - $hour['start'];
            $overlap = min($windowStart, $hour['end']) - max($now, $hour['start']);
            if ($duration <= 0 || $overlap <= 0 || $hour['value'] === null) {
                continue;
            }
            $solarKW = $hour['value'] * 3600 / $duration;
            $surplusKW = max(0.0, min($batteryWatts / 1000, $solarKW - $loadKW));
            $stored += $surplusKW * $overlap / 3600 * $efficiency;
        }
        return $stored;
    }

    public static function storageProjection(
        array $data, array $prices, array $options, int $now, array $hourly = [], ?float $houseLoadKW = null
    ): ?array {
        $battery = $data['battery'];
        $cost = $options['cost'];
        $efficiency = $options['efficiency'];
        if ($battery === null || $battery['direct'] || $battery['soc'] === null || !is_finite($battery['capacity'])
            || $battery['capacity'] <= 0 || $battery['chargeMax'] === null || $battery['dischargeMax'] === null
            || $cost === null || !is_finite($cost) || $efficiency <= 0 || $options['target'] <= $options['reserve']) {
            return null;
        }
        $chargePower = $battery['chargeMax'];
        if ($options['importLimit'] !== null) {
            if ($data['import'] === null) {
                return null;
            }
            $chargePower = min($chargePower, $options['importLimit'] - $options['headroom'] - $data['import']);
        }
        $chargePower = self::wholeWatts($chargePower);
        $dischargePower = self::wholeWatts($battery['dischargeMax']);
        $capacity = $battery['capacity'];
        $stored = $capacity * $battery['soc'] / 100;
        $reserve = $capacity * $options['reserve'] / 100;
        $target = $capacity * $options['target'] / 100;
        $best = ['profit' => 0.0, 'gridCharge' => 0.0, 'solarCharge' => 0.0, 'feedIn' => 0.0];
        $summary = ['capacity' => $target - $reserve, 'until' => $prices === [] ? null : max(array_column($prices, 'end'))];
        if ($battery['chargeMax'] <= 0 || $dischargePower <= 0 || $stored >= $target || $summary['until'] === null) {
            return $best + $summary;
        }

        $buySlots = $options['buySlots'] ?? [['start' => $now, 'end' => $summary['until'] ?? $now, 'value' => $cost]];
        $inputs = self::projectionInputs($prices, $buySlots, $hourly, $houseLoadKW, $now, $summary['until'],
            $battery['chargeMax'], $chargePower, $options['hkn']);
        if ($inputs === []) {
            return $best + $summary;
        }
        usort($inputs, static fn(array $a, array $b): int => ($b['solar'] <=> $a['solar'])
            ?: ($a['value'] <=> $b['value']) ?: ($a['start'] <=> $b['start']));
        $minimum = self::minimumSalePrice(min(array_column($inputs, 'value')), $options);
        $sales = array_values(array_filter($prices, static fn(array $slot): bool =>
            $slot['start'] > $now && $slot['end'] > $slot['start'] && $slot['value'] !== null && $slot['value'] >= $minimum));
        usort($sales, static fn(array $a, array $b): int => $b['value'] <=> $a['value'] ?: $a['start'] <=> $b['start']);

        // Check when charging could finish, then sell across the best later intervals within one cycle.
        foreach ($sales as $sale) {
            $cutoff = $sale['start'];
            $base = $stored + ($houseLoadKW === null ? ($options['solarBeforeWindow'] ?? 0.0) : 0.0);
            if ($base >= $target) {
                continue;
            }
            $later = array_filter($sales, static fn(array $laterSale): bool => $laterSale['start'] >= $cutoff);
            $bestPrice = $later[array_key_first($later)]['value'];
            $purchase = self::projectionPurchases($inputs, $cutoff, $target - $base, $bestPrice, $options);
            $candidate = self::projectionSales($later, $purchase, $dischargePower, $base, $reserve, $options);
            if ($candidate['profit'] > $best['profit']) {
                $best = $candidate;
            }
        }
        $best['profit'] = round($best['profit'], 2);
        return $best + $summary;
    }

    private static function projectionInputs(
        array $sales, array $buys, array $hourly, ?float $houseLoadKW, int $now, int $until,
        float $batteryWatts, float $gridWatts, float $hkn
    ): array {
        $boundaries = [$now, $until];
        foreach ([$sales, $buys, $hourly] as $rows) {
            foreach ($rows as $row) {
                if ($row['end'] > $now && $row['start'] < $until) {
                    $boundaries[] = max($now, $row['start']);
                    $boundaries[] = min($until, $row['end']);
                }
            }
        }
        $boundaries = array_values(array_unique($boundaries));
        sort($boundaries, SORT_NUMERIC);
        $indices = [0, 0, 0];
        $inputs = [];
        for ($i = 0, $last = count($boundaries) - 1; $i < $last; $i++) {
            $start = $boundaries[$i];
            $end = $boundaries[$i + 1];
            $sale = self::projectionSlot($sales, $indices[0], $start);
            $buy = self::projectionSlot($buys, $indices[1], $start);
            $sun = self::projectionSlot($hourly, $indices[2], $start);
            $solarWatts = 0.0;
            if ($houseLoadKW !== null && ($sun['value'] ?? null) !== null && ($sale['value'] ?? null) !== null) {
                $productionKW = $sun['value'] * 3600 / ($sun['end'] - $sun['start']);
                $solarWatts = max(0.0, min($batteryWatts, ($productionKW - $houseLoadKW) * 1000));
                if ($solarWatts > 0) {
                    // PV surplus could alternatively be exported now, unless the compensation is negative.
                    $inputs[] = ['start' => $start, 'end' => $end, 'watts' => $solarWatts,
                        'value' => max(0.0, $sale['value'] + $hkn), 'solar' => true];
                }
            }
            $availableGrid = min($gridWatts, $batteryWatts - $solarWatts);
            if ($availableGrid > 0 && ($buy['value'] ?? null) !== null) {
                $inputs[] = ['start' => $start, 'end' => $end, 'watts' => $availableGrid,
                    'value' => $buy['value'], 'solar' => false];
            }
        }
        return $inputs;
    }

    private static function projectionSlot(array $rows, int &$index, int $time): ?array
    {
        while (isset($rows[$index]) && $rows[$index]['end'] <= $time) {
            $index++;
        }
        return isset($rows[$index]) && $rows[$index]['start'] <= $time ? $rows[$index] : null;
    }

    private static function projectionPurchases(array $inputs, int $before, float $room, float $bestPrice, array $options): array
    {
        $purchases = [];
        foreach ($inputs as $slot) {
            $seconds = min($slot['end'], $before) - $slot['start'];
            if ($seconds <= 0 || self::minimumSalePrice($slot['value'], $options) > $bestPrice) {
                continue;
            }
            $energy = min($room, $slot['watts'] * $seconds / 3_600_000 * $options['efficiency']);
            if ($energy <= 0) {
                break;
            }
            $purchases[] = ['energy' => $energy, 'price' => $slot['value'], 'solar' => $slot['solar']];
            $room -= $energy;
        }
        usort($purchases, static fn(array $a, array $b): int => $a['price'] <=> $b['price']);
        return $purchases;
    }

    private static function projectionSales(
        array $sales, array $purchases, int $watts, float $stored, float $reserve, array $options
    ): array {
        $efficiency = $options['efficiency'];
        $reserveDeficit = max(0.0, $reserve - $stored);
        $cost = $sold = $revenue = 0.0;
        $charged = ['gridCharge' => 0.0, 'solarCharge' => 0.0];
        $purchaseIndex = 0;
        foreach ($purchases as $i => &$purchase) {
            if ($reserveDeficit <= 0) {
                break;
            }
            $energy = min($reserveDeficit, $purchase['energy']);
            $cost += $energy * $purchase['price'] / $efficiency;
            $charged[$purchase['solar'] ? 'solarCharge' : 'gridCharge'] += $energy / $efficiency;
            $reserveDeficit -= $energy;
            $purchase['energy'] -= $energy;
            $purchaseIndex = $purchase['energy'] > 0 ? $i : $i + 1;
        }
        unset($purchase);
        $existing = max(0.0, $stored - $reserve);
        foreach ($sales as $sale) {
            if (!isset($purchases[$purchaseIndex])) {
                break;
            }
            $slotEnergy = $watts * ($sale['end'] - $sale['start']) / 3_600_000;
            $fromExisting = min($existing, $slotEnergy);
            $existing -= $fromExisting;
            $remaining = $slotEnergy - $fromExisting;
            while ($remaining > 0 && isset($purchases[$purchaseIndex])) {
                $purchase = &$purchases[$purchaseIndex];
                if ($sale['value'] < self::minimumSalePrice($purchase['price'], $options)) {
                    unset($purchase);
                    break 2;
                }
                $energy = min($remaining, $purchase['energy']);
                $revenue += $energy * $sale['value'];
                $cost += $energy * $purchase['price'] / $efficiency;
                $sold += $energy;
                $charged[$purchase['solar'] ? 'solarCharge' : 'gridCharge'] += $energy / $efficiency;
                $remaining -= $energy;
                $purchase['energy'] -= $energy;
                if ($purchase['energy'] <= 0) {
                    $purchaseIndex++;
                }
                unset($purchase);
            }
        }
        return ['profit' => $sold > 0 ? $revenue - $cost : 0.0, 'feedIn' => $sold] + $charged;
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
        $maximum = $requested > 0 ? ($battery['chargeMax'] ?? 0) : ($battery['dischargeMax'] ?? 0);
        if ($requested > 0 && $options['importLimit'] !== null) {
            if ($data['import'] === null || $data['export'] === null || $battery['power'] === null) {
                return [0, 'Manueller Speichertest · Netzmessung für die Bezugsgrenze fehlt'];
            }
            $baseImport = $data['import'] - $data['export'] - ($owned ? max(0, $battery['power']) : 0);
            $maximum = min($maximum, $options['importLimit'] - $options['headroom'] - $baseImport);
        }
        $watts = self::wholeWatts(min(abs($requested), $maximum));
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

    private static function powerBeforeBoundary(float $remainingSoC, float $capacity): float
    {
        // Leave enough room for the command to run until the next measurement reaches the controller.
        return $remainingSoC / 100 * $capacity * 3_600_000 / self::POWER_GUARD_SECONDS;
    }

    private static function wholeWatts(float $power): int
    {
        return (int) floor(max(0, $power));
    }
}
