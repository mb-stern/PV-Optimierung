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
            throw new RuntimeException('Datenquelle meldet HTTP ' . $status . '.', $status);
        }
        return $body;
    }

    public static function exchangeRates(string $body): array
    {
        $document = new DOMDocument();
        if ($body === '' || !$document->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
            throw new RuntimeException('Die EZB hat keine lesbaren Referenzkurse geliefert.');
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('fx', 'http://www.ecb.int/vocabulary/2002-08-01/eurofxref');
        $day = $xpath->query('/*/fx:Cube/fx:Cube[@time]')->item(0);
        if (!$day instanceof DOMElement) {
            throw new RuntimeException('In den EZB-Referenzkursen fehlt das Kursdatum.');
        }
        $date = $day->getAttribute('time');
        $time = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($time === false || $time->format('Y-m-d') !== $date) {
            throw new RuntimeException('Das Kursdatum der EZB ist ungültig.');
        }
        $rates = [];
        foreach ($xpath->query('fx:Cube[@currency][@rate]', $day) as $row) {
            $currency = $row->getAttribute('currency');
            $rate = self::number($row->getAttribute('rate'));
            if (preg_match('/^[A-Z]{3}$/D', $currency) && $rate !== null && $rate > 0) {
                $rates[$currency] = $rate;
            }
        }
        return ['day' => $time->getTimestamp(), 'rates' => self::nonEmpty($rates, 'Die EZB hat keine gültigen Referenzkurse geliefert.')];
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
            $known = ['pvpower_total', 'pvenergy', 'pv_energy', 'pvproduction', 'pv_production', 'pvgeneration', 'pv_generation', 'pvpower', 'pv_power', 'power', 'energy', 'yield'];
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
            if (self::instant($date) !== null) {
                $date = substr($date, 0, 10);
            }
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
        if (!$daily) {
            return self::intervalEnergy($rows, $start, $end);
        }
        foreach ($rows as $row) {
            if ($row['start'] === $start && $row['end'] === $end) {
                return $row['value'];
            }
        }
        return null;
    }

    public static function meteoblueHourly(string $body, DateTimeZone $zone): array
    {
        $data = json_decode($body, true);
        $hours = $data['data_1h'] ?? [];
        $field = 'pvpower_backwards';
        if (!is_array($hours['time'] ?? null) || !is_array($hours[$field] ?? null)) {
            throw new RuntimeException('Meteoblue liefert keine stündliche PV-Prognose. Zugriff auf PV Pro Hourly prüfen.');
        }
        $unit = strtolower(trim((string) ($data['units'][$field] ?? $data['units']['power'] ?? 'kWh')));
        $factor = ['wh' => 0.001, 'kwh' => 1.0, 'mwh' => 1000.0, 'w' => 0.001, 'kw' => 1.0, 'mw' => 1000.0][$unit] ?? null;
        if ($factor === null) {
            throw new RuntimeException('Meteoblue liefert Stundenwerte in einer unbekannten Einheit.');
        }
        $rows = [];
        $offset = $data['metadata']['utc_timeoffset'] ?? null;
        if (is_numeric($offset) && abs((float) $offset) <= 14 * 3600 && (int) $offset % 60 === 0) {
            $offsetMinutes = (int) $offset / 60;
            $zone = new DateTimeZone(sprintf('%s%02d:%02d', $offsetMinutes < 0 ? '-' : '+', intdiv(abs((int) $offsetMinutes), 60), abs((int) $offsetMinutes) % 60));
        }
        foreach ($hours['time'] as $i => $point) {
            $stamp = is_string($point) ? preg_replace('/([+-]\d{2})(\d{2})$/D', '$1:$2', $point) : $point;
            $end = self::instant($stamp);
            if (is_int($point) || (is_string($point) && preg_match('/^\d{1,10}$/D', $point))) {
                $end = (int) $point;
            } elseif ($end === null && is_string($point)) {
                $local = str_replace('T', ' ', $point);
                $format = strlen($local) === 19 ? 'Y-m-d H:i:s' : 'Y-m-d H:i';
                $date = DateTimeImmutable::createFromFormat('!' . $format, $local, $zone);
                $end = $date !== false && $date->format($format) === $local ? $date->getTimestamp() : null;
            }
            $energy = self::number($hours[$field][$i] ?? null);
            if ($end !== null && $end > 0 && $end < 10_000_000_000 && $energy !== null && $energy >= 0) {
                $start = $end - 3600;
                $rows[$start] = ['start' => $start, 'end' => $end, 'value' => $energy * $factor];
            }
        }
        ksort($rows);
        return self::nonEmpty(array_values($rows), 'Meteoblue liefert keine gültigen PV-Stundenwerte.');
    }

    public static function intervalEnergy(array $rows, int $start, int $end): ?float
    {
        $cursor = $start;
        $total = 0.0;
        foreach ($rows as $row) {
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
