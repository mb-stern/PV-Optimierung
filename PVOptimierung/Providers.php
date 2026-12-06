<?php

declare(strict_types=1);

namespace PVOptimization;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

final class Providers
{
    public static function get(string $url, array $headers = []): string
    {
        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);

        if (!is_string($body) || $status === 0) {
            throw new RuntimeException('Verbindung zur Datenquelle fehlgeschlagen.');
        }
        if ($status !== 200) {
            throw new RuntimeException('Datenquelle meldet HTTP ' . $status . '.');
        }
        return $body;
    }

    public static function entsoeUrl(string $token, string $area, DateTimeImmutable $day): string
    {
        $utc = new DateTimeZone('UTC');
        $params = [
            'securityToken' => $token,
            'documentType' => 'A44',
            'in_Domain' => $area,
            'out_Domain' => $area,
            'periodStart' => $day->setTimezone($utc)->format('YmdHi'),
            'periodEnd' => $day->modify('+2 days')->setTimezone($utc)->format('YmdHi'),
        ];
        return 'https://web-api.tp.entsoe.eu/api?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public static function prices(string $body): array
    {
        $document = new DOMDocument();
        if (!$document->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            throw new RuntimeException('Ungültiges ENTSO-E-Dokument.');
        }
        $xpath = new DOMXPath($document);
        $seriesList = [];
        foreach ($xpath->query('/*[local-name()="Publication_MarketDocument"]/*[local-name()="TimeSeries"]') as $series) {
            if (self::child($series, 'currency_Unit.name') !== 'EUR' || strtoupper(self::child($series, 'price_Measure_Unit.name')) !== 'MWH') {
                continue;
            }
            $sequence = self::child($series, 'classificationSequence_AttributeInstanceComponent.position');
            $seriesList[] = ['series' => $series, 'sequence' => $sequence === '' ? PHP_INT_MAX : (int) $sequence];
        }
        usort($seriesList, static fn(array $a, array $b): int => $a['sequence'] <=> $b['sequence']);

        $rows = [];
        $claimedPeriods = [];
        foreach ($seriesList as $candidate) {
            $series = $candidate['series'];
            $variableBlocks = self::child($series, 'curveType') === 'A03';
            foreach ($xpath->query('./*[local-name()="Period"]', $series) as $period) {
                $start = self::instant($xpath->evaluate('string(./*[local-name()="timeInterval"]/*[local-name()="start"])', $period));
                $end = self::instant($xpath->evaluate('string(./*[local-name()="timeInterval"]/*[local-name()="end"])', $period));
                $step = match (self::child($period, 'resolution')) {
                    'PT15M' => 900,
                    'PT30M' => 1800,
                    'PT60M', 'PT1H' => 3600,
                    default => 0,
                };
                if ($start === null || $end === null || $step === 0 || $end <= $start || $end - $start > 3 * 86400 || ($end - $start) % $step !== 0) {
                    continue;
                }
                $periodKey = $start . ':' . $end;
                if (isset($claimedPeriods[$periodKey])) {
                    continue;
                }
                $count = intdiv($end - $start, $step);
                $points = [];
                foreach ($xpath->query('./*[local-name()="Point"]', $period) as $point) {
                    $position = filter_var(self::child($point, 'position'), FILTER_VALIDATE_INT);
                    $amount = self::number(self::child($point, 'price.amount'));
                    if ($position !== false && $position >= 1 && $position <= $count && $amount !== null) {
                        $points[$position] = $amount;
                    }
                }
                if ($points === []) {
                    continue;
                }
                $claimedPeriods[$periodKey] = true;
                $last = null;
                for ($position = 1; $position <= $count; $position++) {
                    $last = $points[$position] ?? ($variableBlocks ? $last : null);
                    if ($last !== null) {
                        $slot = $start + ($position - 1) * $step;
                        $rows[$slot] ??= ['start' => $slot, 'end' => $slot + $step, 'value' => $last];
                    }
                }
            }
        }
        ksort($rows);
        return self::nonEmpty(array_values($rows), 'Keine ENTSO-E-Preise in EUR/MWh verfügbar.');
    }

    public static function solcast(string $body): array
    {
        $data = json_decode($body, true);
        $rows = [];
        foreach (($data['forecasts'] ?? []) as $point) {
            $end = self::instant($point['period_end'] ?? null);
            $power = self::number($point['pv_estimate'] ?? null);
            $duration = $point['period'] ?? '';
            if ($end === null || $power === null || $power < 0 || !is_string($duration) || !preg_match('/^PT(?=\d)(?:(\d{1,2})H)?(?:(\d{1,2})M)?$/D', $duration, $parts)) {
                continue;
            }
            $seconds = (int) ($parts[1] ?? 0) * 3600 + (int) ($parts[2] ?? 0) * 60;
            if ($seconds > 0 && $seconds <= 3600) {
                $start = $end - $seconds;
                $rows[$start] = ['start' => $start, 'end' => $end, 'value' => $power];
            }
        }
        ksort($rows);
        return self::nonEmpty(array_values($rows), 'Solcast liefert keine gültige PV-Leistungsprognose.');
    }

    public static function meteoblue(string $body, DateTimeZone $zone, string $field, string $unit): array
    {
        $data = json_decode($body, true);
        $days = $data['data_day'] ?? [];
        $units = $data['units'] ?? [];
        $factors = ['wh' => 0.001, 'kwh' => 1.0, 'mwh' => 1000.0];
        if (!is_array($days) || !is_array($units) || !is_array($days['time'] ?? null)) {
            throw new RuntimeException('Meteoblue liefert keine gültigen Tagesdaten.');
        }

        if ($field === '') {
            $known = ['pvenergy', 'pv_energy', 'pvproduction', 'pv_production', 'pvgeneration', 'pv_generation', 'pvpower', 'pv_power', 'power', 'energy', 'yield'];
            foreach ($known as $name) {
                if (is_array($days[$name] ?? null) && ($unit !== 'auto' || isset($factors[strtolower(trim((string) ($units[$name] ?? '')))]))) {
                    $field = $name;
                    break;
                }
            }
            if ($field === '' && $unit === 'auto') {
                $candidates = array_filter(array_keys($days), static fn(string $name): bool => isset($factors[strtolower(trim((string) ($units[$name] ?? '')))]));
                if (count($candidates) === 1) {
                    $field = reset($candidates);
                }
            }
        }
        $factor = $factors[$unit === 'auto' ? strtolower(trim((string) ($units[$field] ?? ''))) : $unit] ?? null;
        if (!is_array($days[$field] ?? null) || $factor === null) {
            throw new RuntimeException('Meteoblue: Ertragsfeld und Energieeinheit im Formular prüfen.');
        }
        $rows = [];
        foreach ($days['time'] as $i => $date) {
            $day = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone) : false;
            $energy = self::number($days[$field][$i] ?? null);
            if ($day !== false && $day->format('Y-m-d') === $date && $energy !== null && $energy >= 0) {
                $rows[$day->getTimestamp()] = ['start' => $day->getTimestamp(), 'end' => $day->modify('+1 day')->getTimestamp(), 'value' => $energy * $factor];
            }
        }
        ksort($rows);
        return self::nonEmpty(array_values($rows), 'Meteoblue liefert keine gültige PV-Tagesprognose.');
    }

    public static function dayEnergy(array $rows, DateTimeImmutable $day, bool $daily): ?float
    {
        $start = $day->getTimestamp();
        $end = $day->add(new DateInterval('P1D'))->getTimestamp();
        $cursor = $start;
        $total = 0.0;
        foreach ($rows as $row) {
            if ($daily) {
                if ($row['start'] === $start && $row['end'] === $end) {
                    return $row['value'];
                }
                continue;
            }
            if ($row['end'] <= $cursor) {
                continue;
            }
            if ($row['start'] > $cursor) {
                break;
            }
            $next = min($end, $row['end']);
            $total += $row['value'] * ($next - $cursor) / 3600;
            $cursor = $next;
            if ($cursor === $end) {
                return $total;
            }
        }
        return null;
    }

    private static function child(DOMElement $element, string $name): string
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                return trim($child->textContent);
            }
        }
        return '';
    }

    private static function instant(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        $date = date_parse($value);
        return $date['error_count'] === 0 && $date['warning_count'] === 0 ? strtotime($value) : null;
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function nonEmpty(array $rows, string $message): array
    {
        if ($rows === []) {
            throw new RuntimeException($message);
        }
        return $rows;
    }
}
