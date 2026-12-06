<?php

declare(strict_types=1);

namespace PVOptimization;

final class GoodWeBattery
{
    public static function mode(int $watts): int
    {
        return $watts > 0 ? 11 : ($watts < 0 ? 12 : 1);
    }

    public static function currentMode(int $instance): ?int
    {
        $value = EnergyManager::number(EnergyManager::ident($instance, 'Addr47511'));
        return $value === null ? null : (int) $value;
    }

    public static function actionAvailable(int $variable, int $type): bool
    {
        if ($variable <= 0 || !IPS_VariableExists($variable)) {
            return false;
        }
        $info = IPS_GetVariable($variable);
        return $info['VariableType'] === $type && ($info['VariableCustomAction'] ?: $info['VariableAction']) > 0;
    }

    public static function available(int $instance): bool
    {
        return PlantBindings::isGoodWe($instance)
            && self::actionAvailable(EnergyManager::ident($instance, 'Addr47511'), 1)
            && self::actionAvailable(EnergyManager::ident($instance, 'Addr47512'), 1);
    }

    public static function apply(int $instance, int $watts): void
    {
        if (!self::available($instance)) {
            throw new \RuntimeException('GoodWe-Stellvariablen für Betriebsart und Leistung fehlen.');
        }
        $mode = EnergyManager::ident($instance, 'Addr47511');
        $power = EnergyManager::ident($instance, 'Addr47512');
        $previous = (int) GetValue($mode);
        $next = self::mode($watts);

        // Return to self-use before selecting a different direction or clearing the old target.
        if ($previous !== 1 && $previous !== $next) {
            self::request($mode, 1);
            $previous = 1;
        }
        if ((int) GetValue($power) !== abs($watts)) {
            self::request($power, abs($watts));
        }
        if ($previous !== $next) {
            self::request($mode, $next);
        }
    }

    private static function request(int $id, int $value): void
    {
        if (!@RequestAction($id, $value)) {
            throw new \RuntimeException('GoodWe-Aktion wurde nicht angenommen.');
        }
    }
}
