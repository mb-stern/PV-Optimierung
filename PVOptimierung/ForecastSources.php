<?php

declare(strict_types=1);

namespace PVOptimization;

use DateTimeZone;
use DateTimeImmutable;

final class ForecastSources
{
    public const PROVIDERS = ['solcast' => 'Solcast', 'meteoblue' => 'Meteoblue'];
    private const LOCATION_CONTROL = '{45E97A63-F870-408A-B259-2933F7EABF74}';
    private const WEATHER = [
        'Latitude' => 0.0, 'Longitude' => 0.0, 'Altitude' => 0, 'Capacity' => 10.0,
        'Tilt' => 30.0, 'Facing' => 0.0, 'Efficiency' => 0.9, 'Tracker' => 0,
    ];

    public static function rows(string $json): array
    {
        $rows = json_decode($json, true);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    public static function symconLocation(bool $includeInstance = false): ?array
    {
        foreach (IPS_GetInstanceListByModuleID(self::LOCATION_CONTROL) as $instance) {
            try {
                $value = IPS_GetProperty($instance, 'Location');
                $location = is_string($value) ? json_decode($value, true) : null;
                $latitude = $location['latitude'] ?? null;
                $longitude = $location['longitude'] ?? null;
                if (is_numeric($latitude) && is_numeric($longitude) && self::validLocation((float) $latitude, (float) $longitude)) {
                    return ['latitude' => (float) $latitude, 'longitude' => (float) $longitude]
                        + ($includeInstance ? ['instance' => $instance] : []);
                }
            } catch (\Throwable) {
                // A missing or unreadable core instance is shown as a missing forecast input.
            }
        }
        return null;
    }

    public static function locationSource(array $row): string
    {
        if (isset($row['LocationSource'])) {
            return $row['LocationSource'] === 'manual' ? 'manual' : 'symcon';
        }
        return (float) ($row['Latitude'] ?? 0) !== 0.0 || (float) ($row['Longitude'] ?? 0) !== 0.0 ? 'manual' : 'symcon';
    }

    public static function fromRow(array $row, DateTimeZone $zone, ?array $location = null): array
    {
        $provider = (string) ($row['Provider'] ?? '');
        $token = trim((string) ($row['Token'] ?? ''));
        $name = trim((string) ($row['Name'] ?? ''));
        $area = trim((string) ($row['Area'] ?? ''));
        $site = trim((string) ($row['Site'] ?? ''));
        $field = trim((string) ($row['Field'] ?? ''));
        $unit = (string) ($row['Unit'] ?? 'auto');
        $weather = array_replace(self::WEATHER, array_intersect_key($row, self::WEATHER));
        $locationSource = self::locationSource($row);
        if ($provider === 'meteoblue' && $locationSource === 'symcon') {
            $weather['Latitude'] = $location['latitude'] ?? 0.0;
            $weather['Longitude'] = $location['longitude'] ?? 0.0;
        }
        // The form uses south as zero. Meteoblue measures clockwise from north.
        $facing = fmod((float) $weather['Facing'] + 180.0, 360.0);
        $parameters = [
            'lat' => (float) $weather['Latitude'], 'lon' => (float) $weather['Longitude'], 'asl' => (int) $weather['Altitude'],
            'kwp' => (float) $weather['Capacity'], 'slope' => (float) $weather['Tilt'], 'facing' => $facing,
            'power_efficiency' => (float) $weather['Efficiency'], 'tracker' => (int) $weather['Tracker'],
        ];
        if ($provider === 'meteoblue' && $locationSource === 'symcon' && $parameters['asl'] === 0) {
            unset($parameters['asl']);
        }
        $input = $provider === 'meteoblue' ? [$parameters, $field, $unit, $zone->getName()] : $site;
        $identity = $parameters;
        if ($locationSource === 'symcon') {
            unset($identity['lat'], $identity['lon']);
        }
        $from = self::clockMinute($row['FetchFrom'] ?? '00:00');
        $until = self::clockMinute($row['FetchUntil'] ?? '00:00');
        return [
            'provider' => $provider, 'label' => $name !== '' ? $name : (self::PROVIDERS[$provider] ?? 'Solarprognose'),
            'area' => strcasecmp($area, 'Gesamtanlage') === 0 ? '' : $area,
            'hourly' => $provider === 'meteoblue' && ($row['MeteoblueResolution'] ?? 'day') === 'hour',
            'token' => $token, 'site' => $site, 'field' => $field, 'unit' => $unit, 'parameters' => $parameters,
            'weight' => (float) ($row['Weight'] ?? 100), 'limit' => max(1, min(1440, (int) ($row['Limit'] ?? 4))),
            'key' => hash('sha256', serialize([$provider, $token, $input])),
            'identity' => hash('sha256', serialize([$provider, $provider === 'meteoblue' ? [$identity, $field, $unit] : $site])),
            'enabled' => (bool) ($row['Enabled'] ?? false),
            'chart' => (bool) ($row['ShowInForecastChart'] ?? true),
            'account' => $provider . ':' . hash('sha256', $token),
            'input' => $input,
            'locationSource' => $locationSource,
            'daylight' => (bool) ($row['FetchDaylight'] ?? false),
            'schedule' => $from !== null && $until !== null ? ['from' => $from, 'until' => $until] : null,
            'interval' => max(0, min(1440, (int) ($row['FetchInterval'] ?? 0))),
        ];
    }

    private static function clockMinute(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', trim($value), $parts)) {
            return null;
        }
        return (int) $parts[1] * 60 + (int) $parts[2];
    }

    public static function inWindow(array $schedule, \DateTimeImmutable $at): bool
    {
        ['from' => $from, 'until' => $until] = $schedule;
        $minute = (int) $at->format('G') * 60 + (int) $at->format('i');
        if ($from === $until) {
            return true;
        }
        return $from < $until ? $minute >= $from && $minute < $until : $minute >= $from || $minute < $until;
    }

    public static function intervalSeconds(array $source, ?array $daylight = null): int
    {
        if ($source['interval'] > 0) {
            return $source['interval'] * 60;
        }
        if ($daylight !== null) {
            return max(60, (int) ceil(($daylight['end'] - $daylight['start']) / $source['limit']));
        }
        ['from' => $from, 'until' => $until] = $source['schedule'];
        $minutes = ($until - $from + 1440) % 1440 ?: 1440;
        return max(60, (int) ceil($minutes * 60 / $source['limit']));
    }

    public static function daylightWindow(DateTimeImmutable $day, ?array $location): ?array
    {
        if ($location === null) {
            return null;
        }
        $day = $day->setTime(0, 0);
        $start = $day->getTimestamp();
        $end = $day->modify('+1 day')->getTimestamp();
        $times = date_sun_info($day->setTime(12, 0)->getTimestamp(), $location['latitude'], $location['longitude']);
        $window = [];
        foreach (['start' => 'Sunrise', 'end' => 'Sunset'] as $edge => $ident) {
            $instance = $location['instance'] ?? 0;
            $variable = $instance > 0 ? (int) @IPS_GetObjectIDByIdent($ident, $instance) : 0;
            $time = $variable > 0 && IPS_VariableExists($variable) ? GetValue($variable) : null;
            if (!is_int($time) || $time < $start || $time >= $end) {
                // The Location Control variables advance separately to the next day as each event passes.
                $time = $times[strtolower($ident)];
            }
            if ($time === false) {
                return null;
            }
            $window[$edge] = $time === true ? ($edge === 'start' ? $start : $end) : $time;
        }
        return $window['start'] < $window['end'] ? $window : null;
    }

    public static function credentialIssue(array $source): string
    {
        if (!isset(self::PROVIDERS[$source['provider']])) {
            return 'Einen Prognoseanbieter auswählen.';
        }
        if ($source['token'] === '' || preg_match('/[\r\n]/', $source['token'])) {
            return 'Einen gültigen API-Schlüssel eintragen.';
        }
        if ($source['provider'] === 'solcast' && !preg_match('/^[a-zA-Z0-9-]+$/D', $source['site'])) {
            return 'Die Solcast Rooftop Resource ID eintragen.';
        }
        $latitude = $source['parameters']['lat'];
        $longitude = $source['parameters']['lon'];
        if ($source['provider'] === 'meteoblue' && !self::validLocation($latitude, $longitude)) {
            return $source['locationSource'] === 'symcon'
                ? 'In Symcon unter Kern-Instanzen → Standort gültige Koordinaten hinterlegen oder Manuell wählen.'
                : 'Den manuellen Standort der PV-Anlage für Meteoblue prüfen.';
        }
        return '';
    }

    private static function validLocation(float $latitude, float $longitude): bool
    {
        return ($latitude !== 0.0 || $longitude !== 0.0) && is_finite($latitude) && is_finite($longitude)
            && abs($latitude) <= 90 && abs($longitude) <= 180;
    }

    public static function signature(array $rows, DateTimeZone $zone, ?array $location = null): array
    {
        $signature = [];
        foreach ($rows as $row) {
            $source = self::fromRow($row, $zone, $location);
            if (($row['Enabled'] ?? false) && $source['weight'] > 0 && is_finite($source['weight'])) {
                $entry = [$source['provider'], $source['weight'], $source['input']];
                $signature[] = $source['area'] === '' ? $entry : [...$entry, $source['area']];
            }
        }
        return $signature;
    }

    public static function migrate(array &$config, array &$state, DateTimeZone $zone): void
    {
        if (isset($config['SolarForecasts'])) {
            $rows = self::rows($config['SolarForecasts']);
            $saved = $rows;
            foreach ($rows as &$row) {
                if (($row['Provider'] ?? '') === 'meteoblue' && !isset($row['LocationSource'])) {
                    $row['LocationSource'] = self::locationSource($row);
                }
            }
            unset($row);
            if ($rows !== $saved) {
                $config['SolarForecasts'] = json_encode($rows, JSON_THROW_ON_ERROR);
            }
        }
        if (!isset($config['ForecastSource']) && !isset($config['ForecastProviders'])) {
            return;
        }
        $mode = $config['ForecastSource'] ?? 'none';
        $weighted = self::rows($config['ForecastProviders'] ?? '[{"Provider":"solcast","Enabled":true,"Weight":50},{"Provider":"meteoblue","Enabled":true,"Weight":50}]');
        $weights = [];
        foreach ($weighted as $row) {
            $provider = $row['Provider'] ?? '';
            $weight = (float) ($row['Weight'] ?? 0);
            if (($row['Enabled'] ?? false) && isset(self::PROVIDERS[$provider]) && $weight > 0 && is_finite($weight)) {
                $weights[$provider] = $weight;
            }
        }
        $weather = self::WEATHER;
        foreach ($weather as $name => &$default) {
            $default = is_int($default) ? (int) ($config[$name] ?? $default) : (float) ($config[$name] ?? $default);
        }
        unset($default);
        $site = (string) ($config['SolcastSite'] ?? '');
        $field = (string) ($config['MeteoblueField'] ?? '');
        $unit = (string) ($config['MeteoblueUnit'] ?? 'auto');
        if (!isset($config['SolarForecasts'])) {
            $rows = [];
            foreach (array_unique([...array_keys($weights), ...array_keys(self::PROVIDERS)]) as $provider) {
                $daily = $provider === 'meteoblue';
                $token = (string) ($config[$daily ? 'MeteoblueToken' : 'SolcastToken'] ?? '');
                $enabled = $mode === $provider || ($mode === 'weighted' && isset($weights[$provider]));
                $limit = (int) ($config[$daily ? 'MeteoblueLimit' : 'SolcastLimit'] ?? 4);
                $hasSettings = $daily ? $weather !== self::WEATHER || $field !== '' || $unit !== 'auto' : $site !== '';
                if (!$enabled && $token === '' && !$hasSettings && $limit === 4) {
                    continue;
                }
                $row = [
                    'Provider' => $provider, 'Enabled' => $enabled, 'Weight' => $mode === 'weighted' ? ($weights[$provider] ?? 100.0) : 100,
                    'Token' => $token, 'Limit' => $limit,
                ] + ($daily ? ['Field' => $field, 'Unit' => $unit, 'LocationSource' => self::locationSource($weather)] + $weather : ['Site' => $site]);
                $rows[] = $row;
                $source = self::fromRow($row, $zone);
                if (isset($state['quota'][$provider])) {
                    $state['quota'][$source['account']] = $state['quota'][$provider];
                }
            }
            $config['SolarForecasts'] = json_encode($rows, JSON_THROW_ON_ERROR);
            foreach ([$state['forecast'] ?? [], ...array_values($state['forecastByProvider'] ?? [])] as $cache) {
                if (isset($cache['key'])) {
                    $state['forecastSources'][$cache['key']] = $cache;
                }
            }
            $usedMeteoblue = $mode === 'meteoblue' || ($mode === 'weighted' && isset($weights['meteoblue']));
            if ($mode !== 'none' && !$usedMeteoblue) {
                $state['legacyForecastCalibration'] = [
                    'signature' => json_encode(self::signature($rows, $zone), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                    'fields' => json_encode([$mode, $weights, $site, $field, $unit, $weather['Latitude'], $weather['Longitude'],
                        $weather['Capacity'], $weather['Altitude'], $weather['Tilt'], $weather['Facing'], $weather['Efficiency'], $weather['Tracker']],
                        JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                ];
            }
        }
        unset($state['forecast'], $state['forecastByProvider'], $state['quota']['solcast'], $state['quota']['meteoblue']);
        foreach (['ForecastSource', 'ForecastProviders', 'SolcastToken', 'SolcastSite', 'SolcastLimit', 'MeteoblueToken',
            'MeteoblueLimit', 'MeteoblueField', 'MeteoblueUnit', ...array_keys(self::WEATHER)] as $name) {
            unset($config[$name]);
        }
    }
}
