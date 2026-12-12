<?php

declare(strict_types=1);

namespace PVOptimization;

final class PlantBindings
{
    private const GOODWE = '{D1086D5A-8D52-4E19-AAAD-EFADC81633BD}';
    private const HOYMILES_OPENDTU = '{3CEA9993-1F13-9C04-E421-5A3DB44431C3}';
    private const NATIVE = [
        self::GOODWE => ['idents' => ['power' => 'Addr35301', 'target' => 'Addr47510', 'guard' => 'Addr47509'], 'maximum' => 30000, 'limitUnit' => ' W'],
        self::HOYMILES_OPENDTU => ['idents' => ['power' => '0_power', 'target' => 'status_limit_relative', 'absolute' => 'status_limit_absolute'], 'maximum' => 100, 'limitUnit' => ' %'],
    ];

    public static function isGoodWe(int $instance): bool
    {
        return $instance > 0 && IPS_InstanceExists($instance)
            && IPS_GetInstance($instance)['ModuleInfo']['ModuleID'] === self::GOODWE;
    }

    public static function discover(): array
    {
        $instances = [];
        foreach ([self::GOODWE => 'GoodWe', self::HOYMILES_OPENDTU => 'Hoymiles OpenDTU'] as $module => $label) {
            foreach (IPS_GetInstanceListByModuleID($module) as $id) {
                $instances[] = $label . ' · ' . IPS_GetLocation($id) . ' (#' . $id . ')';
            }
        }
        sort($instances, SORT_NATURAL | SORT_FLAG_CASE);
        return $instances;
    }

    public static function native(int $instance): ?array
    {
        if ($instance <= 0 || !IPS_InstanceExists($instance)) {
            return null;
        }
        $module = IPS_GetInstance($instance)['ModuleInfo']['ModuleID'];
        $settings = self::NATIVE[$module] ?? null;
        if ($settings === null) {
            return null;
        }
        $variables = [];
        foreach ($settings['idents'] as $role => $ident) {
            $id = self::find($instance, $ident);
            $variables[$role] = ['ident' => $ident, 'id' => $id > 0 && IPS_VariableExists($id) ? $id : 0];
        }
        return $settings + ['variables' => $variables, 'goodWe' => $module === self::GOODWE];
    }

    public static function controlMode(array $row, ?array $native): string
    {
        $mode = $row['Mode'] ?? 'monitor';
        if (in_array($mode, ['native', 'binary', 'limit'], true)) {
            return $mode;
        }
        $value = $row['Restricted'] ?? null;
        if ($mode !== 'monitor' || $native === null || !is_numeric($value)) {
            return 'monitor';
        }
        $limit = (float) $value;
        // Older measurement-only rows stored zero as a placeholder next to the unused normal limit.
        if (!is_finite($limit) || $limit < 0 || ($limit === 0.0 && array_key_exists('Normal', $row))) {
            return 'monitor';
        }
        return 'native';
    }

    public static function resolve(string $configuration, int $owner): array
    {
        $plants = [];
        $settings = json_decode($configuration, true);
        foreach (is_array($settings) ? $settings : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $instance = (int) ($row['Instance'] ?? 0);
            $power = (int) ($row['Power'] ?? 0);
            $target = (int) ($row['Target'] ?? 0);
            if ($instance === 0 && $power === 0 && $target === 0) {
                continue;
            }
            $hasInstance = $instance > 0 && $instance !== $owner && IPS_InstanceExists($instance);
            $native = $hasInstance ? self::native($instance) : null;
            $mode = self::controlMode($row, $native);
            $unit = ($row['Unit'] ?? 'w') === 'kw' ? 'kw' : 'w';
            $guard = null;
            $maximum = null;
            $limitUnit = '';
            $dynamic = '';
            if (($power === 0 || ($row['PowerAuto'] ?? false)) && $native !== null) {
                $power = $native['variables']['power']['id'];
                $unit = 'w';
            }

            if ($mode === 'native') {
                $target = $native['variables']['target']['id'] ?? 0;
                $guard = $native['variables']['guard']['id'] ?? null;
                $maximum = $native['maximum'] ?? null;
                $limitUnit = $native['limitUnit'] ?? '';
                if ($native !== null && !$native['goodWe']) {
                    $dynamic = 'percent';
                }
            } elseif ($mode === 'limit') {
                $guard = (int) ($row['Guard'] ?? 0) ?: null;
                $dynamic = in_array($row['ProductionLimit'] ?? '', ['watts', 'percent'], true) ? $row['ProductionLimit'] : '';
                if ($dynamic !== '') {
                    $limitUnit = $dynamic === 'percent' ? ' %' : ' W';
                    $maximum = $dynamic === 'percent' ? 100 : null;
                }
            } elseif ($mode !== 'binary') {
                $mode = 'monitor';
                $target = 0;
            }
            if (!self::externalVariable($power, $owner)) {
                $power = 0;
            }
            if (!self::externalVariable($target, $owner)) {
                $target = 0;
            }
            $plants[] = [
                'name' => $hasInstance ? IPS_GetName($instance) : ($power > 0 ? IPS_GetName($power) : 'PV-Anlage'),
                'instance' => $hasInstance ? $instance : 0,
                'goodWe' => $native['goodWe'] ?? false,
                'power' => $power,
                'unit' => $unit,
                'mode' => $mode,
                'target' => $target,
                'guard' => $guard,
                'maximum' => $maximum,
                'limitUnit' => $limitUnit,
                'dynamic' => $dynamic,
                'absolute' => $mode === 'native' ? ($native['variables']['absolute']['id'] ?? 0) : 0,
                'restricted' => is_numeric($row['Restricted'] ?? null) ? (float) $row['Restricted'] : -1.0,
            ];
        }
        return $plants;
    }

    public static function controlVariableCounts(array $plants): array
    {
        return array_count_values(array_filter([...array_column($plants, 'target'), ...array_column($plants, 'guard')],
            static fn(?int $id): bool => $id > 0));
    }

    public static function power(array $plant): ?float
    {
        if ($plant['power'] === 0) {
            return null;
        }
        $value = GetValue($plant['power']);
        if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
            return null;
        }
        return max(0, $value) / ($plant['unit'] === 'w' ? 1000 : 1);
    }

    private static function find(int $instance, string $ident): int
    {
        return (int) @IPS_GetObjectIDByIdent($ident, $instance);
    }

    private static function externalVariable(int $id, int $owner): bool
    {
        return $id > 0 && IPS_VariableExists($id) && IPS_GetParent($id) !== $owner;
    }
}
