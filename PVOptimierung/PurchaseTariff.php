<?php

declare(strict_types=1);

namespace PVOptimization;

use DateTimeImmutable;
use DateTimeZone;

final class PurchaseTariff
{
    public static function issues(array $tariff): array
    {
        $issues = [];
        if (self::valid(['energy' => $tariff['highEnergy'], 'grid' => $tariff['highGrid']]) === null) {
            $issues[] = 'Unter Bezugstarif einen gültigen Einheitspreis oder Hochtarif pro kWh eingeben.';
        }
        if ($tariff['dual']) {
            $start = self::minute($tariff['start']);
            $end = self::minute($tariff['end']);
            if ($start === null || $end === null || $start === $end) {
                $issues[] = 'Für den Niedertarif unterschiedliche gültige Start- und Endzeiten (HH:MM) eintragen.';
            }
            if (self::valid(['energy' => $tariff['lowEnergy'], 'grid' => $tariff['lowGrid']]) === null) {
                $issues[] = 'Unter Bezugstarif einen gültigen Niedertarif pro kWh eingeben.';
            }
        }
        return $issues;
    }

    public static function at(int $timestamp, DateTimeZone $zone, array $tariff): ?array
    {
        $high = ['energy' => $tariff['highEnergy'], 'grid' => $tariff['highGrid'], 'period' => $tariff['dual'] ? 'Hochtarif' : 'Einheitstarif'];
        if (!$tariff['dual']) {
            return self::valid($high);
        }
        $start = self::minute($tariff['start']);
        $end = self::minute($tariff['end']);
        if ($start === null || $end === null || $start === $end) {
            return null;
        }
        $at = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
        $minute = (int) $at->format('G') * 60 + (int) $at->format('i');
        $lowAt = $start < $end ? $minute >= $start && $minute < $end : $minute >= $start || $minute < $end;
        if ($lowAt || ($tariff['weekends'] && (int) $at->format('N') >= 6)) {
            return self::valid(['energy' => $tariff['lowEnergy'], 'grid' => $tariff['lowGrid'], 'period' => 'Niedertarif']);
        }
        return self::valid($high);
    }

    public static function nextCheaper(int $now, DateTimeZone $zone, array $tariff, float $current): ?int
    {
        $start = self::minute($tariff['start']);
        $end = self::minute($tariff['end']);
        if (!$tariff['dual'] || $start === null || $end === null || $start === $end) {
            return null;
        }
        $day = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0);
        $boundaries = [];
        foreach ([$day, $day->modify('+1 day'), $day->modify('+2 days')] as $date) {
            foreach ([0, $start, $end] as $minute) {
                $boundaries[] = $date->setTime(intdiv($minute, 60), $minute % 60)->getTimestamp();
            }
        }
        sort($boundaries);
        foreach ($boundaries as $boundary) {
            if ($boundary > $now && (self::at($boundary, $zone, $tariff)['total'] ?? INF) < $current) {
                return $boundary;
            }
        }
        return null;
    }

    private static function minute(string $value): ?int
    {
        if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $value, $parts)) {
            return null;
        }
        return (int) $parts[1] * 60 + (int) $parts[2];
    }

    private static function valid(array $price): ?array
    {
        $total = $price['energy'] + $price['grid'];
        return is_finite($total) && $total > 0 ? $price + ['total' => $total] : null;
    }
}
