<?php

declare(strict_types=1);

namespace PVOptimization;

use DateTimeImmutable;

final class ForecastVerification
{
    public const MINIMUM_DAYS = 3;

    public static function compare(array $state, array $meters, string $key, DateTimeImmutable $today, ?array $reference = null): array
    {
        $archive = ArchiveHistory::instance();
        if ($archive <= 0 || $meters === []) {
            return ['message' => 'Für den Vergleich braucht es ein Symcon-Archiv und mindestens eine PV-Leistungsvariable.', 'factor' => null, 'count' => 0];
        }
        foreach ($meters as $id => $unit) {
            if (!IPS_VariableExists($id) || !@AC_GetLoggingStatus($archive, $id)) {
                return ['message' => 'Alle PV-Leistungsvariablen müssen im Symcon-Archiv aufgezeichnet werden.', 'factor' => null, 'count' => 0];
            }
        }
        $checks = [];
        $legacyEfficiencies = null;
        $predicted = $measured = $adjustable = 0.0;
        $count = 0;
        for ($i = 1; $i <= 14; $i++) {
            $day = $today->modify("-{$i} days");
            $date = $day->format('Y-m-d');
            $snapshot = $state['forecastJournal'][$date] ?? [];
            if (($snapshot['value'] ?? 0) <= 0) {
                continue;
            }
            $scale = 1.0;
            if (($snapshot['key'] ?? '') !== $key) {
                if ($reference === null) {
                    continue;
                }
                if (isset($snapshot['referenceKey'])) {
                    $oldBase = $snapshot['referenceKey'] === $reference['key'] ? ($snapshot['baseEfficiency'] ?? null) : null;
                } else {
                    $legacyEfficiencies ??= self::legacyEfficiencies($reference['signature'], $meters, $today);
                    $oldBase = $legacyEfficiencies[$snapshot['key'] ?? ''] ?? null;
                }
                if ($oldBase === null || !is_finite((float) $oldBase) || $oldBase <= 0) {
                    continue;
                }
                $scale = $reference['base'] / $oldBase;
            }
            if (!empty($state['forecastCurtailment'][$date])) {
                $checks[] = $date . ' · wegen PV-Abregelung ausgelassen';
                continue;
            }
            $actual = self::measured($archive, $meters, $day);
            if ($actual === null || $actual <= 0) {
                $checks[] = $date . ' · kein vollständiger positiver Messwert';
                continue;
            }
            $estimated = (float) $snapshot['value'] * $scale;
            $part = (float) ($snapshot['adjustable'] ?? $snapshot['value']) * $scale;
            if ($part <= 0 || $part > $estimated + 0.000001) {
                continue;
            }
            $checks[] = sprintf('%s · Prognose %.2f kWh · gemessen %.2f kWh', $date, $estimated, $actual);
            $predicted += $estimated;
            $adjustable += $part;
            $measured += $actual;
            $count++;
        }
        $factor = $count >= self::MINIMUM_DAYS && $adjustable > 0
            ? round(max(0.5, min(1.5, ($measured - ($predicted - $adjustable)) / $adjustable)), 3) : null;
        return [
            'message' => $checks === [] ? 'Noch keine vergleichbaren Tagesprognosen gespeichert.' : implode("\n", $checks),
            'factor' => $factor,
            'count' => $count,
            'predicted' => $predicted,
            'measured' => $measured,
        ];
    }

    private static function legacyEfficiencies(array $signature, array $meters, DateTimeImmutable $today): array
    {
        // Old entries contain only the full key. Check the values supported by the three-decimal form field.
        $efficiencies = [];
        $zone = $today->getTimezone()->getName();
        for ($step = 1; $step <= 1000; $step++) {
            $efficiency = $step / 1000.0;
            $signature[0][2][0]['power_efficiency'] = $efficiency;
            $efficiencies[hash('sha256', serialize([$meters, $zone, $signature]))] = $efficiency;
        }
        return $efficiencies;
    }

    private static function measured(int $archive, array $meters, DateTimeImmutable $day): ?float
    {
        $from = $day->getTimestamp();
        $to = $day->modify('+1 day')->getTimestamp();
        $total = 0.0;
        foreach ($meters as $id => $unit) {
            $rows = @AC_GetLoggedValues($archive, $id, $from, $to - 1, 10000);
            if (!is_array($rows) || $rows === [] || count($rows) >= 10000) {
                return null;
            }
            $rows = array_reverse($rows);
            if (($rows[0]['TimeStamp'] ?? null) !== $from) {
                $previous = @AC_GetLoggedValues($archive, $id, 0, $from - 1, 1);
                if (!is_array($previous) || $previous === [] || ($previous[0]['TimeStamp'] ?? 0) < $from - 72 * 3600) {
                    return null;
                }
                array_unshift($rows, ['TimeStamp' => $from, 'Value' => $previous[0]['Value']]);
            }
            foreach ($rows as $index => $row) {
                $value = $row['Value'] ?? null;
                if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                    return null;
                }
                $seconds = ($rows[$index + 1]['TimeStamp'] ?? $to) - $row['TimeStamp'];
                $total += max(0, $value) * $seconds / (3600 * ($unit === 'w' ? 1000 : 1));
            }
        }
        return $total;
    }
}
