<?php

declare(strict_types=1);

namespace PVOptimization;

final class BatteryControl
{
    public static function actionAvailable(int $variable, array $types): bool
    {
        if ($variable <= 0 || !IPS_VariableExists($variable)) {
            return false;
        }
        $info = IPS_GetVariable($variable);
        return in_array($info['VariableType'], $types, true) && ($info['VariableCustomAction'] ?: $info['VariableAction']) > 0;
    }

    public static function available(?array $binding): bool
    {
        return $binding !== null && self::actionAvailable($binding['power'], [1, 2])
            && ($binding['signed'] || ($binding['power'] !== $binding['mode']
                && self::actionAvailable($binding['mode'], [1])
                && count(array_unique([$binding['idle'], $binding['charge'], $binding['discharge']])) === 3));
    }

    public static function current(array $binding): ?float
    {
        return EnergyManager::number($binding['signed'] ? $binding['power'] : $binding['mode']);
    }

    public static function authority(array $binding, int $watts, ?int $holdMode = null): int
    {
        if ($binding['signed']) {
            return $binding['invert'] ? -$watts : $watts;
        }
        return $watts > 0 ? $binding['charge'] : ($watts < 0 ? $binding['discharge'] : ($holdMode ?? $binding['idle']));
    }

    public static function apply(array $binding, int $watts, ?int $holdMode = null): void
    {
        if (!self::available($binding)) {
            throw new \RuntimeException('Speicher-Stellvariablen fehlen oder sind ungültig.');
        }
        $next = self::authority($binding, $watts, $holdMode);
        if ($binding['signed']) {
            self::request($binding['power'], $next);
            return;
        }

        $mode = self::current($binding);
        // Go back to the normal operating mode before reversing charge direction.
        if ($mode !== (float) $binding['idle'] && $mode !== (float) $next) {
            self::request($binding['mode'], $binding['idle']);
            $mode = (float) $binding['idle'];
        }
        self::request($binding['power'], abs($watts));
        if ($mode !== (float) $next) {
            self::request($binding['mode'], $next);
        }
    }

    private static function request(int $id, int $value): void
    {
        if (EnergyManager::number($id) === (float) $value) {
            return;
        }
        $target = IPS_GetVariable($id)['VariableType'] === 2 ? (float) $value : $value;
        if (!@RequestAction($id, $target)) {
            throw new \RuntimeException('Speicheraktion für Variable #' . $id . ' wurde nicht angenommen.');
        }
    }
}
