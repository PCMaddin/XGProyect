<?php

declare(strict_types=1);

namespace App\Services\Game;

/**
 * Distance, fuel, speed and the missions possible are worked out in the
 * third step of sending a fleet and kept in the session. The fourth step
 * uses them only for the same planet and the same ships: with another
 * planet or other ships chosen in between (a second tab), a fleet flew the
 * short way of the first planet, or a thousand battleships on the fuel of
 * one probe.
 */
final class FleetRoute
{
    /**
     * @param array<string, mixed> $data     the session's fleet_data
     * @param array<int, int>      $missions what the third step offers
     *
     * @return array<string, mixed>
     */
    public static function seal(array $data, int $planetId, array $missions): array
    {
        return ['route' => ['planet' => $planetId, 'ships' => $data['fleetarray'] ?? null, 'missions' => array_values($missions)]] + $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function matches(array $data, int $planetId, int $mission): bool
    {
        $route = is_array($data['route'] ?? null) ? $data['route'] : [];

        return ($route['planet'] ?? null) === $planetId &&
            is_string($route['ships'] ?? null) &&
            $route['ships'] === ($data['fleetarray'] ?? null) &&
            in_array($mission, is_array($route['missions'] ?? null) ? $route['missions'] : [], true);
    }
}
