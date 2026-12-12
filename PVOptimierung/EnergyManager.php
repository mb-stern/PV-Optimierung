<?php

declare(strict_types=1);

namespace PVOptimization;

final class EnergyManager
{
    public const MODULE_ID = '{2E863560-5434-7166-C3F6-111D5D471A43}';
    public const LOAD_AUTOMATIC = 0;
    public const LOAD_INACTIVE = 1;
    public const LOAD_ACTIVE = 2;
    private const POWER_PRICE = '{9354E28B-4E62-AEE5-8F88-BECA9F3F4F8F}';

    public static function read(int $instance): array
    {
        $settings = self::settings($instance, self::MODULE_ID);
        if ($settings === null) {
            return ['available' => false, 'import' => null, 'export' => null, 'gridMeters' => [], 'batteries' => [], 'loads' => [],
                'wallboxes' => [], 'plants' => [], 'market' => 0];
        }
        $import = $export = null;
        $exportUpdated = 0;
        $gridMeters = [];
        if (($settings['SourceMode'] ?? '') === 'relative') {
            $sourceId = (int) ($settings['SourceID'] ?? 0);
            if ($sourceId > 0 && IPS_VariableExists($sourceId)) {
                $exportUpdated = IPS_GetVariable($sourceId)['VariableUpdated'] ?? 0;
            }
            $source = self::number($sourceId);
            if ($settings['IndividualDeficitVariable'] ?? false) {
                $deficitId = (int) ($settings['DeficitID'] ?? 0);
                $deficit = self::number($deficitId);
                $gridMeters = $sourceId === $deficitId ? [$sourceId => 0.0] : [$sourceId => 0.001, $deficitId => -0.001];
                if ($source !== null && $source >= 0 && $deficit !== null && $deficit >= 0) {
                    [$import, $export] = [$deficit, $source];
                }
            } else {
                $direction = (int) ($settings['SourceInvert'] ?? 1) === -1 ? -1 : 1;
                $gridMeters = [$sourceId => $direction / 1000];
                if ($source !== null) {
                    $balance = $source * $direction;
                    [$import, $export] = [max(0, -$balance), max(0, $balance)];
                }
            }
        }

        $batteryRows = self::rows($settings, 'Batteries');
        $batteries = [];
        foreach ($batteryRows as $row) {
            $id = (int) ($row['InstanceID'] ?? 0);
            $device = $id > 1 && IPS_InstanceExists($id) ? $id : 0;
            $level = (int) ($row['LevelVariableID'] ?? 0);
            if ($device === 0 && $level <= 1) {
                continue;
            }
            // Custom rows have no template instance. Use their stable level variable instead.
            $key = $device > 0 ? $device : -$level;
            $soc = self::number($level);
            $powerVariable = (int) ($row['CurrentUsageVariableID'] ?? 0);
            $power = self::number($powerVariable);
            $batteries[$key] = [
                'key' => $key,
                'instance' => $device,
                'levelVariable' => $level,
                'powerVariable' => $powerVariable,
                'name' => $row['Name'] ?? 'Speicher',
                'direct' => ($batteries[$key]['direct'] ?? false) || (bool) ($row['Active'] ?? false),
                'capacity' => (float) ($row['Capacity'] ?? 0),
                'soc' => $soc !== null && $soc >= 0 && $soc <= 100 ? $soc : null,
                'power' => $power === null ? null : $power * ((int) ($row['CurrentUsageInvert'] ?? 1) === -1 ? -1 : 1),
            ];
        }

        $wallboxRows = self::rows($settings, 'EVs');
        $loads = $wallboxes = $missingLoadModes = [];
        foreach (['Consumers' => self::rows($settings, 'Consumers'), 'EVs' => $wallboxRows] as $group => $rows) {
            foreach ($rows as $row) {
                $id = (int) ($row['VariableID'] ?? 0);
                $meter = (int) ($row['CurrentUsageVariableID'] ?? 0);
                $mode = $id > 1 ? self::ident($instance, 'Mode' . $id) : 0;
                $power = self::number($meter);
                $modeValue = self::number($mode);
                if ($mode <= 0 || isset($loads[$mode])) {
                    $missingLoadModes[] = ($row['Name'] ?? '') ?: 'Verbraucher';
                } else {
                    $command = IPS_VariableExists($id) ? GetValue($id) : null;
                    $name = trim((string) ($row['Name'] ?? ''));
                    $loads[$mode] = [
                        'name' => $name !== '' ? $name : IPS_GetName($mode),
                        'mode' => $modeValue === null ? null : (int) $modeValue,
                        'power' => $power,
                        'powerVariable' => $meter,
                        'commandVariable' => $id,
                        'condition' => $row['Condition'] ?? '[]',
                        'command' => $command,
                        'surplusMinimum' => 0.0,
                        'surplusMaximum' => (float) ($row['Usage'] ?? 0),
                    ];
                    if ($group === 'EVs') {
                        $openWB = ($row['Template'] ?? '') === 'openwb###series2' ? (int) ($row['InstanceID'] ?? 0) : 0;
                        $wallboxes[$mode] = $loads[$mode] + [
                            'enable' => self::ident($instance, 'CheapChargeActive' . $id),
                            'overnight' => self::ident($instance, 'OvernightChargeActive' . $id),
                            'lockedUntil' => ($row['ForceCondition'] ?? false) ? 0 : (int) self::number(self::ident($instance, 'LockedUntil' . $id)),
                            'socVariable' => (int) ($row['SoC'] ?? 0),
                            'plugVariable' => self::ident($openWB, 'PlugState'),
                            'energyVariable' => self::ident($openWB, 'Imported'),
                            'minimumPower' => 230.0 * (float) ($row['MinChargingCurrent'] ?? 0) * (int) ($row['Phases'] ?? 0),
                            'maximumPower' => 230.0 * (float) ($row['MaxChargingCurrent'] ?? 0) * (int) ($row['Phases'] ?? 0),
                        ];
                        $wallboxes[$mode] += self::vehicleChargeState($wallboxes[$mode]['socVariable'], $wallboxes[$mode]['plugVariable']);
                        $switching = $row['Switching'] ?? false;
                        $loads[$mode]['surplusMinimum'] = $switching
                            ? 230.0 * (float) ($row['MinChargingCurrent'] ?? 0) : $wallboxes[$mode]['minimumPower'];
                        $loads[$mode]['surplusMaximum'] = $wallboxes[$mode]['maximumPower'];
                        if (is_int($command) || is_float($command)) {
                            // With phase switching, use a lower bound for the setpoint unless it is already in total watts.
                            $phases = $switching ? 1 : (int) ($row['Phases'] ?? 0);
                            $factor = (int) ($row['Unit'] ?? 0) === 1 ? 230 * $phases : (($row['PowerPerPhase'] ?? false) ? $phases : 1);
                            $loads[$mode]['requestedWatts'] = $command * $factor;
                        }
                    }
                }
            }
        }

        $plannedLoadVariable = self::ident($instance, 'UsedPower');
        return [
            'available' => true,
            'import' => $import,
            'export' => $export,
            'exportUpdated' => $exportUpdated,
            'gridMeters' => $gridMeters,
            'batteries' => $batteries,
            'loads' => $loads,
            'missingLoadModes' => $missingLoadModes,
            'wallboxes' => $wallboxes,
            'configuredWallboxes' => count($wallboxRows),
            'plannedLoad' => self::number($plannedLoadVariable),
            'plannedLoadVariable' => $plannedLoadVariable,
            'loadHysteresis' => max(0.0, (float) ($settings['Hysteresis'] ?? 0)),
            'updateInterval' => max(0, (int) ($settings['Interval'] ?? 0)),
            'plants' => self::rows($settings, 'EnergyProductionVariables'),
            'market' => (int) ($settings['EnergyPricesID'] ?? 0),
        ];
    }

    public static function loadActionAvailable(int $variable, int $manager, array $types = [1]): bool
    {
        if ($variable <= 0 || $manager <= 0 || !IPS_VariableExists($variable) || IPS_GetParent($variable) !== $manager
            || !IPS_InstanceExists($manager) || IPS_GetInstance($manager)['ModuleInfo']['ModuleID'] !== self::MODULE_ID) {
            return false;
        }
        $info = IPS_GetVariable($variable);
        return in_array($info['VariableType'], $types, true) && ($info['VariableCustomAction'] ?: $info['VariableAction']) === $manager;
    }

    public static function conditionPassing(mixed $condition): bool
    {
        if ($condition === '' || $condition === '[]' || $condition === []) {
            return true;
        }
        try {
            $configuration = is_array($condition) ? json_encode($condition, JSON_THROW_ON_ERROR) : $condition;
            return is_string($configuration) && @IPS_IsConditionPassing($configuration) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function vehicleChargeState(int $socVariable, int $plugVariable): array
    {
        $plugged = $plugVariable > 0 && IPS_VariableExists($plugVariable) ? GetValue($plugVariable) : null;
        $connectedSince = $plugged === true ? (int) (IPS_GetVariable($plugVariable)['VariableChanged'] ?? 0) : null;
        $hasSoC = $socVariable > 0 && IPS_VariableExists($socVariable);
        // Repeated reports of the previous vehicle's percentage must not mark it as fresh.
        $fresh = $hasSoC && ($connectedSince === null || (IPS_GetVariable($socVariable)['VariableChanged'] ?? 0) > $connectedSince);
        $soc = $fresh && $plugged !== false ? self::number($socVariable) : null;
        if ($soc !== null && ($soc < 0 || $soc > 100)) {
            $soc = null;
        }
        return [
            'plugged' => $plugged,
            'connectedSince' => $connectedSince,
            'soc' => $soc,
            'waitingSoc' => $plugged === true && $soc === null && $hasSoC,
        ];
    }

    public static function conditionVariables(mixed $condition): array
    {
        $groups = is_string($condition) ? json_decode($condition, true) : $condition;
        $variables = [];
        foreach (is_array($groups) ? $groups : [] as $group) {
            $rules = $group['rules']['variable'] ?? [];
            foreach (is_array($rules) ? $rules : [] as $rule) {
                $variables[] = (int) ($rule['variableID'] ?? 0);
                if (($rule['type'] ?? 0) === 1) {
                    $variables[] = (int) ($rule['value'] ?? 0);
                }
            }
        }
        return $variables;
    }

    public static function availableSurplusConsumers(array $energy, array $releasedLoads, float $surplus, float $tolerance, array &$missing = []): array
    {
        $hysteresis = $energy['loadHysteresis'] ?? 0.0;
        if ($surplus <= $tolerance || $surplus < $hysteresis) {
            return [];
        }
        $consumers = [];
        foreach ($releasedLoads as $id => $load) {
            $command = $load['command'] ?? null;
            $maximum = $load['surplusMaximum'] ?? 0;
            $wallbox = $energy['wallboxes'][$id] ?? null;
            if ($wallbox !== null && ($wallbox['plugged'] === false
                || ($wallbox['plugged'] === true && $wallbox['soc'] === 100.0))) {
                continue;
            }
            if ($command !== true && (!is_finite($maximum) || $maximum <= 0)) {
                $missing[$id] = $load['name'] . ' (Maximalleistung fehlt)';
                continue;
            }
            $power = max(0.0, $load['power'] ?? 0.0);
            if (is_bool($command)) {
                if (!$command && $maximum - $power > $tolerance && $surplus >= $maximum - $power) {
                    $consumers[$id] = $load['name'];
                }
                continue;
            }
            if ((!is_float($command) && !is_int($command)) || !is_finite($command) || $load['power'] === null) {
                $missing[$id] = $load['name'] . ' (Stellwert oder Leistung fehlt)';
                continue;
            }
            $minimum = $load['surplusMinimum'] ?? 0;
            if ($wallbox !== null && (!is_finite($minimum) || $minimum <= 0 || $minimum > $maximum)) {
                $missing[$id] = $load['name'] . ' (Mindestleistung prüfen)';
                continue;
            }
            $requested = $load['requestedWatts'] ?? 0.0;
            if (($command > 0 && $power <= $tolerance)
                || ($requested - $power > max($tolerance, $hysteresis))) {
                continue;
            }
            if ($maximum - $power > $tolerance && $surplus >= max($tolerance, $minimum - $power)) {
                $consumers[$id] = $load['name'];
            }
        }
        return $consumers;
    }

    public static function wallboxConditionsWithoutPause(array $loads, int $mode, int $pause): ?array
    {
        $result = null;
        foreach ($loads as $id => $load) {
            $condition = $load['condition'] ?? '[]';
            $groups = is_string($condition) ? json_decode($condition, true) : $condition;
            foreach (is_array($groups) ? $groups : [] as $g => $group) {
                foreach ($group['rules']['variable'] ?? [] as $r => $rule) {
                    $source = ($rule['variableID'] ?? 0) === $pause;
                    $target = ($rule['type'] ?? 0) === 1 && ($rule['value'] ?? 0) === $pause;
                    if (!$source && !$target) {
                        continue;
                    }
                    if ($id !== $mode || $result !== null || ($group['id'] ?? null) !== 0 || ($group['operation'] ?? null) !== 0
                        || ($rule['type'] ?? null) !== 0 || ($rule['comparison'] ?? null) !== 0 || ($rule['value'] ?? null) !== false) {
                        return null;
                    }
                    $result = $groups;
                    unset($result[$g]['rules']['variable'][$r]);
                    $result[$g]['rules']['variable'] = array_values($result[$g]['rules']['variable']);
                }
            }
        }
        return $result;
    }

    public static function withWallboxPauseCondition(array $loads, int $mode, int $pause): ?array
    {
        foreach ($loads as $load) {
            if (in_array($pause, self::conditionVariables($load['condition']), true)) {
                return null;
            }
        }
        $condition = $loads[$mode]['condition'] ?? [];
        $groups = $condition === '' ? [] : (is_string($condition) ? json_decode($condition, true) : $condition);
        if (!is_array($groups) || !array_is_list($groups)) {
            return null;
        }
        $root = ['id' => 0, 'parentID' => 0, 'operation' => 0, 'rules' => ['variable' => [], 'date' => [], 'time' => [], 'dayOfTheWeek' => []]];
        $groupIds = array_column($groups, 'id');
        $rootIndex = array_search(0, $groupIds, true);
        if ($groups === []) {
            $groups[] = $root;
            $rootIndex = 0;
        } elseif ($rootIndex === false || count($groupIds) !== count($groups) || count(array_unique($groupIds)) !== count($groups)
            || ($groups[$rootIndex]['parentID'] ?? null) !== 0 || !in_array($groups[$rootIndex]['operation'] ?? null, [0, 1], true)) {
            return null;
        } elseif ($groups[$rootIndex]['operation'] === 1) {
            // Keep the original OR expression together under a new AND root.
            $nextId = max($groupIds) + 1;
            foreach ($groups as &$group) {
                if ($group['id'] === 0) {
                    $group['id'] = $nextId;
                } elseif (($group['parentID'] ?? null) === 0) {
                    $group['parentID'] = $nextId;
                }
            }
            unset($group);
            array_unshift($groups, $root);
            $rootIndex = 0;
        }
        $rules = &$groups[$rootIndex]['rules']['variable'];
        $rules ??= [];
        if (!is_array($rules)) {
            return null;
        }
        $id = max([-1, ...array_column($rules, 'id')]) + 1;
        $rules[] = ['id' => $id, 'variableID' => $pause, 'comparison' => 0, 'value' => false, 'type' => 0];
        return $groups;
    }

    public static function prices(int $variable): array
    {
        if ($variable <= 0 || !IPS_VariableExists($variable)) {
            throw new \RuntimeException('Im Energie Manager ist keine Marktpreisvariable ausgewählt.');
        }
        $value = GetValue($variable);
        $slots = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($slots)) {
            throw new \RuntimeException('Die Marktpreisvariable enthält keine lesbaren Zeitintervalle.');
        }

        $base = 0.0;
        $factor = 1.0;
        $settings = self::settings(IPS_GetParent($variable), self::POWER_PRICE);
        if ($settings !== null) {
            if (($settings['Provider'] ?? '') !== 'EPEXSpot' || ($settings['EPEXSpotMarket'] ?? '') !== 'CH') {
                throw new \RuntimeException('Für die Einspeisevergütung Schweizer EPEX-Marktdaten auswählen.');
            }
            $base = (float) ($settings['PriceBase'] ?? 0);
            $factor = (1 + (float) ($settings['PriceSurcharge'] ?? 0) / 100)
                * (1 + (float) ($settings['PriceTax'] ?? 0) / 100);
        }
        if (!is_finite($base) || !is_finite($factor) || $factor <= 0) {
            throw new \RuntimeException('Preisaufschläge der Strompreis-Instanz prüfen.');
        }
        $rows = [];
        foreach ($slots as $slot) {
            if (!is_array($slot) || !isset($slot['start'], $slot['end'], $slot['price'])
                || !is_numeric($slot['start']) || !is_numeric($slot['end']) || !is_numeric($slot['price'])) {
                continue;
            }
            $start = (int) $slot['start'];
            $end = (int) $slot['end'];
            $price = ((float) $slot['price'] - $base) * 10 / $factor;
            if ($start > 0 && $end > $start && $end - $start <= 3600 && is_finite($price)) {
                $rows[$start] = ['start' => $start, 'end' => $end, 'value' => $price];
            }
        }
        if ($rows === []) {
            throw new \RuntimeException('Die Marktpreisvariable enthält keine gültigen Zeitintervalle.');
        }
        ksort($rows);
        return array_values($rows);
    }

    private static function settings(int $instance, string $module): ?array
    {
        if ($instance <= 0 || !IPS_InstanceExists($instance)
            || IPS_GetInstance($instance)['ModuleInfo']['ModuleID'] !== $module) {
            return null;
        }
        $settings = json_decode(IPS_GetConfiguration($instance), true);
        return is_array($settings) ? $settings : null;
    }

    private static function rows(array $settings, string $key): array
    {
        $value = $settings[$key] ?? [];
        $rows = is_string($value) ? json_decode($value, true) : $value;
        return is_array($rows) ? array_filter($rows, 'is_array') : [];
    }

    public static function ident(int $parent, string $ident): int
    {
        return $parent > 0 ? (int) @IPS_GetObjectIDByIdent($ident, $parent) : 0;
    }

    public static function number(int $id): ?float
    {
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return null;
        }
        $value = GetValue($id);
        return (is_int($value) || is_float($value)) && is_finite($value) ? (float) $value : null;
    }
}
