<?php

declare(strict_types=1);

require_once __DIR__ . '/Providers.php';
require_once __DIR__ . '/PlantBindings.php';
require_once __DIR__ . '/EnergyManager.php';
require_once __DIR__ . '/EnergyPlan.php';
require_once __DIR__ . '/BatteryControl.php';
require_once __DIR__ . '/GoodWeBattery.php';
require_once __DIR__ . '/PurchaseTariff.php';
require_once __DIR__ . '/ForecastVerification.php';
require_once __DIR__ . '/ForecastSources.php';

use PVOptimization\BatteryControl;
use PVOptimization\EnergyManager;
use PVOptimization\EnergyPlan;
use PVOptimization\GoodWeBattery;
use PVOptimization\ForecastSources;
use PVOptimization\ForecastVerification;
use PVOptimization\PlantBindings;
use PVOptimization\Providers;
use PVOptimization\PurchaseTariff;

class PVOptimierung extends IPSModule
{
    private const PRICE_RULE_FIELDS = ['MinimumPrice', 'UseForecast', 'MinimumForecast', 'OnMissingData'];
    private const STORAGE_RULE_FIELDS = ['BatteryLevelVariable', 'BatteryFullLevel'];
    private const TILE_VISUALIZATION = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';
    private const ECB_RATES = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
    private const FORECAST_DAYS = [
        ['heute', 'TodayForecast', 'TodayForecastAvailable', 130],
        ['morgen', 'TomorrowForecast', 'ForecastAvailable', 150],
        ['übermorgen', 'DayAfterTomorrowForecast', 'DayAfterTomorrowForecastAvailable', 170],
    ];
    private const OVERLAPPING_FORECAST_AREAS = 'Für die Solarprognose entweder Quellen für die Gesamtanlage oder Teilflächen mit eigenem Ertrag verwenden.';
    private const LEGACY_BATTERY_SETTINGS = [
        'BatteryControlMode' => 'auto', 'BatteryPowerAction' => 0, 'BatteryPowerInvert' => false,
        'BatteryModeAction' => 0, 'BatteryIdleMode' => 0, 'BatteryChargeMode' => 0, 'BatteryDischargeMode' => 0,
        'BatteryChargeLimitVariable' => 0, 'BatteryDischargeLimitVariable' => 0,
    ];

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Currency', 'EUR');
        $this->RegisterPropertyFloat('PriceFactor', 100);
        $this->RegisterPropertyFloat('PriceFee', 0);

        $this->RegisterPropertyString('SolarForecasts', '[]');
        $this->RegisterPropertyBoolean('ShowForecastMix', true);
        $this->RegisterPropertyInteger('ForecastChartDays', 5);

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
        $this->RegisterPropertyInteger('EnergyManagerInstance', 0);
        $this->RegisterPropertyBoolean('BatteryArbitrage', false);
        $this->RegisterPropertyInteger('BatterySelection', 0);
        $this->RegisterPropertyString('Batteries', '[]');
        $this->RegisterPropertyString('PurchaseTariffInput', 'total');
        $this->RegisterPropertyFloat('PurchaseTotalPrice', 0);
        $this->RegisterPropertyFloat('OffPeakTotalPrice', 0);
        $this->RegisterPropertyFloat('FixedPurchasePrice', 0);
        $this->RegisterPropertyFloat('FixedGridPrice', 0);
        $this->RegisterPropertyBoolean('DualTariff', false);
        $this->RegisterPropertyFloat('OffPeakPurchasePrice', 0);
        $this->RegisterPropertyFloat('OffPeakGridPrice', 0);
        $this->RegisterPropertyString('OffPeakStart', '22:00');
        $this->RegisterPropertyString('OffPeakEnd', '06:00');
        $this->RegisterPropertyBoolean('OffPeakWeekends', false);
        $this->RegisterPropertyFloat('BatteryEfficiency', 90);
        $this->RegisterPropertyFloat('MinimumSalePrice', 0);
        $this->RegisterPropertyFloat('MinimumBatteryMargin', 0.03);
        $this->RegisterPropertyInteger('BatteryChargeMaximum', 2000);
        $this->RegisterPropertyInteger('BatteryDischargeMaximum', 2000);
        $this->RegisterPropertyFloat('BatteryReserve', 20);
        $this->RegisterPropertyFloat('BatteryTarget', 90);
        $this->RegisterPropertyInteger('BatteryLookahead', 12);
        $this->RegisterPropertyBoolean('ImportLimitEnabled', false);
        $this->RegisterPropertyInteger('MaximumGridImport', 0);
        $this->RegisterPropertyInteger('ImportHeadroom', 200);
        $this->RegisterPropertyBoolean('AllowSurplusLoads', false);
        $this->RegisterPropertyString('ManagedLoads', '[]');
        $this->RegisterPropertyBoolean('PeakPushEnabled', false);
        $this->RegisterPropertyString('PeakPushVisualizations', '[]');
        $this->RegisterPropertyInteger('PeakPushHours', 3);

        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('Tile', '{}');
        $this->RegisterAttributeInteger('AutomaticControlState', -1);
        $this->RegisterAttributeInteger('BatteryArbitrageState', -1);
        $this->RegisterAttributeString('PVControlOwnership', '{}');
        $this->RegisterAttributeString('ForecastCalibration', '{}');
        $this->RegisterAttributeString('ForecastVariableSources', '{}');
        $this->RegisterVariableFloat('MarketPrice', 'Börsenpreis (EUR/MWh)', '', 10);
        $this->RegisterVariableFloat('Compensation', 'Vergütung pro kWh', '', 20);
        $this->RegisterVariableString('CurrencyCode', 'Vergütungswährung', '', 30);
        $this->RegisterVariableBoolean('PriceAvailable', 'Aktuelle Vergütung verfügbar', '', 40);
        $this->RegisterVariableFloat('CurrentPower', 'PV-Leistung (kW)', '', 50);
        foreach (self::FORECAST_DAYS as [$day, $valueIdent, $availableIdent, $position]) {
            $this->RegisterVariableFloat($valueIdent, 'Solarprognose ' . $day . ' (kWh)', '', $position);
            $this->RegisterVariableBoolean($availableIdent, 'Solarprognose für ' . $day . ' verfügbar', '', $position + 10);
        }
        $this->RegisterVariableBoolean('FeedInRecommended', 'Einspeiseempfehlung', '', 80);
        $this->RegisterVariableBoolean('RecommendationValid', 'Einspeiseempfehlung verfügbar', '', 90);
        $this->RegisterVariableString('ControlStatus', 'Regelungsstatus', '', 100);
        $this->RegisterVariableString('PurchaseMarketData', 'Bezugspreise für Energie Manager', '', 110);
        $this->RegisterVariableString('IntegrationStatus', 'Energie-Manager-Regelung', '', 120);
        $this->RegisterTimer('Update', 0, 'PVOPT_Update($_IPS["TARGET"]);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetVisualizationType(defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1);
        $this->SetTimerInterval('Update', 15000);
    }

    public function Migrate($JSONData)
    {
        parent::Migrate($JSONData);
        $data = json_decode($JSONData, false, 512, JSON_THROW_ON_ERROR);
        $original = (array) ($data->configuration ?? []);
        $config = $original;
        $state = json_decode($data->attributes->State ?? '{}', true) ?? [];
        $originalState = $state;
        foreach (['PriceSource', 'EntsoeToken', 'MarketArea', 'TimeZone', 'UseEnergyManagerPrices', 'ExchangeRate'] as $property) {
            unset($config[$property]);
        }
        $legacy = (int) ($config['PeakPushVisualization'] ?? 0);
        if ($legacy > 0 && !isset($config['PeakPushVisualizations'])) {
            $config['PeakPushVisualizations'] = json_encode([['Instance' => $legacy, 'Enabled' => true]], JSON_THROW_ON_ERROR);
            if (isset($state['pushAttempt']) || isset($state['pushUntil'])) {
                $state['pushTargets'][$legacy] = ['attempt' => $state['pushAttempt'] ?? 0, 'until' => $state['pushUntil'] ?? 0];
                unset($state['pushAttempt'], $state['pushUntil']);
            }
        }
        unset($config['PeakPushVisualization']);
        $settings = array_replace(self::LEGACY_BATTERY_SETTINGS, array_intersect_key($config, self::LEGACY_BATTERY_SETTINGS));
        $source = (int) ($config['BatterySelection'] ?? 0);
        if (!isset($config['Batteries']) && ($source !== 0 || ($config['BatteryArbitrage'] ?? false) || $settings !== self::LEGACY_BATTERY_SETTINGS)) {
            $config['Batteries'] = json_encode([['BatterySource' => $source] + $settings], JSON_THROW_ON_ERROR);
        }
        $config = array_diff_key($config, self::LEGACY_BATTERY_SETTINGS);
        ForecastSources::migrate($config, $state, new DateTimeZone(date_default_timezone_get()));
        if ($config === $original) {
            return '';
        }
        if ($state !== $originalState) {
            $data->attributes ??= new stdClass();
            $data->attributes->State = json_encode($state, JSON_THROW_ON_ERROR);
        }
        $data->configuration = (object) $config;
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $energy = $this->energy();
        $state = json_decode($this->ReadAttributeString('State'), true) ?? [];
        $exchange = $state['exchange'] ?? [];
        $storageRule = $this->usesStorageRule();
        $tariffFields = $this->tariffVisibility($this->ReadPropertyString('PurchaseTariffInput'), $this->ReadPropertyBoolean('DualTariff'));
        foreach ($this->formFields($form['elements']) as &$element) {
            if (($element['name'] ?? '') === 'EnergyManagerSettings') {
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'ManagedLoads') {
                        $item['columns'][0]['edit']['options'] = $this->managedLoadChoices($energy);
                    }
                }
                unset($item);
            } elseif (($element['name'] ?? '') === 'Plants') {
                $plants = json_decode($this->ReadPropertyString('Plants'), true);
                $element['values'] = $this->plantFormRows(is_array($plants) ? array_values(array_filter($plants, 'is_array')) : []);
                $element['form'] = 'return json_decode(PVOPT_GetPlantRowForm($id, (int) ($Plants["Instance"] ?? 0), $Plants["Mode"] ?? "monitor", (int) ($Plants["Power"] ?? 0), (bool) ($Plants["PowerAuto"] ?? false)), true);';
            } elseif (($element['name'] ?? '') === 'SolarForecasts') {
                $element['form'] = 'return json_decode(PVOPT_GetForecastRowForm($id, $SolarForecasts["Provider"] ?? "solcast", $SolarForecasts["LocationSource"] ?? "symcon", (bool) ($SolarForecasts["FetchDaylight"] ?? false)), true);';
            } elseif (($element['name'] ?? '') === 'ForecastScheduleStatus') {
                $schedule = $this->forecastDaylightStatus($state, new DateTimeImmutable());
                $element['visible'] = $schedule !== [];
                $element['caption'] = implode(' · ', $schedule);
            } elseif (($element['name'] ?? '') === 'PurchaseTariffSettings') {
                foreach ($element['items'] as &$item) {
                    if (isset($tariffFields[$item['name'] ?? ''])) {
                        $item['visible'] = $tariffFields[$item['name']];
                    }
                }
                unset($item);
            } elseif (($element['name'] ?? '') === 'ForecastCalibrationSettings') {
                $element['items'][0]['caption'] = $this->forecastCalibrationSummary();
            } elseif (($element['name'] ?? '') === 'Batteries') {
                $element['columns'][0]['edit']['options'] = $this->batteryChoices($energy);
                $element['values'] = $this->batteryFormRows($this->batterySettings(), $energy);
                $element['form'] = 'return json_decode(PVOPT_GetBatteryRowForm($id, (int) ($Batteries["BatterySource"] ?? 0), $Batteries["BatteryControlMode"] ?? "monitor"), true);';
            } elseif (($element['name'] ?? '') === 'BatterySelection') {
                $element['options'] = $this->batteryChoices($energy);
            } elseif (($element['name'] ?? '') === 'CompensationSettings' && $this->ReadPropertyString('Currency') !== 'EUR') {
                $currency = $this->ReadPropertyString('Currency');
                $rate = $this->exchangeRate($exchange, $currency, time());
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'ExchangeRateStatus' && $rate !== null) {
                        $item['caption'] = 'EZB-Referenzkurs vom ' . gmdate('d.m.Y', $exchange['day']) . ' · 1 EUR = '
                            . number_format($rate, 6, ',', '') . ' ' . $currency;
                    }
                }
                unset($item);
            } elseif (($element['name'] ?? '') === 'ControlSettings') {
                foreach ($element['items'] as &$item) {
                    if (in_array($item['name'] ?? '', self::PRICE_RULE_FIELDS, true)) {
                        $item['visible'] = !$storageRule && ($item['name'] !== 'MinimumForecast' || $this->ReadPropertyBoolean('UseForecast'));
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
            } elseif (($action['name'] ?? '') === 'BatteryArbitrageToggle') {
                $action['value'] = $this->batteryArbitrageEnabled();
                $action['enabled'] = $action['value'] || $this->batteryArbitrageReady($energy);
            }
        }
        $issues = $this->configurationIssues($energy, $exchange);
        if ($issues !== []) {
            $hints = [['type' => 'Label', 'caption' => 'Hinweise zur gespeicherten Konfiguration']];
            foreach ($issues as $issue) {
                $hints[] = ['type' => 'Label', 'caption' => '• ' . $issue];
            }
            $form['elements'] = array_merge($hints, $form['elements']);
        }
        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    private function formFields(array &$elements): array
    {
        $fields = [];
        foreach ($elements as &$element) {
            $fields[] = &$element;
            if (in_array($element['name'] ?? '', ['SolarSection', 'PlantSection', 'StorageSection'], true)) {
                foreach ($element['items'] as &$item) {
                    $fields[] = &$item;
                }
                unset($item);
            }
        }
        return $fields;
    }

    public function FindEnergyManager(): string
    {
        $instances = IPS_GetInstanceListByModuleID(EnergyManager::MODULE_ID);
        if ($instances === []) {
            return 'Kein Energie Manager gefunden. Lege zuerst die Instanz in Symcon an.';
        }
        if (count($instances) === 1) {
            $instance = reset($instances);
            $this->UpdateFormField('EnergyManagerInstance', 'value', $instance);
            return IPS_GetLocation($instance) . ' (#' . $instance . ') wurde im Formular ausgewählt. Bitte übernehmen.';
        }
        $locations = [];
        foreach ($instances as $instance) {
            $locations[] = IPS_GetLocation($instance) . ' (#' . $instance . ')';
        }
        sort($locations, SORT_NATURAL | SORT_FLAG_CASE);
        return "Mehrere Energie Manager gefunden. Wähle im Formular die passende Instanz.\n" . implode("\n", $locations);
    }

    public function CheckConfiguration(): string
    {
        $state = json_decode($this->ReadAttributeString('State'), true) ?? [];
        $issues = $this->configurationIssues($this->energy(), $state['exchange'] ?? []);
        return $issues === [] ? 'Die gespeicherte Konfiguration ist vollständig.' : implode("\n", $issues);
    }

    private function configurationIssues(array $energy, array $exchange): array
    {
        $batteryPricing = $this->batteryArbitrageEnabled();
        $peakPush = $this->ReadPropertyBoolean('PeakPushEnabled');
        $limit = $this->ReadPropertyBoolean('ImportLimitEnabled');
        $surplus = $this->ReadPropertyBoolean('AllowSurplusLoads');
        $issues = [];
        if (!$energy['available']) {
            $instances = IPS_GetInstanceListByModuleID(EnergyManager::MODULE_ID);
            $issues[] = match (count($instances)) {
                0 => 'Kein Energie Manager gefunden. Lege die Instanz in Symcon an und wähle sie hier aus.',
                1 => 'Energie Manager gefunden: ' . IPS_GetLocation(reset($instances)) . '. Mit Energie Manager finden auswählen und übernehmen.',
                default => 'Mehrere Energie Manager gefunden. Unter Energie Manager und Netzanschluss die passende Instanz auswählen und übernehmen.',
            };
        } else {
            try {
                $rows = $this->marketPrices($energy);
                $now = time();
                if (!array_filter($rows, static fn(array $row): bool => $row['start'] <= $now && $now < $row['end'])) {
                    $issues[] = 'Die Energiepreise im Energie Manager enthalten kein aktuelles Preisintervall. Die Strompreis-Instanz prüfen.';
                } elseif (($batteryPricing || $peakPush) && !array_filter($rows, static fn(array $row): bool => $row['start'] > $now)) {
                    $issues[] = 'Die Energiepreise im Energie Manager enthalten noch keine künftigen Preisintervalle für die Planung.';
                }
            } catch (RuntimeException $error) {
                $issues[] = $error->getMessage();
            }
        }
        $currency = $this->ReadPropertyString('Currency');
        if ($this->exchangeRate($exchange, $currency, time()) === null) {
            $issues[] = $this->exchangeMessage($exchange, $currency);
        }

        if ($batteryPricing || $peakPush) {
            array_push($issues, ...PurchaseTariff::issues($this->purchaseTariff()));
            $efficiency = $this->ReadPropertyFloat('BatteryEfficiency');
            if (!is_finite($efficiency) || $efficiency <= 0 || $efficiency > 100) {
                $issues[] = 'Für die Preisplanung einen Speicherwirkungsgrad zwischen 1 und 100 % eintragen.';
            }
        }
        if ($batteryPricing) {
            $battery = $energy['battery'];
            if ($energy['available'] && $battery === null) {
                $issues[] = 'Für die Preisregelung im Energie Manager einen Speicher zuordnen und unter Batteriespeicher auswählen.';
            } elseif ($battery !== null) {
                if ($battery['direct']) {
                    $issues[] = 'Der Energie Manager steuert den Speicher direkt. Für die Preisregelung der PV-Optimierung den Speicher dort indirekt zuordnen.';
                }
                if (!is_finite($battery['capacity']) || $battery['capacity'] <= 0 || $battery['soc'] === null || $battery['power'] === null) {
                    $issues[] = 'Für den Speicher im Energie Manager Kapazität, Ladezustand und aktuelle Batterieleistung hinterlegen.';
                }
                if ($battery['configurationCount'] !== 1) {
                    $issues[] = 'Für den ausgewählten Speicher genau eine Zeile in der Tabelle Batteriespeicher anlegen.';
                } elseif (!$battery['ready']) {
                    $issues[] = 'In der Tabelle Batteriespeicher die Betriebsart und die schaltbaren Stellvariablen des ausgewählten Speichers prüfen.';
                } elseif ($battery['chargeMax'] === null || $battery['dischargeMax'] === null
                    || $battery['chargeMax'] < 0 || $battery['dischargeMax'] < 0) {
                    $issues[] = 'Die verfügbaren Lade- und Entladegrenzen des Speichers prüfen.';
                }
            }
            if ($this->ReadPropertyFloat('BatteryTarget') <= $this->ReadPropertyFloat('BatteryReserve')) {
                $issues[] = 'Das Ladeziel muss über der Speicherreserve liegen.';
            }
        }
        if ($peakPush) {
            $targets = $this->peakPushTargets();
            if ($targets === []) {
                $issues[] = 'Unter Push-Hinweise mindestens eine Symcon-Kachel-Visualisierung in der Tabelle auswählen und aktivieren.';
            }
            foreach ($targets as $target) {
                if (!$this->peakVisualizationAvailable($target)) {
                    $issues[] = 'Unter Push-Hinweise die aktive Kachel-Visualisierung #' . $target . ' prüfen.';
                }
            }
        }
        if ($energy['available'] && ($limit || $surplus)) {
            if ($energy['import'] === null || $energy['export'] === null) {
                $issues[] = 'Im Energie Manager den relativen Überschussmodus mit gültigen Netzbezugs- und Einspeisewerten einrichten.';
            }
            array_push($issues, ...$this->loadConfigurationIssues($energy, $limit, $surplus));
        }
        array_push($issues, ...$this->plantConfigurationIssues($energy), ...$this->forecastConfigurationIssues());
        if ($this->ReadPropertyInteger('BatteryActionVariable') > 0 && $this->batteryControlTarget() === null) {
            $issues[] = 'Für den Kachelschalter Netzladen eine gültige Boolesche Aktionsvariable des Energie Managers wählen.';
        }
        return $issues;
    }

    private function loadConfigurationIssues(array $energy, bool $limit, bool $surplus): array
    {
        $issues = [];
        $rows = $this->managedLoadSettings();
        $selected = $this->selectedLoads($energy);
        $surplusSelected = false;
        foreach ($rows as $index => $row) {
            $shed = $limit && ($row['Shed'] ?? false);
            $useSurplus = $surplus && ($row['Surplus'] ?? false);
            if (!$shed && !$useSurplus) {
                continue;
            }
            $surplusSelected = $surplusSelected || $useSurplus;
            $id = (int) ($row['ModeVariable'] ?? 0);
            $load = $energy['loads'][$id] ?? null;
            $name = $load['name'] ?? 'Verbraucher in Zeile ' . ((int) $index + 1);
            if ($load === null || $load['mode'] === null || !$load['controllable']) {
                $issues[] = $name . ' benötigt eine schaltbare Modusvariable aus dem ausgewählten Energie Manager.';
                continue;
            }
            if ($shed && $load['power'] === null) {
                $issues[] = $name . ' benötigt einen aktuellen Leistungsmesswert im Energie Manager.';
            }
            if ($useSurplus && $selected[$id]['watts'] <= 0) {
                $issues[] = 'Für ' . $name . ' die Maximalleistung für das Einschalten bei Überschuss hinterlegen.';
            }
        }
        if ($surplus && !$surplusSelected) {
            $issues[] = 'Für die Überschussnutzung mindestens einen Verbraucher auswählen und die entsprechende Checkbox setzen.';
        }
        return $issues;
    }

    private function plantConfigurationIssues(array $energy): array
    {
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        $issues = [];
        foreach ($plants as $plant) {
            if (EnergyManager::number($plant['power']) === null) {
                $issues[] = 'Für ' . $plant['name'] . ' eine gültige PV-Leistungsvariable zuordnen.';
            }
        }
        if ($plants === [] && ($energy['available'] || $this->ReadPropertyInteger('PowerVariable') > 0)
            && EnergyManager::number($this->ReadPropertyInteger('PowerVariable')) === null) {
            $issues[] = 'Für die PV-Anzeige die Leistung der Anlagen im Energie Manager oder unter PV-Anlagen zuordnen.';
        }
        if (!$this->automaticControlEnabled()) {
            return $issues;
        }
        if ($this->usesStorageRule() && $this->batteryLevel($energy) === null) {
            $issues[] = 'Für die Abregelung bei vollem Speicher den Ladezustand im Energie Manager oder unter Regelung zuordnen.';
        }
        if ($plants !== [] && array_unique(array_column($plants, 'mode')) === ['monitor']) {
            $issues[] = 'Für die aktive PV-Regelung mindestens eine Anlage mit Stellbefehl und passenden Limits einrichten.';
            return $issues;
        }
        $state = [];
        [$status, $perPlant] = $this->control($state, $plants, false, time(), true);
        if ($plants === [] && !str_ends_with($status, ' würde angefordert')) {
            $issues[] = 'Für die aktive PV-Regelung eine PV-Anlage mit Stellbefehl oder eine gültige Freigabevariable konfigurieren.';
        }
        foreach ($perPlant as $index => $result) {
            if ($plants[$index]['mode'] !== 'monitor' && !str_ends_with($result, ' würde angefordert')) {
                $issues[] = $plants[$index]['name'] . ' · ' . $result . '.';
            }
        }
        return $issues;
    }

    private function forecastConfigurationIssues(): array
    {
        $zone = new DateTimeZone(date_default_timezone_get());
        $sources = $this->forecastSources($zone);
        $issues = [];
        $weighted = array_filter($sources, static fn(array $source): bool => is_finite($source['weight']) && $source['weight'] > 0);
        if (!$this->usesStorageRule() && $this->ReadPropertyBoolean('UseForecast') && $weighted === []) {
            $issues[] = 'Für die Regelung mit Mindestprognose eine Solarprognose mit positivem Gewicht aktivieren.';
        }
        $areas = array_unique(array_column($weighted, 'area'));
        if (count($areas) > 1 && in_array('', $areas, true)) {
            $issues[] = self::OVERLAPPING_FORECAST_AREAS;
        }
        foreach ($sources as $source) {
            $issue = ForecastSources::credentialIssue($source);
            if ($issue !== '') {
                $issues[] = $source['label'] . ' · ' . $issue;
            }
            if (!$source['daylight'] && $source['schedule'] === null) {
                $issues[] = $source['label'] . ' · Beginn und Ende der Abrufzeit im Format HH:MM eintragen.';
            }
        }
        return $issues;
    }

    public function UpdateForecastFields(string $provider, string $locationSource = 'symcon'): void
    {
        $fields = $this->forecastFormVisibility($provider, $locationSource);
        if ($fields['SymconForecastLocation']) {
            $this->UpdateFormField('SymconForecastLocation', 'caption', $this->forecastLocationCaption());
        }
        foreach ($fields as $field => $visible) {
            $this->UpdateFormField($field, 'visible', $visible);
        }
    }

    public function UpdateForecastLocationFields(string $source): void
    {
        $this->UpdateForecastFields('meteoblue', $source);
    }

    public function UpdateForecastScheduleFields(bool $daylight): void
    {
        $this->UpdateFormField('ForecastClockWindow', 'visible', !$daylight);
    }

    public function GetForecastRowForm(string $provider, string $locationSource = 'symcon', bool $daylight = false): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $fields = $this->forecastFormVisibility($provider, $locationSource) + ['ForecastClockWindow' => !$daylight];
        foreach ($this->formFields($form['elements']) as $element) {
            if (($element['name'] ?? '') !== 'SolarForecasts') {
                continue;
            }
            $editor = $element['form'];
            foreach ($editor as &$item) {
                $name = $item['name'] ?? '';
                if (isset($fields[$name])) {
                    $item['visible'] = $fields[$name];
                    if ($name === 'SymconForecastLocation' && $item['visible']) {
                        $item['caption'] = $this->forecastLocationCaption();
                    }
                }
            }
            unset($item);
            return json_encode($editor, JSON_THROW_ON_ERROR);
        }
        return '[]';
    }

    private function forecastFormVisibility(string $provider, string $locationSource): array
    {
        $meteoblue = $provider === 'meteoblue';
        $manual = $meteoblue && $locationSource === 'manual';
        return [
            'Site' => $provider === 'solcast',
            'SolcastResourceHelp' => $provider === 'solcast',
            'LocationSource' => $meteoblue,
            'SymconForecastLocation' => $meteoblue && !$manual,
            'Latitude' => $manual,
            'Longitude' => $manual,
        ] + array_fill_keys(['MeteoblueResolution', 'Altitude', 'Capacity', 'Tilt', 'Facing', 'Efficiency', 'Tracker', 'Field', 'Unit'], $meteoblue);
    }

    private function forecastLocationCaption(): string
    {
        $location = ForecastSources::symconLocation();
        if ($location === null) {
            return 'In Symcon unter Kern-Instanzen → Standort sind keine gültigen Koordinaten hinterlegt.';
        }
        return 'Breitengrad ' . number_format($location['latitude'], 6, ',', '') . '° · Längengrad '
            . number_format($location['longitude'], 6, ',', '') . '°';
    }

    public function SelectBatterySource(int $source): void
    {
        $energy = EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
        $mode = $this->goodWeEditorBinding($energy, $source) !== null ? 'auto' : 'monitor';
        $this->UpdateFormField('BatteryControlMode', 'value', $mode);
        $this->UpdateBatteryFields($mode, $source);
    }

    public function UpdateBatteryFields(string $mode, int $source = 0): void
    {
        $energy = EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
        foreach ($this->batteryEditorFields($energy, $source, $mode) as $field => $settings) {
            foreach ($settings as $setting => $value) {
                $this->UpdateFormField($field, $setting, is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value);
            }
        }
    }

    public function GetBatteryRowForm(int $source, string $mode): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $energy = EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
        $fields = $this->batteryEditorFields($energy, $source, $mode);
        foreach ($this->formFields($form['elements']) as $element) {
            if (($element['name'] ?? '') !== 'Batteries') {
                continue;
            }
            $editor = $element['form'];
            foreach ($editor as &$item) {
                $name = $item['name'] ?? '';
                if ($name === 'BatterySource') {
                    $item['options'] = $this->batteryChoices($energy, $source);
                } elseif (isset($fields[$name])) {
                    $item = array_replace($item, $fields[$name]);
                }
            }
            unset($item);
            return json_encode($editor, JSON_THROW_ON_ERROR);
        }
        return '[]';
    }

    private function goodWeEditorBinding(array $energy, int $source): ?array
    {
        if ($source === 0 && count($energy['batteries']) === 1) {
            $source = array_key_first($energy['batteries']);
        }
        return GoodWeBattery::binding($energy['batteries'][$source]['instance'] ?? 0);
    }

    private function batteryFormRows(array $rows, array $energy): array
    {
        $soleBattery = count($energy['batteries']) === 1 ? array_key_first($energy['batteries']) : 0;
        foreach ($rows as &$row) {
            $source = (int) ($row['BatterySource'] ?? 0) ?: $soleBattery;
            $battery = $energy['batteries'][$source] ?? null;
            $binding = GoodWeBattery::binding($battery['instance'] ?? 0);
            $row['BatteryConnection'] = match (true) {
                $battery === null => 'Speicherzuordnung fehlt',
                $battery['direct'] => $binding === null ? 'Steuerung im Energie Manager' : 'GoodWe · Steuerung im Energie Manager',
                in_array($row['BatteryControlMode'] ?? '', ['signed', 'mode'], true) => 'Manuell zugeordnet',
                BatteryControl::available($binding) => 'GoodWe · Automatisch zugeordnet',
                $binding !== null => 'GoodWe · EMS-Stellvariablen prüfen',
                default => 'Nur Messwerte',
            };
        }
        unset($row);
        return $rows;
    }

    private function batteryEditorFields(array $energy, int $source, string $mode): array
    {
        $binding = $this->goodWeEditorBinding($energy, $source);
        $manual = $mode === 'signed' || $mode === 'mode';
        // Preserve explicitly configured custom bindings on older GoodWe rows.
        $native = $binding !== null && !$manual;
        $ready = BatteryControl::available($binding);
        $options = [
            ['value' => 'monitor', 'caption' => 'Nur Messwerte'],
            ['value' => 'signed', 'caption' => 'Manuell · Leistung mit Vorzeichen'],
            ['value' => 'mode', 'caption' => 'Manuell · Betriebsart und Leistung'],
        ];
        if ($binding !== null || $mode === 'auto') {
            array_splice($options, 1, 0, [[
                'value' => 'auto', 'caption' => $binding === null ? 'Automatik · GoodWe-Zuordnung fehlt' : 'Automatik (GoodWe)',
            ]]);
        }
        return [
            'BatteryControlMode' => ['visible' => !$native, 'options' => $options],
            'GoodWeBatteryInfo' => ['visible' => $native, 'caption' => $ready
                ? 'GoodWe erkannt · EMS-Betriebsart und Sollleistung automatisch zugeordnet. Ein und Aus in der Kachel.'
                : 'GoodWe erkannt · Schaltbare EMS-Betriebsart und Sollleistung in der GoodWe-Instanz prüfen.'],
            'BatteryPowerAction' => ['visible' => $manual],
            'BatteryPolaritySettings' => ['visible' => $mode === 'signed'],
            'BatteryModeSettings' => ['visible' => $mode === 'mode'],
            'BatteryLimitSettings' => ['visible' => $manual],
        ];
    }

    public function UpdateTariffFields(string $mode, bool $dual): void
    {
        foreach ($this->tariffVisibility($mode, $dual) as $field => $visible) {
            $this->UpdateFormField($field, 'visible', $visible);
        }
    }

    private function tariffVisibility(string $mode, bool $dual): array
    {
        $split = $mode === 'split';
        return [
            'PurchaseTotalPrice' => !$split, 'FixedPurchasePrice' => $split, 'FixedGridPrice' => $split,
            'OffPeakTotalPrice' => $dual && !$split, 'OffPeakPurchasePrice' => $dual && $split, 'OffPeakGridPrice' => $dual && $split,
            'OffPeakStart' => $dual, 'OffPeakEnd' => $dual, 'OffPeakWeekends' => $dual,
        ];
    }

    public function UpdateCurtailmentFields(string $mode, ?bool $useForecast = null): void
    {
        $storageRule = $mode === 'negative_full';
        $forecast = $useForecast ?? $this->ReadPropertyBoolean('UseForecast');
        foreach (self::PRICE_RULE_FIELDS as $field) {
            $this->UpdateFormField($field, 'visible', !$storageRule && ($field !== 'MinimumForecast' || $forecast));
        }
        foreach (self::STORAGE_RULE_FIELDS as $field) {
            $this->UpdateFormField($field, 'visible', $storageRule);
        }
    }

    public function GetVisualizationTile(): string
    {
        $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
        $tile['automaticControl'] = $this->automaticControlEnabled();
        $tile['batteryArbitrage'] = $this->batteryArbitrageEnabled();
        $tile['batteryArbitrageReady'] ??= $this->batteryArbitrageReady($this->energy());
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
            'SetBatteryArbitrage' => $this->SetBatteryArbitrage($Value),
            'SetBatteryControl' => $this->SetBatteryControl($Value),
            default => throw new InvalidArgumentException('Ungültige Aktion für die PV-Optimierung.'),
        };
    }

    public function SetAutomaticControl(bool $enabled): void
    {
        $this->setAutomationState('AutomaticControlState', 'automaticControl', $enabled);
    }

    public function SetBatteryArbitrage(bool $enabled): void
    {
        $this->setAutomationState('BatteryArbitrageState', 'batteryArbitrage', $enabled);
    }

    private function setAutomationState(string $attribute, string $tileKey, bool $enabled): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Die PV-Optimierung aktualisiert ihre Daten. Bitte erneut versuchen.');
        }
        try {
            if ($tileKey === 'batteryArbitrage' && $enabled && !$this->batteryArbitrageReady($this->energy())) {
                throw new RuntimeException('Zuerst einen indirekt eingebundenen Speicher mit freigegebenen Stellvariablen konfigurieren.');
            }
            $this->WriteAttributeInteger($attribute, $enabled ? 1 : 0);
            $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
            $tile[$tileKey] = $enabled;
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

    public function GetPlantRowForm(int $instance, string $mode, int $power, bool $automaticPower): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $fields = $this->plantFormFields(PlantBindings::native($instance), $mode, $power, $automaticPower);
        $scripts = [
            'Instance' => 'PVOPT_SelectPlantInstance($id, (int) $Instance, $Mode);',
            'Mode' => 'PVOPT_UpdatePlantForm($id, (int) $Instance, $Mode, (int) $Power, (bool) $PowerAuto);',
            'Power' => 'PVOPT_SelectPlantPower($id, (int) $Instance, $Mode, (int) $Power);',
            'Normal' => 'PVOPT_SelectNativePlantBinding($id, (int) $Instance, (int) $Power, (bool) $PowerAuto, $Mode);',
            'Restricted' => 'PVOPT_SelectNativePlantBinding($id, (int) $Instance, (int) $Power, (bool) $PowerAuto, $Mode);',
        ];
        $editor = [];
        foreach ($this->formFields($form['elements']) as $element) {
            if (($element['name'] ?? '') !== 'Plants') {
                continue;
            }
            foreach ($element['columns'] as $column) {
                $name = $column['name'];
                if ($name === 'PlantConnection') {
                    continue;
                }
                if ($name === 'PowerAuto') {
                    $editor[] = ['name' => $name, 'type' => 'CheckBox', 'caption' => 'Leistung automatisch', 'visible' => false];
                    continue;
                }
                $item = $column['edit'] + ['name' => $name, 'caption' => $column['caption']];
                if (isset($scripts[$name])) {
                    $item['onChange'] = $scripts[$name];
                }
                $editor[] = array_replace($item, $fields[$name] ?? []);
                if ($name === 'Mode') {
                    foreach (['PlantDetectedPower', 'PlantDetectedTarget', 'PlantDetectedGuard'] as $label) {
                        $editor[] = ['type' => 'Label', 'name' => $label] + $fields[$label];
                    }
                }
            }
            break;
        }
        return json_encode($editor, JSON_THROW_ON_ERROR);
    }

    public function SelectPlantInstance(int $instance, string $mode): void
    {
        $native = PlantBindings::native($instance);
        $mode = $native !== null ? 'native' : ($mode === 'native' ? 'monitor' : $mode);
        $power = $native['variables']['power']['id'] ?? 0;
        $values = ['Mode' => $mode, 'Power' => $power, 'PowerAuto' => $native !== null, 'Unit' => 'w',
            'Target' => $native['variables']['target']['id'] ?? 0];
        foreach ($values as $field => $value) {
            $this->UpdateFormField($field, 'value', $value);
        }
        $this->updatePlantFields($native, $mode, $power, $native !== null);
    }

    public function SelectNativePlantBinding(int $instance, int $power, bool $automaticPower, string $mode = 'monitor'): void
    {
        $native = PlantBindings::native($instance);
        if ($native !== null && $mode === 'monitor') {
            $this->UpdateFormField('Mode', 'value', 'native');
            $this->updatePlantFields($native, 'native', $power, $automaticPower);
        }
    }

    public function SelectPlantPower(int $instance, string $mode, int $power): void
    {
        $native = PlantBindings::native($instance);
        $automatic = $native !== null && ($power === 0 || $power === $native['variables']['power']['id']);
        $this->UpdateFormField('PowerAuto', 'value', $automatic);
        if ($automatic) {
            $this->UpdateFormField('Unit', 'value', 'w');
        }
        $this->updatePlantFields($native, $mode, $power, $automatic);
    }

    public function UpdatePlantForm(int $instance, string $mode, int $power, bool $automaticPower): void
    {
        $this->updatePlantFields(PlantBindings::native($instance), $mode, $power, $automaticPower);
    }

    private function updatePlantFields(?array $native, string $mode, int $power, bool $automaticPower): void
    {
        foreach ($this->plantFormFields($native, $mode, $power, $automaticPower) as $field => $settings) {
            foreach ($settings as $setting => $value) {
                $this->UpdateFormField($field, $setting, is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value);
            }
        }
    }

    private function plantFormFields(?array $native, string $mode, int $power, bool $automaticPower): array
    {
        $manual = $mode === 'binary' || $mode === 'limit';
        $detected = $native !== null && !$manual;
        $hasNativePower = ($native['variables']['power']['id'] ?? 0) > 0;
        $settings = [
            'Mode' => ['visible' => !$detected],
        ];
        foreach (['PlantDetectedPower' => ['power', 'AC-Leistung'], 'PlantDetectedTarget' => ['target', 'Leistungsgrenze'],
            'PlantDetectedGuard' => ['guard', 'Freigabe der Einspeisebegrenzung']] as $field => [$key, $label]) {
            $variable = $native['variables'][$key] ?? null;
            $visible = $variable !== null && ($key === 'power' || $detected);
            $id = $variable['id'] ?? 0;
            $caption = $id > 0 ? $label . ' · ' . IPS_GetName($id) . ' (#' . $id . ', ' . $variable['ident'] . ')'
                : $label . ' · ' . ($variable['ident'] ?? '') . ' fehlt an der Instanz.';
            $settings[$field] = ['caption' => $caption, 'visible' => $visible];
        }
        $settings['Power'] = ['visible' => !$detected || !$hasNativePower || ($power > 0 && !$automaticPower)];
        $settings['Unit'] = ['visible' => $settings['Power']['visible']];
        $settings['Target'] = ['visible' => $manual, 'validVariableTypes' => $mode === 'binary' ? [0] : [1, 2]];
        $settings['Normal'] = $settings['Restricted'] = [
            'visible' => $detected || $mode === 'limit', 'suffix' => $detected ? $native['limitUnit'] : '',
        ];
        return $settings;
    }

    private function plantFormRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $native = PlantBindings::native((int) ($row['Instance'] ?? 0));
            $mode = $row['Mode'] ?? 'monitor';
            if (in_array($mode, ['binary', 'limit'], true)) {
                $row['PlantConnection'] = 'Manuell zugeordnet';
                continue;
            }
            if ($native === null) {
                $row['PlantConnection'] = $mode === 'native' ? 'Gerätezuordnung prüfen' : 'Nur Messwerte';
                continue;
            }
            $name = $native['goodWe'] ? 'GoodWe' : 'Hoymiles/OpenDTU';
            $target = $native['variables']['target']['id'];
            $guard = $native['variables']['guard']['id'] ?? null;
            $limits = ['normal' => (float) ($row['Normal'] ?? 0), 'restricted' => (float) ($row['Restricted'] ?? 0)] + $native;
            $row['PlantConnection'] = $name . ' · ' . match (true) {
                !BatteryControl::actionAvailable($target, [1, 2]) => 'Stellvariable prüfen',
                $mode === 'monitor' || !$this->validPVLimits($limits, IPS_GetVariable($target)['VariableType'] === 1) => 'Limits speichern',
                $guard !== null && (!IPS_VariableExists($guard) || GetValue($guard) !== true) => 'Einspeisebegrenzung freigeben',
                default => 'Automatisch zugeordnet',
            };
        }
        unset($row);
        return $rows;
    }

    public function EvaluateForecast(bool $apply): string
    {
        $today = new DateTimeImmutable('today');
        $zone = $today->getTimezone();
        $energy = $this->energy();
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        $meters = $this->forecastMeters($plants);
        $state = json_decode($this->ReadAttributeString('State'), true) ?? [];
        $key = $this->forecastCalibrationKey($meters, $zone, $state);
        $result = ForecastVerification::compare($state, $meters, $key, $today);
        if ($result['factor'] === null) {
            return $result['message'] . "\nFür eine Korrektur braucht es mindestens drei vergleichbare Tage.";
        }
        $before = $this->forecastCorrection($key);
        $message = sprintf('Bisheriger Faktor %.3f · Vorschlag %.3f anhand von %d Tagen.', $before, $result['factor'], $result['count']);
        if ($apply) {
            $this->WriteAttributeString('ForecastCalibration', json_encode(
                ['key' => $key, 'factor' => $result['factor'], 'count' => $result['count'], 'date' => $today->format('Y-m-d')],
                JSON_THROW_ON_ERROR
            ));
            $this->UpdateFormField('ForecastCalibrationSummary', 'caption', $this->forecastCalibrationSummary());
            $message = sprintf('Faktor von %.3f auf %.3f geändert · %d Vergleichstage.', $before, $result['factor'], $result['count']);
        }
        return $message . "\n" . $result['message'];
    }

    public function ResetForecastCalibration(): void
    {
        $this->WriteAttributeString('ForecastCalibration', '{}');
        $this->UpdateFormField('ForecastCalibrationSummary', 'caption', $this->forecastCalibrationSummary());
    }

    public function TestSolarForecasts(): string
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            return 'Eine Aktualisierung läuft. Den Prognosetest danach erneut starten.';
        }
        try {
            $stored = $this->ReadAttributeString('State');
            $state = json_decode($stored, true) ?? [];
            $messages = $this->updateForecast($state, new DateTimeImmutable('today'), true, true);
            $updated = json_encode($state, JSON_THROW_ON_ERROR);
            if ($updated !== $stored) {
                $this->WriteAttributeString('State', $updated);
            }
            return $messages === [] ? 'Keine aktivierte Solarprognose gespeichert. Eine Tabellenzeile aktivieren und übernehmen.' : implode("\n", $messages);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function FindEnergyManagerDevices(): string
    {
        $energy = $this->energy();
        if (!$energy['available']) {
            return 'Eine Energie-Manager-Instanz auswählen und die Konfiguration speichern.';
        }
        $list = [];
        foreach ($energy['plants'] as $plant) {
            $list[] = ($plant['Name'] ?? 'PV-Anlage') . ' · Messvariable #' . (int) ($plant['VariableID'] ?? 0);
        }
        foreach ($energy['loads'] as $id => $load) {
            $list[] = $load['name'] . ' · Modusvariable #' . $id;
        }
        return $list === [] ? 'Keine PV-Anlagen oder Verbraucher zugeordnet.' : implode("\n", $list);
    }

    public function ImportEnergyManagerLoads(string $draft): string
    {
        $energy = $this->energy();
        if (!$energy['available']) {
            return 'Zuerst einen Energie Manager auswählen und übernehmen.';
        }
        $loads = array_filter($energy['loads'], static fn(array $load): bool => $load['controllable']);
        if ($loads === []) {
            return 'Im Energie Manager sind keine steuerbaren Verbraucher oder Wallboxen mit Modusvariable vorhanden.';
        }
        $rows = $this->managedLoadSettings($draft);
        $existing = array_map('intval', array_column($rows, 'ModeVariable'));
        $added = 0;
        foreach (array_keys($loads) as $id) {
            if (in_array($id, $existing, true)) {
                continue;
            }
            $rows[] = ['ModeVariable' => $id, 'Shed' => false, 'Surplus' => false, 'RatedPower' => 0];
            $added++;
        }
        if ($added === 0) {
            return 'Alle steuerbaren Verbraucher aus dem Energie Manager sind bereits in der Tabelle.';
        }
        $this->UpdateFormField('ManagedLoads', 'values', json_encode($rows, JSON_THROW_ON_ERROR));
        return sprintf('%d Verbraucher in die Tabelle aufgenommen. Gewünschte Steuerung markieren und übernehmen.', $added);
    }

    public function ImportEnergyManagerPlants(): string
    {
        $energy = $this->energy();
        $rows = $this->plantSettings($energy, true);
        if ($energy['plants'] === [] || $rows === []) {
            return 'Keine PV-Messvariablen im ausgewählten Energie Manager gefunden.';
        }
        $this->UpdateFormField('Plants', 'values', json_encode($this->plantFormRows($rows), JSON_THROW_ON_ERROR));
        return 'Anlagenliste geladen. Geräteanbindung und Limits prüfen und speichern.';
    }

    public function FindEnergyManagerBatteries(): string
    {
        $energy = $this->energy();
        if (!$energy['available']) {
            return 'Zuerst einen Energie Manager auswählen und übernehmen.';
        }
        $this->UpdateFormField('BatterySelection', 'options', json_encode($this->batteryChoices($energy), JSON_THROW_ON_ERROR));
        if ($energy['batteries'] === []) {
            return 'Im Energie Manager ist kein Speicher mit Instanz oder Ladezustandsvariable zugeordnet.';
        }
        $labels = [];
        foreach ($energy['batteries'] as $battery) {
            $adapter = PlantBindings::isGoodWe($battery['instance']) ? 'GoodWe-Idents verfügbar' : 'Stellvariablen manuell zuordnen';
            $labels[] = $this->batteryLabel($battery) . ' · ' . $adapter;
        }
        if (count($labels) === 1) {
            $this->UpdateFormField('BatterySelection', 'value', array_key_first($energy['batteries']));
            $labels[] = 'Speicher im Formular gewählt. Bitte übernehmen.';
        }
        return implode("\n", $labels);
    }

    public function ImportEnergyManagerBatteries(string $draft): string
    {
        $energy = EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
        if (!$energy['available']) {
            return 'Zuerst einen Energie Manager auswählen und übernehmen.';
        }
        if ($energy['batteries'] === []) {
            return 'Im Energie Manager ist kein Speicher mit Instanz oder Ladezustandsvariable zugeordnet.';
        }
        $rows = $this->batterySettings($draft);
        $existing = [];
        $soleBattery = count($energy['batteries']) === 1 ? array_key_first($energy['batteries']) : 0;
        foreach ($rows as $row) {
            $key = (int) ($row['BatterySource'] ?? 0);
            $existing[$key === 0 ? $soleBattery : $key] = true;
        }
        $added = 0;
        foreach ($energy['batteries'] as $key => $battery) {
            if (isset($existing[$key])) {
                continue;
            }
            $rows[] = ['BatterySource' => $key, 'BatteryControlMode' => PlantBindings::isGoodWe($battery['instance']) ? 'auto' : 'monitor'];
            $added++;
        }
        if ($added === 0) {
            return 'Alle Speicher aus dem Energie Manager sind bereits in der Tabelle.';
        }
        $this->UpdateFormField('Batteries', 'values', json_encode($this->batteryFormRows($rows, $energy), JSON_THROW_ON_ERROR));
        return sprintf('%d Speicher in die Tabelle aufgenommen. Einstellungen prüfen und übernehmen.', $added);
    }

    public function TestEnergyIntegration(string $scenario): string
    {
        $energy = $this->energy();
        if (!$energy['available']) {
            return 'Simulation · Energie-Manager-Instanz auswählen und speichern.';
        }
        $now = time();
        $zone = new DateTimeZone(date_default_timezone_get());
        $options = $this->energyOptions($now, $zone);
        $selection = $this->selectedLoads($energy);
        $currency = $this->ReadPropertyString('Currency');
        $setups = match ($scenario) {
            'all' => ['charge', 'sell', 'curtail', 'import', 'missing'],
            'charge', 'sell', 'curtail', 'import', 'missing' => [$scenario],
            default => throw new InvalidArgumentException('Unbekanntes Testszenario.'),
        };
        $lines = ['Simulation mit gespeicherten Einstellungen'];
        $lines[] = 'Bezug / Einspeisung · ' . ($energy['import'] === null ? 'fehlend' : round($energy['import']) . ' / ' . round($energy['export']) . ' W');
        $lines[] = 'Marktdaten · ' . ($energy['market'] > 0 ? '#' . $energy['market'] : 'keine Preisvariable');
        try {
            $rows = $this->marketPrices($energy);
            $future = array_filter($rows, static fn(array $row): bool => $row['end'] > $now);
            $lines[] = 'Gültige Preisintervalle ab jetzt · ' . count($future);
        } catch (RuntimeException $error) {
            $lines[] = $error->getMessage();
        }
        $lines[] = 'Speicher-Stellvariablen · ' . (($energy['battery']['ready'] ?? false) ? 'vorhanden' : 'fehlen');
        if ($options['purchase'] !== null) {
            $lines[] = sprintf('Bezugstarif · %.4f %s/kWh', $options['purchase']['total'], $currency);
        }

        $threshold = $options['efficiency'] > 0
            ? max($options['minimumSale'], $options['saleCost'] / $options['efficiency'] + $options['margin']) + 0.10 : 0.50;
        foreach ($setups as $setup) {
            $example = $energy;
            $example['import'] = 0.0;
            $example['export'] = 0.0;
            if ($example['battery'] !== null) {
                $example['battery']['soc'] = max(0, $options['reserve'] - 1);
            }
            $price = 0.0;
            $future = [];
            $label = match ($setup) {
                'charge' => 'Vorladen vor Hochpreisfenster',
                'sell' => 'Entladen bei hoher Vergütung',
                'curtail' => 'Voller Speicher und negative Vergütung',
                'import' => 'Netzbezugsgrenze überschritten',
                'missing' => 'Preis und Netzzähler fehlen',
            };
            if ($setup === 'charge') {
                $future[] = ['start' => $now + 900, 'end' => $now + 1800, 'value' => $threshold];
            } elseif ($setup === 'sell') {
                $price = $threshold;
                if ($example['battery'] !== null) {
                    $example['battery']['soc'] = 100;
                }
            } elseif ($setup === 'curtail') {
                $price = -0.05;
                $example['export'] = 4000.0;
                if ($example['battery'] !== null) {
                    $example['battery']['soc'] = 100;
                }
                foreach ($selection as $id => $selected) {
                    if ($selected['surplus']) {
                        $example['loads'][$id]['mode'] = 1;
                    }
                }
            } elseif ($setup === 'import') {
                $example['import'] = ($options['importLimit'] ?? 4000) + 500;
                foreach ($selection as $id => $selected) {
                    if ($selected['shed']) {
                        $example['loads'][$id]['mode'] = 0;
                        $example['loads'][$id]['power'] = max(100.0, $selected['watts']);
                    }
                }
            } else {
                $price = null;
                $example['import'] = $example['export'] = null;
            }
            [$watts, $batteryStatus] = EnergyPlan::battery($example, $future, $price, $options, $now, false);
            $loadPlan = EnergyPlan::loads($example, $selection, [], [
                'limit' => $options['importLimit'], 'headroom' => $options['headroom'], 'surplus' => $options['surplus'],
            ], $price);
            $level = $setup === 'curtail' ? 100.0 : ($example['battery']['soc'] ?? null);
            $decision = $this->recommendation($price, $this->ReadPropertyFloat('MinimumForecast'), $level);
            $lines[] = '';
            $lines[] = $label;
            $lines[] = 'Batterie · ' . $batteryStatus . ($watts !== 0 ? ' · ' . abs($watts) . ' W' : '');
            $lines[] = $loadPlan === [] ? 'Verbraucher · keine Aktion' : $example['loads'][$loadPlan['id']]['name'] . ' · ' . $loadPlan['reason'];
            if ($loadPlan !== []) {
                $id = $loadPlan['id'];
                $example['loads'][$id]['mode'] = $loadPlan['mode'];
                $after = EnergyPlan::loads($example, [], [$id => ['set' => $loadPlan['mode'], 'watts' => $selection[$id]['watts']]],
                    ['limit' => null, 'headroom' => $options['headroom'], 'surplus' => false], null);
                if (($after['mode'] ?? null) === EnergyManager::LOAD_AUTOMATIC) {
                    $lines[] = 'Verbraucher nach Ende · zurück auf Automatisch';
                }
            }
            $lines[] = 'PV · ' . (!$this->automaticControlEnabled() ? 'Automatik aus'
                : ($decision === false ? 'Reduziertes Limit · bei eingebundenem GoodWe zuerst dort' : ($decision === true ? 'Normales Limit' : 'Zustand halten')));
            if ($setup === 'charge') {
                $hint = $this->peakHint($future, $options, $zone, $now);
                $lines[] = $hint === null ? 'Push · kein Hochpreishinweis' : 'Push-Vorschau · ' . $hint['text'];
            }
        }
        return implode("\n", $lines);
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

    public function TestConfiguredDevices(): string
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return 'Eine Regelung oder Aktualisierung läuft gerade. Den Gerätetest danach erneut starten.';
        }
        try {
            $energy = $this->energy();
            $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
            $targets = array_count_values(array_column($plants, 'target'));
            $devices = [];
            foreach ($plants as $plant) {
                $target = $plant['target'];
                $guard = $plant['guard'];
                $binary = $plant['mode'] === 'binary';
                $measurement = PlantBindings::power($plant);
                $power = $measurement === null ? 'Leistungsmesswert fehlt' : number_format($measurement, 2, ',', '') . ' kW gemessen';
                $issue = match (true) {
                    $plant['mode'] === 'monitor' => 'Nur Messwerte eingerichtet',
                    ($targets[$target] ?? 0) > 1 => 'Aktionsvariable mehrfach zugeordnet',
                    $guard !== null && ($guard <= 0 || !IPS_VariableExists($guard) || GetValue($guard) !== true)
                        => 'GoodWe-Einspeisebegrenzung nicht freigegeben',
                    !BatteryControl::actionAvailable($target, $binary ? [0] : [1, 2]) => 'Stellvariable fehlt oder ist nicht schaltbar',
                    !$binary && !$this->validPVLimits($plant, IPS_GetVariable($target)['VariableType'] === 1)
                        => 'Normalwert und reduziertes Limit prüfen',
                    default => '',
                };
                $devices[] = ['name' => $plant['name'], 'status' => $power, 'issue' => $issue, 'targets' => [$target]];
            }
            $battery = $energy['battery'];
            if ($battery !== null) {
                $binding = $battery['binding'] ?? $battery['nativeBinding'];
                $soc = $battery['soc'] === null ? 'Ladezustand fehlt' : number_format($battery['soc'], 1, ',', '') . ' % geladen';
                $issue = match (true) {
                    $battery['direct'] => 'Steuerung liegt beim Energie Manager',
                    $binding === null => 'Nur Messwerte eingerichtet',
                    !BatteryControl::available($binding) => 'Stellvariablen fehlen oder sind nicht schaltbar',
                    BatteryControl::current($binding) !== (float) BatteryControl::authority($binding, 0) => 'Speicher befindet sich in einem Stellbetrieb',
                    default => '',
                };
                $devices[] = ['name' => $this->batteryLabel($battery), 'status' => $soc, 'issue' => $issue,
                    'targets' => $binding === null ? [] : ($binding['signed'] ? [$binding['power']] : [$binding['power'], $binding['mode']])];
            }
            return $devices === [] ? 'Keine PV-Anlagen oder Speicher in der gespeicherten Konfiguration gefunden.' : $this->testDeviceTargets($devices);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function testDeviceTargets(array $devices): string
    {
        $results = [];
        $pending = [];
        $targets = [];
        foreach ($devices as $index => $device) {
            if ($device['issue'] !== '') {
                $results[$index][] = $device['issue'];
                continue;
            }
            foreach ($device['targets'] as $id) {
                $targets[$id][] = $index;
            }
        }
        foreach ($targets as $id => $indices) {
            $label = IPS_GetName($id);
            if (count($indices) > 1) {
                foreach ($indices as $index) {
                    $results[$index][] = $label . ' mehrfach zugeordnet';
                }
                continue;
            }
            $index = $indices[0];
            $before = IPS_GetVariable($id)['VariableUpdated'];
            $current = GetValue($id);
            if ($before <= 0 || (!is_bool($current) && (!is_numeric($current) || !is_finite((float) $current)))) {
                $results[$index][] = $label . ' · Aktueller Stellwert fehlt';
                continue;
            }
            try {
                if (@RequestAction($id, $current)) {
                    $pending[$id] = ['result' => $index, 'label' => $label, 'before' => $before, 'value' => $current];
                    continue;
                }
            } catch (Throwable) {
                // A rejected or unavailable action is reported per variable.
            }
            $results[$index][] = $label . ' · Stellbefehl abgelehnt';
        }
        $deadline = microtime(true) + 2.5;
        while ($pending !== []) {
            foreach ($pending as $id => $probe) {
                $updated = IPS_GetVariable($id)['VariableUpdated'] > $probe['before'];
                if ($updated && GetValue($id) === $probe['value']) {
                    $results[$probe['result']][] = $probe['label'] . ' · Stellwert in Symcon bestätigt';
                    unset($pending[$id]);
                }
            }
            if ($pending === [] || microtime(true) >= $deadline) {
                break;
            }
            IPS_Sleep(100);
        }
        foreach ($pending as $probe) {
            $results[$probe['result']][] = $probe['label'] . ' · Gesendet, frische Rückmeldung fehlt';
        }
        $lines = ['Gerätetest mit gespeicherter Konfiguration'];
        foreach ($devices as $index => $device) {
            $lines[] = $device['name'] . ' · ' . $device['status'] . ' · ' . implode(' / ', $results[$index] ?? []);
        }
        return implode("\n", $lines);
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
            unset($state['market']);
            $energy = $this->energy();
            $today = new DateTimeImmutable('today');
            try {
                $market = ['rows' => $this->marketPrices($energy)];
            } catch (RuntimeException $error) {
                $market = ['error' => $error->getMessage()];
            }
            $this->updateExchangeRates($state, time(), $manual);
            $this->updateForecast($state, $today, $manual);
            $this->publish($state, $today, $energy, $market);
            $updated = json_encode($state, JSON_THROW_ON_ERROR);
            if ($updated !== $stored) {
                $this->WriteAttributeString('State', $updated);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function marketPrices(array $energy): array
    {
        if (!$energy['available']) {
            throw new RuntimeException('Unter Energie Manager und Netzanschluss eine Instanz auswählen.');
        }
        $market = $energy['market'];
        if ($market <= 0 || !IPS_VariableExists($market)) {
            throw new RuntimeException('Im Energie Manager unter Energiepreise die Marktdaten des Symcon-Strompreis-Moduls auswählen.');
        }
        if (IPS_GetParent($market) === $this->InstanceID) {
            throw new RuntimeException('Im Energie Manager sind die Bezugspreise der PV-Optimierung ausgewählt. Dort die Marktdaten des Symcon-Strompreis-Moduls auswählen.');
        }
        return EnergyManager::prices($market);
    }

    private function updateExchangeRates(array &$state, int $now, bool $manual): void
    {
        if ($this->ReadPropertyString('Currency') === 'EUR') {
            return;
        }
        $previous = $state['exchange'] ?? [];
        $delay = $manual ? 60 : (!empty($previous['error']) ? 900 : 21600);
        if ($now - ($previous['attempt'] ?? 0) < $delay) {
            return;
        }
        $state['exchange']['attempt'] = $now;
        try {
            $incoming = Providers::exchangeRates(Providers::get(self::ECB_RATES));
            if ($incoming['day'] > $now || $incoming['day'] < ($previous['day'] ?? 0)) {
                throw new RuntimeException('Die EZB-Antwort enthält ein unerwartetes Kursdatum.');
            }
            $state['exchange'] = $incoming + ['attempt' => $now];
        } catch (RuntimeException $error) {
            $state['exchange']['error'] = $error->getMessage();
        }
    }

    private function exchangeRate(array $exchange, string $currency, int $now): ?float
    {
        if ($currency === 'EUR') {
            return 1.0;
        }
        $day = $exchange['day'] ?? 0;
        $rate = $exchange['rates'][$currency] ?? null;
        return $day <= $now && $now - $day <= 7 * 86400 && is_numeric($rate) && is_finite((float) $rate) && $rate > 0
            ? (float) $rate : null;
    }

    private function exchangeMessage(array $exchange, string $currency): string
    {
        $message = 'Kein aktueller EZB-Referenzkurs für ' . $currency . ' verfügbar.';
        return isset($exchange['error']) ? $message . ' ' . $exchange['error'] : $message;
    }

    private function energy(): array
    {
        $energy = EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
        $key = $this->ReadPropertyInteger('BatterySelection');
        $soleBattery = count($energy['batteries']) === 1 ? array_key_first($energy['batteries']) : 0;
        if ($key === 0) {
            $key = $soleBattery;
        }
        $battery = $energy['batteries'][$key] ?? null;
        if ($battery !== null) {
            $explicit = [];
            $automatic = [];
            foreach ($this->batterySettings() as $row) {
                $source = (int) ($row['BatterySource'] ?? 0);
                if ($source === $key) {
                    $explicit[] = $row;
                } elseif ($source === 0 && $key === $soleBattery) {
                    $automatic[] = $row;
                }
            }
            $matches = $explicit ?: $automatic;
            $settings = count($matches) === 1 ? $matches[0] : [];
            $battery['configurationCount'] = count($matches);
            $instance = $battery['instance'];
            $goodWe = PlantBindings::isGoodWe($instance);
            $battery['nativeBinding'] = $goodWe && count($matches) === 1 && ($settings['BatteryControlMode'] ?? 'monitor') === 'monitor'
                ? GoodWeBattery::binding($instance) : null;
            $battery['binding'] = $this->batteryBinding($battery, $settings);
            if ($battery['binding'] === null && $this->ReadAttributeInteger('BatteryArbitrageState') === 1) {
                $battery['binding'] = $battery['nativeBinding'];
            }
            $battery['ready'] = BatteryControl::available($battery['binding']);
            $battery['chargeMax'] = $this->batteryLimit($instance, $settings, $goodWe, true);
            $battery['dischargeMax'] = $this->batteryLimit($instance, $settings, $goodWe, false);
        }
        $energy['battery'] = $battery;
        return $energy;
    }

    private function batterySettings(?string $draft = null): array
    {
        $rows = json_decode($draft ?? $this->ReadPropertyString('Batteries'), true);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private function batteryChoices(array $energy, int $edited = 0): array
    {
        $options = [['value' => 0, 'caption' => 'Automatisch bei genau einem Speicher']];
        foreach ($energy['batteries'] as $key => $battery) {
            $options[] = ['value' => $key, 'caption' => $this->batteryLabel($battery)];
        }
        $sources = [...array_column($this->batterySettings(), 'BatterySource'), $this->ReadPropertyInteger('BatterySelection'), $edited];
        foreach (array_unique(array_map('intval', $sources)) as $source) {
            if ($source !== 0 && !isset($energy['batteries'][$source])) {
                $options[] = ['value' => $source, 'caption' => 'Zuordnung fehlt im Energie Manager (#' . abs($source) . ')'];
            }
        }
        return $options;
    }

    private function batteryLabel(array $battery): string
    {
        $instance = $battery['instance'];
        return $instance > 0 ? IPS_GetLocation($instance) . ' (#' . $instance . ')'
            : $battery['name'] . ' · Ladezustand #' . abs($battery['key']);
    }

    private function batteryBinding(array $battery, array $settings): ?array
    {
        $mode = $settings['BatteryControlMode'] ?? 'monitor';
        if ($mode === 'auto') {
            return GoodWeBattery::binding($battery['instance']);
        }
        if (!in_array($mode, ['signed', 'mode'], true)) {
            return null;
        }
        $signed = $mode === 'signed';
        $power = (int) ($settings['BatteryPowerAction'] ?? 0);
        $modeVariable = $signed ? 0 : (int) ($settings['BatteryModeAction'] ?? 0);
        foreach ([$power, $modeVariable] as $id) {
            if ($id > 0 && IPS_VariableExists($id) && IPS_GetParent($id) === $this->InstanceID) {
                return null;
            }
        }
        return [
            'battery' => $battery['key'], 'mode' => $modeVariable, 'power' => $power, 'signed' => $signed,
            'idle' => $signed ? 0 : (int) ($settings['BatteryIdleMode'] ?? 0),
            'charge' => $signed ? 1 : (int) ($settings['BatteryChargeMode'] ?? 0),
            'discharge' => $signed ? -1 : (int) ($settings['BatteryDischargeMode'] ?? 0),
            'invert' => $signed && ($settings['BatteryPowerInvert'] ?? false),
        ];
    }

    private function batteryLimit(int $instance, array $settings, bool $goodWe, bool $charge): ?float
    {
        $mode = $settings['BatteryControlMode'] ?? 'monitor';
        $limit = $charge ? 'BatteryChargeLimitVariable' : 'BatteryDischargeLimitVariable';
        $configured = $mode === 'auto' ? 0 : (int) ($settings[$limit] ?? 0);
        if ($configured > 0) {
            return EnergyManager::number($configured);
        }
        if ($goodWe) {
            return EnergyManager::number(EnergyManager::ident($instance, $charge ? 'MaxLaden' : 'MaxEntladen'));
        }
        return (float) $this->ReadPropertyInteger($charge ? 'BatteryChargeMaximum' : 'BatteryDischargeMaximum');
    }

    private function forecastSources(DateTimeZone $zone, bool $includeDisabled = false): array
    {
        $sources = [];
        $limits = [];
        $duplicates = [];
        $location = ForecastSources::symconLocation();
        foreach (ForecastSources::rows($this->ReadPropertyString('SolarForecasts')) as $row) {
            $source = ForecastSources::fromRow($row, $zone, $location);
            $identity = substr($source['identity'], 0, 20);
            $duplicates[$identity] = ($duplicates[$identity] ?? 0) + 1;
            $source['ident'] = 'Forecast' . $identity . 'Source' . $duplicates[$identity];
            if (!$source['enabled'] && !$includeDisabled) {
                continue;
            }
            if ($source['enabled']) {
                $account = $source['account'];
                $limits[$account] = min($limits[$account] ?? $source['limit'], $source['limit']);
            }
            $sources[] = $source;
        }
        foreach ($sources as &$source) {
            $source['limit'] = $limits[$source['account']] ?? $source['limit'];
        }
        return $sources;
    }

    private function updateForecast(array &$state, DateTimeImmutable $today, bool $manual, bool $test = false): array
    {
        $sources = $this->forecastSources($today->getTimezone());
        $now = time();
        if (isset($state['forecastSources'])) {
            $state['forecastSources'] = array_filter($state['forecastSources'], static fn(array $cache): bool =>
                $now - max($cache['attempt'] ?? 0, $cache['updated'] ?? 0) < 7 * 86400);
        }
        if (isset($state['quota'])) {
            $state['quota'] = array_filter($state['quota'], static fn(array $usage): bool => $now - ($usage['attempt'] ?? 0) < 2 * 86400);
        }
        $attempts = array_column($state['forecastSources'] ?? [], 'attempt', 'key');
        usort($sources, static fn(array $a, array $b): int => ($attempts[$a['key']] ?? 0) <=> ($attempts[$b['key']] ?? 0));
        $messages = [];
        $fetched = false;
        foreach ($sources as $source) {
            $key = $source['key'];
            $state['forecastSources'][$key] ??= ['key' => $key];
            $cache = &$state['forecastSources'][$key];
            [$attempted, $message] = $this->updateForecastProvider($state, $cache, $today->getTimezone(), $source, $manual, $test || !$fetched);
            $fetched = $fetched || $attempted;
            $messages[] = $source['label'] . ' · ' . $message;
            unset($cache);
        }
        return $messages;
    }

    private function updateForecastProvider(array &$state, array &$cache, DateTimeZone $zone, array $source, bool $manual, bool $allowed): array
    {
        $issue = ForecastSources::credentialIssue($source);
        if ($issue !== '') {
            $cache['error'] = $issue;
            return [false, $issue];
        }
        $now = time();
        $daylight = null;
        if ($source['daylight']) {
            $localTime = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
            $daylight = ForecastSources::daylightWindow($localTime, ForecastSources::symconLocation(true));
            if ($daylight === null || $now < $daylight['start'] || $now >= $daylight['end']) {
                return [false, 'Abruf nur bei Tageslicht gemäss Symcon-Standort.'];
            }
        } elseif (!$manual) {
            if ($source['schedule'] === null) {
                return [false, 'Abrufzeit im Format HH:MM eintragen.'];
            }
            $localTime = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
            if (!ForecastSources::inWindow($source['schedule'], $localTime)) {
                return [false, 'Ausserhalb des Abruffensters.'];
            }
        }
        $day = gmdate('Y-m-d', $now);
        $usage = &$state['quota'][$source['account']];
        if (($usage['day'] ?? null) !== $day) {
            $usage = ['day' => $day, 'count' => 0, 'attempt' => $usage['attempt'] ?? 0];
        }
        $delay = match (true) {
            $daylight !== null => ForecastSources::intervalSeconds($source, $daylight),
            $manual && !$source['hourly'] => 60,
            $source['schedule'] === null => 3600,
            default => ForecastSources::intervalSeconds($source),
        };
        $attempt = $cache['attempt'] ?? $cache['updated'] ?? 0;
        if ($usage['count'] >= $source['limit'] || $now - $attempt < $delay || !$allowed) {
            $message = $usage['count'] >= $source['limit'] ? 'Tageslimit erreicht.' : 'Abruf wartet auf das nächste Intervall.';
            if (!empty($cache['error'])) {
                $message .= ' Letzter Abruf · ' . $cache['error'];
            } elseif (isset($cache['updated'])) {
                $message .= ' Letzter Abruf erfolgreich am ' . (new DateTimeImmutable('@' . $cache['updated']))->setTimezone($zone)->format('d.m. H:i') . '.';
            }
            return [false, $message];
        }
        $usage['count']++;
        $usage['attempt'] = $now;
        $cache['attempt'] = $now;
        // Reserve the request before I/O so an interrupted call still counts.
        $this->WriteAttributeString('State', json_encode($state, JSON_THROW_ON_ERROR));
        try {
            if ($source['provider'] === 'meteoblue') {
                $package = $source['hourly'] ? 'pvpro-1h,pvpro-day' : 'pvpro-day';
                $parameters = $source['parameters'] + ['apikey' => $source['token']];
                if ($source['hourly']) {
                    $parameters += ['tz' => $zone->getName(), 'timeformat' => 'iso8601'];
                }
                $body = Providers::get('https://my.meteoblue.com/packages/' . $package . '?'
                    . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
                $cache['rows'] = Providers::meteoblue($body, $zone, $source['field'], $source['unit']);
                $cache['updated'] = $now;
                if ($source['hourly']) {
                    $this->cacheMeteoblueHours($cache, Providers::meteoblueHourly($body, $zone), $zone, $now);
                } else {
                    unset($cache['hours'], $cache['hoursUpdated']);
                }
            } else {
                $url = 'https://api.solcast.com.au/rooftop_sites/' . rawurlencode($source['site']) . '/forecasts?format=json';
                $cache['rows'] = Providers::solcast(Providers::get($url, ['Authorization: Bearer ' . $source['token']]));
            }
            $cache['updated'] = $now;
            $cache['error'] = '';
            $count = count($cache['rows']) + count($cache['hours'] ?? []);
            return [true, $count === 1 ? 'API-Schlüssel akzeptiert · 1 Prognosewert empfangen.'
                : 'API-Schlüssel akzeptiert · ' . $count . ' Prognosewerte empfangen.'];
        } catch (RuntimeException $error) {
            $cache['error'] = match ($error->getCode()) {
                401 => 'API-Schlüssel abgelehnt (HTTP 401).',
                403 => 'Zugriff verweigert (HTTP 403). API-Schlüssel und Berechtigung für den Dienst prüfen.',
                429 => 'Der Anbieter meldet zu viele Anfragen (HTTP 429).',
                default => $error->getMessage(),
            };
            return [true, $cache['error']];
        }
    }

    private function cacheMeteoblueHours(array &$cache, array $rows, DateTimeZone $zone, int $now): void
    {
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0);
        if ($now - ($cache['hoursUpdated'] ?? 0) <= 36 * 3600) {
            // Keep the hours already elapsed when a new model run starts later in the day.
            $byStart = array_column($rows, null, 'start');
            foreach ($cache['hours'] ?? [] as $row) {
                if ($row['end'] > $today->getTimestamp() && $row['end'] <= $now) {
                    $byStart[$row['start']] ??= $row;
                }
            }
            ksort($byStart);
            $rows = array_values($byStart);
        }
        $cache['hours'] = $rows;
        $cache['hoursUpdated'] = $now;
    }

    private function publish(array &$state, DateTimeImmutable $today, array $energy, array $market): void
    {
        $now = time();
        $currency = $this->ReadPropertyString('Currency');
        $exchange = $state['exchange'] ?? [];
        $rate = $this->exchangeRate($exchange, $currency, $now);
        $price = null;
        $compensation = null;
        $purchasePrice = null;
        $purchasePrices = [];
        $graphPrices = [];
        $purchaseEnabled = $this->ReadPropertyBoolean('PurchasePriceEnabled');
        $purchaseAdder = $this->ReadPropertyFloat('PurchasePriceAdder');
        foreach ($market['rows'] ?? [] as $row) {
            $converted = $rate !== null
                ? $row['value'] / 1000 * $rate * $this->ReadPropertyFloat('PriceFactor') / 100 - $this->ReadPropertyFloat('PriceFee')
                : null;
            $purchase = $purchaseEnabled && $rate !== null && is_finite($purchaseAdder)
                ? $row['value'] / 1000 * $rate + $purchaseAdder : null;
            if ($row['start'] <= $now && $now < $row['end']) {
                $price = $row['value'];
                $compensation = $converted;
                $purchasePrice = $purchase;
            }
            if ($purchase !== null && $row['end'] > $now) {
                $purchasePrices[] = ['start' => $row['start'], 'end' => $row['end'], 'price' => round($purchase * 100, 4)];
            }
            if ($row['end'] > $now - 7200 && $row['start'] < $now + 48 * 3600) {
                $graphPrices[] = ['start' => $row['start'], 'end' => $row['end'], 'value' => $converted, 'spot' => $row['value']];
            }
        }

        $forecast = $this->forecastView($state, $today, $now);
        $mixedForecast = $forecast['mixed'];
        $hourlyForecast = $forecast['hourly'];
        $tomorrow = $mixedForecast[1]['value'];
        $forecastLabel = $forecast['label'];
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        $calibrationKey = $this->forecastCalibrationKey($this->forecastMeters($plants), $today->getTimezone(), $state);
        if ($tomorrow !== null) {
            $date = $today->modify('+1 day')->format('Y-m-d');
            $state['forecastJournal'][$date] = ['key' => $calibrationKey, 'value' => $tomorrow];
        }
        $correction = $this->forecastCorrection($calibrationKey);
        if ($correction !== 1.0) {
            $mixedForecast = $this->correctForecast($mixedForecast, $correction);
            $hourlyForecast = $this->correctForecast($hourlyForecast, $correction);
            $tomorrow = $mixedForecast[1]['value'];
            $forecastLabel .= ' · korrigiert';
        }
        $power = $this->measure($state, $plants, $now);
        $storageRule = $this->usesStorageRule();
        $batteryLevel = $storageRule ? $this->batteryLevel($energy) : null;
        $decision = $this->recommendation($compensation, $tomorrow, $batteryLevel);
        $energyOptions = $this->energyOptions($now, $today->getTimezone());
        $integration = $this->coordinateEnergy($state, $energy, $graphPrices, $compensation, $now, $energyOptions);
        $peakHint = $this->peakHint($graphPrices, $energyOptions, $today->getTimezone(), $now);
        $this->notifyPeak($state, $peakHint, $now);
        [$pvDecision, $goodWeFirst, $pvWait] = $this->stageCurtailment($state, $energy, $plants, $decision, $now, $integration['surplusChanging']);
        [$status, $plantStatuses] = $this->control($state, $plants, $pvDecision, $now, onlyGoodWe: $goodWeFirst);
        if ($pvWait !== '') {
            $status = $pvWait;
        }
        if ($pvDecision === false && $this->automaticControlEnabled() && $plants !== []) {
            $state['forecastCurtailment'][$today->format('Y-m-d')] = true;
        }
        $oldestForecast = $today->modify('-14 days')->format('Y-m-d');
        foreach (['forecastJournal', 'forecastCurtailment'] as $key) {
            $state[$key] = array_filter($state[$key] ?? [], static fn(string $date): bool => $date >= $oldestForecast, ARRAY_FILTER_USE_KEY);
        }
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
        $this->publishForecastVariables($mixedForecast, $forecast['series']);
        $this->SetValue('FeedInRecommended', $decision ?? false);
        $this->SetValue('RecommendationValid', $decision !== null);
        $details = array_map(static fn(array $plant): string => $plant['name'] . ' · ' . $plant['status'], $plantReadings);
        $this->SetValue('ControlStatus', implode("\n", [$status, ...$details]));
        $this->SetValue('IntegrationStatus', implode("\n", $integration['status']));
        $marketData = json_encode($purchasePrices, JSON_THROW_ON_ERROR);
        if ($marketData !== $this->GetValue('PurchaseMarketData')) {
            $this->SetValue('PurchaseMarketData', $marketData);
        }
        $forecastChartDays = $this->ReadPropertyInteger('ForecastChartDays');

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
            'batteryArbitrage' => $this->batteryArbitrageEnabled(),
            'batteryArbitrageReady' => $this->batteryArbitrageReady($energy),
            'batteryControl' => $batteryTarget === null ? null : GetValue($batteryTarget),
            'showBattery' => $purchaseEnabled || $this->ReadPropertyInteger('BatteryActionVariable') > 0,
            'purchasePrice' => $purchasePrice,
            'batteryMaximumPrice' => $this->batteryMaximumPrice(),
            'integration' => $this->ReadPropertyInteger('EnergyManagerInstance') > 0 ? [
                'import' => $energy['import'],
                'export' => $energy['export'],
                'importLimit' => $energyOptions['importLimit'],
                'purchase' => $energyOptions['purchase'],
                'status' => $integration['status'],
            ] : null,
            'peakHint' => $peakHint['text'] ?? null,
            'actual' => array_values($state['samples'] ?? []),
            'forecastPower' => $forecast['power'],
            'forecastLabel' => $forecastLabel,
            'forecastChart' => [
                'days' => in_array($forecastChartDays, [2, 3, 5, 7], true) ? $forecastChartDays : 5,
                'mixed' => $forecast['hasMix'] && $this->ReadPropertyBoolean('ShowForecastMix') ? [
                    'id' => 'mix', 'label' => $forecast['chartLabel'], 'rows' => $mixedForecast, 'hours' => $hourlyForecast,
                ] : null,
                'sources' => array_values(array_map(
                    static fn(array $series): array => array_intersect_key($series, array_flip(['id', 'label', 'rows', 'hours'])),
                    array_filter($forecast['series'], static fn(array $series): bool => $series['visible'])
                )),
            ],
            'prices' => $graphPrices,
            'marketError' => $market['error'] ?? ($rate !== null ? '' : $this->exchangeMessage($exchange, $currency)),
            'forecastError' => $forecast['error'] ?? '',
            'quota' => $forecast['quota'],
            'forecastSchedule' => $this->forecastDaylightStatus($state, (new DateTimeImmutable('@' . $now))->setTimezone($today->getTimezone())),
        ]);
    }

    private function forecastDaylightStatus(array $state, DateTimeImmutable $now): array
    {
        $sources = array_filter($this->forecastSources($now->getTimezone()), static fn(array $source): bool => $source['daylight']);
        if ($sources === []) {
            return [];
        }
        $location = ForecastSources::symconLocation(true);
        if ($location === null) {
            return ['Für den Tageslichtabruf Koordinaten unter Kern-Instanzen → Standort hinterlegen.'];
        }
        $windows = array_map(static fn(int $offset): ?array => ForecastSources::daylightWindow($now->modify('+' . $offset . ' days'), $location), [0, 1, 2]);
        $format = static fn(int $time, string $format): string => (new DateTimeImmutable('@' . $time))->setTimezone($now->getTimezone())->format($format);
        $lines = [$windows[0] === null ? 'Kein Tageslichtfenster heute' : 'Sonne heute '
            . $format($windows[0]['start'], 'H:i') . '–' . $format($windows[0]['end'], 'H:i')];
        foreach ($sources as $source) {
            $cache = $state['forecastSources'][$source['key']] ?? [];
            $attempt = $cache['attempt'] ?? $cache['updated'] ?? 0;
            $quota = $state['quota'][$source['account']] ?? [];
            $caption = $source['label'] . ' · ' . ($source['interval'] > 0 ? 'alle ' . $source['interval'] . ' min' : 'nach Tageslimit verteilt');
            foreach (array_filter($windows) as $window) {
                $candidate = max($window['start'], $now->getTimestamp(), $attempt + ForecastSources::intervalSeconds($source, $window));
                if (($quota['day'] ?? '') === gmdate('Y-m-d', $candidate) && ($quota['count'] ?? 0) >= $source['limit']) {
                    $candidate = (new DateTimeImmutable('@' . $candidate))->setTime(0, 0)->modify('+1 day')->getTimestamp();
                }
                if ($candidate < $window['end']) {
                    $caption .= ' · Nächster Abruf ' . $format($candidate, 'd.m. H:i');
                    break;
                }
            }
            $lines[] = $caption;
        }
        return $lines;
    }

    private function forecastView(array $state, DateTimeImmutable $today, int $now): array
    {
        $days = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $days[] = $today->modify('+' . $offset . ' days');
        }
        $sources = $this->forecastSources($today->getTimezone(), true);
        $hourSlots = [];
        if (array_filter($sources, static fn(array $source): bool => $source['enabled'] && $source['hourly']) !== []) {
            $end = $days[2]->getTimestamp();
            for ($start = $days[0]->getTimestamp(); $start < $end; $start += 3600) {
                $hourSlots[] = ['start' => $start, 'end' => min($start + 3600, $end)];
            }
        }
        $series = [];
        $power = ['label' => '', 'rows' => []];
        $selected = null;
        $weightedLabels = [];
        $areas = [];
        $errors = [];
        foreach ($sources as $source) {
            $enabled = $source['enabled'];
            $visible = $enabled && $source['chart'];
            $cache = $state['forecastSources'][$source['key']] ?? [];
            $rows = $enabled && $now - ($cache['updated'] ?? 0) <= 36 * 3600 ? $cache['rows'] ?? [] : [];
            $weight = $enabled && is_finite($source['weight']) && $source['weight'] > 0 ? $source['weight'] : 0.0;
            $daily = $source['provider'] === 'meteoblue';
            $intervals = !$daily ? $rows : [];
            if ($enabled && $source['hourly'] && $now - ($cache['hoursUpdated'] ?? 0) <= 36 * 3600) {
                $intervals = $cache['hours'] ?? [];
            }
            $series[] = [
                'id' => $source['ident'], 'label' => $source['label'], 'visible' => $visible, 'weight' => $weight,
                'rows' => array_map(static fn(DateTimeImmutable $day): array => [
                    'start' => $day->getTimestamp(), 'end' => $day->modify('+1 day')->getTimestamp(),
                    'value' => Providers::dayEnergy($rows, $day, $daily),
                ], $days),
                'hours' => array_map(static function (array $slot) use ($intervals): array {
                    $duration = $slot['end'] - $slot['start'];
                    $energy = Providers::intervalEnergy($intervals, $slot['start'], $slot['end']);
                    return $slot + ['value' => $energy === null ? null : $energy * 3600 / $duration];
                }, $hourSlots),
            ];
            if ($weight > 0) {
                $weightedLabels[] = $source['label'];
                $areas[$source['area']][] = array_key_last($series);
            }
            if ($enabled) {
                $selected ??= $source;
            }
            if ($visible && $source['provider'] === 'solcast' && $rows !== [] && $power['rows'] === []) {
                $power = ['label' => $source['label'], 'rows' => $rows];
                $selected = $source;
            }
            if ($enabled && !empty($cache['error'])) {
                $errors[] = $source['label'] . ' · ' . $cache['error'];
            }
        }
        $overlap = count($areas) > 1 && isset($areas['']);
        if ($overlap) {
            $errors[] = self::OVERLAPPING_FORECAST_AREAS;
        }
        $mixed = [];
        foreach ($days as $offset => $day) {
            $mixed[] = [
                'start' => $day->getTimestamp(), 'end' => $day->modify('+1 day')->getTimestamp(),
                'value' => $overlap ? null : $this->forecastTotal($areas, $series, $offset, 'rows'),
            ];
        }
        $hourly = [];
        foreach ($hourSlots as $index => $slot) {
            $hourly[] = $slot + ['value' => $overlap ? null : $this->forecastTotal($areas, $series, $index, 'hours')];
        }
        $quota = $state['quota'][$selected['account'] ?? ''] ?? [];
        return [
            'mixed' => $mixed, 'hourly' => $hourly, 'series' => $series, 'power' => $power, 'hasMix' => $weightedLabels !== [],
            'chartLabel' => count($areas) === 1 && count($weightedLabels) > 1 ? 'Mischprognose' : 'Solarprognose gesamt',
            'label' => match (true) {
                $overlap => 'Anlagenzuordnung prüfen',
                count($areas) > 1 => 'Summe der Teilanlagen',
                $weightedLabels === [] => 'Keine aktive Quelle für die Solarprognose',
                count($weightedLabels) === 1 => $weightedLabels[0],
                default => 'Gewichtete Mischprognose',
            },
            'error' => implode(' · ', $errors),
            'quota' => $selected === null ? null : [
                'used' => ($quota['day'] ?? '') === gmdate('Y-m-d', $now) ? $quota['count'] : 0,
                'limit' => $selected['limit'],
            ],
        ];
    }

    private function correctForecast(array $rows, float $factor): array
    {
        foreach ($rows as &$row) {
            if ($row['value'] !== null) {
                $row['value'] *= $factor;
            }
        }
        return $rows;
    }

    private function forecastTotal(array $areas, array $series, int $index, string $period): ?float
    {
        if ($areas === []) {
            return null;
        }
        $total = 0.0;
        foreach ($areas as $members) {
            $weighted = $weights = 0.0;
            foreach ($members as $member) {
                $source = $series[$member];
                $value = $source[$period][$index]['value'];
                if ($value !== null) {
                    $weighted += $value * $source['weight'];
                    $weights += $source['weight'];
                }
            }
            if ($weights === 0.0) {
                return null;
            }
            $total += $weighted / $weights;
        }
        return $total;
    }

    private function publishForecastVariables(array $mixed, array $series): void
    {
        $previous = json_decode($this->ReadAttributeString('ForecastVariableSources'), true) ?? [];
        $registered = [];
        foreach ($series as $index => $source) {
            $registered[$source['id']] = [$source['label'], $index];
        }
        // A removed source's outputs stay available to existing links and archive queries.
        foreach (array_keys(array_diff_key($previous, $registered)) as $id) {
            foreach (self::FORECAST_DAYS as [,, $availableIdent]) {
                $this->SetValue($id . $availableIdent, false);
            }
        }
        foreach (self::FORECAST_DAYS as $offset => [$day, $valueIdent, $availableIdent]) {
            $value = $mixed[$offset]['value'];
            $this->SetValue($valueIdent, $value ?? 0.0);
            $this->SetValue($availableIdent, $value !== null);
            foreach ($series as $index => $source) {
                $id = $source['id'];
                if (($previous[$id] ?? null) !== $registered[$id]) {
                    $position = 200 + $index * 60 + $offset * 20;
                    $label = $source['label'] . ' · ' . $day;
                    $this->RegisterVariableFloat($id . $valueIdent, $label . ' (kWh)', '', $position);
                    $this->RegisterVariableBoolean($id . $availableIdent, $label . ' verfügbar', '', $position + 10);
                }
                $value = $source['rows'][$offset]['value'];
                $this->SetValue($id . $valueIdent, $value ?? 0.0);
                $this->SetValue($id . $availableIdent, $value !== null);
            }
        }
        if ($previous !== $registered) {
            $this->WriteAttributeString('ForecastVariableSources', json_encode($registered, JSON_THROW_ON_ERROR));
        }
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

    private function forecastMeters(array $plants): array
    {
        $meters = [];
        if ($plants === []) {
            $id = $this->ReadPropertyInteger('PowerVariable');
            return $id > 0 ? [$id => $this->ReadPropertyString('PowerUnit')] : [];
        }
        foreach ($plants as $plant) {
            $id = $plant['power'];
            if ($id <= 0 || ($meters[$id] ?? $plant['unit']) !== $plant['unit']) {
                return [];
            }
            $meters[$id] = $plant['unit'];
        }
        ksort($meters);
        return $meters;
    }

    private function forecastCalibrationKey(array $meters, DateTimeZone $zone, array $state): string
    {
        $signature = ForecastSources::signature(ForecastSources::rows($this->ReadPropertyString('SolarForecasts')), $zone, ForecastSources::symconLocation());
        $legacy = $state['legacyForecastCalibration'] ?? [];
        if (($legacy['signature'] ?? '') === json_encode($signature, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) {
            $fields = json_decode($legacy['fields'], true, 512, JSON_THROW_ON_ERROR);
            return hash('sha256', serialize([$meters, $zone->getName(), ...$fields]));
        }
        return hash('sha256', serialize([$meters, $zone->getName(), $signature]));
    }

    private function forecastCorrection(string $key): float
    {
        $current = json_decode($this->ReadAttributeString('ForecastCalibration'), true) ?? [];
        return ($current['key'] ?? '') === $key ? (float) ($current['factor'] ?? 1.0) : 1.0;
    }

    private function forecastCalibrationSummary(): string
    {
        $current = json_decode($this->ReadAttributeString('ForecastCalibration'), true) ?? [];
        return isset($current['date']) ? sprintf('Korrekturfaktor %.3f · %s · %d Vergleichstage', $current['factor'], $current['date'], $current['count'])
            : 'Korrekturfaktor 1,00';
    }

    private function plantSettings(array $energy, bool $merge = false): array
    {
        $configuration = $this->ReadPropertyString('Plants');
        $decoded = json_decode($configuration, true);
        $rows = is_array($decoded) ? $decoded : [];
        if ($rows !== [] && !$merge) {
            return $rows;
        }
        $used = array_column(PlantBindings::resolve($configuration, $this->InstanceID), 'power');
        foreach ($energy['plants'] as $plant) {
            $power = (int) ($plant['VariableID'] ?? 0);
            if ($power > 0 && !in_array($power, $used, true) && IPS_VariableExists($power) && IPS_GetParent($power) !== $this->InstanceID) {
                $rows[] = ['Instance' => IPS_GetParent($power), 'Mode' => 'monitor', 'Power' => $power, 'Unit' => 'w', 'Target' => 0, 'Normal' => 0, 'Restricted' => 0];
                $used[] = $power;
            }
        }
        return $rows;
    }

    private function purchaseTariff(): array
    {
        $split = $this->ReadPropertyString('PurchaseTariffInput') === 'split';
        return [
            'split' => $split,
            'highEnergy' => $this->ReadPropertyFloat($split ? 'FixedPurchasePrice' : 'PurchaseTotalPrice'),
            'highGrid' => $split ? $this->ReadPropertyFloat('FixedGridPrice') : 0,
            'lowEnergy' => $this->ReadPropertyFloat($split ? 'OffPeakPurchasePrice' : 'OffPeakTotalPrice'),
            'lowGrid' => $split ? $this->ReadPropertyFloat('OffPeakGridPrice') : 0,
            'dual' => $this->ReadPropertyBoolean('DualTariff'),
            'start' => trim($this->ReadPropertyString('OffPeakStart')),
            'end' => trim($this->ReadPropertyString('OffPeakEnd')),
            'weekends' => $this->ReadPropertyBoolean('OffPeakWeekends'),
        ];
    }

    private function energyOptions(int $now, DateTimeZone $zone): array
    {
        $tariff = $this->purchaseTariff();
        $purchase = PurchaseTariff::at($now, $zone, $tariff);
        $nextCheaper = $purchase === null ? null : PurchaseTariff::nextCheaper($now, $zone, $tariff, $purchase['total']);
        if ($purchase !== null) {
            $purchase['split'] = $tariff['split'];
        }
        $fixed = $tariff['highEnergy'] + $tariff['highGrid'];
        $low = $tariff['lowEnergy'] + $tariff['lowGrid'];
        return [
            'enabled' => $this->batteryArbitrageEnabled(),
            'purchase' => isset($purchase['total']) ? $purchase : null,
            'cost' => $purchase['total'] ?? null,
            'saleCost' => $tariff['dual'] ? max($fixed, $low) : $fixed,
            'nextCheaper' => $nextCheaper,
            'efficiency' => min(1.0, $this->ReadPropertyFloat('BatteryEfficiency') / 100),
            'minimumSale' => $this->ReadPropertyFloat('MinimumSalePrice'),
            'margin' => max(0, $this->ReadPropertyFloat('MinimumBatteryMargin')),
            'maxCharge' => max(0, min(10000, $this->ReadPropertyInteger('BatteryChargeMaximum'))),
            'maxDischarge' => max(0, min(10000, $this->ReadPropertyInteger('BatteryDischargeMaximum'))),
            'reserve' => max(0, min(100, $this->ReadPropertyFloat('BatteryReserve'))),
            'target' => max(0, min(100, $this->ReadPropertyFloat('BatteryTarget'))),
            'lookahead' => max(1, min(48, $this->ReadPropertyInteger('BatteryLookahead'))),
            'importLimit' => $this->ReadPropertyBoolean('ImportLimitEnabled') ? max(0, $this->ReadPropertyInteger('MaximumGridImport')) : null,
            'headroom' => max(0, $this->ReadPropertyInteger('ImportHeadroom')),
            'surplus' => $this->ReadPropertyBoolean('AllowSurplusLoads'),
        ];
    }

    private function selectedLoads(array $energy): array
    {
        $selected = [];
        foreach ($this->managedLoadSettings() as $row) {
            $id = (int) ($row['ModeVariable'] ?? 0);
            if (!isset($energy['loads'][$id])) {
                continue;
            }
            $power = (float) ($row['RatedPower'] ?? 0);
            $nominal = $energy['loads'][$id]['nominal'];
            $selected[$id] = [
                'shed' => (bool) ($row['Shed'] ?? false),
                'surplus' => (bool) ($row['Surplus'] ?? false),
                'watts' => max(is_finite($power) ? $power : 0, is_finite($nominal) ? $nominal : 0, 0),
            ];
        }
        return $selected;
    }

    private function managedLoadSettings(?string $draft = null): array
    {
        $rows = json_decode($draft ?? $this->ReadPropertyString('ManagedLoads'), true);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private function managedLoadChoices(array $energy): array
    {
        $options = [0 => 'Verbraucher auswählen'];
        foreach ($energy['loads'] as $id => $load) {
            if ($load['controllable']) {
                $options[$id] = $load['name'];
            }
        }
        foreach ($this->managedLoadSettings() as $row) {
            $id = (int) ($row['ModeVariable'] ?? 0);
            $options[$id] ??= 'Zuordnung prüfen (#' . $id . ')';
        }
        $choices = [];
        foreach ($options as $value => $caption) {
            $choices[] = ['value' => $value, 'caption' => $caption];
        }
        return $choices;
    }

    private function peakHint(array $prices, array $options, DateTimeZone $zone, int $now): ?array
    {
        if ($options['cost'] === null || $options['efficiency'] <= 0) {
            return null;
        }
        $minimum = max($options['minimumSale'], $options['cost'] / $options['efficiency'] + $options['margin']);
        $window = null;
        foreach ($prices as $row) {
            if ($row['start'] <= $now || $row['start'] > $now + $options['lookahead'] * 3600) {
                continue;
            }
            if ($row['value'] === null || $row['value'] < $minimum || ($window !== null && $row['start'] !== $window['end'])) {
                if ($window !== null) {
                    break;
                }
                continue;
            }
            $window = $window === null ? $row : [
                'start' => $window['start'], 'end' => $row['end'], 'value' => max($window['value'], $row['value']),
            ];
        }
        if ($window === null) {
            return null;
        }
        $from = (new DateTimeImmutable('@' . $window['start']))->setTimezone($zone)->format('d.m. H:i');
        $to = (new DateTimeImmutable('@' . $window['end']))->setTimezone($zone)->format('H:i');
        return [
            'start' => $window['start'],
            'end' => $window['end'],
            'text' => sprintf(
                '%s bis %s Uhr · Vergütung bis %.4f %s/kWh · berechnete Schwelle %.4f',
                $from, $to, $window['value'], $this->ReadPropertyString('Currency'), $minimum
            ),
        ];
    }

    private function peakPushTargets(): array
    {
        $rows = json_decode($this->ReadPropertyString('PeakPushVisualizations'), true);
        $targets = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ($row['Enabled'] ?? false) {
                $targets[(int) ($row['Instance'] ?? 0)] = true;
            }
        }
        return array_keys($targets);
    }

    private function peakVisualizationAvailable(int $id): bool
    {
        return $id > 0 && IPS_InstanceExists($id) && function_exists('VISU_PostNotification')
            && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::TILE_VISUALIZATION;
    }

    private function notifyPeak(array &$state, ?array $hint, int $now): void
    {
        if ($hint === null || !$this->ReadPropertyBoolean('PeakPushEnabled')
            || $hint['start'] - $now > $this->ReadPropertyInteger('PeakPushHours') * 3600) {
            return;
        }
        $deliveries = array_filter($state['pushTargets'] ?? [], static fn(array $record): bool =>
            ($record['until'] ?? 0) > $now || $now - ($record['attempt'] ?? 0) < 900);
        foreach ($this->peakPushTargets() as $target) {
            $record = $deliveries[$target] ?? [];
            if ($hint['start'] < ($record['until'] ?? 0) || $now - ($record['attempt'] ?? 0) < 900
                || !$this->peakVisualizationAvailable($target)) {
                continue;
            }
            $deliveries[$target]['attempt'] = $now;
            try {
                if (@VISU_PostNotification($target, 'PV-Preisfenster', $hint['text'], 'Info', $this->InstanceID) !== false) {
                    $deliveries[$target]['until'] = $hint['end'];
                }
            } catch (Throwable $error) {
                $this->SendDebug('PV-Preisfenster #' . $target, $error->getMessage(), 0);
            }
        }
        $state['pushTargets'] = $deliveries;
    }

    private function coordinateEnergy(array &$state, array $energy, array $prices, ?float $price, int $now, array $options): array
    {
        $owner = $state['batteryCommand'] ?? [];
        $battery = $energy['battery'];
        $cost = $state['recentBatteryCharge'] ?? [];
        $currency = $this->ReadPropertyString('Currency');
        $binding = $battery['binding'] ?? null;
        $ownsCharge = ($owner['watts'] ?? 0) > 0 && $binding !== null
            && ($owner['binding'] ?? GoodWeBattery::binding($owner['instance'] ?? 0)) === $binding;
        if ($battery !== null && $battery['soc'] !== null) {
            if (($cost['battery'] ?? $cost['instance'] ?? 0) !== $battery['key'] || ($cost['currency'] ?? '') !== $currency
                || $battery['soc'] < ($cost['startSoc'] ?? 0)) {
                $cost = [];
            }
            if ($cost !== [] && $ownsCharge && $battery['power'] > 0 && $options['cost'] !== null
                && BatteryControl::current($binding) === (float) BatteryControl::authority($binding, $owner['watts'])) {
                $cost['price'] = max($cost['price'], $options['cost']);
                $cost['chargedUpTo'] = max($cost['chargedUpTo'], $battery['soc']);
            }
        }
        $options['recentCharge'] = $cost === [] ? null : $cost;
        [$watts, $batteryStatus] = EnergyPlan::battery($energy, $prices, $price, $options, $now, $ownsCharge);
        $actionStatus = $this->applyBatteryPlan($state, $energy, $watts, $now);
        if ($cost === [] && $watts > 0 && ($state['batteryCommand']['watts'] ?? 0) > 0 && $battery !== null) {
            $cost = [
                'battery' => $battery['key'], 'currency' => $currency, 'price' => $options['cost'],
                'startSoc' => $battery['soc'], 'chargedUpTo' => $battery['soc'],
            ];
        }
        if ($cost !== [] && $watts <= 0 && $battery !== null && $battery['soc'] !== null
            && $battery['soc'] <= $cost['startSoc']) {
            $cost = [];
        }
        $state['recentBatteryCharge'] = $cost;
        $status = [$batteryStatus . ($actionStatus === '' ? '' : ' · ' . $actionStatus)];

        $selection = $this->selectedLoads($energy);
        $owned = $state['managedLoads'] ?? [];
        foreach ($owned as $id => $record) {
            if ($record['set'] === EnergyManager::LOAD_AUTOMATIC || !IPS_VariableExists($id)) {
                unset($owned[$id]);
                continue;
            }
            if (!isset($energy['loads'][$id]) && EnergyManager::loadActionAvailable($id, $record['manager'] ?? 0)) {
                $mode = EnergyManager::number($id);
                $energy['loads'][$id] = ['name' => IPS_GetName($id), 'mode' => $mode === null ? null : (int) $mode,
                    'power' => null, 'controllable' => true, 'condition' => false, 'locked' => false];
            }
            $current = $energy['loads'][$id]['mode'] ?? null;
            if ($current !== null && $current !== $record['set'] && $now - $record['at'] >= 45) {
                unset($owned[$id]);
            } elseif ($current !== null && $current !== $record['set']) {
                unset($selection[$id]);
            }
        }
        $loadOptions = [
            'limit' => $options['importLimit'], 'headroom' => $options['headroom'], 'surplus' => $options['surplus'],
            'settling' => $now - ($state['loadChangedAt'] ?? 0) < 45 || $watts > max(0, $owner['watts'] ?? 0),
        ];
        $loadPlan = EnergyPlan::loads($energy, $selection, $owned, $loadOptions, $price);
        $surplusChanging = false;
        if ($loadPlan !== []) {
            $id = $loadPlan['id'];
            $name = $energy['loads'][$id]['name'];
            $manager = $owned[$id]['manager'] ?? $this->ReadPropertyInteger('EnergyManagerInstance');
            $accepted = false;
            $attempted = false;
            try {
                $expected = $energy['loads'][$id]['mode'];
                if (EnergyManager::loadActionAvailable($id, $manager) && EnergyManager::number($id) === (float) $expected) {
                    $attempted = true;
                    $accepted = @RequestAction($id, $loadPlan['mode']);
                }
            } catch (Throwable) {
                // The mode is read back below in case the change took effect before the error.
            }
            $applied = EnergyManager::number($id) === (float) $loadPlan['mode'];
            if ($attempted && ($accepted || $applied)) {
                $status[] = $name . ' · ' . $loadPlan['reason'];
                $state['loadChangedAt'] = $now;
                $surplusChanging = $loadPlan['mode'] === EnergyManager::LOAD_ACTIVE;
                if ($loadPlan['restore']) {
                    if ($applied) {
                        unset($owned[$id]);
                    }
                } else {
                    $owned[$id] = [
                        'set' => $loadPlan['mode'], 'manager' => $manager,
                        'watts' => max($selection[$id]['watts'], $energy['loads'][$id]['power'] ?? 0),
                        'at' => $now,
                    ];
                }
            } else {
                $status[] = $name . ' · Energie Manager hat die Aktion nicht angenommen';
            }
        }
        $state['managedLoads'] = $owned;

        if ($options['importLimit'] !== null && $energy['import'] === null) {
            $status[] = 'Netzbezugsgrenze · Netzzähler fehlt';
        } elseif ($options['importLimit'] !== null && $energy['import'] > $options['importLimit']) {
            $status[] = 'Netzbezugsgrenze überschritten';
        }
        foreach ($energy['loads'] as $load) {
            if (($load['power'] ?? 0) > 50) {
                $status[] = $load['name'] . ' · ' . round($load['power']) . ' W';
            }
        }
        return ['status' => $status, 'surplusChanging' => $surplusChanging];
    }

    private function applyBatteryPlan(array &$state, array $energy, int $watts, int $now): string
    {
        $previous = $state['batteryCommand'] ?? [];
        if ($previous === [] && $watts === 0) {
            return '';
        }
        $selected = $energy['battery']['binding'] ?? null;
        $binding = $previous === [] ? $selected : ($previous['binding'] ?? GoodWeBattery::binding($previous['instance']));
        if ($binding !== $selected) {
            $watts = 0;
        }
        if ($binding !== null && ($energy['batteries'][$binding['battery']]['direct'] ?? false)) {
            unset($state['batteryCommand']);
            return 'Der Energie Manager hat die Speichersteuerung übernommen';
        }
        if (!BatteryControl::available($binding)) {
            return 'Speicher-Stellvariablen fehlen oder sind ungültig';
        }
        $current = BatteryControl::current($binding);
        if ($current === null) {
            return 'Aktueller Speicher-Stellwert fehlt';
        }
        $idle = (float) BatteryControl::authority($binding, 0);
        $ownedValues = $previous['values'] ?? $previous['modes'] ?? [];
        if ($current !== $idle && !in_array($current, array_map('floatval', $ownedValues), true)) {
            unset($state['batteryCommand']);
            return 'Andere Speichersteuerung hat Vorrang';
        }
        $message = $watts === 0 ? 'Speicher auf Normalbetrieb zurückgesetzt'
            : abs($watts) . ' W ' . ($watts > 0 ? 'Ladeleistung' : 'Entladeleistung') . ' angefordert';
        if (($previous['watts'] ?? null) === $watts && $now - ($previous['attempt'] ?? 0) < 30) {
            return $previous['status'];
        }

        $state['batteryCommand'] = [
            'binding' => $binding,
            'watts' => $watts,
            'values' => array_unique([$current, BatteryControl::authority($binding, $watts)]),
            'attempt' => $now,
            'status' => $message,
        ];
        try {
            BatteryControl::apply($binding, $watts);
            if ($watts === 0) {
                unset($state['batteryCommand']);
            }
            return $message;
        } catch (Throwable $error) {
            $state['batteryCommand']['status'] = $error->getMessage();
            return $error->getMessage();
        }
    }

    private function stageCurtailment(array &$state, array $energy, array $plants, ?bool $decision, int $now, bool $surplusChanging): array
    {
        $linked = $this->ReadPropertyInteger('EnergyManagerInstance') > 0;
        if ($decision !== false || !$this->usesStorageRule() || !$linked || !$this->automaticControlEnabled()) {
            unset($state['pvCurtailment'], $state['surplusAt']);
            return [$decision, false, ''];
        }
        if ($energy['export'] === null) {
            return [null, false, 'PV-Abregelung wartet auf den Netzzähler'];
        }
        if ($surplusChanging) {
            $state['surplusAt'] = $now;
        }
        $stage = $state['pvCurtailment'] ?? [];
        if ($stage === []) {
            if ($energy['export'] <= 50) {
                return [null, false, 'Keine relevante Netzeinspeisung zum Abregeln'];
            }
            if ($now - ($state['surplusAt'] ?? 0) < 45) {
                return [null, false, 'Energie Manager erhält Zeit für zusätzliche Überschussnutzung'];
            }
            foreach ($plants as $plant) {
                if ($plant['goodWe'] && $plant['mode'] === 'native' && $plant['target'] > 0 && $plant['guard'] > 0
                    && IPS_VariableExists($plant['guard']) && GetValue($plant['guard']) === true) {
                    $stage = ['start' => $now, 'all' => false];
                    break;
                }
            }
            $stage = $stage === [] ? ['start' => $now, 'all' => true] : $stage;
        }
        if ($now - $stage['start'] >= 45 && $energy['export'] > 50) {
            $stage['all'] = true;
        }
        $state['pvCurtailment'] = $stage;
        return [false, !$stage['all'], ''];
    }

    private function automaticControlEnabled(): bool
    {
        $state = $this->ReadAttributeInteger('AutomaticControlState');
        return $state === -1 ? $this->ReadPropertyBoolean('AutomaticControl') : $state === 1;
    }

    private function batteryArbitrageEnabled(): bool
    {
        $state = $this->ReadAttributeInteger('BatteryArbitrageState');
        return $state === -1 ? $this->ReadPropertyBoolean('BatteryArbitrage') : $state === 1;
    }

    private function batteryArbitrageReady(array $energy): bool
    {
        $battery = $energy['battery'];
        return $battery !== null && !$battery['direct'] && $battery['configurationCount'] === 1
            && ($battery['ready'] || BatteryControl::available($battery['nativeBinding']));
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
        return $parent > 0 && IPS_InstanceExists($parent) && IPS_GetInstance($parent)['ModuleInfo']['ModuleID'] === EnergyManager::MODULE_ID;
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

    private function batteryLevel(array $energy): ?float
    {
        $id = $this->ReadPropertyInteger('BatteryLevelVariable');
        if ($id <= 0) {
            return $energy['battery']['soc'] ?? null;
        }
        if (!IPS_VariableExists($id) || IPS_GetParent($id) === $this->InstanceID) {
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

    private function control(array &$state, array $plants, ?bool $decision, int $now, bool $simulate = false, bool $onlyGoodWe = false): array
    {
        $description = match ($decision) {
            true => 'Einspeisung empfohlen',
            false => 'Einspeisung nicht empfohlen',
            null => 'Regeldaten fehlen',
        };
        if (!$simulate && !$this->automaticControlEnabled()) {
            unset($state['control']);
            $release = $this->restorePVSetpoints($now);
            return [$description . ($release !== '' ? ' · ' . $release : ($plants === [] ? ' · Automatik aus' : '')), []];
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
            } elseif ($onlyGoodWe && !$plant['goodWe']) {
                $statuses[$index] = 'GoodWe begrenzt zuerst';
                if (isset($previous[$target])) {
                    $commands[$target] = $previous[$target];
                }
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
            $integer = $variable['VariableType'] === 1;
            if (!$this->validPVLimits($plant, $integer)) {
                $command = [];
                return 'Normalwert und reduziertes Limit prüfen';
            }
            $limit = $allow ? $plant['normal'] : $plant['restricted'];
            $value = $integer ? (int) $limit : $limit;
            $label = ($allow ? 'Normales Limit ' : 'Reduziertes Limit ') . $value . $plant['limitUnit'];
        }
        if ($simulate) {
            return $label . ' würde angefordert';
        }
        $current = GetValue($target);
        $matches = $this->samePVSetpoint($current, $value);
        if ($matches && (($command['last'] ?? null) === $value || (!$legacy && $variable['VariableUpdated'] > 0))) {
            return $legacy ? $label . ' angefordert' : $label . ' in Symcon';
        }
        if (($command['requested'] ?? null) === $value && $now - ($command['attempt'] ?? 0) < 60) {
            return $command['status'];
        }
        if ($variable['VariableUpdated'] <= 0 || ($binary ? !is_bool($current) : !is_numeric($current) || !is_finite((float) $current))) {
            return 'Aktueller Stellwert für die spätere Rückgabe fehlt';
        }
        $command['requested'] = $value;
        $command['attempt'] = $now;
        $this->rememberPVSetpoint($target, $guard, $current, $value, $now);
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

    private function validPVLimits(array $plant, bool $integer): bool
    {
        $normal = $plant['normal'];
        $restricted = $plant['restricted'];
        $maximum = $plant['maximum'] ?? ($integer ? PHP_INT_MAX : INF);
        return is_finite($normal) && is_finite($restricted) && $restricted >= 0 && $normal > $restricted && $normal <= $maximum
            && (!$integer || ($normal < PHP_INT_MAX && floor($normal) === $normal && floor($restricted) === $restricted));
    }

    private function samePVSetpoint(mixed $actual, mixed $expected): bool
    {
        return is_bool($expected) ? $actual === $expected
            : is_numeric($actual) && is_numeric($expected) && abs((float) $actual - (float) $expected) < 0.000001;
    }

    private function rememberPVSetpoint(int $target, ?int $guard, mixed $current, bool|int|float $value, int $now): void
    {
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        $previous = $owned[$target] ?? null;
        $stillOwned = $previous !== null && ($this->samePVSetpoint($current, $previous['original'])
            || $this->samePVSetpoint($current, $previous['requested']) || $this->samePVSetpoint($current, $previous['observed']));
        $owned[$target] = ['guard' => $guard, 'original' => $stillOwned ? $previous['original'] : $current,
            'observed' => $current, 'requested' => $value, 'attempt' => $now];
        // Save the original setting before issuing the command so an interrupted update can still hand it back.
        $this->WriteAttributeString('PVControlOwnership', json_encode($owned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function restorePVSetpoints(int $now): string
    {
        $stored = $this->ReadAttributeString('PVControlOwnership');
        $owned = json_decode($stored, true) ?? [];
        $restored = false;
        foreach ($owned as $target => &$control) {
            $guard = $control['guard'];
            if (!BatteryControl::actionAvailable($target, [0, 1, 2]) || IPS_GetParent($target) === $this->InstanceID
                || ($guard !== null && (!IPS_VariableExists($guard) || GetValue($guard) !== true))) {
                unset($owned[$target]);
                continue;
            }
            $current = GetValue($target);
            if ($this->samePVSetpoint($current, $control['original'])) {
                if (isset($control['restoreAttempt']) || $now - $control['attempt'] >= 60) {
                    unset($owned[$target]);
                }
                continue;
            }
            if (!$this->samePVSetpoint($current, $control['requested']) && !$this->samePVSetpoint($current, $control['observed'])) {
                unset($owned[$target]);
                continue;
            }
            if ($now - ($control['restoreAttempt'] ?? 0) < 60) {
                continue;
            }
            $control['restoreAttempt'] = $now;
            try {
                @RequestAction($target, $control['original']);
            } catch (Throwable) {
                // Keep the ownership record so the next timer can retry a failed handoff.
            }
            if ($this->samePVSetpoint(GetValue($target), $control['original'])) {
                $restored = true;
                unset($owned[$target]);
            }
        }
        unset($control);
        $updated = json_encode($owned === [] ? (object) [] : $owned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($updated !== $stored) {
            $this->WriteAttributeString('PVControlOwnership', $updated);
        }
        return $owned !== [] ? 'PV-Rückgabe wartet auf Rückmeldung' : ($restored ? 'PV-Stellwerte zurückgegeben' : '');
    }
}
