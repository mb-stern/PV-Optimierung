<?php

declare(strict_types=1);

namespace PVOptimization;

use DateTimeZone;

final class ForecastSources
{
    public const PROVIDERS = ['solcast' => 'Solcast', 'meteoblue' => 'Meteoblue'];
    private const WEATHER = [
        'Latitude' => 0.0, 'Longitude' => 0.0, 'Altitude' => 0, 'Capacity' => 10.0,
        'Tilt' => 30.0, 'Facing' => 0.0, 'Efficiency' => 0.9, 'Tracker' => 0,
    ];

    public static function rows(string $json): array
    {
        $rows = json_decode($json, true);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    public static function fromRow(array $row, DateTimeZone $zone): array
    {
        $provider = (string) ($row['Provider'] ?? '');
        $token = trim((string) ($row['Token'] ?? ''));
        $name = trim((string) ($row['Name'] ?? ''));
        $site = trim((string) ($row['Site'] ?? ''));
        $field = trim((string) ($row['Field'] ?? ''));
        $unit = (string) ($row['Unit'] ?? 'auto');
        $weather = array_replace(self::WEATHER, array_intersect_key($row, self::WEATHER));
        $parameters = [
            'lat' => (float) $weather['Latitude'], 'lon' => (float) $weather['Longitude'], 'asl' => (int) $weather['Altitude'],
            'kwp' => (float) $weather['Capacity'], 'slope' => (float) $weather['Tilt'], 'facing' => (float) $weather['Facing'],
            'power_efficiency' => (float) $weather['Efficiency'], 'tracker' => (int) $weather['Tracker'],
        ];
        $input = $provider === 'meteoblue' ? [$parameters, $field, $unit, $zone->getName()] : $site;
        return [
            'provider' => $provider, 'label' => $name !== '' ? $name : (self::PROVIDERS[$provider] ?? 'Solarprognose'),
            'token' => $token, 'site' => $site, 'field' => $field, 'unit' => $unit, 'parameters' => $parameters,
            'weight' => (float) ($row['Weight'] ?? 100), 'limit' => max(1, min(1440, (int) ($row['Limit'] ?? 4))),
            'key' => hash('sha256', serialize([$provider, $token, $input])),
            'account' => $provider . ':' . hash('sha256', $token),
            'input' => $input,
        ];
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
        if ($source['provider'] === 'meteoblue' && (($latitude === 0.0 && $longitude === 0.0)
            || !is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180)) {
            return 'Den Standort der PV-Anlage für Meteoblue prüfen.';
        }
        return '';
    }

    public static function signature(array $rows, DateTimeZone $zone): array
    {
        $signature = [];
        foreach ($rows as $row) {
            $source = self::fromRow($row, $zone);
            if (($row['Enabled'] ?? false) && $source['weight'] > 0 && is_finite($source['weight'])) {
                $signature[] = [$source['provider'], $source['weight'], $source['input']];
            }
        }
        return $signature;
    }

    public static function migrate(array &$config, array &$state, DateTimeZone $zone): void
    {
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
                ] + ($daily ? ['Field' => $field, 'Unit' => $unit] + $weather : ['Site' => $site]);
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
            if ($mode !== 'none') {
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
