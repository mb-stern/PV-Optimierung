<?php

declare(strict_types=1);

namespace PVOptimization;

final class PlantBindings
{
    private const GOODWE = '{D1086D5A-8D52-4E19-AAAD-EFADC81633BD}';
    private const HOYMILES_OPENDTU = '{3CEA9993-1F13-9C04-E421-5A3DB44431C3}';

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
            $module = $hasInstance ? IPS_GetInstance($instance)['ModuleInfo']['ModuleID'] : '';
            $mode = $row['Mode'] ?? 'monitor';
            $unit = ($row['Unit'] ?? 'w') === 'kw' ? 'kw' : 'w';
            $guard = null;
            $maximum = null;
            $limitUnit = '';
            if ($power === 0 && $module === self::GOODWE) {
                $power = self::find($instance, 'Addr35301');
                $unit = 'w';
            } elseif ($power === 0 && $module === self::HOYMILES_OPENDTU) {
                $power = self::find($instance, '0_power');
                $unit = 'w';
            }

            if ($mode === 'native') {
                $target = 0;
                if ($module === self::GOODWE) {
                    $target = self::find($instance, 'Addr47510');
                    $guard = self::find($instance, 'Addr47509');
                    $maximum = 30000;
                    $limitUnit = ' W';
                } elseif ($module === self::HOYMILES_OPENDTU) {
                    $target = self::find($instance, 'status_limit_relative');
                    $maximum = 100;
                    $limitUnit = ' %';
                }
            } elseif (!in_array($mode, ['binary', 'limit'], true)) {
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
                'goodWe' => $module === self::GOODWE,
                'power' => $power,
                'unit' => $unit,
                'mode' => $mode,
                'target' => $target,
                'guard' => $guard,
                'maximum' => $maximum,
                'limitUnit' => $limitUnit,
                'normal' => (float) ($row['Normal'] ?? 0),
                'restricted' => (float) ($row['Restricted'] ?? 0),
            ];
        }
        return $plants;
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
