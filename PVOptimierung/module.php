<?php

declare(strict_types=1);

require_once __DIR__ . '/Providers.php';
require_once __DIR__ . '/PlantBindings.php';

use PVOptimization\PlantBindings;
use PVOptimization\Providers;

class PVOptimierung extends IPSModule
{
    private const ENERGY_MANAGER = '{2E863560-5434-7166-C3F6-111D5D471A43}';
    private const PRICE_RULE_FIELDS = ['MinimumPrice', 'UseForecast', 'MinimumForecast', 'OnMissingData'];
    private const STORAGE_RULE_FIELDS = ['BatteryLevelVariable', 'BatteryFullLevel'];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('PriceSource', 'entsoe');
        $this->RegisterPropertyString('EntsoeToken', '');
        $this->RegisterPropertyString('MarketArea', '10YCH-SWISSGRIDZ');
        $this->RegisterPropertyString('TimeZone', 'Europe/Zurich');
        $this->RegisterPropertyString('Currency', 'EUR');
        $this->RegisterPropertyFloat('ExchangeRate', 0);
        $this->RegisterPropertyFloat('PriceFactor', 100);
        $this->RegisterPropertyFloat('PriceFee', 0);

        $this->RegisterPropertyString('ForecastSource', 'none');
        $this->RegisterPropertyString('MeteoblueToken', '');
        $this->RegisterPropertyInteger('MeteoblueLimit', 4);
        $this->RegisterPropertyFloat('Latitude', 0);
        $this->RegisterPropertyFloat('Longitude', 0);
        $this->RegisterPropertyInteger('Altitude', 0);
        $this->RegisterPropertyFloat('Capacity', 10);
        $this->RegisterPropertyFloat('Tilt', 30);
        $this->RegisterPropertyFloat('Facing', 0);
        $this->RegisterPropertyFloat('Efficiency', 0.9);
        $this->RegisterPropertyInteger('Tracker', 0);
        $this->RegisterPropertyString('MeteoblueField', '');
        $this->RegisterPropertyString('MeteoblueUnit', 'auto');
        $this->RegisterPropertyString('SolcastToken', '');
        $this->RegisterPropertyString('SolcastSite', '');
        $this->RegisterPropertyInteger('SolcastLimit', 4);

        $this->RegisterPropertyString('Plants', '[]');
        $this->RegisterPropertyInteger('PowerVariable', 0);
        $this->RegisterPropertyString('PowerUnit', 'w');
        $this->RegisterPropertyString('CurtailmentMode', 'price');
        $this->RegisterPropertyInteger('BatteryLevelVariable', 0);
        $this->RegisterPropertyFloat('BatteryFullLevel', 100);
        $this->RegisterPropertyFloat('MinimumPrice', 0);
        $this->RegisterPropertyBoolean('UseForecast', false);
        $this->RegisterPropertyFloat('MinimumForecast', 0);
        $this->RegisterPropertyBoolean('AutomaticControl', false);
        $this->RegisterPropertyInteger('ControlVariable', 0);
        $this->RegisterPropertyString('OnMissingData', 'hold');
        $this->RegisterPropertyBoolean('PurchasePriceEnabled', false);
        $this->RegisterPropertyFloat('PurchasePriceAdder', 0);
        $this->RegisterPropertyInteger('BatteryActionVariable', 0);
        $this->RegisterPropertyInteger('BatteryMaximumPriceVariable', 0);

        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('Tile', '{}');
        $this->RegisterAttributeInteger('AutomaticControlState', -1);
        $this->RegisterVariableFloat('MarketPrice', 'Börsenpreis (EUR/MWh)', '', 10);
        $this->RegisterVariableFloat('Compensation', 'Vergütung pro kWh', '', 20);
        $this->RegisterVariableString('CurrencyCode', 'Vergütungswährung', '', 30);
        $this->RegisterVariableBoolean('PriceAvailable', 'Aktuelle Vergütung verfügbar', '', 40);
        $this->RegisterVariableFloat('CurrentPower', 'PV-Leistung (kW)', '', 50);
        $this->RegisterVariableFloat('TomorrowForecast', 'Solarprognose morgen (kWh)', '', 60);
        $this->RegisterVariableBoolean('ForecastAvailable', 'Solarprognose für morgen verfügbar', '', 70);
        $this->RegisterVariableBoolean('FeedInRecommended', 'Einspeiseempfehlung', '', 80);
        $this->RegisterVariableBoolean('RecommendationValid', 'Einspeiseempfehlung verfügbar', '', 90);
        $this->RegisterVariableString('ControlStatus', 'Regelungsstatus', '', 100);
        $this->RegisterVariableString('PurchaseMarketData', 'Bezugspreise für Energie Manager', '', 110);
        $this->RegisterTimer('Update', 0, 'PVOPT_Update($_IPS["TARGET"]);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('Update', 15000);
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $source = $this->ReadPropertyString('ForecastSource');
        $storageRule = $this->usesStorageRule();
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'MeteoblueSettings') {
                $element['visible'] = $source === 'meteoblue';
            } elseif (($element['name'] ?? '') === 'SolcastSettings') {
                $element['visible'] = $source === 'solcast';
            } elseif (($element['name'] ?? '') === 'ControlSettings') {
                foreach ($element['items'] as &$item) {
                    if (in_array($item['name'] ?? '', self::PRICE_RULE_FIELDS, true)) {
                        $item['visible'] = !$storageRule;
                    } elseif (in_array($item['name'] ?? '', self::STORAGE_RULE_FIELDS, true)) {
                        $item['visible'] = $storageRule;
                    }
                }
                unset($item);
            }
        }
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'AutomaticControlToggle') {
                $action['value'] = $this->automaticControlEnabled();
            } elseif (($action['name'] ?? '') === 'TestBatteryNotFull') {
                $action['visible'] = $storageRule;
            }
        }
        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    public function UpdateForecastFields(string $source): void
    {
        $this->UpdateFormField('MeteoblueSettings', 'visible', $source === 'meteoblue');
        $this->UpdateFormField('SolcastSettings', 'visible', $source === 'solcast');
    }

    public function UpdateCurtailmentFields(string $mode): void
    {
        $storageRule = $mode === 'negative_full';
        foreach (self::PRICE_RULE_FIELDS as $field) {
            $this->UpdateFormField($field, 'visible', !$storageRule);
        }
        foreach (self::STORAGE_RULE_FIELDS as $field) {
            $this->UpdateFormField($field, 'visible', $storageRule);
        }
        $this->UpdateFormField('TestBatteryNotFull', 'visible', $storageRule);
    }

    public function GetVisualizationTile(): string
    {
        $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
        $tile['automaticControl'] = $this->automaticControlEnabled();
        $tile['batteryControl'] = $this->batteryControlValue();
        $payload = json_encode($tile, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        return str_replace('__PV_INITIAL_DATA__', $payload, file_get_contents(__DIR__ . '/module.html'));
    }

    public function RequestAction($Ident, $Value)
    {
        if (!is_bool($Value)) {
            throw new InvalidArgumentException('Ungültige Aktion für die PV-Optimierung.');
        }
        match ($Ident) {
            'SetAutomaticControl' => $this->SetAutomaticControl($Value),
            'SetBatteryControl' => $this->SetBatteryControl($Value),
            default => throw new InvalidArgumentException('Ungültige Aktion für die PV-Optimierung.'),
        };
    }

    public function SetAutomaticControl(bool $enabled): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Die PV-Optimierung aktualisiert ihre Daten. Bitte erneut versuchen.');
        }
        try {
            $this->WriteAttributeInteger('AutomaticControlState', $enabled ? 1 : 0);
            $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
            $tile['automaticControl'] = $enabled;
            $this->updateTile($tile);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function SetBatteryControl(bool $enabled): void
    {
        $target = $this->batteryControlTarget();
        if ($target === null) {
            throw new RuntimeException('Eine eigene Aktionsvariable für günstiges Laden im Energie Manager auswählen.');
        }
        if (GetValue($target) !== $enabled && !RequestAction($target, $enabled)) {
            throw new RuntimeException('Der Energie Manager hat die Schaltaktion abgelehnt.');
        }
        $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
        $tile['batteryControl'] = GetValue($target);
        $this->updateTile($tile);
    }

    public function Refresh(): void
    {
        $this->runUpdate(true);
    }

    public function Update(): void
    {
        $this->runUpdate(false);
    }

    public function FindSupportedPlants(): string
    {
        $instances = PlantBindings::discover();
        return $instances === [] ? 'Keine GoodWe- oder Hoymiles-OpenDTU-Instanz gefunden.' : implode("\n", $instances);
    }

    public function TestControl(string $scenario): string
    {
        $storageRule = $this->usesStorageRule();
        $minPrice = $storageRule ? 0.0 : $this->ReadPropertyFloat('MinimumPrice');
        $price = match ($scenario) {
            'normal' => $minPrice,
            'restricted', 'not_full' => $minPrice - 0.01,
            'missing' => null,
            default => throw new InvalidArgumentException('Unbekanntes Testszenario.'),
        };
        $forecast = $this->ReadPropertyFloat('MinimumForecast');
        $fullLevel = $this->batteryFullLevel();
        $level = match ($scenario) {
            'not_full' => max(0, $fullLevel - 1),
            'missing' => null,
            default => $fullLevel,
        };
        $decision = $this->recommendation($price, $forecast, $level);
        $plants = PlantBindings::resolve($this->ReadPropertyString('Plants'), $this->InstanceID);
        $state = [];
        [$status, $details] = $this->control($state, $plants, $decision, time(), true);
        $lines = ['Simulation mit gespeicherten Einstellungen · ' . $status];
        if ($storageRule && $price !== null) {
            $lines[] = sprintf(
                'Vergütung %.2f %s/kWh · Speicher %.1f %% · Vollgrenze %.1f %%',
                $price,
                $this->ReadPropertyString('Currency'),
                $level,
                $fullLevel
            );
        }
        foreach ($plants as $index => $plant) {
            $lines[] = $plant['name'] . ' · ' . $details[$index];
        }
        return implode("\n", $lines);
    }

    public function TestBatteryControl(string $scenario): string
    {
        $maxPrice = $this->batteryMaximumPrice();
        if ($maxPrice === null) {
            return 'Simulation · Maximalpreis-Variable aus dem Energie Manager auswählen.';
        }
        $price = match ($scenario) {
            'cheap' => $maxPrice - 1,
            'expensive' => $maxPrice + 1,
            'missing' => null,
            default => throw new InvalidArgumentException('Unbekanntes Testszenario.'),
        };
        if ($price === null) {
            return 'Simulation · Bezugspreis fehlt. Für dieses Intervall gibt es keine Preisfreigabe.';
        }
        $result = $price <= $maxPrice ? 'Preisbedingung erfüllt' : 'Bezugspreis überschreitet das Limit';
        $currency = $this->ReadPropertyString('Currency');
        return sprintf('Simulation · %s · Bezug %.4f / Maximalpreis %.4f %s/kWh.', $result, $price / 100, $maxPrice / 100, $currency);
    }

    private function runUpdate(bool $manual): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return;
        }
        try {
            $stored = $this->ReadAttributeString('State');
            $state = json_decode($stored, true) ?? [];
            $zoneName = trim($this->ReadPropertyString('TimeZone'));
            try {
                $zone = new DateTimeZone($zoneName);
                $today = (new DateTimeImmutable('now', $zone))->setTime(0, 0);
                $this->updateMarket($state, $today, $manual);
                $this->updateForecast($state, $today, $manual);
            } catch (Exception $error) {
                $zone = new DateTimeZone('UTC');
                $today = (new DateTimeImmutable('now', $zone))->setTime(0, 0);
                $state['market'] = ['error' => 'Ungültige Zeitzone.'];
                $state['forecast'] = ['error' => 'Ungültige Zeitzone.'];
            }
            $this->publish($state, $today);
            $updated = json_encode($state, JSON_THROW_ON_ERROR);
            if ($updated !== $stored) {
                $this->WriteAttributeString('State', $updated);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function updateMarket(array &$state, DateTimeImmutable $today, bool $manual): void
    {
        $source = $this->ReadPropertyString('PriceSource');
        $token = trim($this->ReadPropertyString('EntsoeToken'));
        $area = strtoupper(trim($this->ReadPropertyString('MarketArea')));
        $key = hash('sha256', serialize([$source, $token, $area, $today->getTimezone()->getName()]));
        if (($state['market']['key'] ?? null) !== $key) {
            $state['market'] = ['key' => $key];
        }
        $cache = &$state['market'];
        if ($source !== 'entsoe' || $token === '' || !preg_match('/^[A-Z0-9-]{16}$/D', $area)) {
            $cache['error'] = 'ENTSO-E: Token und Gebotszone prüfen.';
            return;
        }
        $now = time();
        $delay = $manual ? 60 : 1800;
        if ($now - ($cache['attempt'] ?? 0) < $delay) {
            return;
        }
        $cache['attempt'] = $now;
        try {
            $incoming = Providers::prices(Providers::get(Providers::entsoeUrl($token, $area, $today)));
            $cache['rows'] = $this->mergePrices($cache['rows'] ?? [], $incoming, $today->getTimestamp() - 86400);
            $cache['error'] = '';
        } catch (RuntimeException $error) {
            $cache['error'] = 'ENTSO-E: ' . $error->getMessage();
        }
    }

    private function mergePrices(array $previous, array $incoming, int $cutoff): array
    {
        $rows = [];
        $first = $incoming[0]['start'];
        $last = max(array_column($incoming, 'end'));
        foreach ($previous as $row) {
            if ($row['end'] > $cutoff && ($row['end'] <= $first || $row['start'] >= $last)) {
                $rows[$row['start']] = $row;
            }
        }
        foreach ($incoming as $row) {
            $rows[$row['start']] = $row;
        }
        ksort($rows);
        return array_values($rows);
    }

    private function updateForecast(array &$state, DateTimeImmutable $today, bool $manual): void
    {
        $source = $this->ReadPropertyString('ForecastSource');
        if ($source === 'none') {
            $state['forecast'] = [];
            return;
        }
        $daily = $source === 'meteoblue';
        $token = trim($this->ReadPropertyString($daily ? 'MeteoblueToken' : 'SolcastToken'));
        $site = trim($this->ReadPropertyString('SolcastSite'));
        $limit = max(1, min(1440, $this->ReadPropertyInteger($daily ? 'MeteoblueLimit' : 'SolcastLimit')));
        $parameters = [
            'lat' => $this->ReadPropertyFloat('Latitude'),
            'lon' => $this->ReadPropertyFloat('Longitude'),
            'asl' => $this->ReadPropertyInteger('Altitude'),
            'kwp' => $this->ReadPropertyFloat('Capacity'),
            'slope' => $this->ReadPropertyFloat('Tilt'),
            'facing' => $this->ReadPropertyFloat('Facing'),
            'power_efficiency' => $this->ReadPropertyFloat('Efficiency'),
            'tracker' => $this->ReadPropertyInteger('Tracker'),
        ];
        $field = trim($this->ReadPropertyString('MeteoblueField'));
        $unit = $this->ReadPropertyString('MeteoblueUnit');
        $key = hash('sha256', serialize([$source, $token, $daily ? [$parameters, $field, $unit, $today->getTimezone()->getName()] : $site]));
        if (($state['forecast']['key'] ?? null) !== $key) {
            $state['forecast'] = ['key' => $key];
        }
        $cache = &$state['forecast'];
        if (!in_array($source, ['meteoblue', 'solcast'], true) || $token === '' || (!$daily && !preg_match('/^[a-zA-Z0-9-]+$/D', $site))) {
            $cache['error'] = 'Prognosequelle, API-Schlüssel und ggf. Solcast Resource ID prüfen.';
            return;
        }
        if ($daily && $parameters['lat'] === 0.0 && $parameters['lon'] === 0.0) {
            $cache['error'] = 'Meteoblue: Standort der PV-Anlage eintragen.';
            return;
        }
        $now = time();
        $day = gmdate('Y-m-d', $now);
        $usage = &$state['quota'][$source];
        if (($usage['day'] ?? null) !== $day) {
            $usage = ['day' => $day, 'count' => 0, 'attempt' => $usage['attempt'] ?? 0];
        }
        $delay = $manual ? 60 : (int) ceil(86400 / $limit);
        if ($usage['count'] >= $limit || $now - $usage['attempt'] < $delay) {
            return;
        }
        $usage['count']++;
        $usage['attempt'] = $now;
        // Reserve the call before I/O so an interrupted request still counts.
        $this->WriteAttributeString('State', json_encode($state, JSON_THROW_ON_ERROR));
        try {
            if ($daily) {
                $url = 'https://my.meteoblue.com/packages/pvpro-day?' . http_build_query($parameters + ['apikey' => $token], '', '&', PHP_QUERY_RFC3986);
                $cache['rows'] = Providers::meteoblue(Providers::get($url), $today->getTimezone(), $field, $unit);
            } else {
                $url = 'https://api.solcast.com.au/rooftop_sites/' . rawurlencode($site) . '/forecasts?format=json';
                $cache['rows'] = Providers::solcast(Providers::get($url, ['Authorization: Bearer ' . $token]));
            }
            $cache['updated'] = $now;
            $cache['error'] = '';
        } catch (RuntimeException $error) {
            $cache['error'] = ucfirst($source) . ': ' . $error->getMessage();
        }
    }

    private function publish(array &$state, DateTimeImmutable $today): void
    {
        $now = time();
        $currency = $this->ReadPropertyString('Currency');
        $rate = $currency === 'EUR' ? 1.0 : $this->ReadPropertyFloat('ExchangeRate');
        $price = null;
        $compensation = null;
        $purchasePrice = null;
        $purchasePrices = [];
        $graphPrices = [];
        $purchaseEnabled = $this->ReadPropertyBoolean('PurchasePriceEnabled');
        $purchaseAdder = $this->ReadPropertyFloat('PurchasePriceAdder');
        foreach ($state['market']['rows'] ?? [] as $row) {
            $converted = $rate > 0
                ? $row['value'] / 1000 * $rate * $this->ReadPropertyFloat('PriceFactor') / 100 - $this->ReadPropertyFloat('PriceFee')
                : null;
            $purchase = $purchaseEnabled && $rate > 0 && is_finite($rate) && is_finite($purchaseAdder)
                ? $row['value'] / 1000 * $rate + $purchaseAdder : null;
            if ($row['start'] <= $now && $now < $row['end']) {
                $price = $row['value'];
                $compensation = $converted;
                $purchasePrice = $purchase;
            }
            if ($purchase !== null && $row['end'] > $now) {
                $purchasePrices[] = ['start' => $row['start'], 'end' => $row['end'], 'price' => round($purchase * 100, 4)];
            }
            if ($converted !== null && $row['end'] > $now - 7200 && $row['start'] < $now + 30 * 3600) {
                $graphPrices[] = ['start' => $row['start'], 'end' => $row['end'], 'value' => $converted];
            }
        }

        $source = $this->ReadPropertyString('ForecastSource');
        $daily = $source === 'meteoblue';
        $forecast = $state['forecast'] ?? [];
        $forecastRows = $now - ($forecast['updated'] ?? 0) <= 36 * 3600 ? $forecast['rows'] ?? [] : [];
        $tomorrow = Providers::dayEnergy($forecastRows, $today->modify('+1 day'), $daily);
        $plants = PlantBindings::resolve($this->ReadPropertyString('Plants'), $this->InstanceID);
        $power = $this->measure($state, $plants, $now);
        $storageRule = $this->usesStorageRule();
        $batteryLevel = $storageRule ? $this->batteryLevel() : null;
        $decision = $this->recommendation($compensation, $tomorrow, $batteryLevel);
        [$status, $plantStatuses] = $this->control($state, $plants, $decision, $now);
        $batteryTarget = $this->batteryControlTarget($plants);
        $plantReadings = [];
        foreach ($plants as $index => $plant) {
            $plantReadings[] = [
                'name' => $plant['name'],
                'power' => $plant['reading'],
                'samples' => array_values($state['plantSamples'][$plant['measurementKey']] ?? []),
                'mode' => $plant['mode'],
                'status' => $plantStatuses[$index] ?? ($plant['mode'] === 'monitor' ? 'Nur Anzeige' : 'Automatik aus'),
            ];
        }

        $this->SetValue('MarketPrice', $price ?? 0.0);
        $this->SetValue('Compensation', $compensation ?? 0.0);
        $this->SetValue('CurrencyCode', $currency);
        $this->SetValue('PriceAvailable', $compensation !== null);
        $this->SetValue('CurrentPower', $power ?? 0.0);
        $this->SetValue('TomorrowForecast', $tomorrow ?? 0.0);
        $this->SetValue('ForecastAvailable', $tomorrow !== null);
        $this->SetValue('FeedInRecommended', $decision ?? false);
        $this->SetValue('RecommendationValid', $decision !== null);
        $details = array_map(static fn(array $plant): string => $plant['name'] . ' · ' . $plant['status'], $plantReadings);
        $this->SetValue('ControlStatus', implode("\n", [$status, ...$details]));
        $marketData = json_encode($purchasePrices, JSON_THROW_ON_ERROR);
        if ($marketData !== $this->GetValue('PurchaseMarketData')) {
            $this->SetValue('PurchaseMarketData', $marketData);
        }

        $quota = $state['quota'][$source] ?? [];
        $this->updateTile([
            'now' => $now,
            'zone' => $today->getTimezone()->getName(),
            'currency' => $currency,
            'market' => $price,
            'compensation' => $compensation,
            'power' => $power,
            'plants' => $plantReadings,
            'tomorrow' => $tomorrow,
            'status' => $status,
            'storageRule' => $storageRule ? ['level' => $batteryLevel, 'fullLevel' => $this->batteryFullLevel()] : null,
            'automaticControl' => $this->automaticControlEnabled(),
            'batteryControl' => $batteryTarget === null ? null : GetValue($batteryTarget),
            'showBattery' => $purchaseEnabled || $this->ReadPropertyInteger('BatteryActionVariable') > 0,
            'purchasePrice' => $purchasePrice,
            'batteryMaximumPrice' => $this->batteryMaximumPrice(),
            'source' => $source,
            'actual' => array_values($state['samples'] ?? []),
            'forecast' => $forecastRows,
            'prices' => $graphPrices,
            'marketError' => $rate > 0 ? ($state['market']['error'] ?? '') : 'Wechselkurs in der Konfiguration fehlt.',
            'forecastError' => $forecast['error'] ?? '',
            'quota' => $source === 'none' ? null : [
                'used' => $quota['day'] === gmdate('Y-m-d', $now) ? $quota['count'] : 0,
                'limit' => $this->ReadPropertyInteger($daily ? 'MeteoblueLimit' : 'SolcastLimit'),
            ],
        ]);
    }

    private function updateTile(array $tile): void
    {
        $data = json_encode($tile, JSON_THROW_ON_ERROR);
        if ($data !== $this->ReadAttributeString('Tile')) {
            $this->WriteAttributeString('Tile', $data);
            $this->UpdateVisualizationValue($data);
        }
    }

    private function updateLock(): string
    {
        return 'PVOptimierung.' . $this->InstanceID;
    }

    private function automaticControlEnabled(): bool
    {
        $state = $this->ReadAttributeInteger('AutomaticControlState');
        return $state === -1 ? $this->ReadPropertyBoolean('AutomaticControl') : $state === 1;
    }

    private function batteryControlValue(): ?bool
    {
        $target = $this->batteryControlTarget();
        return $target === null ? null : GetValue($target);
    }

    private function batteryControlTarget(?array $plants = null): ?int
    {
        $id = $this->ReadPropertyInteger('BatteryActionVariable');
        if (!$this->isEnergyManagerVariable($id)) {
            return null;
        }
        $variable = IPS_GetVariable($id);
        if ($variable['VariableType'] !== 0 || ($variable['VariableCustomAction'] ?: $variable['VariableAction']) <= 0) {
            return null;
        }
        $plants ??= PlantBindings::resolve($this->ReadPropertyString('Plants'), $this->InstanceID);
        $pvTargets = $plants === [] ? [$this->ReadPropertyInteger('ControlVariable')] : array_column($plants, 'target');
        return in_array($id, $pvTargets, true) ? null : $id;
    }

    private function batteryMaximumPrice(): ?float
    {
        $id = $this->ReadPropertyInteger('BatteryMaximumPriceVariable');
        if (!$this->isEnergyManagerVariable($id)) {
            return null;
        }
        $value = GetValue($id);
        return (is_int($value) || is_float($value)) && is_finite($value) ? $value : null;
    }

    private function isEnergyManagerVariable(int $id): bool
    {
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return false;
        }
        $parent = IPS_GetParent($id);
        return $parent > 0 && IPS_InstanceExists($parent) && IPS_GetInstance($parent)['ModuleInfo']['ModuleID'] === self::ENERGY_MANAGER;
    }

    private function measure(array &$state, array &$plants, int $now): ?float
    {
        $slot = intdiv($now, 300) * 300;
        if ($plants === []) {
            $id = $this->ReadPropertyInteger('PowerVariable');
            $unit = $this->ReadPropertyString('PowerUnit');
            $key = $id . ':' . $unit;
            $valid = $id > 0 && IPS_VariableExists($id) && IPS_GetParent($id) !== $this->InstanceID;
            $power = $valid ? PlantBindings::power(['power' => $id, 'unit' => $unit]) : null;
            unset($state['plantSamples']);
        } else {
            $readings = [];
            $units = [];
            $complete = true;
            foreach ($plants as &$plant) {
                $id = $plant['power'];
                $unit = $plant['unit'];
                $powerKey = $id . ':' . $unit;
                $plant['measurementKey'] = $powerKey;
                if (!array_key_exists($powerKey, $readings)) {
                    $readings[$powerKey] = PlantBindings::power($plant);
                }
                $plant['reading'] = $readings[$powerKey];
                if ($plant['reading'] === null || (isset($units[$id]) && $units[$id] !== $unit)) {
                    $complete = false;
                }
                $units[$id] = $unit;
            }
            unset($plant);
            $sources = array_keys($readings);
            sort($sources, SORT_STRING);
            $key = implode(',', $sources);
            $power = $complete ? array_sum($readings) : null;
            $samplesBySource = [];
            foreach ($readings as $source => $reading) {
                $samplesBySource[$source] = $this->recordPower(
                    $state['plantSamples'][$source] ?? [],
                    $reading,
                    $slot,
                    $now - 6 * 3600
                );
            }
            $state['plantSamples'] = $samplesBySource;
        }
        if (($state['measurement'] ?? null) !== $key) {
            $state['measurement'] = $key;
            $state['samples'] = [];
        }
        $state['samples'] = $this->recordPower($state['samples'], $power, $slot, $now - 18 * 3600);
        return $power;
    }

    private function recordPower(array $samples, ?float $power, int $slot, int $cutoff): array
    {
        $samples = array_filter($samples, static fn(array $row): bool => $row['time'] > $cutoff);
        if ($power !== null && !isset($samples[$slot])) {
            $samples[$slot] = ['time' => $slot, 'value' => $power];
        }
        return $samples;
    }

    private function usesStorageRule(): bool
    {
        return $this->ReadPropertyString('CurtailmentMode') === 'negative_full';
    }

    private function batteryFullLevel(): float
    {
        return max(1.0, min(100.0, $this->ReadPropertyFloat('BatteryFullLevel')));
    }

    private function batteryLevel(): ?float
    {
        $id = $this->ReadPropertyInteger('BatteryLevelVariable');
        if ($id <= 0 || !IPS_VariableExists($id) || IPS_GetParent($id) === $this->InstanceID) {
            return null;
        }
        $level = GetValue($id);
        return (is_int($level) || is_float($level)) && is_finite($level) && $level >= 0 && $level <= 100 ? (float) $level : null;
    }

    private function recommendation(?float $compensation, ?float $tomorrow, ?float $batteryLevel): ?bool
    {
        if ($this->usesStorageRule()) {
            if (($compensation !== null && $compensation >= 0)
                || ($batteryLevel !== null && $batteryLevel < $this->batteryFullLevel())) {
                return true;
            }
            return $compensation === null || $batteryLevel === null ? null : false;
        }
        $usesForecast = $this->ReadPropertyBoolean('UseForecast');
        if ($compensation === null || ($usesForecast && $tomorrow === null)) {
            return null;
        }
        return $compensation >= $this->ReadPropertyFloat('MinimumPrice')
            && (!$usesForecast || $tomorrow >= $this->ReadPropertyFloat('MinimumForecast'));
    }

    private function control(array &$state, array $plants, ?bool $decision, int $now, bool $simulate = false): array
    {
        $description = match ($decision) {
            true => 'Einspeisung empfohlen',
            false => 'Einspeisung nicht empfohlen',
            null => 'Regeldaten fehlen',
        };
        if (!$simulate && !$this->automaticControlEnabled()) {
            unset($state['control']);
            return [$plants === [] ? $description . ' · Automatik aus' : $description, []];
        }

        $legacy = $plants === [];
        if ($legacy) {
            $plants[] = ['mode' => 'binary', 'target' => $this->ReadPropertyInteger('ControlVariable'), 'guard' => null];
        }
        $previous = $state['control'] ?? [];
        $commands = [];
        $statuses = [];
        $targets = array_count_values(array_column($plants, 'target'));
        $allow = $decision;
        if ($allow === null && !$this->usesStorageRule() && $this->ReadPropertyString('OnMissingData') === 'block') {
            $allow = false;
        }
        foreach ($plants as $index => $plant) {
            $target = $plant['target'];
            if ($plant['mode'] === 'monitor') {
                $statuses[$index] = 'Nur Anzeige';
            } elseif ($target > 0 && $targets[$target] > 1) {
                $statuses[$index] = 'Aktionsvariable mehrfach zugeordnet';
            } else {
                $command = $previous[$target] ?? [];
                $statuses[$index] = $this->controlPlant($plant, $command, $allow, $now, $legacy, $simulate);
                if ($command !== []) {
                    $commands[$target] = $command;
                }
            }
        }
        $state['control'] = $commands;
        if ($legacy) {
            return [$description . ' · ' . $statuses[0], []];
        }
        return [$description, $statuses];
    }

    private function controlPlant(array $plant, array &$command, ?bool $allow, int $now, bool $legacy, bool $simulate): string
    {
        $target = $plant['target'];
        $binary = $plant['mode'] === 'binary';
        $variable = $target > 0 && IPS_VariableExists($target) && IPS_GetParent($target) !== $this->InstanceID
            ? IPS_GetVariable($target) : null;
        $types = $binary ? [0] : [1, 2];
        if ($variable === null || !in_array($variable['VariableType'], $types, true)
            || ($variable['VariableCustomAction'] ?: $variable['VariableAction']) <= 0) {
            $command = [];
            return $binary ? 'Boolean-Aktionsvariable fehlt oder ist ungültig' : 'Numerische Aktionsvariable fehlt oder ist ungültig';
        }
        $guard = $plant['guard'];
        if ($guard !== null && ($guard <= 0 || !IPS_VariableExists($guard) || GetValue($guard) !== true)) {
            $command = [];
            return 'GoodWe-Einspeisebegrenzung nicht aktiv';
        }
        if ($allow === null) {
            return 'Zustand gehalten';
        }

        $value = $allow;
        $label = $allow ? 'Freigabe' : 'Sperre';
        if (!$binary) {
            $normal = $plant['normal'];
            $restricted = $plant['restricted'];
            $integer = $variable['VariableType'] === 1;
            $maximum = $plant['maximum'] ?? ($integer ? PHP_INT_MAX : INF);
            if (!is_finite($normal) || !is_finite($restricted) || $restricted < 0 || $normal <= $restricted
                || $normal > $maximum || ($integer && ($normal >= PHP_INT_MAX || floor($normal) !== $normal || floor($restricted) !== $restricted))) {
                $command = [];
                return 'Normalwert und reduziertes Limit prüfen';
            }
            $limit = $allow ? $normal : $restricted;
            $value = $integer ? (int) $limit : $limit;
            $label = ($allow ? 'Normales Limit ' : 'Reduziertes Limit ') . $value . $plant['limitUnit'];
        }
        if ($simulate) {
            return $label . ' würde angefordert';
        }
        $current = GetValue($target);
        $matches = $binary ? $current === $value : is_numeric($current) && abs((float) $current - $value) < 0.000001;
        if ($matches && (($command['last'] ?? null) === $value || (!$legacy && $variable['VariableUpdated'] > 0))) {
            return $legacy ? $label . ' angefordert' : $label . ' in Symcon';
        }
        if (($command['requested'] ?? null) === $value && $now - ($command['attempt'] ?? 0) < 60) {
            return $command['status'];
        }
        $command['requested'] = $value;
        $command['attempt'] = $now;
        try {
            if (@RequestAction($target, $value) === false) {
                throw new RuntimeException('Aktion fehlgeschlagen.');
            }
            $command['last'] = $value;
            $command['status'] = $label . ' angefordert';
        } catch (Throwable $error) {
            $command['status'] = 'Schaltbefehl fehlgeschlagen · Wiederholung in einer Minute';
        }
        return $command['status'];
    }
}
