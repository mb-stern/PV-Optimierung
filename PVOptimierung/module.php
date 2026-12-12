<?php

declare(strict_types=1);

require_once __DIR__ . '/Providers.php';
require_once __DIR__ . '/PlantBindings.php';
require_once __DIR__ . '/EnergyManager.php';
require_once __DIR__ . '/EnergyPlan.php';
require_once __DIR__ . '/BatteryControl.php';
require_once __DIR__ . '/GoodWeBattery.php';
require_once __DIR__ . '/PurchaseTariff.php';
require_once __DIR__ . '/ArchiveHistory.php';
require_once __DIR__ . '/VehicleChargingHistory.php';
require_once __DIR__ . '/ControlJournal.php';
require_once __DIR__ . '/ForecastVerification.php';
require_once __DIR__ . '/ForecastSources.php';

use PVOptimization\ArchiveHistory;
use PVOptimization\BatteryControl;
use PVOptimization\ControlJournal;
use PVOptimization\EnergyManager;
use PVOptimization\EnergyPlan;
use PVOptimization\GoodWeBattery;
use PVOptimization\ForecastSources;
use PVOptimization\ForecastVerification;
use PVOptimization\PlantBindings;
use PVOptimization\Providers;
use PVOptimization\PurchaseTariff;
use PVOptimization\VehicleChargingHistory;

class PVOptimierung extends IPSModule
{
    private const UPDATE_INTERVAL = 15000;
    private const INPUT_UPDATE_DELAY = 250;
    private const POWER_UPDATE_DELAY = 2000;
    private const CHARGING_EXPORT_WATTS = 1000;
    private const CHARGING_EXPORT_SECONDS = 300;
    private const MANUAL_TEST_SECONDS = 300;
    private const PV_TEST_RESPONSE_SECONDS = 2.5;
    private const GOODWE_PV_TEST_RESPONSE_SECONDS = 15;
    private const GOODWE_PV_RESTORE_SECONDS = 10;
    private const GOODWE_TEST_POWER = 1;
    private const TILE_VISUALIZATION = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';
    private const ECB_RATES = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';
    private const FORECAST_DAYS = [
        ['heute', 'TodayForecast', 130],
        ['morgen', 'TomorrowForecast', 150],
        ['übermorgen', 'DayAfterTomorrowForecast', 170],
    ];
    private const ARCHIVED_OUTPUTS = ['CurrentPower', 'MarketPrice', 'Compensation', 'PriceAvailable'];
    private const OVERLAPPING_FORECAST_AREAS = 'Für die Solarprognose entweder Quellen für die Gesamtanlage oder Teilflächen mit eigenem Ertrag verwenden.';
    private const PURCHASE_PRICE_FIELDS = [
        'PurchaseTotalPrice', 'FixedPurchasePrice', 'FixedGridPrice',
        'OffPeakTotalPrice', 'OffPeakPurchasePrice', 'OffPeakGridPrice', 'PurchasePriceAdder',
    ];
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('Currency', 'EUR');
        $this->RegisterPropertyFloat('PriceFactor', 100);
        $this->RegisterPropertyFloat('PriceFee', 0);
        $this->RegisterPropertyFloat('PriceHknRappen', 0);

        $this->RegisterPropertyString('SolarForecasts', '[]');
        $this->RegisterPropertyBoolean('ForecastAutoCalibration', true);

        $this->RegisterPropertyString('Plants', '[]');
        $this->RegisterPropertyInteger('PowerVariable', 0);
        $this->RegisterPropertyString('PowerUnit', 'w');
        $this->RegisterPropertyBoolean('AutomaticControl', false);
        $this->RegisterPropertyInteger('ControlVariable', 0);
        $this->RegisterPropertyInteger('EnergyManagerInstance', 0);
        $this->RegisterPropertyInteger('WallboxSelection', 0);
        $this->RegisterPropertyString('PurchaseTariffType', 'fixed');
        $this->RegisterPropertyString('PurchaseTariffInput', 'total');
        foreach (self::PURCHASE_PRICE_FIELDS as $field) {
            $this->RegisterPropertyFloat($field, 0.0);
            $this->RegisterPropertyFloat($field . 'Rappen', 0.0);
        }
        $this->RegisterPropertyBoolean('DualTariff', false);
        $this->RegisterPropertyString('OffPeakStart', '22:00');
        $this->RegisterPropertyString('OffPeakEnd', '06:00');
        $this->RegisterPropertyBoolean('OffPeakWeekends', false);
        $this->RegisterPropertyBoolean('ForecastPushEnabled', true);
        $this->RegisterPropertyString('PeakPushVisualizations', '[]');

        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('ControlJournal', '{}');
        $this->RegisterAttributeString('Tile', '{}');
        $this->RegisterAttributeInteger('AutomaticControlState', -1);
        $this->RegisterAttributeBoolean('WallboxControl', false);
        $this->RegisterAttributeString('WallboxCommand', '{}');
        $this->RegisterAttributeString('ManualControl', '{}');
        $this->RegisterAttributeString('PVControlOwnership', '{}');
        $this->RegisterAttributeString('ForecastCalibration', '{}');
        $this->RegisterVariableFloat('MarketPrice', 'Börsenpreis (EUR/MWh)', '', 10);
        $this->RegisterVariableFloat('Compensation', 'Vergütung pro kWh', '', 20);
        $this->RegisterVariableString('CurrencyCode', 'Vergütungswährung', '', 30);
        $this->RegisterVariableBoolean('PriceAvailable', 'Aktuelle Vergütung verfügbar', '', 40);
        $this->RegisterVariableFloat('CurrentPower', 'PV-Leistung (kW)', '', 50);
        foreach (self::FORECAST_DAYS as [$day, $valueIdent, $position]) {
            $this->RegisterVariableFloat($valueIdent, 'Solarprognose ' . $day . ' (kWh)', '', $position);
        }
        $this->RegisterVariableBoolean('FeedInRecommended', 'Einspeiseempfehlung', '', 80);
        $this->RegisterVariableBoolean('RecommendationValid', 'Einspeiseempfehlung verfügbar', '', 90);
        $this->RegisterVariableString('ControlStatus', 'Regelungsstatus', '', 100);
        $this->RegisterVariableString('IntegrationStatus', 'Energie-Manager-Regelung', '', 120);
        $this->RegisterVariableBoolean('WallboxChargePause', 'Wallbox-Ladepause', '', 190);
        $this->RegisterTimer('Update', 0, 'PVOPT_Update($_IPS["TARGET"]);');
        $this->RegisterTimer('InputUpdate', 0, 'PVOPT_UpdateFromInput($_IPS["TARGET"]);');
        $this->RegisterTimer('WallboxPauseGuard', 0, 'PVOPT_CheckWallboxPause($_IPS["TARGET"]);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->writeWallboxPause(null, time());
        $this->SetBuffer('ArchiveCharts', '');
        $this->SetBuffer('ArchiveLogging', '');
        $this->SetBuffer('VehicleLearning', '');
        $this->removeObsoleteForecastVariables();
        $legacyProfit = EnergyManager::ident($this->InstanceID, 'ProjectedStorageProfit');
        if ($legacyProfit > 0 && IPS_VariableExists($legacyProfit) && !IPS_GetObject($legacyProfit)['ObjectIsHidden']) {
            IPS_SetHidden($legacyProfit, true);
        }
        $this->SetVisualizationType(defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN : 1);
        $this->SetTimerInterval('Update', self::UPDATE_INTERVAL);
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Update();
        }
    }

    private function removeObsoleteForecastVariables(): void
    {
        $availability = ['TodayForecastAvailable', 'ForecastAvailable', 'DayAfterTomorrowForecastAvailable'];
        $sourceVariable = '/^Forecast[a-f0-9]{20}Source[1-9][0-9]*(?:TodayForecast(?:Available)?|TomorrowForecast|ForecastAvailable|DayAfterTomorrowForecast(?:Available)?)$/D';
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $id) {
            if (!IPS_VariableExists($id)) {
                continue;
            }
            $ident = IPS_GetObject($id)['ObjectIdent'];
            if (in_array($ident, $availability, true) || preg_match($sourceVariable, $ident)) {
                $this->UnregisterVariable($ident);
            }
        }
    }

    public function Migrate($JSONData)
    {
        parent::Migrate($JSONData);
        $data = json_decode($JSONData, false, 512, JSON_THROW_ON_ERROR);
        $original = (array) ($data->configuration ?? []);
        $config = $original;
        $state = json_decode($data->attributes->State ?? '{}', true) ?? [];
        $originalState = $state;
        foreach (['PriceSource', 'EntsoeToken', 'MarketArea', 'TimeZone', 'UseEnergyManagerPrices', 'ExchangeRate', 'ShowForecastMix', 'ForecastChartDays'] as $property) {
            unset($config[$property]);
        }
        foreach (['MinimumPrice', 'UseForecast', 'MinimumForecast', 'OnMissingData', 'CurtailmentMode', 'BatteryLevelVariable', 'BatteryFullLevel'] as $property) {
            unset($config[$property]);
        }
        unset($config['BatteryLookahead'], $config['AllowSurplusLoads'], $state['surplusAt'], $state['loadChangedAt']);
        unset($config['ImportLimitEnabled'], $config['MaximumGridImport'], $config['ImportHeadroom'], $config['ManagedLoads']);
        unset($config['VehicleDetectionVariable'], $config['Vehicles']);
        unset($config['BatteryActionVariable'], $config['BatteryMaximumPriceVariable']);
        if (array_key_exists('PurchasePriceEnabled', $config)) {
            $config['PurchaseTariffType'] ??= $config['PurchasePriceEnabled'] ? 'dynamic' : 'fixed';
            unset($config['PurchasePriceEnabled']);
        }
        if (($config['Currency'] ?? '') === 'CHF') {
            foreach (self::PURCHASE_PRICE_FIELDS as $field) {
                $rappen = $field . 'Rappen';
                if (isset($config[$field]) && !array_key_exists($rappen, $config)) {
                    $config[$rappen] = (float) $config[$field] * 100;
                    unset($config[$field]);
                }
            }
        }
        $plants = json_decode($config['Plants'] ?? '[]', true);
        if (is_array($plants)) {
            $oldPlants = $plants;
            foreach ($plants as &$plant) {
                if (!is_array($plant) || !array_key_exists('Normal', $plant)) {
                    continue;
                }
                if (in_array($plant['Mode'] ?? '', ['native', 'limit'], true)
                    && (float) $plant['Normal'] <= (float) ($plant['Restricted'] ?? 0)) {
                    $plant['Mode'] = 'monitor';
                }
                if (($plant['Mode'] ?? 'monitor') === 'monitor' && (float) ($plant['Restricted'] ?? 0) === 0.0) {
                    $plant['Restricted'] = -1;
                }
                unset($plant['Normal']);
            }
            unset($plant);
            if ($plants !== $oldPlants) {
                $config['Plants'] = json_encode($plants, JSON_THROW_ON_ERROR);
            }
        }
        $legacy = (int) ($config['PeakPushVisualization'] ?? 0);
        if ($legacy > 0 && !isset($config['PeakPushVisualizations'])) {
            $config['PeakPushVisualizations'] = json_encode([['Instance' => $legacy, 'Enabled' => true]], JSON_THROW_ON_ERROR);
        }
        $removedSettings = [
            'PeakPushVisualization', 'PeakPushEnabled', 'PeakPushHours', 'BatteryArbitrage', 'BatterySelection', 'Batteries', 'MinimumSalePrice',
            'MinimumBatteryMargin', 'HighPriceDifference', 'HighPriceDifferenceRappen', 'BatteryControlMode',
            'BatteryPowerAction', 'BatteryPowerInvert', 'BatteryModeAction', 'BatteryIdleMode', 'BatteryChargeMode',
            'BatteryDischargeMode', 'BatteryChargeLimitVariable', 'BatteryDischargeLimitVariable', 'BatteryChargeMaximum',
            'BatteryDischargeMaximum', 'BatteryPreserveForPeak', 'BatteryEfficiency', 'BatteryReserve', 'BatteryTarget',
        ];
        $config = array_diff_key($config, array_fill_keys($removedSettings, true));
        unset($state['pushTargets'], $state['pushAttempt'], $state['pushUntil'], $state['recentBatteryCharge']);
        $manual = json_decode($data->attributes->ManualControl ?? '{}', true) ?? [];
        $hadManualBattery = isset($manual['battery']);
        if ($hadManualBattery) {
            unset($manual['battery']);
            $data->attributes->ManualControl = json_encode((object) $manual, JSON_THROW_ON_ERROR);
        }
        ForecastSources::migrate($config, $state, new DateTimeZone(date_default_timezone_get()));
        if (isset($config['SolarForecasts'])) {
            $rows = ForecastSources::rows($config['SolarForecasts']);
            $updated = array_map(static fn(array $row): array =>
                $row + ['AutoCalibration' => (bool) ($config['ForecastAutoCalibration'] ?? true)], $rows);
            if ($updated !== $rows) {
                $config['SolarForecasts'] = json_encode($updated, JSON_THROW_ON_ERROR);
            }
        }
        unset($config['ForecastAutoCalibration']);
        if ($config === $original && $state === $originalState && !$hadManualBattery) {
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
        $currency = $this->ReadPropertyString('Currency');
        $wallboxPauseSetup = $this->wallboxPauseSetup($energy);
        foreach ($this->formFields($form['elements']) as &$element) {
            if (($element['name'] ?? '') === 'WallboxSelection') {
                $element['visible'] = count($energy['wallboxes']) > 1 || $this->ReadPropertyInteger('WallboxSelection') !== 0;
                $element['options'] = [['value' => 0, 'caption' => 'Automatisch bei einer Wallbox']];
                foreach ($energy['wallboxes'] as $id => $wallbox) {
                    $element['options'][] = ['value' => $id, 'caption' => $wallbox['name']];
                }
            } elseif (($element['name'] ?? '') === 'WallboxPauseSetupStatus') {
                $element['caption'] = $wallboxPauseSetup['message'];
                $element['visible'] = $wallboxPauseSetup['message'] !== '';
            } elseif (($element['name'] ?? '') === 'WallboxPauseSetupButton') {
                $element['visible'] = $wallboxPauseSetup['condition'] !== null;
            } elseif (($element['name'] ?? '') === 'Plants') {
                $plants = json_decode($this->ReadPropertyString('Plants'), true);
                $element['values'] = $this->plantFormRows(is_array($plants) ? array_values(array_filter($plants, 'is_array')) : []);
                $element['form'] = 'return json_decode(PVOPT_GetPlantRowForm($id, (int) ($Plants["Instance"] ?? 0), $Plants["Mode"] ?? "monitor", (int) ($Plants["Power"] ?? 0), (bool) ($Plants["PowerAuto"] ?? false)), true);';
            } elseif (($element['name'] ?? '') === 'SolarForecasts') {
                $element['values'] = $this->forecastRows();
                $element['form'] = 'return json_decode(PVOPT_GetForecastRowForm($id, $SolarForecasts["Provider"] ?? "solcast", $SolarForecasts["LocationSource"] ?? "symcon", (bool) ($SolarForecasts["FetchDaylight"] ?? false)), true);';
            } elseif (($element['name'] ?? '') === 'ForecastScheduleStatus') {
                $schedule = $this->forecastSchedule($state, new DateTimeImmutable())['lines'];
                $element['visible'] = $schedule !== [];
                $element['caption'] = implode(' · ', $schedule);
            } elseif (($element['name'] ?? '') === 'PurchaseTariffSettings') {
                $visibility = $this->tariffVisibility(
                    $this->ReadPropertyString('PurchaseTariffInput'),
                    $this->ReadPropertyBoolean('DualTariff'),
                    $currency,
                    $this->dynamicPurchaseTariff()
                );
                $element['items'] = $this->tariffFormItems($element['items'], $visibility, $currency);
            } elseif (($element['name'] ?? '') === 'PriceHknRappen') {
                $element['visible'] = $currency === 'CHF';
            } elseif (($element['name'] ?? '') === 'CompensationSettings' && $currency !== 'EUR') {
                $rate = $this->exchangeRate($exchange, $currency, time());
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'ExchangeRateStatus' && $rate !== null) {
                        $item['caption'] = 'EZB-Referenzkurs vom ' . gmdate('d.m.Y', $exchange['day']) . ' · 1 EUR = '
                            . number_format($rate, 6, ',', '') . ' ' . $currency;
                    }
                }
                unset($item);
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
            if (isset($element['items'])) {
                $fields = array_merge($fields, $this->formFields($element['items']));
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
        $configuration = $issues === [] ? 'Die gespeicherte Konfiguration ist vollständig.' : implode("\n", $issues);
        $archiveStatus = $this->archiveStatus();
        return $archiveStatus === null ? $configuration : $configuration . "\n\n" . $archiveStatus;
    }

    private function archiveStatus(): ?string
    {
        $archive = ArchiveHistory::instance();
        if ($archive <= 0) {
            return 'Symcon-Archiv · Keine Archive-Control-Instanz verfügbar.';
        }
        $outputs = $this->archivedOutputIds();
        if ($outputs === []) {
            return null;
        }
        $missing = [];
        foreach ($outputs as $id) {
            try {
                if (@AC_GetLoggingStatus($archive, $id)) {
                    continue;
                }
            } catch (Throwable) {
                return 'Symcon-Archiv · Aufzeichnungsstatus konnte nicht gelesen werden.';
            }
            $missing[] = IPS_GetName($id);
        }
        $status = sprintf('Symcon-Archiv · %d von %d Modulvariablen werden aufgezeichnet.', count($outputs) - count($missing), count($outputs));
        return $missing === [] ? $status : $status . "\n" . 'Aufzeichnung fehlt bei ' . implode(', ', $missing) . '.';
    }

    private function archivedOutputIds(): array
    {
        $ids = [];
        foreach ([...self::ARCHIVED_OUTPUTS, ...array_column(self::FORECAST_DAYS, 1)] as $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false && IPS_VariableExists($id)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    private function configureArchiveLogging(int $archive, array $sources, int $now, int $plug = 0): void
    {
        if ($archive <= 0) {
            return;
        }
        $sources = array_values(array_unique(array_filter($sources, static fn(int $id): bool => $id > 0)));
        sort($sources);
        $key = $archive . ':' . $plug . ':' . implode(',', $sources);
        $state = json_decode($this->GetBuffer('ArchiveLogging'), true) ?? [];
        if (($state['key'] ?? null) === $key && ($state['ready'] || $now - $state['attempt'] < 300)) {
            return;
        }
        $external = ArchiveHistory::enableLogging($archive, $sources, $this->InstanceID);
        $plugLogging = $plug === 0 || ArchiveHistory::enableLogging($archive, [$plug], $this->InstanceID, true);
        $outputs = ArchiveHistory::enableLogging($archive, $this->archivedOutputIds());
        $this->SetBuffer('ArchiveLogging', json_encode([
            'key' => $key, 'attempt' => $now, 'ready' => $external && $plugLogging && $outputs,
        ], JSON_THROW_ON_ERROR));
    }

    private function configurationIssues(array $energy, array $exchange): array
    {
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
                } elseif ($this->ReadAttributeBoolean('WallboxControl') && $this->selectedWallbox($energy) !== null
                    && !array_filter($rows, static fn(array $row): bool => $row['start'] > $now)) {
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

        if ($this->ReadPropertyBoolean('ForecastPushEnabled')) {
            $targets = $this->forecastPushTargets();
            foreach ($targets as $target) {
                if (!$this->forecastVisualizationAvailable($target)) {
                    $issues[] = 'Unter Einspeisevergütung → Push-Hinweise die aktive Kachel-Visualisierung #' . $target . ' prüfen.';
                }
            }
        }
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        array_push($issues, ...$this->plantConfigurationIssues($energy, $plants), ...$this->wallboxConfigurationIssues($energy, $plants),
            ...$this->forecastConfigurationIssues());
        return $issues;
    }

    private function plantConfigurationIssues(array $energy, array $plants): array
    {
        $issues = [];
        foreach ($plants as $plant) {
            if (EnergyManager::number($plant['power']) === null) {
                $issues[] = 'Für ' . $plant['name'] . ' eine gültige PV-Leistungsvariable zuordnen.';
            }
        }
        $legacyPower = $this->ReadPropertyInteger('PowerVariable');
        if ($plants === [] && $legacyPower > 0 && EnergyManager::number($legacyPower) === null) {
            $issues[] = 'PV-Anzeige · Die zugeordnete PV-Leistungsvariable prüfen.';
        }
        if (!$this->automaticControlEnabled() || ($plants === [] && $legacyPower === 0 && $this->ReadPropertyInteger('ControlVariable') === 0)) {
            return $issues;
        }
        if ($energy['available'] && $energy['export'] === null) {
            $issues[] = 'PV-Abregelung · Im Energie Manager unter Zähler die Netzeinspeisung in Watt zuordnen.';
        }
        if ($plants !== [] && array_unique(array_column($plants, 'mode')) === ['monitor']) {
            $issues[] = 'Für die aktive PV-Regelung mindestens eine Anlage mit Stellbefehl und Abregelungsgrenze einrichten.';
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

    private function batteryMeterIssues(array $battery, bool $capacityRequired = true): array
    {
        return array_keys(array_filter([
            'Kapazität (kWh)' => $capacityRequired && (!is_finite($battery['capacity']) || $battery['capacity'] <= 0),
            'Ladestand (%)' => $battery['soc'] === null,
            'aktuelle Batterieleistung (W)' => $battery['power'] === null,
        ]));
    }

    private function wallboxConfigurationIssues(array $energy, array $plants): array
    {
        if (!$energy['available'] || !$this->ReadAttributeBoolean('WallboxControl')
            || ($energy['configuredWallboxes'] === 0 && $this->ReadPropertyInteger('WallboxSelection') === 0)) {
            return [];
        }
        $wallbox = $this->selectedWallbox($energy);
        if ($wallbox === null) {
            return ['Wallboxregelung · Die Wallbox im Energie Manager prüfen und unter Energie Manager und Netzanschluss auswählen.'];
        }

        $issues = [];
        if ($energy['import'] === null || $energy['export'] === null) {
            $issues[] = 'Wallboxregelung · Im Energie Manager unter Zähler Netzbezug und Netzeinspeisung in Watt zuordnen.';
        }
        if ($wallbox['power'] === null) {
            $issues[] = 'Wallboxregelung · Im Energie Manager bei der Wallbox Aktueller Verbrauch (W) zuordnen.';
        }
        if ($wallbox['mode'] === null) {
            $issues[] = 'Wallboxregelung · Die Modusvariable der Wallbox im Energie Manager prüfen.';
        }
        if (!is_finite($wallbox['maximumPower']) || $wallbox['maximumPower'] <= 0) {
            $issues[] = 'Wallboxregelung · Im Energie Manager Phasen und maximalen Ladestrom der Wallbox prüfen.';
        }

        $pause = EnergyManager::ident($this->InstanceID, 'WallboxChargePause');
        if ($pause <= 1 || EnergyManager::wallboxConditionsWithoutPause($energy['loads'], $wallbox['modeVariable'], $pause) === null) {
            $issues[] = 'Wallbox-Ladepause · Im Energie Manager die Bedingung «Wallbox-Ladepause ist Aus» verknüpfen.';
            return $issues;
        }
        if (!is_finite($wallbox['minimumPower']) || $wallbox['minimumPower'] <= 0 || $wallbox['minimumPower'] > $wallbox['maximumPower']) {
            $issues[] = 'Wallbox-Ladepause · Im Energie Manager den minimalen Ladestrom der Wallbox prüfen.';
        }
        if ($wallbox['socVariable'] <= 1 || !IPS_VariableExists($wallbox['socVariable'])
            || !in_array(IPS_GetVariable($wallbox['socVariable'])['VariableType'], [1, 2], true)) {
            $issues[] = 'Wallbox-Ladepause · Im Energie Manager den Fahrzeug-Ladestand (%) zuordnen.';
        }
        if ($wallbox['plugVariable'] <= 1 || !IPS_VariableExists($wallbox['plugVariable']) || !is_bool($wallbox['plugged'])) {
            $issues[] = 'Wallbox-Ladepause · Die Wallbox-Zuordnung im Energie Manager und den erkannten Steckerstatus prüfen.';
        }
        if ($this->measure($plants) === null) {
            $issues[] = 'Wallbox-Ladepause · PV-Leistung im Energie Manager oder unter PV-Anlagen zuordnen.';
        }
        $sources = $this->forecastSources(new DateTimeZone(date_default_timezone_get()));
        if (!array_filter($sources, static fn(array $source): bool => $source['hourly'] || $source['provider'] === 'solcast')) {
            $issues[] = 'Wallbox-Ladepause · Eine stündliche Solarprognose einrichten.';
        }
        if (ArchiveHistory::instance() <= 0) {
            $issues[] = 'Wallbox-Ladepause · Das Symcon-Archiv für das Lernen der Fahrzeug-Ladeenergie einrichten.';
        }
        foreach ($energy['batteries'] as $battery) {
            $missing = $this->batteryMeterIssues($battery, ($battery['soc'] ?? 0) < 100);
            if ($missing !== []) {
                $issues[] = 'Wallbox-Ladepause · Im Energie Manager für ' . $battery['name'] . ' prüfen: ' . implode(', ', $missing) . '.';
            }
        }
        return $issues;
    }

    private function forecastConfigurationIssues(): array
    {
        $zone = new DateTimeZone(date_default_timezone_get());
        $sources = $this->forecastSources($zone);
        $issues = [];
        $areas = array_unique(array_column($sources, 'area'));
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

    public function UpdateTariffFields(string $mode, bool $dual, string $currency = '', string $type = ''): void
    {
        $currency = $currency !== '' ? $currency : $this->ReadPropertyString('Currency');
        $this->UpdateFormField('PriceHknRappen', 'visible', $currency === 'CHF');
        $dynamic = $type === '' ? $this->dynamicPurchaseTariff() : $type === 'dynamic';
        foreach ($this->tariffVisibility($mode, $dual, $currency, $dynamic) as $field => $visible) {
            $this->UpdateFormField($field, 'visible', $visible);
        }
        foreach (self::PURCHASE_PRICE_FIELDS as $field) {
            $this->UpdateFormField($field, 'suffix', ' ' . $currency . '/kWh');
        }
    }

    private function tariffVisibility(string $mode, bool $dual, string $currency, bool $dynamic): array
    {
        $fixed = !$dynamic;
        $split = $mode === 'split';
        $offPeak = $fixed && $dual;
        $visible = [
            'PurchaseTariffInput' => $fixed, 'DualTariff' => $fixed,
            'PurchaseTotalPrice' => $fixed && !$split, 'FixedPurchasePrice' => $fixed && $split, 'FixedGridPrice' => $fixed && $split,
            'OffPeakTotalPrice' => $offPeak && !$split, 'OffPeakPurchasePrice' => $offPeak && $split, 'OffPeakGridPrice' => $offPeak && $split,
            'OffPeakStart' => $offPeak, 'OffPeakEnd' => $offPeak, 'OffPeakWeekends' => $offPeak,
            'PurchasePriceAdder' => $dynamic, 'DynamicTariffNote' => $dynamic,
        ];
        foreach (self::PURCHASE_PRICE_FIELDS as $field) {
            $visible[$field . 'Rappen'] = $visible[$field] && $currency === 'CHF';
            $visible[$field] = $visible[$field] && $currency !== 'CHF';
        }
        return $visible;
    }

    private function tariffFormItems(array $items, array $visibility, string $currency): array
    {
        $result = [];
        foreach ($items as $item) {
            $name = $item['name'] ?? '';
            if (isset($visibility[$name])) {
                $item['visible'] = $visibility[$name];
            }
            if (in_array($name, self::PURCHASE_PRICE_FIELDS, true)) {
                $rappen = $name . 'Rappen';
                $result[] = array_replace($item, ['name' => $rappen, 'suffix' => ' Rp./kWh', 'visible' => $visibility[$rappen]]);
                $item['suffix'] = ' ' . $currency . '/kWh';
            }
            $result[] = $item;
        }
        return $result;
    }

    public function GetVisualizationTile(): string
    {
        $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
        $tile['instanceId'] = $this->InstanceID;
        $tile['automaticControl'] = $this->automaticControlEnabled();
        $tile['wallboxControl'] = $this->ReadAttributeBoolean('WallboxControl');
        $payload = json_encode($tile, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        return str_replace('__PV_INITIAL_DATA__', $payload, file_get_contents(__DIR__ . '/module.html'));
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'SetManualPV' && in_array($Value, ['reduce', 'release', 'auto'], true)) {
            $this->setManualPV($Value === 'auto' ? null : $Value);
            return;
        }
        if (!is_bool($Value)) {
            throw new InvalidArgumentException('Ungültige Aktion für die PV-Optimierung.');
        }
        match ($Ident) {
            'SetAutomaticControl' => $this->SetAutomaticControl($Value),
            'SetWallboxControl' => $this->SetWallboxControl($Value),
            default => throw new InvalidArgumentException('Ungültige Aktion für die PV-Optimierung.'),
        };
    }

    private function manualControls(int $now): array
    {
        $manual = json_decode($this->ReadAttributeString('ManualControl'), true) ?? [];
        return array_filter($manual, static fn(array $entry): bool => $entry['until'] > $now);
    }

    private function manualPVTargets(array $plants): array
    {
        return array_column(array_filter($plants, static fn(array $plant): bool => $plant['mode'] !== 'monitor' && $plant['target'] > 0), 'target');
    }

    private function setManualPV(?string $command): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Eine Aktualisierung läuft. Bitte erneut versuchen.');
        }
        try {
            $now = time();
            $manual = $this->manualControls($now);
            if ($command === null) {
                unset($manual['pv']);
            } else {
                $energy = $this->energy();
                $entry = ['command' => $command, 'until' => $now + self::MANUAL_TEST_SECONDS];
                $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
                $entry['targets'] = $this->manualPVTargets($plants);
                if ($entry['targets'] === []) {
                    throw new RuntimeException('Zuerst eine steuerbare PV-Anlage mit Abregelungsgrenze konfigurieren.');
                }
                $manual['pv'] = $entry;
            }
            $this->WriteAttributeString('ManualControl', json_encode((object) $manual, JSON_THROW_ON_ERROR));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->runUpdate(false);
    }

    public function SetWallboxControl(bool $enabled): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Die PV-Optimierung aktualisiert ihre Daten. Bitte erneut versuchen.');
        }
        try {
            $this->WriteAttributeBoolean('WallboxControl', $enabled);
            if (!$enabled) {
                $this->writeWallboxPause(null, time());
            }
            $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
            $tile['wallboxControl'] = $enabled;
            $tile['wallboxStatus'] = $enabled ? 'Wallboxregelung wird geprüft' : 'Wallbox wird an den Energie Manager zurückgegeben';
            $tile['wallboxPause'] = null;
            $this->updateTile($tile);
            $this->SetTimerInterval('Update', 250);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function SetAutomaticControl(bool $enabled): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Die PV-Optimierung aktualisiert ihre Daten. Bitte erneut versuchen.');
        }
        try {
            $this->WriteAttributeInteger('AutomaticControlState', $enabled ? 1 : 0);
            $this->WriteAttributeString('ManualControl', '{}');
            $tile = json_decode($this->ReadAttributeString('Tile'), true) ?? [];
            $tile['automaticControl'] = $enabled;
            if (isset($tile['manual'])) {
                $tile['manual']['pv'] = null;
            }
            $tile['status'] = $enabled ? 'PV-Abregelung wird geprüft' : '';
            $tile['pvCurtailmentUntil'] = null;
            $tile['pvCheckUntil'] = null;
            $this->updateTile($tile);
            $this->SetTimerInterval('Update', 250);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function Refresh(): void
    {
        $this->runUpdate(true);
    }

    public function Update(): void
    {
        if ($this->GetTimerInterval('Update') !== self::UPDATE_INTERVAL) {
            $this->SetTimerInterval('Update', self::UPDATE_INTERVAL);
        }
        if (!$this->runUpdate(false)) {
            $this->SetTimerInterval('Update', 250);
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === IM_CHANGESETTINGS && $SenderID === $this->ReadPropertyInteger('EnergyManagerInstance')) {
            $this->scheduleInputUpdate(self::INPUT_UPDATE_DELAY);
        } elseif ($Message === VM_UPDATE && ($Data[1] ?? false)) {
            $inputs = json_decode($this->GetBuffer('InputUpdates'), true) ?? [];
            if (isset($inputs[$SenderID])) {
                $this->scheduleInputUpdate($inputs[$SenderID]);
            }
        }
    }

    public function UpdateFromInput(): void
    {
        if ($this->GetTimerInterval('InputUpdate') > 0) {
            $this->Update();
        }
    }

    private function scheduleInputUpdate(int $delay): void
    {
        $lock = 'PVOptimierung.InputUpdate.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, self::INPUT_UPDATE_DELAY)) {
            return;
        }
        try {
            $pending = $this->GetTimerInterval('InputUpdate');
            if ($pending !== $delay && ($delay === 0 || $pending === 0 || $delay < $pending)) {
                $this->SetTimerInterval('InputUpdate', $delay);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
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
        ];
        $editor = [];
        foreach ($this->formFields($form['elements']) as $element) {
            if (($element['name'] ?? '') !== 'Plants') {
                continue;
            }
            foreach ($element['columns'] as $column) {
                $name = $column['name'];
                if ($name === 'PlantConnection' || $name === 'PlantCurtailmentLimit') {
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
            'Target' => $native['variables']['target']['id'] ?? 0, 'Guard' => 0, 'ProductionLimit' => 'fixed'];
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
            'PlantDetectedGuard' => ['guard', 'Schalter der Einspeisebegrenzung']] as $field => [$key, $label]) {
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
        $settings['Guard'] = ['visible' => $mode === 'limit'];
        $settings['ProductionLimit'] = ['visible' => $mode === 'limit'];
        $settings['Restricted'] = [
            'visible' => $detected || $mode === 'limit',
            'caption' => $detected ? ($native['goodWe'] ? 'Maximale Netzeinspeisung bei Abregelung' : 'Untergrenze des dynamischen Leistungslimits')
                : 'Grenzwert (bei dynamischer Regelung Untergrenze)',
            'suffix' => $detected ? $native['limitUnit'] : '',
        ];
        if ($detected) {
            $settings['Restricted']['maximum'] = $native['maximum'];
        }
        return $settings;
    }

    private function plantFormRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $native = PlantBindings::native((int) ($row['Instance'] ?? 0));
            $mode = PlantBindings::controlMode($row, $native);
            $restricted = is_numeric($row['Restricted'] ?? null) ? (float) $row['Restricted'] : -1.0;
            $row['PlantCurtailmentLimit'] = in_array($mode, ['native', 'limit'], true) && $restricted >= 0
                ? (string) $restricted . ($mode === 'native' ? $native['limitUnit'] ?? '' : '') : '—';
            if (in_array($mode, ['binary', 'limit'], true)) {
                $row['PlantConnection'] = 'Manuell zugeordnet';
                if ($mode === 'limit' && in_array($row['ProductionLimit'] ?? '', ['watts', 'percent'], true) && $restricted >= 0) {
                    $row['PlantCurtailmentLimit'] = 'Dynamisch bis ' . $restricted . ($row['ProductionLimit'] === 'watts' ? ' W' : ' %');
                }
                continue;
            }
            if ($native === null) {
                $row['PlantConnection'] = $mode === 'native' ? 'Gerätezuordnung prüfen' : 'Nur Messwerte';
                continue;
            }
            $name = $native['goodWe'] ? 'GoodWe' : 'Hoymiles/OpenDTU';
            if (!$native['goodWe'] && $mode === 'native' && $restricted >= 0) {
                $row['PlantCurtailmentLimit'] = 'Dynamisch bis ' . $restricted . ' %';
            }
            $target = $native['variables']['target']['id'];
            $guard = $native['variables']['guard']['id'] ?? null;
            $limits = ['restricted' => $restricted] + $native;
            $row['PlantConnection'] = $name . ' · ' . match (true) {
                !BatteryControl::actionAvailable($target, [1, 2]) => 'Stellvariable prüfen',
                $mode === 'monitor' || !$this->validReducedPVLimit($limits, IPS_GetVariable($target)['VariableType'] === 1) => 'Abregelungsgrenze speichern',
                $guard !== null && !$this->pvLimitSwitchReady($guard) => 'Schalter für Einspeisebegrenzung prüfen',
                default => 'Automatisch zugeordnet',
            };
        }
        unset($row);
        return $rows;
    }

    public function EvaluateForecast(bool $apply): string
    {
        $today = new DateTimeImmutable('today');
        $meters = $this->configuredForecastMeters($this->energy());
        $state = json_decode($this->ReadAttributeString('State'), true) ?? [];
        $context = $this->forecastCalibrationContext($meters, $today->getTimezone(), $state);
        $key = $context['key'];
        $result = ForecastVerification::compare($state, $meters, $key, $today, $context['efficiencyReference']);
        if ($result['factor'] === null) {
            return $result['message'] . "\nFür eine Korrektur braucht es mindestens drei vergleichbare Tage.";
        }
        $current = $this->storedForecastCalibration();
        $before = $this->forecastCorrection($current, $key);
        $message = sprintf('Bisheriger Faktor %.3f · Vorschlag %.3f anhand von %d Tagen.', $before, $result['factor'], $result['count']);
        if ($apply) {
            $lock = $this->updateLock();
            if (!IPS_SemaphoreEnter($lock, 5000)) {
                return 'Eine Aktualisierung läuft. Den Faktor danach erneut übernehmen.';
            }
            try {
                $this->saveForecastCalibration($this->forecastCalibrationResult($context, $today, $result, false));
            } finally {
                IPS_SemaphoreLeave($lock);
            }
            $this->SetTimerInterval('Update', 250);
            $message = sprintf('Faktor von %.3f auf %.3f geändert · %d Vergleichstage.', $before, $result['factor'], $result['count']);
        }
        return $message . "\n" . $result['message'];
    }

    public function ResetForecastCalibration(): void
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Eine Aktualisierung läuft. Den Faktor danach erneut zurücksetzen.');
        }
        try {
            $current = $this->storedForecastCalibration();
            $this->saveForecastCalibration(array_intersect_key($current, ['review' => true]));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->SetTimerInterval('Update', 250);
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

    public function TestControl(string $scenario): string
    {
        $price = match ($scenario) {
            'normal' => 0.0,
            'restricted', 'not_full' => -0.01,
            'missing' => null,
            default => throw new InvalidArgumentException('Unbekanntes Testszenario.'),
        };
        $decision = $this->recommendation($price);
        $plants = PlantBindings::resolve($this->ReadPropertyString('Plants'), $this->InstanceID);
        $state = [];
        [$status, $details] = $this->control($state, $plants, $decision, time(), true);
        $lines = ['Simulation mit gespeicherten Einstellungen · ' . $status];
        foreach ($plants as $index => $plant) {
            $lines[] = $plant['name'] . ' · ' . $details[$index];
        }
        return implode("\n", $lines);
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
            $counts = PlantBindings::controlVariableCounts($plants);
            $devices = [];
            foreach ($plants as $plant) {
                $target = $plant['target'];
                $guard = $plant['guard'];
                $binary = $plant['mode'] === 'binary';
                $goodWePV = $plant['mode'] === 'native' && $plant['goodWe'];
                $measurement = PlantBindings::power($plant);
                $power = $measurement === null ? 'Leistungsmesswert fehlt' : number_format($measurement, 2, ',', '') . ' kW gemessen';
                $issue = match (true) {
                    $plant['mode'] === 'monitor' => 'Nur Messwerte eingerichtet',
                    ($counts[$target] ?? 0) > 1 || ($counts[$guard ?? 0] ?? 0) > 1 => 'Aktionsvariable mehrfach zugeordnet',
                    $goodWePV && $guard === null => 'GoodWe-Freigabeschalter fehlt',
                    $guard !== null && !$this->pvLimitSwitchReady($guard, $plant['mode'] === 'limit' || $goodWePV)
                        => 'Freigabeschalter fehlt oder ist nicht schaltbar',
                    !BatteryControl::actionAvailable($target, $binary ? [0] : [1, 2]) => 'Stellvariable fehlt oder ist nicht schaltbar',
                    !$binary && !$this->validReducedPVLimit($plant, IPS_GetVariable($target)['VariableType'] === 1)
                        => 'Abregelungsgrenze prüfen',
                    default => '',
                };
                $testTargets = $guard !== null && BatteryControl::actionAvailable($guard, [0]) ? [$target, $guard] : [$target];
                $devices[] = ['name' => $plant['name'], 'status' => $power, 'issue' => $issue, 'targets' => $testTargets,
                    'goodWePV' => $goodWePV ? $plant : null,
                    'waitSeconds' => self::PV_TEST_RESPONSE_SECONDS];
            }
            return $devices === [] ? 'Keine PV-Anlagen in der gespeicherten Konfiguration gefunden.' : $this->testDeviceTargets($devices);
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
            if (isset($devices[$index]['goodWePV'])) {
                continue;
            }
            $before = IPS_GetVariable($id)['VariableUpdated'];
            $current = GetValue($id);
            if ($before <= 0 || (!is_bool($current) && (!is_numeric($current) || !is_finite((float) $current)))) {
                $results[$index][] = $label . ' · Aktueller Stellwert fehlt';
                continue;
            }
            if ($this->requestDeviceTestValue($id, $current)) {
                $waitSeconds = $devices[$index]['waitSeconds'];
                $pending[$id] = ['result' => $index, 'label' => $label, 'before' => $before, 'value' => $current,
                    'waitSeconds' => $waitSeconds, 'deadline' => microtime(true) + $waitSeconds];
                continue;
            }
            $results[$index][] = $label . ' · Stellbefehl abgelehnt';
        }
        while ($pending !== []) {
            foreach ($pending as $id => $probe) {
                $updated = IPS_GetVariable($id)['VariableUpdated'] > $probe['before'];
                if ($updated && GetValue($id) === $probe['value']) {
                    $results[$probe['result']][] = $probe['label'] . ' · Stellwert in Symcon bestätigt';
                    unset($pending[$id]);
                } elseif (microtime(true) >= $probe['deadline']) {
                    $seconds = str_replace('.', ',', (string) $probe['waitSeconds']);
                    $message = $updated ? 'kein passender Stellwert gemeldet' : 'keine neue Rückmeldung';
                    $results[$probe['result']][] = $probe['label'] . ' · Stellbefehl angenommen, ' . $message . ' in ' . $seconds . ' s';
                    unset($pending[$id]);
                }
            }
            if ($pending !== []) {
                IPS_Sleep(100);
            }
        }
        foreach ($devices as $index => $device) {
            if (isset($device['goodWePV']) && !isset($results[$index])) {
                $results[$index] = $this->testGoodWePV($device['goodWePV']);
            }
        }
        $lines = ['Gerätetest mit gespeicherter Konfiguration'];
        foreach ($devices as $index => $device) {
            $lines[] = $device['name'] . ' · ' . $device['status'] . ' · ' . implode(' / ', $results[$index] ?? []);
        }
        return implode("\n", $lines);
    }

    private function testGoodWePV(array $plant): array
    {
        $target = $plant['target'];
        $guard = $plant['guard'];
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        if (isset($owned[$target])) {
            return ['GoodWe-Einspeisebegrenzung befindet sich bereits in einem Stellvorgang'];
        }
        $variable = IPS_GetVariable($target);
        if (GetValue($guard) !== false || !$this->samePVSetpoint(GetValue($target), 0) || $variable['VariableUpdated'] <= 0) {
            return ['GoodWe-PV-Test setzt Einspeisebegrenzung Aus und einen bestätigten Grenzwert von 0 W voraus'];
        }

        $integer = $variable['VariableType'] === 1;
        $original = $integer ? 0 : 0.0;
        $testValue = $integer ? self::GOODWE_TEST_POWER : (float) self::GOODWE_TEST_POWER;
        $owned[$target] = [
            'guard' => $guard, 'original' => $original, 'observed' => $original, 'requested' => $testValue,
            'attempt' => time(), 'switchWasOff' => true, 'deviceTest' => true,
        ];
        $this->savePVSetpoints($owned);
        $results = [];
        $switchAttempted = false;
        try {
            $deadline = microtime(true) + self::GOODWE_PV_TEST_RESPONSE_SECONDS;
            if (!$this->testGoodWeValue($target, $testValue, $deadline, true, true)) {
                $results[] = '1 W Testgrenzwert in Symcon unbestätigt · Begrenzung nicht eingeschaltet';
            } elseif (GetValue($guard) !== false || !$this->samePVSetpoint(GetValue($target), $testValue)) {
                $results[] = 'GoodWe-Stellwerte wurden während des Tests geändert';
            } else {
                $results[] = '1 W Testgrenzwert in Symcon bestätigt';
                $switchAttempted = true;
                $owned[$target]['switchAttempt'] = time();
                $this->savePVSetpoints($owned);
                $enabled = $this->testGoodWeValue($guard, true, $deadline, true, true);
                $results[] = $enabled ? 'Einspeisebegrenzung Ein in Symcon bestätigt' : 'Einspeisebegrenzung Ein in Symcon unbestätigt';
            }
        } finally {
            $deadline = microtime(true) + self::GOODWE_PV_RESTORE_SECONDS;
            $current = GetValue($target);
            $matchesTest = $this->samePVSetpoint($current, $testValue) || $this->samePVSetpoint($current, $original);
            $off = $matchesTest && ($switchAttempted
                ? $this->testGoodWeValue($guard, false, $deadline, true, true) : GetValue($guard) === false);
            $current = GetValue($target);
            $reset = $off && ($this->samePVSetpoint($current, $testValue) || $this->samePVSetpoint($current, $original))
                && $this->testGoodWeValue($target, $original, $deadline, true, true);
            if ($reset && GetValue($guard) === false) {
                unset($owned[$target]);
                $this->savePVSetpoints($owned);
                $results[] = 'Rückstellung auf Aus und 0 W in Symcon bestätigt';
            } else {
                $results[] = 'Rückstellung auf Aus und 0 W unbestätigt · PV-Rückgabe wird im Regelzyklus geprüft';
            }
        }
        return $results;
    }

    private function testGoodWeValue(int $id, bool|int|float $value, float $deadline, bool $force = false, bool $fresh = false): bool
    {
        $before = GetValue($id);
        $matchedBefore = $this->samePVSetpoint($before, $value);
        $updated = $fresh ? IPS_GetVariable($id)['VariableUpdated'] : 0;
        if (!$force && $matchedBefore) {
            return true;
        }
        if (microtime(true) >= $deadline || !$this->requestDeviceTestValue($id, $value)) {
            return false;
        }
        do {
            if ($this->samePVSetpoint(GetValue($id), $value)
                && (!$fresh || !$matchedBefore || IPS_GetVariable($id)['VariableUpdated'] > $updated)) {
                return true;
            }
            IPS_Sleep(100);
        } while (microtime(true) < $deadline);
        return false;
    }

    private function requestDeviceTestValue(int $id, mixed $value): bool
    {
        try {
            return @RequestAction($id, $value);
        } catch (Throwable) {
            return false;
        }
    }

    private function runUpdate(bool $manual): bool
    {
        $lock = $this->updateLock();
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return false;
        }
        try {
            $this->scheduleInputUpdate(0);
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
        } catch (Throwable $error) {
            $this->writeWallboxPause(null, time());
            throw $error;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        return true;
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
        return EnergyManager::read($this->ReadPropertyInteger('EnergyManagerInstance'));
    }

    private function batteryHistory(array $batteries, array $series): ?array
    {
        if ($batteries === []) {
            return null;
        }
        $count = count($batteries);
        $powerReadings = array_column($batteries, 'power', 'powerVariable');
        $history = [
            'count' => $count,
            'power' => in_array(null, $powerReadings, true) ? null : array_sum($powerReadings),
            'level' => null,
            'samples' => [],
        ];
        $weights = $levels = $validSeries = [];
        foreach ($batteries as $battery) {
            $id = $battery['levelVariable'];
            $capacity = $count === 1 ? 1.0 : $battery['capacity'];
            if ($id <= 0 || !is_finite($capacity) || $capacity <= 0) {
                return $history;
            }
            $weights[$id] = ($weights[$id] ?? 0.0) + $capacity;
            $levels[$id] = $battery['soc'];
            $validSeries[$id] = array_filter($series[$id] ?? [], static fn(float $value): bool => $value >= 0 && $value <= 100);
        }
        $capacity = array_sum($weights);
        foreach ($weights as &$weight) {
            $weight /= $capacity;
        }
        unset($weight);
        if (!in_array(null, $levels, true)) {
            $history['level'] = array_sum(array_map(static fn(int $id): float => $levels[$id] * $weights[$id], array_keys($levels)));
        }
        $history['samples'] = ArchiveHistory::points($weights, $validSeries);
        return $history;
    }

    private function forecastRows(): array
    {
        $legacy = $this->ReadPropertyBoolean('ForecastAutoCalibration');
        return array_map(static fn(array $row): array => $row + ['AutoCalibration' => $legacy],
            ForecastSources::rows($this->ReadPropertyString('SolarForecasts')));
    }

    private function forecastSources(DateTimeZone $zone): array
    {
        $sources = [];
        $limits = [];
        $location = ForecastSources::symconLocation();
        foreach ($this->forecastRows() as $row) {
            $source = ForecastSources::fromRow($row, $zone, $location);
            if (!$source['enabled']) {
                continue;
            }
            $account = $source['account'];
            $limits[$account] = min($limits[$account] ?? $source['limit'], $source['limit']);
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
            [$attempted, $message] = $this->updateForecastProvider(
                $state, $cache, $today->getTimezone(), $source, $manual, $test, $test || !$fetched, count($sources) === 1
            );
            $fetched = $fetched || $attempted;
            $messages[] = $source['label'] . ' · ' . $message;
            unset($cache);
        }
        return $messages;
    }

    private function updateForecastProvider(
        array &$state, array &$cache, DateTimeZone $zone, array $source, bool $manual, bool $test, bool $allowed, bool $soleSource = false
    ): array
    {
        $issue = ForecastSources::credentialIssue($source);
        if ($issue !== '') {
            $cache['error'] = $issue;
            return [false, $issue];
        }
        $now = time();
        $daylight = null;
        if (!$test && $source['daylight']) {
            $localTime = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
            $daylight = ForecastSources::daylightWindow($localTime, ForecastSources::symconLocation(true));
            if ($daylight === null || $now < $daylight['start'] || $now >= $daylight['end']) {
                return [false, 'Abruf nur bei Tageslicht gemäss Symcon-Standort.'];
            }
        } elseif (!$test && !$manual) {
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
        if ($usage['count'] >= $source['limit'] || (!$test && $now - $attempt < $delay) || !$allowed) {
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
                $applied = null;
                if ($soleSource && $source['autoCalibration']) {
                    $meters = $this->configuredForecastMeters($this->energy());
                    $context = $this->forecastCalibrationContext($meters, $zone, $state);
                    $calibration = $this->reviewForecastCalibration(
                        $this->storedForecastCalibration(), $state, $meters, $context, new DateTimeImmutable('today', $zone)
                    );
                    $applied = $this->meteoblueCalibration($calibration, $context['key'], $parameters['power_efficiency']);
                    if ($applied !== null) {
                        $parameters['power_efficiency'] = $applied['efficiency'];
                    }
                }
                if ($source['hourly']) {
                    $parameters += ['tz' => $zone->getName(), 'timeformat' => 'iso8601'];
                }
                $body = Providers::get('https://my.meteoblue.com/packages/' . $package . '?'
                    . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
                $rows = Providers::meteoblue($body, $zone, $source['field'], $source['unit']);
                if ((float) ($cache['meteoblueCalibration']['ratio'] ?? 1.0) !== ($applied['ratio'] ?? 1.0)) {
                    unset($cache['hours'], $cache['hoursUpdated']);
                }
                $cache['meteoblueCalibration'] = $applied;
                $efficiency = $parameters['power_efficiency'];
                $cache['rows'] = array_map(static fn(array $row): array => $row + ['efficiency' => $efficiency], $rows);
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
        $hkn = $currency === 'CHF' ? max(0.0, $this->ReadPropertyFloat('PriceHknRappen')) / 100 : 0.0;
        $priceFactor = $this->ReadPropertyFloat('PriceFactor') / 100;
        $priceFee = $this->ReadPropertyFloat('PriceFee');
        $purchaseEnabled = $this->dynamicPurchaseTariff();
        $purchaseAdder = $this->purchasePriceProperty('PurchasePriceAdder');
        foreach ($market['rows'] ?? [] as $row) {
            $base = $rate !== null ? $row['value'] / 1000 * $rate * $priceFactor - $priceFee : null;
            $converted = $base === null ? null : $base + $hkn;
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
            $interval = ['start' => $row['start'], 'end' => $row['end']];
            if ($row['end'] > $now - 7200) {
                $graphPrices[] = $interval + ['value' => $converted];
            }
        }
        $purchaseTariff = $purchaseEnabled
            ? ($purchasePrice === null ? null : ['total' => $purchasePrice, 'period' => 'Spotpreis', 'split' => false])
            : $this->fixedPurchaseTariffAt($now, $today->getTimezone());

        $forecast = $this->forecastView($state, $today, $now);
        $nextForecast = $forecast['hasSources']
            ? $this->forecastSchedule($state, (new DateTimeImmutable('@' . $now))->setTimezone($today->getTimezone()))['next'] : null;
        $mixedForecast = $forecast['mixed'];
        $hourlyForecast = $forecast['hourly'];
        $tomorrow = $mixedForecast[1]['value'];
        $forecastLabel = $forecast['label'];
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        $this->syncInputSubscriptions($energy, $plants);
        $meters = $this->forecastMeters($plants);
        $calibrationContext = $this->forecastCalibrationContext($meters, $today->getTimezone(), $state);
        $calibrationKey = $calibrationContext['key'];
        if ($tomorrow !== null) {
            $date = $today->modify('+1 day')->format('Y-m-d');
            $efficiency = $mixedForecast[1]['efficiency'] ?? null;
            $base = $forecast['meteoblueBase'];
            $ratio = $efficiency > 0 && $base > 0 ? $efficiency / $base : 1.0;
            $state['forecastJournal'][$date] = ['key' => $calibrationKey, 'value' => $tomorrow / $ratio];
            $reference = $calibrationContext['efficiencyReference'];
            if ($reference !== null) {
                $state['forecastJournal'][$date] += ['referenceKey' => $reference['key'], 'baseEfficiency' => $reference['base']];
            }
            if ($forecast['partialCalibration']) {
                $state['forecastJournal'][$date]['adjustable'] = $forecast['adjustableDays'][1];
            }
        }
        $calibration = $this->storedForecastCalibration();
        if ($forecast['calibrationEnabled']) {
            $calibration = $this->reviewForecastCalibration($calibration, $state, $meters, $calibrationContext, $today);
        }
        $correction = $forecast['calibrationEnabled'] ? $this->forecastCorrection($calibration, $calibrationKey) : 1.0;
        if (!$forecast['directCorrection'] && $correction !== 1.0) {
            $mixedForecast = $this->correctForecast($mixedForecast, $correction, $forecast['adjustableDays']);
            $hourlyForecast = $this->correctForecast($hourlyForecast, $correction, $forecast['adjustableHours']);
            $tomorrow = $mixedForecast[1]['value'];
        }
        $requestCalibration = $forecast['meteoblueCalibration'];
        $appliedCalibration = $requestCalibration === null ? null : [
            'percent' => round(($requestCalibration['ratio'] - 1) * 100, 1),
            'automatic' => $requestCalibration['automatic'], 'efficiency' => $requestCalibration['efficiency'] * 100,
        ];
        if (!$forecast['directCorrection'] && $forecast['calibrationEnabled'] && ($calibration['key'] ?? '') === $calibrationKey
            && isset($calibration['factor']) && max([0, ...$forecast['adjustableDays']]) > 0) {
            $appliedCalibration = ['percent' => round(($correction - 1) * 100, 1), 'automatic' => $calibration['automatic'] ?? false];
            if ($forecast['partialCalibration']) {
                $appliedCalibration['partial'] = true;
            }
            foreach ($forecast['adjustableDays'] as $offset => $contribution) {
                if ($contribution > 0) {
                    $mixedForecast[$offset]['correctionFactor'] = $correction;
                }
            }
        }
        $power = $this->measure($plants);
        $manual = $this->manualControls($now);
        $manualPV = $manual['pv'] ?? null;
        $wallbox = $this->selectedWallbox($energy);
        $plugVariable = $wallbox['plugVariable'] ?? 0;
        $historyIds = [
            ...array_keys($energy['gridMeters']), ...array_column($energy['batteries'], 'levelVariable'),
            $wallbox['powerVariable'] ?? 0, $wallbox['socVariable'] ?? 0, $plugVariable,
        ];
        $archiveID = ArchiveHistory::instance();
        $archiveCache = json_decode($this->GetBuffer('ArchiveCharts'), true) ?? [];
        $archive = $archiveCache['history'] ?? [];
        $series = ArchiveHistory::read($archiveID, $historyIds, $now, $archive);
        $midnight = $today->setTime(0, 0);
        $pvDaylight = ForecastSources::daylightWindow($today, ForecastSources::symconLocation(true));
        $production = $archiveCache['production'] ?? [];
        $measured = ArchiveHistory::production($archiveID, $meters, $midnight->getTimestamp(), $now, $production);
        $newCache = ['history' => $archive, 'production' => $production];
        if ($newCache !== $archiveCache) {
            $this->SetBuffer('ArchiveCharts', json_encode($newCache, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        }
        unset($state['samples'], $state['plantSamples'], $state['measurement'], $state['batteryHistory'], $state['gridHistory']);
        $batteryHistory = $this->batteryHistory($energy['batteries'], $series);
        $gridSamples = ArchiveHistory::points($energy['gridMeters'], $series);
        $storedJournal = $this->ReadAttributeString('ControlJournal');
        $journal = new ControlJournal(json_decode($storedJournal, true) ?? [], $now);
        $journalContext = ['currency' => $currency, 'price' => $compensation, 'import' => $energy['import'], 'export' => $energy['export']];
        if (array_column($mixedForecast, 'value') !== [null, null, null]) {
            $comparison = $forecast['directCorrection'] ? ($requestCalibration['comparison'] ?? []) : $calibration;
            $this->journalForecastCorrection($state, $journal, $appliedCalibration, $forecast, $comparison, $now);
        }
        $this->notifyForecastCorrection($state, $now);
        $decision = $this->recommendation($compensation);
        $batteryStatus = $this->releaseLegacyBattery($state, $energy, $now, $journal, $journalContext);
        if ($batteryHistory !== null) {
            $batteryHistory['status'] = $batteryStatus;
        }
        $loadStatuses = $this->releaseLegacyLoads($state, $now, $journal, $journalContext);
        foreach ($energy['loads'] as $load) {
            if (($load['power'] ?? 0) > 50) {
                $loadStatuses[] = $load['name'] . ' · ' . number_format($load['power'] / 1000, 2, ',', '') . ' kW';
            }
        }
        $negativeWindows = $wallbox !== null || $decision === false
            ? VehicleChargingHistory::negativeWindows($graphPrices, $hourlyForecast, $now) : [];
        $wallboxView = $wallbox === null ? null : $this->wallboxView(
            $wallbox, $archiveID, $series, $graphPrices, $negativeWindows, $now
        );
        $wallboxNotice = $this->restoreLegacyWallboxCharging($journal, $journalContext)
            ? '' : 'Frühere Wallbox-Einstellungen werden zurückgegeben';
        [$wallboxPause, $wallboxStatus] = $this->updateWallboxPause(
            $energy, $wallbox, $wallboxView, $hourlyForecast, $power, $compensation, $now, $journal, $journalContext
        );
        if ($manualPV === null) {
            $upcoming = $this->upcomingPVCheck($graphPrices, $energy, $now);
            [$pvDecision, $stageTargets, $pvWait] = $this->stageCurtailment($state, $energy, $plants, $decision, $now, $upcoming);
        } else {
            unset($state['pvCurtailment'], $state['pvSurplusWait'], $state['pvCheckUntil'], $state['chargingPeak']);
            $pvDecision = $manualPV['command'] === 'release';
            $stageTargets = null;
            $pvWait = '';
        }
        [$status, $plantStatuses] = $this->control(
            $state, $plants, $pvDecision, $now, stageTargets: $stageTargets, manualTargets: $manualPV['targets'] ?? null,
            journal: $journal, context: $journalContext, handBackReason: $pvWait
        );
        if ($pvWait !== '') {
            $status = $pvWait;
        }
        if ($pvDecision === false && ($this->automaticControlEnabled() || $manualPV !== null) && $plants !== []) {
            $state['forecastCurtailment'][$today->format('Y-m-d')] = true;
        }
        $oldestForecast = $today->modify('-14 days')->format('Y-m-d');
        foreach (['forecastJournal', 'forecastCurtailment'] as $key) {
            $state[$key] = array_filter($state[$key] ?? [], static fn(string $date): bool => $date >= $oldestForecast, ARRAY_FILTER_USE_KEY);
        }
        $this->updateControlJournal($state, $energy, $journal, $storedJournal);
        $plantReadings = [];
        $ownedPV = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        if (isset($state['pvCheckUntil']) && ($ownedPV !== [] || ($state['pvCheckPending'] ?? false))) {
            $state['pvCheckUntil'] = max($state['pvCheckUntil'], $now + $this->consumerWaitSeconds($energy));
            $status = $ownedPV !== [] ? 'PV-Rückgabe wartet auf Rückmeldung'
                : 'PV-Überschuss für den Energie Manager freigeben bis ' . date('H:i:s', $state['pvCheckUntil']);
        }
        $state['pvCheckPending'] = isset($state['pvCheckUntil']) && $ownedPV !== [];
        $currentNegativeWindow = $negativeWindows[0] ?? null;
        $pvCurtailmentUntil = $manualPV === null && $pvDecision === false && $this->automaticControlEnabled()
            && $currentNegativeWindow !== null && $currentNegativeWindow['start'] <= $now
            && $this->pvCurtailmentApplied($ownedPV) ? $currentNegativeWindow['end'] : null;
        foreach ($plants as $index => $plant) {
            $plantReadings[] = [
                'name' => $plant['name'],
                'power' => $plant['reading'],
                'mode' => $plant['mode'],
                'status' => $plantStatuses[$index] ?? ($plant['mode'] === 'monitor' ? 'Nur Anzeige' : 'Automatik aus'),
                'releasePending' => isset($ownedPV[$plant['target']]),
            ];
        }

        $this->SetValue('MarketPrice', $price ?? 0.0);
        $this->SetValue('Compensation', $compensation ?? 0.0);
        $this->SetValue('CurrencyCode', $currency);
        $this->SetValue('PriceAvailable', $compensation !== null);
        $this->SetValue('CurrentPower', $power ?? 0.0);
        foreach (self::FORECAST_DAYS as $offset => [, $ident]) {
            $this->SetValue($ident, $mixedForecast[$offset]['value'] ?? 0.0);
        }
        $this->SetValue('FeedInRecommended', $decision ?? false);
        $this->SetValue('RecommendationValid', $decision !== null);
        $details = array_map(static fn(array $plant): string => $plant['name'] . ' · ' . $plant['status'], $plantReadings);
        $this->SetValue('ControlStatus', implode("\n", [$status !== '' ? $status : 'PV-Automatik aus', ...$details]));
        $this->SetValue('IntegrationStatus', implode("\n", array_filter([$batteryStatus, $wallboxStatus, $wallboxNotice, ...$loadStatuses])));
        $this->configureArchiveLogging($archiveID, [...array_keys($meters), ...$historyIds, $wallbox['energyVariable'] ?? 0], $now, $plugVariable);
        $this->publishPurchasePrices($purchaseEnabled, $purchasePrices);
        $this->updateTile([
            'now' => $now,
            'zone' => $today->getTimezone()->getName(),
            'currency' => $currency,
            'market' => $price,
            'compensation' => $compensation,
            'hknSurcharge' => $hkn,
            'power' => $power,
            'plants' => $plantReadings,
            'todayForecast' => $mixedForecast[0]['value'],
            'tomorrow' => $tomorrow,
            'status' => $status,
            'automaticControl' => $this->automaticControlEnabled(),
            'pvCurtailmentUntil' => $pvCurtailmentUntil,
            'pvCheckUntil' => $ownedPV === [] ? ($state['pvCheckUntil'] ?? null) : null,
            'wallboxControl' => $this->ReadAttributeBoolean('WallboxControl'),
            'wallboxStatus' => $wallboxStatus,
            'wallboxNotice' => $wallboxNotice,
            'wallbox' => $wallboxView,
            'wallboxPause' => $wallboxPause,
            'manual' => [
                'pvReady' => $this->manualPVTargets($plants) !== [],
                'pv' => $manualPV === null ? null : ['until' => $manualPV['until'], 'command' => $manualPV['command']],
            ],
            'integration' => $this->ReadPropertyInteger('EnergyManagerInstance') > 0 ? [
                'import' => $energy['import'],
                'export' => $energy['export'],
                'samples' => $gridSamples,
                'purchase' => $purchaseTariff,
                'status' => $loadStatuses,
            ] : null,
            'measuredSolar' => [
                'today' => [
                    'start' => $midnight->getTimestamp(),
                    'end' => $midnight->modify('+1 day')->getTimestamp(),
                    'value' => $measured['total'],
                    'startedAt' => $measured['startedAt'],
                ],
                'hours' => $measured['hours'],
                'power' => $measured['power'],
                'daylight' => $pvDaylight,
            ],
            'batteryHistory' => $batteryHistory,
            'forecastLabel' => $forecastLabel,
            'nextForecast' => $nextForecast,
            'forecastCorrection' => $appliedCalibration,
            'forecastChart' => $forecast['hasSources'] ? ['rows' => $mixedForecast, 'hours' => $hourlyForecast] : null,
            'prices' => $graphPrices,
            'priceChartEnd' => $graphPrices === [] ? null : max(array_column($graphPrices, 'end')),
            'controlJournal' => $journal->entries(),
            'marketError' => $market['error'] ?? ($rate !== null ? '' : $this->exchangeMessage($exchange, $currency)),
            'forecastError' => $forecast['error'] ?? '',
        ]);
    }

    private function publishPurchasePrices(bool $enabled, array $prices): void
    {
        $ident = 'PurchaseMarketData';
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false && $enabled) {
            $id = $this->RegisterVariableString($ident, 'Bezugspreise für Energie Manager', '', 110);
        }
        if ($id <= 0 || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType'] !== 3) {
            return;
        }
        $data = json_encode($prices, JSON_THROW_ON_ERROR);
        if ($data !== $this->GetValue($ident)) {
            $this->SetValue($ident, $data);
        }
    }

    private function journalForecastCorrection(
        array &$state, ControlJournal $journal, ?array $correction, array $forecast, array $comparison, int $now
    ): void {
        $previous = $state['appliedForecastCorrection'] ?? null;
        if ($previous == $correction) {
            return;
        }
        $state['appliedForecastCorrection'] = $correction;
        $percent = $correction['percent'] ?? 0;
        $change = $correction === null ? 'Korrektur zurückgesetzt'
            : 'Prognosekorrektur ' . ($percent > 0 ? '+' : '') . number_format($percent, 1, ',', '') . ' %';
        $efficiency = $forecast['meteoblueUsed'];
        $method = match (true) {
            $efficiency !== null => 'Meteoblue-Wirkungsgrad ' . number_format($efficiency, 3, ',', ''),
            $correction === null => 'Aktuelle Prognose verwendet wieder die Grundeinstellung',
            default => 'Korrektur der zusammengefassten Prognose',
        };
        $details = $method;
        if ($efficiency !== null) {
            $oldEfficiency = isset($previous['efficiency']) ? $previous['efficiency'] / 100 : $forecast['meteoblueBase'];
            if ($oldEfficiency !== null && abs($oldEfficiency - $efficiency) >= 0.0005) {
                $details = 'Meteoblue-Wirkungsgrad ' . number_format($oldEfficiency, 3, ',', '')
                    . ' → ' . number_format($efficiency, 3, ',', '');
            }
        }
        if ($correction !== null && isset($comparison['count'], $comparison['predicted'], $comparison['measured'])) {
            $details .= sprintf(' · %d Vergleichstage · Prognose %s kWh · gemessen %s kWh', $comparison['count'],
                number_format($comparison['predicted'], 1, ',', ''), number_format($comparison['measured'], 1, ',', ''));
        }
        $journal->command('forecast-correction', ['kind' => 'forecast', 'device' => 'Solarprognose',
            'action' => $change, 'reason' => $details], [], true, false);
        $oldPercent = (float) ($previous['percent'] ?? 0);
        $newPercent = (float) ($correction['percent'] ?? 0);
        $targets = $this->forecastPushTargets();
        if ($this->ReadPropertyBoolean('ForecastPushEnabled') && $targets !== []
            && ($oldPercent !== $newPercent || ($newPercent !== 0.0 && ($previous['efficiency'] ?? null) != ($correction['efficiency'] ?? null)))) {
            $state['forecastPush'] = [
                'text' => $change . ' · ' . $method,
                'expires' => $now + 86400,
                'attempts' => array_fill_keys($targets, 0),
            ];
        }
    }

    private function updateControlJournal(array $state, array $energy, ControlJournal $journal, string $stored): void
    {
        $active = [];
        foreach (json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [] as $id => $record) {
            $active['pv:' . $id] = [];
        }
        foreach ($state['managedLoads'] ?? [] as $id => $record) {
            $active['load:' . $id] = ['watts' => $energy['loads'][$id]['power'] ?? null];
        }
        if ($this->GetValue('WallboxChargePause') === true) {
            $active['wallbox-pause'] = [];
        }
        $journal->update($active, static function (int $id): mixed {
            try {
                return IPS_VariableExists($id) ? GetValue($id) : null;
            } catch (Throwable) {
                return null;
            }
        });
        $updated = json_encode($journal->data(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if ($updated !== $stored) {
            $this->WriteAttributeString('ControlJournal', $updated);
        }
    }

    private function forecastSchedule(array $state, DateTimeImmutable $now): array
    {
        $sources = $this->forecastSources($now->getTimezone());
        $days = array_map(static fn(int $offset): DateTimeImmutable => $now->setTime(0, 0)->modify($offset . ' days'), [-1, 0, 1, 2]);
        $format = static fn(int $time, string $format): string => (new DateTimeImmutable('@' . $time))->setTimezone($now->getTimezone())->format($format);
        $lines = [];
        $daylight = [];
        if (array_filter($sources, static fn(array $source): bool => $source['daylight']) !== []) {
            $location = ForecastSources::symconLocation(true);
            if ($location === null) {
                $lines[] = 'Für den Tageslichtabruf Koordinaten unter Kern-Instanzen → Standort hinterlegen.';
            } else {
                $daylight = array_map(static fn(DateTimeImmutable $day): ?array => ForecastSources::daylightWindow($day, $location), array_slice($days, 1));
                $lines[] = $daylight[0] === null ? 'Kein Tageslichtfenster heute' : 'Sonne heute '
                    . $format($daylight[0]['start'], 'H:i') . '–' . $format($daylight[0]['end'], 'H:i');
            }
        }
        $next = null;
        foreach ($sources as $source) {
            if (ForecastSources::credentialIssue($source) !== '' || (!$source['daylight'] && $source['schedule'] === null)) {
                continue;
            }
            $windows = $source['daylight'] ? $daylight : array_map(static function (DateTimeImmutable $day) use ($source): array {
                ['from' => $from, 'until' => $until] = $source['schedule'];
                if ($from === $until) {
                    return ['start' => $day->getTimestamp(), 'end' => $day->modify('+1 day')->getTimestamp()];
                }
                $endDay = $until < $from ? $day->modify('+1 day') : $day;
                return [
                    'start' => $day->setTime(intdiv($from, 60), $from % 60)->getTimestamp(),
                    'end' => $endDay->setTime(intdiv($until, 60), $until % 60)->getTimestamp(),
                ];
            }, $days);
            $cache = $state['forecastSources'][$source['key']] ?? [];
            $attempt = $cache['attempt'] ?? $cache['updated'] ?? 0;
            $quota = $state['quota'][$source['account']] ?? [];
            $caption = $source['label'] . ' · ' . ($source['interval'] > 0 ? 'alle ' . $source['interval'] . ' min' : 'nach Tageslimit verteilt');
            foreach (array_filter($windows) as $window) {
                $delay = ForecastSources::intervalSeconds($source, $source['daylight'] ? $window : null);
                $candidate = max($window['start'], $now->getTimestamp(), $attempt + $delay);
                if (($quota['day'] ?? '') === gmdate('Y-m-d', $candidate) && ($quota['count'] ?? 0) >= $source['limit']) {
                    $candidate = intdiv($candidate, 86400) * 86400 + 86400;
                }
                if ($candidate < $window['end']) {
                    $next = min($next ?? $candidate, $candidate);
                    $caption .= ' · Nächster Abruf ' . $format($candidate, 'd.m. H:i');
                    break;
                }
            }
            $lines[] = $caption;
        }
        return ['next' => $next, 'lines' => $lines];
    }

    private function forecastView(array $state, DateTimeImmutable $today, int $now): array
    {
        $days = [];
        for ($offset = 0; $offset < count(self::FORECAST_DAYS); $offset++) {
            $days[] = $today->modify('+' . $offset . ' days');
        }
        $sources = $this->forecastSources($today->getTimezone());
        $directCorrection = count($sources) === 1 && $sources[0]['provider'] === 'meteoblue';
        $calibratedSources = count(array_filter($sources, static fn(array $source): bool => $source['autoCalibration']));
        $meteoblueBase = $directCorrection ? $sources[0]['parameters']['power_efficiency'] : null;
        $meteoblueUsed = null;
        $meteoblueCalibration = null;
        $meteoblueRows = [];
        $hourSlots = [];
        if (array_filter($sources, static fn(array $source): bool => $source['hourly'] || $source['provider'] === 'solcast') !== []) {
            $end = $days[2]->getTimestamp();
            for ($start = $days[0]->getTimestamp(); $start < $end; $start += 3600) {
                $hourSlots[] = ['start' => $start, 'end' => min($start + 3600, $end)];
            }
        }
        $areas = [];
        $errors = [];
        foreach ($sources as $source) {
            $cache = $state['forecastSources'][$source['key']] ?? [];
            $rows = $now - ($cache['updated'] ?? 0) <= 36 * 3600 ? $cache['rows'] ?? [] : [];
            $daily = $source['provider'] === 'meteoblue';
            $intervals = !$daily ? $rows : [];
            if ($source['hourly'] && $now - ($cache['hoursUpdated'] ?? 0) <= 36 * 3600) {
                $intervals = $cache['hours'] ?? [];
            }
            $applied = $cache['meteoblueCalibration'] ?? null;
            if ($directCorrection && ($rows !== [] || $intervals !== [])) {
                $meteoblueCalibration = $applied;
                $meteoblueUsed = $applied['efficiency'] ?? $meteoblueBase;
                $meteoblueRows = array_column($rows, null, 'start');
            } elseif ($applied !== null) {
                $rows = $this->correctForecast($rows, 1 / $applied['ratio']);
                $intervals = $this->correctForecast($intervals, 1 / $applied['ratio']);
            }
            $areas[$source['area']][] = [
                'calibrate' => $source['autoCalibration'],
                'days' => array_map(static fn(DateTimeImmutable $day): ?float => Providers::dayEnergy($rows, $day, $daily), $days),
                'hours' => array_map(static function (array $slot) use ($intervals): ?float {
                    $duration = $slot['end'] - $slot['start'];
                    $energy = Providers::intervalEnergy($intervals, $slot['start'], $slot['end']);
                    return $energy === null ? null : $energy * 3600 / $duration;
                }, $hourSlots),
            ];
            if (!empty($cache['error'])) {
                $errors[] = $source['label'] . ' · ' . $cache['error'];
            }
        }
        $overlap = count($areas) > 1 && isset($areas['']);
        if ($overlap) {
            $errors[] = self::OVERLAPPING_FORECAST_AREAS;
        }
        $mixed = $adjustableDays = [];
        foreach ($days as $offset => $day) {
            [$value, $adjustableDays[$offset]] = $overlap ? [null, 0.0] : $this->forecastTotal($areas, $offset, 'days');
            $mixed[] = [
                'start' => $day->getTimestamp(), 'end' => $day->modify('+1 day')->getTimestamp(),
                'value' => $value,
            ];
            if ($directCorrection && $value !== null) {
                $mixed[$offset]['efficiency'] = $meteoblueRows[$day->getTimestamp()]['efficiency'] ?? $meteoblueUsed;
            }
        }
        $hourly = $adjustableHours = [];
        foreach ($hourSlots as $index => $slot) {
            [$value, $adjustableHours[$index]] = $overlap ? [null, 0.0] : $this->forecastTotal($areas, $index, 'hours');
            $hourly[] = $slot + ['value' => $value];
        }
        $selected = $sources[0] ?? null;
        return [
            'mixed' => $mixed, 'hourly' => $hourly, 'hasSources' => $sources !== [],
            'directCorrection' => $directCorrection, 'meteoblueCalibration' => $meteoblueCalibration,
            'meteoblueBase' => $meteoblueBase, 'meteoblueUsed' => $meteoblueUsed,
            'calibrationEnabled' => $calibratedSources > 0,
            'partialCalibration' => $calibratedSources > 0 && $calibratedSources < count($sources),
            'adjustableDays' => $adjustableDays, 'adjustableHours' => $adjustableHours,
            'label' => match (true) {
                $overlap => 'Anlagenzuordnung prüfen',
                count($areas) > 1 => 'Summe der Teilanlagen',
                $sources === [] => 'Keine aktive Quelle für die Solarprognose',
                count($sources) === 1 => $selected['label'],
                default => 'Mittelwert der Prognosen',
            },
            'error' => implode(' · ', $errors),
        ];
    }

    private function correctForecast(array $rows, float $factor, ?array $contributions = null): array
    {
        foreach ($rows as $index => &$row) {
            if ($row['value'] !== null) {
                $row['value'] += ($contributions[$index] ?? $row['value']) * ($factor - 1);
            }
        }
        return $rows;
    }

    private function forecastTotal(array $areas, int $index, string $period): array
    {
        if ($areas === []) {
            return [null, 0.0];
        }
        $total = $adjustable = 0.0;
        foreach ($areas as $members) {
            $sum = $selected = 0.0;
            $count = 0;
            foreach ($members as $source) {
                $value = $source[$period][$index];
                if ($value !== null) {
                    $sum += $value;
                    $selected += $source['calibrate'] ? $value : 0.0;
                    $count++;
                }
            }
            if ($count === 0) {
                return [null, 0.0];
            }
            $total += $sum / $count;
            $adjustable += $selected / $count;
        }
        return [$total, $adjustable];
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

    private function syncInputSubscriptions(array $energy, array $plants): void
    {
        $powerVariables = array_merge(
            array_keys($energy['gridMeters']),
            array_column($energy['loads'], 'powerVariable'),
            array_column($energy['loads'], 'commandVariable'),
            array_column($energy['batteries'], 'powerVariable'),
            array_column($energy['batteries'], 'levelVariable'),
            array_column($energy['wallboxes'], 'socVariable'),
            $plants === [] ? [$this->ReadPropertyInteger('PowerVariable')] : array_column($plants, 'power'),
            [$energy['plannedLoadVariable'] ?? 0]
        );
        $inputs = array_fill_keys($powerVariables, self::POWER_UPDATE_DELAY);
        foreach ($energy['loads'] as $mode => $load) {
            foreach (EnergyManager::conditionVariables($load['condition']) as $id) {
                $inputs[$id] ??= self::INPUT_UPDATE_DELAY;
            }
            $inputs[$mode] = self::INPUT_UPDATE_DELAY;
            if (is_bool($load['command'])) {
                $inputs[$load['commandVariable']] = self::INPUT_UPDATE_DELAY;
            }
        }
        foreach (array_column($energy['wallboxes'], 'plugVariable') as $id) {
            $inputs[$id] = self::INPUT_UPDATE_DELAY;
        }
        $inputs = array_filter($inputs, fn(int $id): bool => $id > 1 && IPS_VariableExists($id)
            && IPS_GetParent($id) !== $this->InstanceID, ARRAY_FILTER_USE_KEY);
        $mapping = json_encode($inputs, JSON_THROW_ON_ERROR);
        if ($this->GetBuffer('InputUpdates') !== $mapping) {
            $this->SetBuffer('InputUpdates', $mapping);
        }

        $manager = $energy['available'] ? $this->ReadPropertyInteger('EnergyManagerInstance') : 0;
        $registered = $this->GetMessageList();
        foreach ($registered as $id => $messages) {
            if (!isset($inputs[$id]) && in_array(VM_UPDATE, $messages, true)) {
                $this->UnregisterMessage($id, VM_UPDATE);
            }
            if ($id !== $manager && in_array(IM_CHANGESETTINGS, $messages, true)) {
                $this->UnregisterMessage($id, IM_CHANGESETTINGS);
            }
        }
        foreach (array_keys($inputs) as $id) {
            if (!in_array(VM_UPDATE, $registered[$id] ?? [], true)) {
                $this->RegisterMessage($id, VM_UPDATE);
            }
        }
        if ($manager > 1 && !in_array(IM_CHANGESETTINGS, $registered[$manager] ?? [], true)) {
            $this->RegisterMessage($manager, IM_CHANGESETTINGS);
        }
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

    private function forecastCalibrationContext(array $meters, DateTimeZone $zone, array $state): array
    {
        $signature = ForecastSources::signature($this->forecastRows(), $zone, ForecastSources::symconLocation());
        $key = hash('sha256', serialize([$meters, $zone->getName(), $signature]));
        $legacy = $state['legacyForecastCalibration'] ?? [];
        if (($legacy['signature'] ?? '') === json_encode($signature, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) {
            $fields = json_decode($legacy['fields'], true, 512, JSON_THROW_ON_ERROR);
            $key = hash('sha256', serialize([$meters, $zone->getName(), ...$fields]));
        }
        $reference = null;
        if (count($signature) === 1 && $signature[0][0] === 'meteoblue') {
            $base = $signature[0][2][0]['power_efficiency'];
            if (is_finite($base) && $base > 0) {
                $signature[0][2][0]['power_efficiency'] = null;
                $reference = [
                    'base' => $base, 'signature' => $signature,
                    'key' => hash('sha256', serialize([$meters, $zone->getName(), $signature])),
                ];
            }
        }
        return ['key' => $key, 'efficiencyReference' => $reference];
    }

    private function configuredForecastMeters(array $energy): array
    {
        $plants = PlantBindings::resolve(json_encode($this->plantSettings($energy), JSON_THROW_ON_ERROR), $this->InstanceID);
        return $this->forecastMeters($plants);
    }

    private function storedForecastCalibration(): array
    {
        return json_decode($this->ReadAttributeString('ForecastCalibration'), true) ?? [];
    }

    private function forecastCorrection(array $current, string $key): float
    {
        return ($current['key'] ?? '') === $key ? (float) ($current['factor'] ?? 1.0) : 1.0;
    }

    private function meteoblueCalibration(array $current, string $key, float $base): ?array
    {
        if (($current['key'] ?? '') !== $key || !isset($current['factor']) || !is_finite($base) || $base <= 0) {
            return null;
        }
        $efficiency = max(0.00001, min(1.0, round($base * $this->forecastCorrection($current, $key), 5)));
        return [
            'base' => $base, 'efficiency' => $efficiency, 'ratio' => $efficiency / $base,
            'automatic' => $current['automatic'] ?? false,
            'comparison' => array_intersect_key($current, ['count' => true, 'predicted' => true, 'measured' => true]),
        ];
    }

    private function reviewForecastCalibration(array $current, array $state, array $meters, array $context, DateTimeImmutable $today): array
    {
        $key = $context['key'];
        $date = $today->format('Y-m-d');
        $review = $current['review'] ?? [];
        $reference = $context['efficiencyReference']['key'] ?? null;
        if (($review['key'] ?? '') === $key && ($review['date'] ?? '') === $date && ($review['efficiencyReference'] ?? null) === $reference) {
            return $current;
        }
        try {
            $result = ForecastVerification::compare($state, $meters, $key, $today, $context['efficiencyReference']);
        } catch (Throwable $error) {
            $this->SendDebug('Solarprognose', $error->getMessage(), 0);
            $result = ['factor' => null, 'count' => 0];
        }
        if ($result['factor'] !== null) {
            $current = $this->forecastCalibrationResult($context, $today, $result, true);
        } else {
            $current['review'] = ['key' => $key, 'date' => $date, 'count' => $result['count'], 'efficiencyReference' => $reference];
        }
        $this->saveForecastCalibration($current);
        return $current;
    }

    private function forecastCalibrationResult(array $context, DateTimeImmutable $today, array $result, bool $automatic): array
    {
        $key = $context['key'];
        $date = $today->format('Y-m-d');
        return [
            'key' => $key, 'date' => $date, 'automatic' => $automatic,
            'factor' => $result['factor'], 'count' => $result['count'],
            'predicted' => $result['predicted'], 'measured' => $result['measured'],
            'review' => [
                'key' => $key, 'date' => $date, 'count' => $result['count'],
                'efficiencyReference' => $context['efficiencyReference']['key'] ?? null,
            ],
        ];
    }

    private function saveForecastCalibration(array $current): void
    {
        $this->WriteAttributeString('ForecastCalibration', json_encode((object) $current, JSON_THROW_ON_ERROR));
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
                $rows[] = ['Instance' => IPS_GetParent($power), 'Mode' => 'monitor', 'Power' => $power, 'Unit' => 'w', 'Target' => 0, 'Restricted' => -1];
                $used[] = $power;
            }
        }
        return $rows;
    }

    private function dynamicPurchaseTariff(): bool
    {
        return $this->ReadPropertyString('PurchaseTariffType') === 'dynamic';
    }

    private function purchaseTariff(): array
    {
        $split = $this->ReadPropertyString('PurchaseTariffInput') === 'split';
        return [
            'split' => $split,
            'highEnergy' => $this->purchasePriceProperty($split ? 'FixedPurchasePrice' : 'PurchaseTotalPrice'),
            'highGrid' => $split ? $this->purchasePriceProperty('FixedGridPrice') : 0,
            'lowEnergy' => $this->purchasePriceProperty($split ? 'OffPeakPurchasePrice' : 'OffPeakTotalPrice'),
            'lowGrid' => $split ? $this->purchasePriceProperty('OffPeakGridPrice') : 0,
            'dual' => $this->ReadPropertyBoolean('DualTariff'),
            'start' => trim($this->ReadPropertyString('OffPeakStart')),
            'end' => trim($this->ReadPropertyString('OffPeakEnd')),
            'weekends' => $this->ReadPropertyBoolean('OffPeakWeekends'),
        ];
    }

    private function purchasePriceProperty(string $field): float
    {
        return $this->ReadPropertyString('Currency') === 'CHF'
            ? $this->ReadPropertyFloat($field . 'Rappen') / 100
            : $this->ReadPropertyFloat($field);
    }

    private function fixedPurchaseTariffAt(int $now, DateTimeZone $zone): ?array
    {
        $tariff = $this->purchaseTariff();
        $purchase = PurchaseTariff::at($now, $zone, $tariff);
        return isset($purchase['total']) ? $purchase + ['split' => $tariff['split']] : null;
    }

    private function forecastPushTargets(): array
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

    private function forecastVisualizationAvailable(int $id): bool
    {
        return $id > 0 && IPS_InstanceExists($id) && function_exists('VISU_PostNotification')
            && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::TILE_VISUALIZATION;
    }

    private function notifyForecastCorrection(array &$state, int $now): void
    {
        $notice = $state['forecastPush'] ?? null;
        if ($notice === null || $notice['expires'] <= $now || !$this->ReadPropertyBoolean('ForecastPushEnabled')) {
            unset($state['forecastPush']);
            return;
        }
        $attempts = array_intersect_key($notice['attempts'], array_fill_keys($this->forecastPushTargets(), true));
        foreach ($attempts as $target => $last) {
            if ($now - $last < 900 || !$this->forecastVisualizationAvailable($target)) {
                continue;
            }
            $attempts[$target] = $now;
            try {
                if (@VISU_PostNotification($target, 'Solarprognose angepasst', $notice['text'], 'Info', $this->InstanceID) !== false) {
                    unset($attempts[$target]);
                }
            } catch (Throwable $error) {
                $this->SendDebug('Solarprognose #' . $target, $error->getMessage(), 0);
            }
        }
        if ($attempts === []) {
            unset($state['forecastPush']);
        } else {
            $state['forecastPush']['attempts'] = $attempts;
        }
    }

    private function releaseLegacyLoads(array &$state, int $now, ControlJournal $journal, array $context): array
    {
        $pending = $state['managedLoads'] ?? [];
        $status = [];
        foreach ($pending as $id => $record) {
            $set = $record['set'] ?? null;
            if (!in_array($set, [EnergyManager::LOAD_INACTIVE, EnergyManager::LOAD_ACTIVE], true) || !IPS_VariableExists($id)) {
                unset($pending[$id]);
                continue;
            }
            $manager = $record['manager'] ?? 0;
            $current = EnergyManager::number($id);
            $lastAttempt = $record['returnAttempt'] ?? null;
            if ($current !== null && $current !== (float) $set
                && ($lastAttempt !== null || $now - ($record['at'] ?? 0) >= 45)) {
                unset($pending[$id]);
                continue;
            }
            $name = IPS_GetName($id);
            if ($current !== (float) $set || !EnergyManager::loadActionAvailable($id, $manager)
                || ($lastAttempt !== null && $now - $lastAttempt < 45)) {
                $status[] = $name . ' · Rückgabe an Energie Manager ausstehend';
                continue;
            }
            $accepted = false;
            $pending[$id]['returnAttempt'] = $now;
            try {
                $accepted = @RequestAction($id, EnergyManager::LOAD_AUTOMATIC);
            } catch (Throwable) {
                // A command may have taken effect before the action raised an error.
            }
            $restored = EnergyManager::number($id) === (float) EnergyManager::LOAD_AUTOMATIC;
            $journal->command('load:' . $id, [
                'kind' => 'load', 'device' => $name, 'action' => 'Automatik wieder freigeben',
                'reason' => 'Frühere Verbrauchersteuerung an den Energie Manager zurückgeben',
            ] + $context, [$id => EnergyManager::LOAD_AUTOMATIC], $accepted || $restored, false);
            if ($restored) {
                unset($pending[$id]);
            }
            $status[] = $name . ($restored ? ' · zurück auf Automatisch' : ' · Rückgabe an Energie Manager ausstehend');
        }
        if ($pending === []) {
            unset($state['managedLoads']);
        } else {
            $state['managedLoads'] = $pending;
        }
        return $status;
    }

    private function releaseLegacyBattery(array &$state, array $energy, int $now, ControlJournal $journal, array $context): string
    {
        $previous = $state['batteryCommand'] ?? [];
        if ($previous === []) {
            return '';
        }
        $binding = $previous['binding'] ?? GoodWeBattery::binding((int) ($previous['instance'] ?? 0));
        $battery = $energy['batteries'][$binding['battery'] ?? 0] ?? null;
        if ($battery['direct'] ?? false) {
            unset($state['batteryCommand']);
            return 'Speichersteuerung beim Energie Manager';
        }
        if (!BatteryControl::available($binding)) {
            return 'Speicher-Rückgabe ausstehend · Stellvariablen prüfen';
        }
        $current = BatteryControl::current($binding);
        if ($current === null) {
            return 'Speicher-Rückgabe ausstehend · Stellwert fehlt';
        }
        $idle = $binding['signed'] ? 0 : $binding['idle'];
        $power = $binding['power'];
        $owned = array_map('floatval', $previous['values'] ?? $previous['modes'] ?? []);
        if ($current !== (float) $idle && !in_array($current, $owned, true)) {
            unset($state['batteryCommand']);
            return 'Andere Speichersteuerung hat Vorrang';
        }
        if ($current === (float) $idle && EnergyManager::number($power) === 0.0) {
            if (!isset($previous['returnAttempt']) && $now - ($previous['attempt'] ?? 0) < 30) {
                return 'Speicher-Rückgabe ausstehend · bisherige Stellbefehle werden geprüft';
            }
            unset($state['batteryCommand']);
            return 'Speicher im Normalbetrieb';
        }

        $pending = 'Speicher-Rückgabe an den Normalbetrieb ausstehend';
        if ($now - ($previous['returnAttempt'] ?? 0) < 30) {
            return $pending;
        }
        $state['batteryCommand']['returnAttempt'] = $now;
        $expected = $binding['signed'] ? [$power => 0] : [$binding['mode'] => $idle, $power => 0];
        $entry = [
            'kind' => 'battery', 'device' => $battery['name'] ?? 'Batteriespeicher',
            'action' => 'Speicher an Normalbetrieb zurückgeben',
        ] + $context;
        try {
            BatteryControl::release($binding);
            $journal->command('battery:' . $power, $entry, $expected, true, false);
        } catch (Throwable $error) {
            $journal->command('battery:' . $power, $entry + ['error' => $error->getMessage()], $expected, false, false);
            return $pending . ' · ' . $error->getMessage();
        }
        if (BatteryControl::current($binding) === (float) $idle && EnergyManager::number($power) === 0.0) {
            unset($state['batteryCommand']);
            return 'Speicher im Normalbetrieb';
        }
        return $pending;
    }

    private function wallboxPauseSetup(array $energy): array
    {
        $wallbox = $this->selectedWallbox($energy);
        if ($wallbox === null) {
            return ['message' => $energy['wallboxes'] === [] ? '' : 'Wallbox für die Ladepause auswählen und übernehmen.', 'condition' => null];
        }
        $pause = EnergyManager::ident($this->InstanceID, 'WallboxChargePause');
        if ($pause <= 1 || !IPS_VariableExists($pause)) {
            return ['message' => 'Die Variable «Wallbox-Ladepause» fehlt.', 'condition' => null];
        }
        $mode = $wallbox['modeVariable'];
        if (EnergyManager::wallboxConditionsWithoutPause($energy['loads'], $mode, $pause) !== null) {
            return ['message' => $wallbox['name'] . ' · Ladepause im Energie Manager eingerichtet.', 'condition' => null];
        }
        $condition = EnergyManager::withWallboxPauseCondition($energy['loads'], $mode, $pause);
        $message = $condition === null ? 'Verknüpfung für die Wallbox-Ladepause im Energie Manager prüfen.'
            : 'Für ' . $wallbox['name'] . ' fehlt im Energie Manager die Bedingung «Wallbox-Ladepause ist Aus».';
        return ['message' => $message, 'condition' => $condition];
    }

    public function InstallWallboxPauseCondition(int $manager, int $selection): string
    {
        if ($manager !== $this->ReadPropertyInteger('EnergyManagerInstance') || $selection !== $this->ReadPropertyInteger('WallboxSelection')) {
            return 'Zuerst die Auswahl von Energie Manager und Wallbox übernehmen.';
        }
        $lock = 'PVOptimierung.WallboxSetup.' . $manager;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return 'Die Wallbox-Zuordnung wird bereits bearbeitet.';
        }
        try {
            $energy = EnergyManager::read($manager);
            $setup = $this->wallboxPauseSetup($energy);
            if ($setup['condition'] === null) {
                return $setup['message'] ?: 'Zuerst eine Wallbox im Energie Manager einrichten.';
            }
            if (IPS_HasChanges($manager)) {
                return 'Zuerst die offenen Änderungen im Energie Manager übernehmen.';
            }
            $wallbox = $this->selectedWallbox($energy);
            $rows = json_decode(IPS_GetProperty($manager, 'EVs'), true, 512, JSON_THROW_ON_ERROR);
            $matches = array_keys(array_filter($rows, static fn(array $row): bool => (int) ($row['VariableID'] ?? 0) === $wallbox['commandVariable']));
            if (count($matches) !== 1) {
                return 'Die Wallbox muss im Energie Manager eindeutig zugeordnet sein.';
            }
            $rows[$matches[0]]['Condition'] = json_encode($setup['condition'], JSON_THROW_ON_ERROR);
            if (!IPS_SetProperty($manager, 'EVs', json_encode($rows, JSON_THROW_ON_ERROR)) || !IPS_ApplyChanges($manager)) {
                return 'Symcon konnte die Wallbox-Bedingung nicht übernehmen.';
            }
            $result = $this->wallboxPauseSetup(EnergyManager::read($manager));
            $this->UpdateFormField('WallboxPauseSetupStatus', 'caption', $result['message']);
            $this->UpdateFormField('WallboxPauseSetupButton', 'visible', $result['condition'] !== null);
            return $result['message'];
        } catch (Throwable $error) {
            $this->SendDebug('Wallbox-Ladepause', $error->getMessage(), 0);
            return 'Die Wallbox-Bedingung konnte im Energie Manager nicht gespeichert werden.';
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function selectedWallbox(array $energy): ?array
    {
        $wallboxes = $energy['wallboxes'];
        $mode = $this->ReadPropertyInteger('WallboxSelection');
        if ($mode === 0 && count($wallboxes) === 1) {
            $mode = array_key_first($wallboxes);
        }
        return isset($wallboxes[$mode]) ? $wallboxes[$mode] + ['modeVariable' => $mode] : null;
    }

    private function vehicleLearning(array $wallbox, int $archive, int $now, ?float $currentSoC): array
    {
        $soc = $wallbox['socVariable'];
        $power = $wallbox['powerVariable'];
        $meter = $wallbox['energyVariable'];
        $plug = $wallbox['plugVariable'];
        if ($archive <= 0 || $soc <= 0 || ($power <= 0 && $meter <= 0)) {
            return [];
        }
        $key = implode(':', [$archive, $soc, $power, $meter, $plug, intdiv($now, 300), $currentSoC, $wallbox['connectedSince'] ?? 0]);
        $cache = json_decode($this->GetBuffer('VehicleLearning'), true) ?? [];
        $sameSource = ($cache['source'] ?? null) === [$archive, $soc, $power, $meter, $plug];
        if ($sameSource && ($cache['key'] ?? null) === $key && $now < ($cache['validUntil'] ?? 0)) {
            return $cache['sessions'];
        }
        $sessions = [];
        $validUntil = (intdiv($now, 300) + 1) * 300;
        try {
            $from = $now - 30 * 86400;
            $socRows = ArchiveHistory::recentReadings($archive, $soc, $from, $now);
            $latestSoC = $socRows[array_key_last($socRows)]['Value'] ?? null;
            if ($currentSoC !== null && (!is_numeric($latestSoC) || (float) $latestSoC !== $currentSoC)) {
                $validUntil = min($validUntil, $now + 15);
            }
            if (count($socRows) >= 2) {
                $plugRows = ArchiveHistory::recentReadings($archive, $plug, $from, $now);
                $lastPlug = $plugRows[array_key_last($plugRows)]['TimeStamp'] ?? null;
                // Reuse older connections during this charge. Rebuild once daily and on plug changes.
                $reuse = $sameSource && $lastPlug !== null && ($cache['lastPlug'] ?? null) === $lastPlug
                    && ($cache['day'] ?? null) === intdiv($now, 86400);
                // Once the last SoC has had time to settle, unchanged readings need no new meter scan.
                $socKey = hash('sha256', serialize([array_column($socRows, 'TimeStamp'), array_column($socRows, 'Value')]));
                if ($reuse && ($cache['socKey'] ?? null) === $socKey && ($currentSoC === null || $currentSoC === (float) $latestSoC)
                    && ($cache['readAt'] ?? 0) >= $socRows[array_key_last($socRows)]['TimeStamp'] + 900) {
                    $cache['sessions'] = array_values(array_filter($cache['sessions'], static fn(array $s): bool => $s['start'] >= $from));
                    $cache['key'] = $key;
                    $cache['validUntil'] = $validUntil;
                    $this->SetBuffer('VehicleLearning', json_encode($cache, JSON_THROW_ON_ERROR));
                    return $cache['sessions'];
                }
                if ($reuse) {
                    $sessions = array_values(array_filter($cache['sessions'], static fn(array $s): bool =>
                        $s['start'] >= $from && $s['last'] < $lastPlug));
                    $socRows = array_values(array_filter($socRows, static fn(array $r): bool => $r['TimeStamp'] > $lastPlug));
                    $from = $lastPlug;
                }
                if (count($socRows) >= 2) {
                    $energy = VehicleChargingHistory::vehicleMeter(
                        ArchiveHistory::chargingReadings($archive, $meter, $from, $now, $socRows),
                        ArchiveHistory::chargingReadings($archive, $power, $from, $now, $socRows),
                        $now
                    );
                    $sessions = array_merge($sessions, VehicleChargingHistory::sessions($socRows, $energy, $plugRows));
                }
            }
        } catch (Throwable $error) {
            $this->SendDebug('Fahrzeug-Ladeenergie', $error->getMessage(), 0);
            return $sameSource ? $cache['sessions'] : [];
        }
        $this->SetBuffer('VehicleLearning', json_encode([
            'socKey' => $socKey ?? null, 'readAt' => $now,
            'lastPlug' => $lastPlug ?? null, 'day' => intdiv($now, 86400),
            'key' => $key, 'source' => [$archive, $soc, $power, $meter, $plug], 'sessions' => $sessions, 'validUntil' => $validUntil,
        ], JSON_THROW_ON_ERROR));
        return $sessions;
    }

    private function wallboxView(
        array $wallbox, int $archive, array $series, array $prices, array $negativeWindows, int $now
    ): array {
        $plug = $wallbox['plugVariable'];
        $plugged = $wallbox['plugged'];
        $socVariable = $wallbox['socVariable'];
        $soc = $wallbox['soc'];
        $waitingSoc = $wallbox['waitingSoc'];
        $connectedSince = $wallbox['connectedSince'];
        $sessions = $this->vehicleLearning($wallbox, $archive, $now, $soc);
        $recent = $sessions[array_key_last($sessions)] ?? null;
        $current = null;
        if ($soc !== null && $recent !== null) {
            $currentConnection = $plugged === true
                ? $recent['start'] > $connectedSince
                : $recent['last'] >= $now - 900 && ($wallbox['power'] ?? 0) > 50;
            if ($currentConnection && $soc >= $recent['soc'] - 2) {
                $current = $recent;
            }
        }
        $profiles = VehicleChargingHistory::profiles($current === null ? $sessions : array_slice($sessions, 0, -1));
        $estimate = $current === null ? null : VehicleChargingHistory::currentEstimate($current, $profiles);
        $match = $estimate['profile'] ?? null;
        // Show the live session once, without letting it confirm its own planning estimate.
        if ($current !== null && $current['points'] >= VehicleChargingHistory::MINIMUM_PROFILE_SOC_GAIN) {
            $profiles = VehicleChargingHistory::profiles($sessions, $current['start']);
        } elseif ($match !== null) {
            $profiles[$match]['active'] = true;
        }
        $remaining = (100 - ($soc ?? 100)) / 100;
        $levelSamples = array_filter($series[$socVariable] ?? [], static fn(float $value, int $time): bool =>
            $value >= 0 && $value <= 100 && (!$waitingSoc || $time < $connectedSince)
            && ($plug === 0 || ($series[$plug][$time] ?? 0.0) === 1.0), ARRAY_FILTER_USE_BOTH);
        return [
            'mode' => $wallbox['mode'], 'plugged' => $plugged, 'soc' => $soc, 'power' => $wallbox['power'],
            'estimates' => $profiles,
            'learningStatus' => match (true) {
                $waitingSoc => 'Warte auf aktuellen Ladestand',
                $socVariable <= 0 => 'Fahrzeug-SoC im Energie Manager fehlt.',
                $estimate['ambiguous'] ?? false => 'Mehrere Ladeprofile passen zum aktuellen SoC-Verlauf.',
                $estimate !== null, $plugged === false => '',
                default => 'Erste Schätzung ab 5 Prozentpunkten Ladestandsanstieg.',
            },
            'estimatedCapacity' => $estimate['capacity'] ?? null,
            'energyToFull' => $estimate === null ? null : $estimate['capacity'] * $remaining,
            'energyToFullForControl' => isset($estimate['planningCapacity']) ? $estimate['planningCapacity'] * $remaining : null,
            'estimateProvisional' => $estimate['provisional'] ?? false,
            'socSamples' => ArchiveHistory::points([$socVariable => 1.0], [$socVariable => $levelSamples]),
            'powerSamples' => ArchiveHistory::points([$wallbox['powerVariable'] => 0.001], $series),
            'windows' => $negativeWindows,
            'pricesAvailable' => (bool) array_filter($prices, static fn(array $row): bool => $row['end'] > $now && $row['value'] !== null),
        ];
    }

    private function updateWallboxPause(
        array $energy, ?array $wallbox, ?array $view, array $forecast, ?float $pv, ?float $price, int $now,
        ControlJournal $journal, array $context
    ): array {
        $id = EnergyManager::ident($this->InstanceID, 'WallboxChargePause');
        $conditions = $wallbox === null || $id <= 0 ? null
            : EnergyManager::wallboxConditionsWithoutPause($energy['loads'], $wallbox['modeVariable'], $id);
        $previous = json_decode($this->GetBuffer('WallboxPause'), true) ?? [];
        $enabled = $this->ReadAttributeBoolean('WallboxControl');
        $plan = null;
        if ($enabled && $conditions !== null && $view['plugged'] === true && $price !== null && $price >= 0
            && $wallbox['mode'] === EnergyManager::LOAD_AUTOMATIC && EnergyManager::conditionPassing($conditions)
            && !$this->wallboxChargeOverride($wallbox['enable']) && !$this->wallboxChargeOverride($wallbox['overnight'])) {
            $chargeWatts = $previous === [] ? ($wallbox['power'] ?? 0) : $previous['chargeWatts'];
            $plan = EnergyPlan::wallboxPause($wallbox, $view, $forecast, $energy, $pv, min($wallbox['maximumPower'], $chargeWatts), $now);
            if ($plan !== null) {
                $plan['mode'] = $wallbox['modeVariable'];
                $plan['device'] = $wallbox['name'];
                if ($previous !== [] && ($previous['start'] !== $plan['start'] || $previous['mode'] !== $plan['mode'])) {
                    $plan = null;
                }
            }
        }
        $changed = $this->writeWallboxPause($plan, $now);
        $ended = json_decode($this->GetBuffer('WallboxPauseEnded'), true);
        if (is_array($ended) && $id > 0) {
            $journal->command('wallbox-pause', ['kind' => 'load', 'device' => $ended['device'],
                'action' => 'Ladepause beendet', 'reason' => 'Ladefreigabe an den Energie Manager zurückgeben', 'window' => $ended,
            ] + $context, [$id => false], true, false);
            $this->SetBuffer('WallboxPauseEnded', '');
        }
        if ($changed && $plan !== null && $id > 0) {
            $journal->command('wallbox-pause', [
                'kind' => 'load', 'device' => $plan['device'], 'action' => 'Ladepause vor Minuspreisfenster',
                'reason' => sprintf('Erwarteter PV-Überschuss %.1f kWh · Ladebedarf %.1f kWh', $plan['available'], $plan['required']),
                'window' => $plan,
            ] + $context, [$id => true], true, true);
        }
        $status = match (true) {
            !$enabled => '',
            $wallbox === null => count($energy['wallboxes']) > 1
                ? 'Wallbox in der Konfiguration auswählen' : 'Wallbox im Energie Manager einrichten',
            $wallbox['mode'] !== EnergyManager::LOAD_AUTOMATIC => 'Energie Manager regelt · Wallbox ausserhalb von Automatisch',
            $conditions === null => 'Ladepause im Energie Manager verknüpfen',
            $plan !== null => 'Ladepause vor negativer Einspeisevergütung',
            $price !== null && $price < 0 => 'Minuspreisfenster · Energie Manager regelt',
            default => '',
        };
        return [$plan, $status];
    }

    private function wallboxChargeOverride(int $id): bool
    {
        return $id > 0 && IPS_VariableExists($id) && GetValue($id) === true;
    }

    public function CheckWallboxPause(): void
    {
        $this->writeWallboxPause(null, time(), true);
    }

    private function writeWallboxPause(?array $plan, int $now, bool $expireOnly = false): bool
    {
        $lock = 'PVOptimierung.WallboxPause.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            throw new RuntimeException('Die Ladefreigabe wird gerade aktualisiert.');
        }
        try {
            $current = $this->GetValue('WallboxChargePause') === true;
            $previous = $current ? $this->GetBuffer('WallboxPause') : '';
            $previousExpiry = json_decode($previous, true)['expires'] ?? 0;
            if ($expireOnly && $previousExpiry > $now) {
                $this->SetTimerInterval('WallboxPauseGuard', ($previousExpiry - $now) * 1000);
                return false;
            }
            $paused = $plan !== null;
            $expires = $paused ? min($plan['start'], $now + 60) : 0;
            $this->SetBuffer('WallboxPause', $paused ? json_encode($plan + ['expires' => $expires], JSON_THROW_ON_ERROR) : '');
            $timer = $this->GetTimerInterval('WallboxPauseGuard');
            if ($expires !== $previousExpiry || $paused !== ($timer > 0)) {
                $this->SetTimerInterval('WallboxPauseGuard', $paused ? max(1, $expires - $now) * 1000 : 0);
            }
            if ($paused !== $current) {
                $this->SetValue('WallboxChargePause', $paused);
                if (!$paused && $previous !== '') {
                    $this->SetBuffer('WallboxPauseEnded', $previous);
                }
            }
            return $paused !== $current;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function restoreLegacyWallboxCharging(ControlJournal $journal, array $context): bool
    {
        $owned = json_decode($this->ReadAttributeString('WallboxCommand'), true) ?? [];
        if ($owned === []) {
            return true;
        }
        $manager = $owned['manager'];
        $active = $owned['active'];
        $price = $owned['price'];
        $currentPrice = EnergyManager::number($price);
        if ($currentPrice !== null && !$this->samePVSetpoint($currentPrice, $owned['requested'])
            && !$this->samePVSetpoint($currentPrice, $owned['original'])) {
            // The threshold was edited after the previous override. The current settings take precedence.
            $this->WriteAttributeString('WallboxCommand', '{}');
            return true;
        }
        if ($owned['enableSent'] ?? false) {
            if (IPS_VariableExists($active) && (GetValue($active) === true || !($owned['confirmed'] ?? false))
                && (!EnergyManager::loadActionAvailable($active, $manager, [0])
                    || !$this->requestWallboxSetting($owned, $active, false, 'Vorherige Ladefreigabe wiederherstellen', $journal, $context)
                    || GetValue($active) !== false)) {
                return false;
            }
            unset($owned['enableSent']);
            $this->WriteAttributeString('WallboxCommand', json_encode($owned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        }
        if (($owned['priceSent'] ?? false) && IPS_VariableExists($price)) {
            $currentPrice = EnergyManager::number($price);
            $pending = !($owned['priceConfirmed'] ?? false) && $this->samePVSetpoint($currentPrice, $owned['original']);
            if (($pending || $this->samePVSetpoint($currentPrice, $owned['requested']))
                && (!EnergyManager::loadActionAvailable($price, $manager, [2])
                    || !$this->requestWallboxSetting($owned, $price, $owned['original'], 'Vorherigen Wallbox-Maximalpreis wiederherstellen', $journal, $context)
                    || !$this->samePVSetpoint(GetValue($price), $owned['original']))) {
                return false;
            }
        }
        $this->WriteAttributeString('WallboxCommand', '{}');
        return true;
    }

    private function requestWallboxSetting(array $owned, int $variable, bool|float $value, string $action, ControlJournal $journal, array $context): bool
    {
        $accepted = $this->requestDeviceTestValue($variable, $value);
        $journal->command('wallbox:' . $variable, ['kind' => 'load', 'device' => $owned['name'], 'action' => $action] + $context,
            [$variable => $value], $accepted, false);
        return $accepted;
    }

    private function consumerWaitSeconds(array $energy): int
    {
        $interval = $energy['updateInterval'] ?? 0;
        return $interval > 0 ? 2 * $interval : 60;
    }

    private function upcomingPVCheck(array $prices, array $energy, int $now): ?int
    {
        $until = $now + $this->consumerWaitSeconds($energy);
        foreach ($prices as $price) {
            if ($price['start'] > $now && $price['start'] <= $until && $price['value'] !== null && $price['value'] < 0) {
                return $price['start'];
            }
        }
        return null;
    }

    private function stageCurtailment(array &$state, array $energy, array $plants, ?bool $decision, int $now, ?int $upcoming = null): array
    {
        // Keep the timer only across consecutive eligible measurements.
        $peak = $state['chargingPeak'] ?? [];
        unset($state['chargingPeak']);
        if ($decision === null || !$this->automaticControlEnabled() || ($decision && $upcoming === null)) {
            unset($state['pvCurtailment'], $state['pvSurplusWait'], $state['pvCheckUntil']);
            return [$decision, null, ''];
        }
        if ($decision) {
            unset($state['pvCurtailment']);
        }
        if (($state['pvCheckUntil'] ?? 0) <= $now && !($state['pvCheckPending'] ?? false)) {
            unset($state['pvCheckUntil']);
        }
        $updated = $energy['exportUpdated'] ?? 0;
        if ($energy['export'] === null || $now - $updated > 45) {
            unset($state['pvCurtailment'], $state['pvSurplusWait'], $state['pvCheckUntil']);
            return [null, null, 'PV-Abregelung wartet auf den Netzzähler'];
        }
        $stage = $state['pvCurtailment'] ?? [];
        $counts = PlantBindings::controlVariableCounts($plants);
        $order = [];
        $dynamic = [];
        $goodWeLimit = null;
        foreach ($plants as $plant) {
            $target = $plant['target'];
            $guard = $plant['guard'];
            $binary = $plant['mode'] === 'binary';
            if ($plant['mode'] === 'monitor' || ($counts[$target] ?? 0) !== 1
                || !BatteryControl::actionAvailable($target, $binary ? [0] : [1, 2])
                || ($guard !== null && (($counts[$guard] ?? 0) !== 1 || !$this->pvLimitSwitchReady($guard, $plant['mode'] === 'limit')))
                || (!$binary && !$this->validReducedPVLimit($plant, IPS_GetVariable($target)['VariableType'] === 1))) {
                continue;
            }
            $order[] = $target;
            if (($plant['dynamic'] ?? '') !== '') {
                $dynamic[$target] = $plant;
            }
            if ($plant['goodWe'] && $plant['mode'] === 'native') {
                $goodWeLimit = min($goodWeLimit ?? $plant['restricted'], $plant['restricted']);
            }
        }
        // Hand back the old sequence before applying a changed order or migrating an older stage.
        $bindings = array_map(static fn(array $p): array => [$p['dynamic'], $p['power'], $p['unit'] ?? 'w', $p['guard'], $p['restricted']], $dynamic);
        if ($stage !== [] && (($stage['order'] ?? null) !== $order || ($stage['bindings'] ?? []) != $bindings)) {
            unset($state['pvCurtailment'], $state['pvSurplusWait']);
            return [null, null, 'Anlagenreihenfolge geändert · Stellwerte zurückgeben'];
        }
        $charging = [];
        foreach ($energy['wallboxes'] ?? [] as $id => $wallbox) {
            if (($wallbox['plugged'] ?? null) !== false && ($energy['loads'][$id]['power'] ?? 0) > 50) {
                $charging[] = $id;
            }
        }
        if ($stage !== [] && array_diff($charging, $stage['charging'] ?? []) !== []) {
            unset($state['pvCurtailment'], $state['pvSurplusWait']);
            return [null, null, 'Ladung gestartet · PV für den Energie Manager freigeben'];
        }
        $exportLimit = max(50.0, $goodWeLimit ?? 0, $charging !== [] ? self::CHARGING_EXPORT_WATTS : 0);
        $excess = $energy['export'] > $exportLimit;
        if (!$excess && $stage === [] && !isset($state['pvCheckUntil'])) {
            unset($state['pvSurplusWait']);
            return [null, null, 'Netzeinspeisung innerhalb der Abregelungsgrenze'];
        }
        // A limit can hide the surplus the next consumer needs to see.
        $offeredSurplus = max($energy['export'], $stage['offeredSurplus'] ?? 0);
        $unknown = $energy['missingLoadModes'] ?? [];
        $released = [];
        foreach ($energy['loads'] as $id => $load) {
            if ($load['mode'] === EnergyManager::LOAD_INACTIVE) {
                continue;
            }
            if (!in_array($load['mode'], [EnergyManager::LOAD_AUTOMATIC, EnergyManager::LOAD_ACTIVE], true)) {
                $unknown[] = $load['name'];
            } elseif (EnergyManager::conditionPassing($load['condition'])) {
                $released[$id] = $load;
            }
        }
        if ($unknown !== []) {
            unset($state['pvCurtailment'], $state['pvSurplusWait']);
            return [null, null, 'Verbrauchermodus fehlt · ' . implode(', ', $unknown)];
        }
        $missing = [];
        $consumers = EnergyManager::availableSurplusConsumers($energy, $released, $offeredSurplus, 50.0, $missing);
        if ($missing !== []) {
            unset($state['pvCurtailment'], $state['pvSurplusWait']);
            return [null, null, 'PV-Abregelung wartet auf ' . implode(', ', $missing)];
        }
        // Newly available loads need to see the current surplus even if the old reading was too low.
        $potential = EnergyManager::availableSurplusConsumers($energy, $released, PHP_FLOAT_MAX, 50.0);
        if ($upcoming !== null && $potential !== [] && !isset($state['pvCheckUntil'])) {
            $state['pvCheckUntil'] = $stage === [] ? $upcoming : max($upcoming, $now + $this->consumerWaitSeconds($energy));
            unset($state['pvCurtailment']);
        }
        if (isset($state['pvCheckUntil'])) {
            $this->consumersSettled($state, $energy, array_keys($released), $consumers, $now);
            return [null, null, 'PV-Überschuss für den Energie Manager freigeben bis ' . date('H:i:s', $state['pvCheckUntil'])];
        }
        if ($decision) {
            return [true, null, ''];
        }
        if ($stage !== [] && ($newLoads = array_diff_key($potential, $stage['potential'] ?? [])) !== []) {
            unset($state['pvCurtailment'], $state['pvSurplusWait']);
            return [null, null, 'Überschuss neu prüfen für ' . implode(', ', $newLoads)];
        }
        $previousControls = $state['pvSurplusWait']['controls'] ?? [];
        $settled = $this->consumersSettled($state, $energy, array_keys($released), $consumers, $now);
        if ($charging !== [] && $stage === []) {
            if (($peak['charging'] ?? []) !== $charging || $updated - $peak['last'] > 45 || $updated < $peak['last']) {
                $peak = ['charging' => $charging, 'since' => $now];
            }
            $peak['last'] = $updated;
            $state['chargingPeak'] = $peak;
            if ($updated - $peak['since'] < self::CHARGING_EXPORT_SECONDS) {
                return [null, null, 'Fahrzeug lädt · Einspeisespitze abwarten'];
            }
        }
        if ($stage !== [] && !$settled) {
            foreach ($released as $id => $load) {
                if ((float) $load['command'] > (float) ($previousControls[$id][1] ?? 0)) {
                    unset($state['pvCurtailment']);
                    return [null, null, 'Leistung freigeben für ' . $load['name']];
                }
            }
        }
        // An idle device may have nothing to heat or charge. A running, scalable
        // consumer with headroom still gets priority after the settling period.
        if ($settled) {
            $consumers = array_filter($consumers, static fn($id): bool =>
                !in_array($id, $charging, true) && !is_bool($released[$id]['command']) && $released[$id]['power'] > 50, ARRAY_FILTER_USE_KEY);
        }
        if ($consumers !== []) {
            unset($state['pvCurtailment']);
            return [null, null, 'PV-Abregelung wartet auf ' . implode(', ', $consumers)];
        }
        if ($stage !== [] && $energy['import'] !== null && $energy['import'] > 50 && $energy['export'] <= 50) {
            $stage['importSince'] ??= $now;
            if ($charging !== [] || $now - $stage['importSince'] >= 45) {
                unset($state['pvCurtailment']);
                return [null, null, 'Netzbezug gemessen · PV-Abregelung aufgehoben'];
            }
        } else {
            unset($stage['importSince']);
        }
        if ($stage === [] && !$settled) {
            return [null, null, 'PV-Abregelung wartet auf den Energie Manager'];
        }
        if ($order === [] && $plants !== []) {
            return [null, null, 'Keine steuerbare PV-Anlage verfügbar'];
        }
        $wait = '';
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        if ($stage === []) {
            if ($owned !== []) {
                return [null, null, 'PV-Rückgabe wartet auf Rückmeldung'];
            }
            $stage = ['order' => $order, 'bindings' => $bindings, 'count' => 1, 'start' => $now];
        }
        $active = $order[$stage['count'] - 1] ?? 0;
        $exhausted = true;
        if (isset($dynamic[$active])) {
            $exhausted = $this->adjustProductionLimit($stage, $dynamic[$active], $owned[$active] ?? [], $energy, $exportLimit, $now, $settled);
            if ($exhausted === null) {
                unset($state['pvCurtailment'], $state['pvSurplusWait']);
                return [null, null, 'Dynamische Begrenzung · Messwerte oder Stellwert prüfen'];
            }
        }
        if ($exhausted && $excess && $stage['count'] < count($order)) {
            $last = $owned[$order[$stage['count'] - 1]] ?? [];
            $since = max($stage['start'], $last['attempt'] ?? 0, $last['switchAttempt'] ?? 0);
            if (!$settled) {
                $wait = 'PV-Abregelung wartet auf den Energie Manager';
            } elseif ($now - $since >= 45) {
                if ($updated <= $since) {
                    $wait = 'PV-Abregelung wartet auf neuen Netzzählerwert';
                } elseif (($last['switchWasOff'] ?? false) && !isset($last['switchAttempt'])
                    && GetValue($last['guard']) === false
                    && $this->samePVSetpoint(GetValue($order[$stage['count'] - 1]), $last['requested'])) {
                    $wait = 'PV-Abregelung wartet auf die Freigabe der Begrenzung';
                } else {
                    $stage['count']++;
                    $stage['start'] = $now;
                    $next = $order[$stage['count'] - 1];
                    if (isset($dynamic[$next]) && $this->adjustProductionLimit(
                        $stage, $dynamic[$next], [], $energy, $exportLimit, $now, true
                    ) === null) {
                        $stage['count']--;
                        $wait = 'Dynamische Begrenzung · Messwerte oder Stellwert prüfen';
                    }
                }
            }
        }
        $stage['offeredSurplus'] = $offeredSurplus;
        $stage['charging'] = $charging;
        unset($state['chargingPeak']);
        $stage['potential'] = $potential;
        $state['pvCurtailment'] = $stage;
        return [false, array_slice($order, 0, $stage['count']), $wait];
    }

    // true: no further reduction available, false: hold this stage, null: hand back.
    private function adjustProductionLimit(array &$stage, array $plant, array $owned, array $energy, float $threshold, int $now, bool $settled): ?bool
    {
        $id = $plant['target'];
        $watts = $plant['reading'] ?? null;
        $current = EnergyManager::number($id);
        if ($watts === null || $current === null || $current < 0 || $plant['power'] <= 0
            || $energy['import'] === null || IPS_GetVariable($id)['VariableUpdated'] <= 0) {
            return null;
        }
        $watts *= 1000;
        $sample = IPS_GetVariable($plant['power'])['VariableUpdated'] ?? 0;
        if ($now - $sample > 45) {
            return null;
        }
        $floor = $plant['restricted'];
        $percent = $plant['dynamic'] === 'percent';
        $previous = $stage['limits'][$id] ?? null;
        if ($previous === null) {
            $disabled = $plant['guard'] !== null && GetValue($plant['guard']) === false;
            $ceiling = $disabled ? ($percent ? 100 : ceil($watts)) : $current;
            $scale = 1.0;
            if ($percent) {
                if ($current > 100) {
                    return null;
                }
                // Capture W per percentage point once, before changing either reading.
                $absoluteId = $plant['absolute'] ?? 0;
                $absolute = EnergyManager::number($absoluteId);
                if ($absolute !== null && abs(IPS_GetVariable($absoluteId)['VariableUpdated'] - IPS_GetVariable($id)['VariableUpdated']) > 45) {
                    $absolute = null;
                }
                $scale = $current > 0 && $absolute > 0 ? $absolute / $current : null;
            }
            $stage['limits'][$id] = ['ceiling' => $ceiling, 'scale' => $scale, 'value' => null];
        } else {
            $ceiling = $previous['ceiling'];
            $scale = $previous['scale'];
            if ($owned !== [] && !$this->samePVSetpoint($current, $owned['requested'])) {
                return $this->samePVSetpoint($current, $owned['observed']) ? false : null;
            }
            $since = max($stage['start'], $owned['attempt'] ?? 0, $owned['switchAttempt'] ?? 0);
            if ($now - $since < 15 || $energy['exportUpdated'] <= $since || $sample <= $since
                || ($plant['guard'] !== null && $previous['value'] !== null && !GetValue($plant['guard']))) {
                return false;
            }
        }
        $import = $energy['import'] ?? 0;
        $reduce = $energy['export'] > $threshold && $import <= 50;
        if ($ceiling <= $floor || ($reduce && ($watts <= 1 || ($previous !== null && $current <= $floor)))) {
            return true;
        }
        if ($reduce && $settled) {
            $base = $previous === null ? $ceiling : $current;
            $excess = $energy['export'] - max(0, $threshold - 25);
            $value = $scale === null ? $base - 5 : floor((min($watts, $base * $scale) - $excess) / $scale);
        } elseif ($import > 50 && $previous !== null && $previous['value'] !== null) {
            $value = $current + ($scale === null ? 5 : ceil($import / $scale));
        } else {
            return false;
        }
        $stage['limits'][$id]['value'] = min($ceiling, max($floor, $value));
        return false;
    }

    private function consumersSettled(array &$state, array $energy, array $released, array $consumers, int $now): bool
    {
        if ($energy['loads'] === []) {
            unset($state['pvSurplusWait']);
            return true;
        }
        $measurements = ['planned' => $energy['plannedLoad'] ?? null]
            + array_map(static fn(array $load): ?float => $load['power'], $energy['loads']);
        $controls = array_map(static function (array $load): array {
            $command = $load['command'] ?? null;
            return [$load['mode'], is_numeric($command) ? (string) $command : $command];
        }, $energy['loads']);
        $wait = $state['pvSurplusWait'] ?? [];
        $previous = $wait['measurements'] ?? [];
        $changed = count($measurements) !== count($previous) || $controls !== ($wait['controls'] ?? [])
            || $released !== ($wait['released'] ?? [])
            || array_diff_key($consumers, $wait['consumers'] ?? []) !== [];
        foreach ($measurements as $id => $watts) {
            $last = $previous[$id] ?? null;
            if (!array_key_exists($id, $previous) || ($watts === null) !== ($last === null)
                || ($watts !== null && abs($watts - $last) >= 50)) {
                $changed = true;
                break;
            }
        }
        if ($changed) {
            $state['pvSurplusWait'] = [
                'since' => $now, 'measurements' => $measurements, 'controls' => $controls, 'released' => $released, 'consumers' => $consumers,
            ];
        }
        return $now - $state['pvSurplusWait']['since'] >= $this->consumerWaitSeconds($energy);
    }

    private function automaticControlEnabled(): bool
    {
        $state = $this->ReadAttributeInteger('AutomaticControlState');
        return $state === -1 ? $this->ReadPropertyBoolean('AutomaticControl') : $state === 1;
    }

    private function measure(array &$plants): ?float
    {
        if ($plants === []) {
            $id = $this->ReadPropertyInteger('PowerVariable');
            $unit = $this->ReadPropertyString('PowerUnit');
            $valid = $id > 0 && IPS_VariableExists($id) && IPS_GetParent($id) !== $this->InstanceID;
            return $valid ? PlantBindings::power(['power' => $id, 'unit' => $unit]) : null;
        }

        $readings = [];
        $units = [];
        $complete = true;
        foreach ($plants as &$plant) {
            $id = $plant['power'];
            $unit = $plant['unit'];
            $powerKey = $id . ':' . $unit;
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
        return $complete ? array_sum($readings) : null;
    }

    private function recommendation(?float $compensation): ?bool
    {
        return $compensation === null ? null : $compensation >= 0;
    }

    private function control(
        array &$state, array $plants, ?bool $decision, int $now, bool $simulate = false, ?array $stageTargets = null,
        ?array $manualTargets = null, ?ControlJournal $journal = null, array $context = [], string $handBackReason = ''
    ): array {
        $description = $manualTargets !== null ? ($decision ? 'Manueller PV-Test · Gerätegrenze' : 'Manueller PV-Test · Abregelungsgrenze') : match ($decision) {
            true => 'Keine preisbedingte PV-Abregelung',
            false => 'Negative Einspeisevergütung',
            null => 'Regeldaten fehlen',
        };
        $names = array_column($plants, 'name', 'target');
        if (!$simulate && $manualTargets === null && !$this->automaticControlEnabled()) {
            unset($state['control']);
            return [$this->restorePVSetpoints($now, $journal, $names, ['reason' => 'PV-Automatik ausgeschaltet'] + $context), []];
        }
        if ($decision !== false) {
            unset($state['control']);
            $reason = $handBackReason !== '' ? $handBackReason : $description;
            $release = $simulate ? '' : $this->restorePVSetpoints($now, $journal, $names, ['reason' => $reason] + $context);
            $statuses = array_map(static fn(array $plant): string => $plant['mode'] === 'monitor' ? 'Nur Anzeige' : 'Normalbetrieb des Wechselrichters', $plants);
            return [$description . ($release !== '' ? ' · ' . $release : ''), $statuses];
        }

        if (!$simulate) {
            $this->restorePVSetpoints($now, $journal, $names, $context, deviceTestsOnly: true);
        }
        $legacy = $plants === [];
        if ($legacy) {
            $plants[] = ['mode' => 'binary', 'target' => $this->ReadPropertyInteger('ControlVariable'), 'guard' => null];
        }
        $previous = $state['control'] ?? [];
        $commands = [];
        $statuses = [];
        $counts = PlantBindings::controlVariableCounts($plants);
        foreach ($plants as $index => $plant) {
            $target = $plant['target'];
            $guard = $plant['guard'];
            if ($plant['mode'] === 'monitor') {
                $statuses[$index] = 'Nur Anzeige';
            } elseif ($manualTargets !== null && !in_array($target, $manualTargets, true)) {
                $statuses[$index] = 'Nicht im manuellen Test';
            } elseif (($counts[$target] ?? 0) > 1 || ($counts[$guard ?? 0] ?? 0) > 1) {
                $statuses[$index] = 'Aktionsvariable mehrfach zugeordnet';
            } elseif ($stageTargets !== null && !in_array($target, $stageTargets, true)) {
                $statuses[$index] = 'Keine Abregelung angefordert';
            } else {
                if ($stageTargets !== null && ($plant['dynamic'] ?? '') !== '') {
                    $limit = $state['pvCurtailment']['limits'][$target]['value'] ?? null;
                    if ($limit === null) {
                        $statuses[$index] = 'Keine dynamische Begrenzung erforderlich';
                        continue;
                    }
                    $plant['restricted'] = $limit;
                    $plant['adjusting'] = true;
                }
                $command = $previous[$target] ?? [];
                $reason = $manualTargets === null ? 'Überschuss am Netzanschluss bei negativer Einspeisevergütung' : 'Manueller PV-Befehl';
                $statuses[$index] = $this->controlPlant($plant, $command, $now, $legacy, $simulate, $journal, ['reason' => $reason] + $context);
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

    private function controlPlant(
        array $plant, array &$command, int $now, bool $legacy, bool $simulate, ?ControlJournal $journal, array $context
    ): string {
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
        if ($guard !== null && !$this->pvLimitSwitchReady($guard, $plant['mode'] === 'limit')) {
            $command = [];
            return 'Freigabeschalter fehlt oder ist nicht schaltbar';
        }
        $enableLimit = $guard !== null && GetValue($guard) === false;
        $value = false;
        $label = 'Sperre';
        if (!$binary) {
            $integer = $variable['VariableType'] === 1;
            if (!$this->validReducedPVLimit($plant, $integer)) {
                $command = [];
                return 'Abregelungsgrenze prüfen';
            }
            $value = $integer ? (int) $plant['restricted'] : $plant['restricted'];
            $label = 'Abregelungsgrenze ' . $value . $plant['limitUnit'];
        }
        if ($simulate) {
            return $label . ($enableLimit ? ' · Einschalten der Begrenzung würde angefordert' : ' würde angefordert');
        }
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        $control = $owned[$target] ?? [];
        if ($control['deviceTest'] ?? false) {
            return 'GoodWe-Gerätetest · Rückgabe wartet auf Rückmeldung';
        }
        if ($control !== [] && $control['guard'] !== $guard) {
            $this->restorePVSetpoints($now, $journal, [$target => $plant['name']], $context, $target);
            $command = [];
            return 'Vorherige Stellwerte werden zurückgegeben';
        }
        if ($enableLimit && $control !== [] && !isset($control['switchRestoreAttempt'])
            && (!($control['switchWasOff'] ?? false) || ($control['switchConfirmed'] ?? false))) {
            return 'Einspeisebegrenzung wurde ausserhalb der PV-Optimierung ausgeschaltet';
        }
        if ($guard !== null && !$enableLimit && isset($control['switchAttempt'])
            && !isset($control['switchRestoreAttempt']) && !($control['switchConfirmed'] ?? false)) {
            $owned[$target]['switchConfirmed'] = true;
            $this->savePVSetpoints($owned);
        }
        $current = GetValue($target);
        $matches = $this->samePVSetpoint($current, $value);
        $adjusting = ($plant['adjusting'] ?? false) && $control !== [];
        if ($adjusting && !$this->samePVSetpoint($current, $control['requested'])
            && !$this->samePVSetpoint($current, $control['observed'])) {
            return 'Stellwert extern geändert';
        }
        if ($matches && (($command['last'] ?? null) === $value || (!$legacy && $variable['VariableUpdated'] > 0))) {
            if ($enableLimit) {
                return $this->enablePVLimit($plant, $current, $value, $label, $now, $journal, $context);
            }
            return $legacy ? $label . ' angefordert' : $label . ' in Symcon';
        }
        if (!$adjusting && !$enableLimit && !$binary && $variable['VariableUpdated'] > 0 && is_numeric($current) && (float) $current < $value) {
            return 'Gerätegrenze bereits tiefer als Abregelungsgrenze';
        }
        if (($command['requested'] ?? null) === $value && $now - ($command['attempt'] ?? 0) < 60) {
            return $command['status'];
        }
        if ($variable['VariableUpdated'] <= 0 || ($binary ? !is_bool($current) : !is_numeric($current) || !is_finite((float) $current))) {
            return 'Aktueller Stellwert für die spätere Rückgabe fehlt';
        }
        $command['requested'] = $value;
        $command['attempt'] = $now;
        $this->rememberPVSetpoint($target, $guard, $current, $value, $now, $enableLimit);
        $accepted = false;
        try {
            if (@RequestAction($target, $value) === false) {
                throw new RuntimeException('Aktion fehlgeschlagen.');
            }
            $command['last'] = $value;
            $command['status'] = $label . ' angefordert';
            $accepted = true;
        } catch (Throwable $error) {
            $command['status'] = 'Schaltbefehl fehlgeschlagen · Wiederholung in einer Minute';
        }
        $journal?->command('pv:' . $target, [
            'kind' => 'pv', 'device' => $plant['name'] ?? IPS_GetName($target),
            'action' => $binary ? 'Einspeisung sperren' : $label,
        ] + $context, [$target => $value], $accepted, true);
        if ($enableLimit && $accepted && $this->samePVSetpoint(GetValue($target), $value)) {
            return $this->enablePVLimit($plant, GetValue($target), $value, $label, $now, $journal, $context);
        }
        return $command['status'];
    }

    private function pvLimitSwitchReady(int $guard, bool $requireAction = false): bool
    {
        if ($guard <= 0 || !IPS_VariableExists($guard) || IPS_GetParent($guard) === $this->InstanceID) {
            return false;
        }
        $variable = IPS_GetVariable($guard);
        $canSwitch = ($variable['VariableCustomAction'] ?: $variable['VariableAction']) > 0;
        return $variable['VariableType'] === 0
            && (!$requireAction || $canSwitch)
            && (GetValue($guard) === true || ($variable['VariableUpdated'] > 0 && $canSwitch));
    }

    private function enablePVLimit(
        array $plant, mixed $current, int|float $value, string $label, int $now, ?ControlJournal $journal, array $context
    ): string {
        $target = $plant['target'];
        $guard = $plant['guard'];
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        $control = $owned[$target] ?? [];
        if (!isset($control['switchRestoreAttempt']) && $now - ($control['switchAttempt'] ?? 0) < 60) {
            return 'Einspeisebegrenzung wartet auf Rückmeldung';
        }
        // Program and confirm the limit before enabling it.
        $this->rememberPVSetpoint($target, $guard, $current, $value, $now, true);
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        unset($owned[$target]['switchRestoreAttempt'], $owned[$target]['switchRestoreSent']);
        $owned[$target]['switchAttempt'] = $now;
        $owned[$target]['switchConfirmed'] = false;
        $this->savePVSetpoints($owned);
        $accepted = $this->requestPVLimitSwitch($guard, true);
        $confirmed = GetValue($guard) === true;
        if ($confirmed) {
            $owned[$target]['switchConfirmed'] = true;
            $this->savePVSetpoints($owned);
        }
        $journal?->command('pv:' . $target, [
            'kind' => 'pv', 'device' => $plant['name'], 'action' => 'Einspeisebegrenzung einschalten · ' . $label,
        ] + $context, [$guard => true, $target => $value], $accepted || $confirmed, true);
        return match (true) {
            $confirmed => $label . ' · Einspeisebegrenzung in Symcon aktiv',
            $accepted => 'Einspeisebegrenzung wartet auf Rückmeldung',
            default => 'Schaltbefehl für die Einspeisebegrenzung fehlgeschlagen · Wiederholung in einer Minute',
        };
    }

    private function requestPVLimitSwitch(int $guard, bool $enabled): bool
    {
        try {
            return @RequestAction($guard, $enabled) !== false;
        } catch (Throwable) {
            return false;
        }
    }

    private function validReducedPVLimit(array $plant, bool $integer): bool
    {
        $restricted = $plant['restricted'];
        $maximum = $plant['maximum'] ?? ($integer ? PHP_INT_MAX : INF);
        return is_finite($restricted) && $restricted >= 0 && $restricted <= $maximum
            && (!$integer || ($restricted < PHP_INT_MAX && floor($restricted) === $restricted));
    }

    private function samePVSetpoint(mixed $actual, mixed $expected): bool
    {
        return is_bool($expected) ? $actual === $expected
            : is_numeric($actual) && is_numeric($expected) && abs((float) $actual - (float) $expected) < 0.000001;
    }

    private function pvCurtailmentApplied(array $owned): bool
    {
        foreach ($owned as $target => $control) {
            if (($control['deviceTest'] ?? false) || isset($control['restoreAttempt']) || isset($control['switchRestoreAttempt'])
                || !IPS_VariableExists($target)) {
                continue;
            }
            $guard = $control['guard'];
            if (($guard === null || (IPS_VariableExists($guard) && GetValue($guard) === true))
                && $this->samePVSetpoint(GetValue($target), $control['requested'])) {
                return true;
            }
        }
        return false;
    }

    private function rememberPVSetpoint(int $target, ?int $guard, mixed $current, bool|int|float $value, int $now, bool $switchWasOff): void
    {
        $owned = json_decode($this->ReadAttributeString('PVControlOwnership'), true) ?? [];
        $previous = $owned[$target] ?? null;
        $stillOwned = $previous !== null && ($this->samePVSetpoint($current, $previous['original'])
            || $this->samePVSetpoint($current, $previous['requested']) || $this->samePVSetpoint($current, $previous['observed']));
        $owned[$target] = ['guard' => $guard, 'original' => $stillOwned ? $previous['original'] : $current,
            'observed' => $current, 'requested' => $value, 'attempt' => $now,
            'switchWasOff' => $switchWasOff || ($previous['switchWasOff'] ?? false)] + ($previous ?? []);
        unset($owned[$target]['restoreAttempt']);
        // Save the original setting before issuing the command so an interrupted update can still hand it back.
        $this->savePVSetpoints($owned);
    }

    private function savePVSetpoints(array $owned): void
    {
        $this->WriteAttributeString('PVControlOwnership', json_encode((object) $owned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function restorePVSetpoints(
        int $now, ?ControlJournal $journal, array $names, array $context, ?int $onlyTarget = null, bool $deviceTestsOnly = false
    ): string
    {
        $stored = $this->ReadAttributeString('PVControlOwnership');
        $owned = json_decode($stored, true) ?? [];
        $restored = false;
        // Ownership records are inserted in command order. Keep that order across retries.
        foreach (array_reverse(array_keys($owned)) as $target) {
            $control = &$owned[$target];
            $deviceTest = $control['deviceTest'] ?? false;
            if (($onlyTarget !== null && $target !== $onlyTarget) || ($deviceTestsOnly && !$deviceTest)) {
                continue;
            }
            $guard = $control['guard'];
            $switchWasOff = $control['switchWasOff'] ?? false;
            if ($guard !== null && !$switchWasOff && (!IPS_VariableExists($guard) || GetValue($guard) !== true)) {
                unset($owned[$target]);
                continue;
            }
            $targetExists = IPS_VariableExists($target) && IPS_GetParent($target) !== $this->InstanceID;
            $current = $targetExists ? GetValue($target) : null;
            if ($targetExists && !$this->samePVSetpoint($current, $control['original']) && !$this->samePVSetpoint($current, $control['requested'])
                && !$this->samePVSetpoint($current, $control['observed'])) {
                unset($owned[$target]);
                continue;
            }
            if ($switchWasOff && isset($control['switchAttempt'])) {
                if (!$this->restorePVLimitSwitch($target, $guard, $control, $now, $journal, $names, $context)) {
                    continue;
                }
                $restored = true;
            }
            if (!$targetExists || !BatteryControl::actionAvailable($target, [0, 1, 2])) {
                unset($owned[$target]);
                continue;
            }
            if (!$deviceTest && $this->samePVSetpoint($current, $control['original'])) {
                if ($this->samePVSetpoint($control['original'], $control['requested'])
                    || isset($control['restoreAttempt']) || $now - $control['attempt'] >= 60) {
                    unset($owned[$target]);
                }
                continue;
            }
            if ($now - ($control['restoreAttempt'] ?? 0) < 60) {
                continue;
            }
            $control['restoreAttempt'] = $now;
            $accepted = false;
            try {
                $accepted = @RequestAction($target, $control['original']) !== false;
            } catch (Throwable) {
                // Keep the ownership record so the next timer can retry a failed handoff.
            }
            $applied = $this->samePVSetpoint(GetValue($target), $control['original']);
            $journal?->command('pv:' . $target, [
                'kind' => 'pv', 'device' => $names[$target] ?? IPS_GetName($target), 'action' => 'PV-Stellwert zurückgeben',
            ] + $context, [$target => $control['original']], $accepted || $applied, false);
            if ($applied && ($accepted || !$deviceTest)) {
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

    private function restorePVLimitSwitch(
        int $target, int $guard, array &$control, int $now, ?ControlJournal $journal, array $names, array $context
    ): bool {
        if ($guard <= 0 || !IPS_VariableExists($guard)) {
            return false;
        }
        // Disable first, so restoring the previous limit never makes it active temporarily.
        if (GetValue($guard) === false && (($control['switchConfirmed'] ?? false) || ($control['switchRestoreSent'] ?? false))) {
            return true;
        }
        if (!BatteryControl::actionAvailable($guard, [0]) || $now - ($control['switchRestoreAttempt'] ?? 0) < 60) {
            return false;
        }
        $control['switchRestoreAttempt'] = $now;
        $accepted = $this->requestPVLimitSwitch($guard, false);
        $control['switchRestoreSent'] = $accepted;
        $journal?->command('pv:' . $target, [
            'kind' => 'pv', 'device' => $names[$target] ?? IPS_GetName($target), 'action' => 'Einspeisebegrenzung ausschalten',
        ] + $context, [$guard => false], $accepted, false);
        return $accepted && GetValue($guard) === false;
    }
}
