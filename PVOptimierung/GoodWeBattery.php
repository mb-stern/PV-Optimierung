<?php

declare(strict_types=1);

namespace PVOptimization;

final class GoodWeBattery
{
    public const SOLAR_CHARGE = 2;

    public static function binding(int $instance): ?array
    {
        return PlantBindings::isGoodWe($instance) ? [
            'battery' => $instance,
            'mode' => EnergyManager::ident($instance, 'Addr47511'),
            'power' => EnergyManager::ident($instance, 'Addr47512'),
            'signed' => false,
            'idle' => 1, 'charge' => 11, 'discharge' => 12,
            'invert' => false,
        ] : null;
    }
}
