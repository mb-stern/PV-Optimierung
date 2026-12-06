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

use PVOptimization\BatteryControl;
use PVOptimization\EnergyManager;
use PVOptimization\EnergyPlan;
use PVOptimization\GoodWeBattery;
use PVOptimization\ForecastVerification;
use PVOptimization\PlantBindings;
use PVOptimization\Providers;
use PVOptimization\PurchaseTariff;

class PVOptimierung extends IPSModule
{
    private const PRICE_RULE_FIELDS = ['MinimumPrice', 'UseForecast', 'MinimumForecast', 'OnMissingData'];
    private const STORAGE_RULE_FIELDS = ['BatteryLevelVariable', 'BatteryFullLevel'];
    private const TILE_VISUALIZATION = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Currency', 'EUR');
        $this->RegisterPropertyFloat('ExchangeRate', 0);
        $this->RegisterPropertyFloat('PriceFactor', 100);
        $this->RegisterPropertyFloat('PriceFee', 0);

        $this->RegisterPropertyString('ForecastSource', 'none');
        $this->RegisterPropertyString('ForecastProviders', '[{"Provider":"solcast","Enabled":true,"Weight":50},{"Provider":"meteoblue","Enabled":true,"Weight":50}]');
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
        $this->RegisterPropertyInteger('EnergyManagerInstance', 0);
        $this->RegisterPropertyBoolean('BatteryArbitrage', false);
        $this->RegisterPropertyInteger('BatterySelection', 0);
        $this->RegisterPropertyString('BatteryControlMode', 'auto');
        $this->RegisterPropertyInteger('BatteryPowerAction', 0);
        $this->RegisterPropertyBoolean('BatteryPowerInvert', false);
        $this->RegisterPropertyInteger('BatteryModeAction', 0);
        $this->RegisterPropertyInteger('BatteryIdleMode', 0);
        $this->RegisterPropertyInteger('BatteryChargeMode', 0);
        $this->RegisterPropertyInteger('BatteryDischargeMode', 0);
        $this->RegisterPropertyInteger('BatteryChargeLimitVariable', 0);
        $this->RegisterPropertyInteger('BatteryDischargeLimitVariable', 0);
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
        $this->RegisterAttributeString('ForecastCalibration', '{}');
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
        $this->RegisterVariableString('IntegrationStatus', 'Energie-Manager-Regelung', '', 120);
        $this->RegisterTimer('Update', 0, 'PVOPT_Update($_IPS["TARGET"]);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('Update', 15000);
    }

    public function Migrate($JSONData)
    {
        parent::Migrate($JSONData);
        $data = json_decode($JSONData, false, 512, JSON_THROW_ON_ERROR);
        $original = (array) ($data->configuration ?? []);
        $config = $original;
        foreach (['PriceSource', 'EntsoeToken', 'MarketArea', 'TimeZone', 'UseEnergyManagerPrices'] as $property) {
            unset($config[$property]);
        }
        $legacy = (int) ($config['PeakPushVisualization'] ?? 0);
        if ($legacy > 0 && !isset($config['PeakPushVisualizations'])) {
            $config['PeakPushVisualizations'] = json_encode([['Instance' => $legacy, 'Enabled' => true]], JSON_THROW_ON_ERROR);
            $state = json_decode($data->attributes->State ?? '{}', true);
            if (isset($state['pushAttempt']) || isset($state['pushUntil'])) {
                $state['pushTargets'][$legacy] = ['attempt' => $state['pushAttempt'] ?? 0, 'until' => $state['pushUntil'] ?? 0];
                unset($state['pushAttempt'], $state['pushUntil']);
                $data->attributes->State = json_encode($state, JSON_THROW_ON_ERROR);
            }
        }
        unset($config['PeakPushVisualization']);
        if ($config === $original) {
            return '';
        }
        $data->configuration = (object) $config;
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $energy = $this->energy();
        $source = $this->ReadPropertyString('ForecastSource');
        $storageRule = $this->usesStorageRule();
        $tariffFields = $this->tariffVisibility($this->ReadPropertyString('PurchaseTariffInput'), $this->ReadPropertyBoolean('DualTariff'));
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'MeteoblueSettings') {
                $element['visible'] = $source === 'meteoblue' || $source === 'weighted';
            } elseif (($element['name'] ?? '') === 'SolcastSettings') {
                $element['visible'] = $source === 'solcast' || $source === 'weighted';
            } elseif (($element['name'] ?? '') === 'ForecastProviders') {
                $element['visible'] = $source === 'weighted';
            } elseif (($element['name'] ?? '') === 'PurchaseTariffSettings') {
                foreach ($element['items'] as &$item) {
                    if (isset($tariffFields[$item['name'] ?? ''])) {
                        $item['visible'] = $tariffFields[$item['name']];
                    }
                }
                unset($item);
            } elseif (($element['name'] ?? '') === 'ForecastCalibrationSettings') {
                $element['items'][0]['caption'] = $this->forecastCalibrationSummary();
            } elseif (($element['name'] ?? '') === 'BatterySettings') {
                $fields = $this->batteryFieldVisibility($this->ReadPropertyString('BatteryControlMode'));
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'BatterySelection') {
                        $item['options'] = $this->batteryChoices($energy);
                    } elseif (isset($fields[$item['name'] ?? ''])) {
                        $item['visible'] = $fields[$item['name']];
                    }
                }
                unset($item);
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
        $issues = $this->configurationIssues($energy);
        if ($issues !== []) {
            $hints = [['type' => 'Label', 'caption' => 'Hinweise zur gespeicherten Konfiguration']];
            foreach ($issues as $issue) {
                $hints[] = ['type' => 'Label', 'caption' => '• ' . $issue];
            }
            $form['elements'] = array_merge($hints, $form['elements']);
        }
        return json_encode($form, JSON_THROW_ON_ERROR);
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
        $issues = $this->configurationIssues($this->energy());
        return $issues === [] ? 'Die gespeicherte Konfiguration ist vollständig.' : implode("\n", $issues);
    }

    private function configurationIssues(array $energy): array
    {
        $batteryPricing = $this->ReadPropertyBoolean('BatteryArbitrage');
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
        $rate = $this->ReadPropertyFloat('ExchangeRate');
        if ($currency !== 'EUR' && (!is_finite($rate) || $rate <= 0)) {
            $issues[] = 'Unter Einspeisevergütung den Wechselkurs in ' . $currency . ' je 1 EUR eintragen.';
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
                if (!$battery['ready']) {
                    $issues[] = 'Unter Batteriespeicher die Betriebsart und schaltbaren Stellvariablen prüfen. Für weitere Hersteller die Variablen manuell zuordnen.';
                }
                if ($battery['chargeMax'] === null || $battery['dischargeMax'] === null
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
        $rows = json_decode($this->ReadPropertyString('ManagedLoads'), true);
        $selected = $this->selectedLoads($energy);
        $surplusSelected = false;
        foreach (is_array($rows) ? $rows : [] as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $shed = $limit && ($row['Shed'] ?? false);
            $useSurplus = $surplus && ($row['Surplus'] ?? false);
            if (!$shed && !$useSurplus) {
                continue;
            }
            $surplusSelected = $surplusSelected || $useSurplus;
            $id = (int) ($row['ModeVariable'] ?? 0);
            $load = $energy['loads'][$id] ?? null;
            $name = $load['name'] ?? 'Verbraucher in Zeile ' . ((int) $index + 1);
            if ($load === null || $load['mode'] === null || !BatteryControl::actionAvailable($id, [1])) {
                $issues[] = $name . ' benötigt eine schaltbare Modusvariable aus dem ausgewählten Energie Manager.';
                continue;
            }
            if ($shed && $load['power'] === null) {
                $issues[] = $name . ' benötigt einen aktuellen Leistungsmesswert im Energie Manager.';
            }
            if ($useSurplus && $selected[$id]['watts'] <= 0) {
                $issues[] = 'Für ' . $name . ' die Leistung für die Freigabe bei Überschuss hinterlegen.';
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
        $source = $this->ReadPropertyString('ForecastSource');
        if ($source === 'none') {
            return !$this->usesStorageRule() && $this->ReadPropertyBoolean('UseForecast')
                ? ['Für die Regelung mit Mindestprognose eine Solarprognose auswählen.'] : [];
        }
        $providers = $source === 'weighted' ? array_keys($this->forecastWeights()) : [$source];
        $issues = [];
        if ($providers === []) {
            $issues[] = 'Für die gewichtete Solarprognose mindestens einen Anbieter mit positivem Gewicht aktivieren.';
        }
        if (in_array('solcast', $providers, true) && (trim($this->ReadPropertyString('SolcastToken')) === ''
            || !preg_match('/^[a-zA-Z0-9-]+$/D', trim($this->ReadPropertyString('SolcastSite'))))) {
            $issues[] = 'Für Solcast API-Schlüssel und Rooftop Resource ID eintragen.';
        }
        if (in_array('meteoblue', $providers, true) && (trim($this->ReadPropertyString('MeteoblueToken')) === ''
            || ($this->ReadPropertyFloat('Latitude') === 0.0 && $this->ReadPropertyFloat('Longitude') === 0.0))) {
            $issues[] = 'Für Meteoblue API-Schlüssel und Standort der PV-Anlage eintragen.';
        }
        return $issues;
    }

    public function UpdateForecastFields(string $source): void
    {
        $this->UpdateFormField('MeteoblueSettings', 'visible', $source === 'meteoblue' || $source === 'weighted');
        $this->UpdateFormField('SolcastSettings', 'visible', $source === 'solcast' || $source === 'weighted');
        $this->UpdateFormField('ForecastProviders', 'visible', $source === 'weighted');
    }

    public function UpdateBatteryFields(string $mode): void
    {
        foreach ($this->batteryFieldVisibility($mode) as $field => $visible) {
            $this->UpdateFormField($field, 'visible', $visible);
        }
    }

    private function batteryFieldVisibility(string $mode): array
    {
        return [
            'BatteryPowerAction' => $mode === 'signed' || $mode === 'mode',
            'BatteryPolaritySettings' => $mode === 'signed',
            'BatteryModeSettings' => $mode === 'mode',
            'BatteryLimitSettings' => $mode === 'signed' || $mode === 'mode',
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

    public function EvaluateForecast(bool $apply): string
    {
        $today = new DateTimeImmutable('today');
        $zone = $today->getTimezone();
        $energy = $this->energy();
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        $meters = $this->forecastMeters($plants);
        $key = $this->forecastCalibrationKey($meters, $zone);
        $state = json_decode($this->ReadAttributeString('State'), true) ?? [];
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

    public function ImportEnergyManagerPlants(): string
    {
        $energy = $this->energy();
        $rows = $this->plantSettings($energy, true);
        if ($energy['plants'] === [] || $rows === []) {
            return 'Keine PV-Messvariablen im ausgewählten Energie Manager gefunden.';
        }
        $this->UpdateFormField('Plants', 'values', $rows);
        return 'Anlagenliste geladen. Betriebsart und Grenzwerte prüfen und speichern.';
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

    private function energy(): array
    {
        $energy = EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
        $key = $this->ReadPropertyInteger('BatterySelection');
        if ($key === 0 && count($energy['batteries']) === 1) {
            $key = array_key_first($energy['batteries']);
        }
        $battery = $energy['batteries'][$key] ?? null;
        if ($battery !== null) {
            $mode = $this->ReadPropertyString('BatteryControlMode');
            $instance = $battery['instance'];
            $battery['binding'] = $this->batteryBinding($battery, $mode);
            $battery['ready'] = BatteryControl::available($battery['binding']);
            $goodWe = PlantBindings::isGoodWe($instance);
            $battery['chargeMax'] = $this->batteryLimit($instance, $mode, $goodWe, true);
            $battery['dischargeMax'] = $this->batteryLimit($instance, $mode, $goodWe, false);
        }
        $energy['battery'] = $battery;
        return $energy;
    }

    private function batteryChoices(array $energy): array
    {
        $options = [['value' => 0, 'caption' => 'Automatisch bei genau einem Speicher']];
        foreach ($energy['batteries'] as $key => $battery) {
            $options[] = ['value' => $key, 'caption' => $this->batteryLabel($battery)];
        }
        $selected = $this->ReadPropertyInteger('BatterySelection');
        if ($selected !== 0 && !isset($energy['batteries'][$selected])) {
            $options[] = ['value' => $selected, 'caption' => 'Gespeicherte Zuordnung fehlt im Energie Manager'];
        }
        return $options;
    }

    private function batteryLabel(array $battery): string
    {
        $instance = $battery['instance'];
        return $instance > 0 ? IPS_GetLocation($instance) . ' (#' . $instance . ')'
            : $battery['name'] . ' · Ladezustand #' . abs($battery['key']);
    }

    private function batteryBinding(array $battery, string $mode): ?array
    {
        if ($mode === 'auto') {
            return GoodWeBattery::binding($battery['instance']);
        }
        if (!in_array($mode, ['signed', 'mode'], true)) {
            return null;
        }
        $signed = $mode === 'signed';
        $power = $this->ReadPropertyInteger('BatteryPowerAction');
        $modeVariable = $signed ? 0 : $this->ReadPropertyInteger('BatteryModeAction');
        foreach ([$power, $modeVariable] as $id) {
            if ($id > 0 && IPS_VariableExists($id) && IPS_GetParent($id) === $this->InstanceID) {
                return null;
            }
        }
        return [
            'battery' => $battery['key'], 'mode' => $modeVariable, 'power' => $power, 'signed' => $signed,
            'idle' => $signed ? 0 : $this->ReadPropertyInteger('BatteryIdleMode'),
            'charge' => $signed ? 1 : $this->ReadPropertyInteger('BatteryChargeMode'),
            'discharge' => $signed ? -1 : $this->ReadPropertyInteger('BatteryDischargeMode'),
            'invert' => $signed && $this->ReadPropertyBoolean('BatteryPowerInvert'),
        ];
    }

    private function batteryLimit(int $instance, string $mode, bool $goodWe, bool $charge): ?float
    {
        $configured = $mode === 'auto' ? 0 : $this->ReadPropertyInteger($charge ? 'BatteryChargeLimitVariable' : 'BatteryDischargeLimitVariable');
        if ($configured > 0) {
            return EnergyManager::number($configured);
        }
        if ($goodWe) {
            return EnergyManager::number(EnergyManager::ident($instance, $charge ? 'MaxLaden' : 'MaxEntladen'));
        }
        return (float) $this->ReadPropertyInteger($charge ? 'BatteryChargeMaximum' : 'BatteryDischargeMaximum');
    }

    private function updateForecast(array &$state, DateTimeImmutable $today, bool $manual): void
    {
        $source = $this->ReadPropertyString('ForecastSource');
        if ($source === 'weighted') {
            $state['forecast'] = [];
            foreach ($this->forecastWeights() as $provider => $weight) {
                $state['forecastByProvider'][$provider] ??= [];
                $cache = &$state['forecastByProvider'][$provider];
                $this->updateForecastProvider($state, $cache, $today, $manual, $provider);
                unset($cache);
            }
        } elseif ($source === 'none') {
            $state['forecast'] = [];
        } else {
            $state['forecast'] ??= [];
            $cache = &$state['forecast'];
            $this->updateForecastProvider($state, $cache, $today, $manual, $source);
        }
    }

    private function forecastWeights(): array
    {
        $settings = json_decode($this->ReadPropertyString('ForecastProviders'), true);
        $active = [];
        foreach (is_array($settings) ? $settings : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $provider = $row['Provider'] ?? '';
            $weight = (float) ($row['Weight'] ?? 0);
            if (($row['Enabled'] ?? false) && in_array($provider, ['solcast', 'meteoblue'], true) && $weight > 0 && is_finite($weight)) {
                $active[$provider] = $weight;
            }
        }
        return $active;
    }

    private function updateForecastProvider(array &$state, array &$cache, DateTimeImmutable $today, bool $manual, string $source): void
    {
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
        if (($cache['key'] ?? null) !== $key) {
            $cache = ['key' => $key];
        }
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

    private function publish(array &$state, DateTimeImmutable $today, array $energy, array $market): void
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
        foreach ($market['rows'] ?? [] as $row) {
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
            if ($row['end'] > $now - 7200 && $row['start'] < $now + 48 * 3600) {
                $graphPrices[] = ['start' => $row['start'], 'end' => $row['end'], 'value' => $converted, 'spot' => $row['value']];
            }
        }

        $source = $this->ReadPropertyString('ForecastSource');
        $daily = $source === 'meteoblue';
        $forecast = $state['forecast'] ?? [];
        $forecastRows = $now - ($forecast['updated'] ?? 0) <= 36 * 3600 ? $forecast['rows'] ?? [] : [];
        $tomorrow = Providers::dayEnergy($forecastRows, $today->modify('+1 day'), $daily);
        $forecastLabel = '';
        if ($source === 'weighted') {
            $providers = $this->forecastWeights();
            $total = $weightSum = 0.0;
            $errors = [];
            $source = 'none';
            $forecastRows = [];
            foreach ($providers as $provider => $weight) {
                $cache = $state['forecastByProvider'][$provider] ?? [];
                $rows = $now - ($cache['updated'] ?? 0) <= 36 * 3600 ? $cache['rows'] ?? [] : [];
                $estimate = Providers::dayEnergy($rows, $today->modify('+1 day'), $provider === 'meteoblue');
                if ($estimate !== null) {
                    $total += $estimate * $weight;
                    $weightSum += $weight;
                }
                if ($rows !== [] && ($source === 'none' || $provider === 'solcast')) {
                    $source = $provider;
                    $forecastRows = $rows;
                }
                if (!empty($cache['error'])) {
                    $errors[] = $cache['error'];
                }
            }
            $tomorrow = $weightSum > 0 ? $total / $weightSum : null;
            $forecastLabel = $tomorrow === null ? 'Gewichtete Prognose fehlt' : 'Gewichtete Tagesprognose';
            $daily = $source === 'meteoblue';
            $forecast['error'] = implode(' · ', $errors);
        }
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        $calibrationKey = $this->forecastCalibrationKey($this->forecastMeters($plants), $today->getTimezone());
        if ($tomorrow !== null) {
            $date = $today->modify('+1 day')->format('Y-m-d');
            $state['forecastJournal'][$date] = ['key' => $calibrationKey, 'value' => $tomorrow];
        }
        $correction = $this->forecastCorrection($calibrationKey);
        if ($correction !== 1.0) {
            $tomorrow = $tomorrow === null ? null : $tomorrow * $correction;
            foreach ($forecastRows as &$row) {
                $row['value'] *= $correction;
            }
            unset($row);
            $forecastLabel = ($forecastLabel ?: ucfirst($source)) . ' · korrigiert';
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
        $this->SetValue('TomorrowForecast', $tomorrow ?? 0.0);
        $this->SetValue('ForecastAvailable', $tomorrow !== null);
        $this->SetValue('FeedInRecommended', $decision ?? false);
        $this->SetValue('RecommendationValid', $decision !== null);
        $details = array_map(static fn(array $plant): string => $plant['name'] . ' · ' . $plant['status'], $plantReadings);
        $this->SetValue('ControlStatus', implode("\n", [$status, ...$details]));
        $this->SetValue('IntegrationStatus', implode("\n", $integration['status']));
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
            'integration' => $this->ReadPropertyInteger('EnergyManagerInstance') > 0 ? [
                'import' => $energy['import'],
                'export' => $energy['export'],
                'importLimit' => $energyOptions['importLimit'],
                'purchase' => $energyOptions['purchase'],
                'status' => $integration['status'],
            ] : null,
            'peakHint' => $peakHint['text'] ?? null,
            'source' => $source,
            'actual' => array_values($state['samples'] ?? []),
            'forecast' => $forecastRows,
            'forecastLabel' => $forecastLabel,
            'prices' => $graphPrices,
            'marketError' => $market['error'] ?? ($rate > 0 ? '' : 'Wechselkurs in der Konfiguration fehlt.'),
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

    private function forecastCalibrationKey(array $meters, DateTimeZone $zone): string
    {
        return hash('sha256', serialize([
            $meters, $zone->getName(), $this->ReadPropertyString('ForecastSource'), $this->forecastWeights(),
            $this->ReadPropertyString('SolcastSite'), $this->ReadPropertyString('MeteoblueField'),
            $this->ReadPropertyString('MeteoblueUnit'), $this->ReadPropertyFloat('Latitude'),
            $this->ReadPropertyFloat('Longitude'), $this->ReadPropertyFloat('Capacity'),
            $this->ReadPropertyInteger('Altitude'), $this->ReadPropertyFloat('Tilt'), $this->ReadPropertyFloat('Facing'),
            $this->ReadPropertyFloat('Efficiency'), $this->ReadPropertyInteger('Tracker'),
        ]));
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
            'enabled' => $this->ReadPropertyBoolean('BatteryArbitrage'),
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
        $rows = json_decode($this->ReadPropertyString('ManagedLoads'), true);
        $selected = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['ModeVariable'] ?? 0);
            if (!isset($energy['loads'][$id])) {
                continue;
            }
            $power = (float) ($row['RatedPower'] ?? 0);
            $selected[$id] = [
                'shed' => (bool) ($row['Shed'] ?? false),
                'surplus' => (bool) ($row['Surplus'] ?? false),
                'watts' => $power > 0 ? $power : $energy['loads'][$id]['nominal'],
            ];
        }
        return $selected;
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
            if (!isset($energy['loads'][$id]) && isset($record['manager']) && IPS_VariableExists($id)
                && IPS_GetParent($id) === $record['manager']) {
                $mode = EnergyManager::number($id);
                $energy['loads'][$id] = ['name' => IPS_GetName($id), 'mode' => $mode === null ? null : (int) $mode, 'power' => null];
            }
            $current = $energy['loads'][$id]['mode'] ?? null;
            if ($current !== null && $current !== $record['set'] && $now - $record['at'] >= 45) {
                unset($owned[$id]);
            } elseif ($current !== null && $current !== $record['set']) {
                unset($selection[$id]);
            }
        }
        $loadOptions = ['limit' => $options['importLimit'], 'headroom' => $options['headroom'], 'surplus' => $options['surplus']];
        $loadPlan = EnergyPlan::loads($energy, $selection, $owned, $loadOptions, $price);
        $surplusChanging = false;
        if ($loadPlan !== []) {
            $id = $loadPlan['id'];
            $name = $energy['loads'][$id]['name'];
            if (BatteryControl::actionAvailable($id, [1]) && @RequestAction($id, $loadPlan['mode'])) {
                $status[] = $name . ' · ' . $loadPlan['reason'];
                $surplusChanging = $loadPlan['mode'] === 0 && !$loadPlan['restore'];
                if ($loadPlan['restore']) {
                    unset($owned[$id]);
                } else {
                    $restore = $owned[$id]['restore'] ?? $energy['loads'][$id]['mode'];
                    if ($restore === $loadPlan['mode']) {
                        unset($owned[$id]);
                    } else {
                        $owned[$id] = [
                            'restore' => $restore,
                            'set' => $loadPlan['mode'],
                            'manager' => IPS_GetParent($id),
                            'watts' => max($selection[$id]['watts'], $energy['loads'][$id]['power'] ?? 0),
                            'at' => $now,
                        ];
                    }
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
