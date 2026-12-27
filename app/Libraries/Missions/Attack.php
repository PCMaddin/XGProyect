<?php

declare(strict_types=1);

namespace App\Libraries\Missions;

use App\Core\Enumerators\PlanetTypesEnumerator;
use App\Libraries\PlanetLib;
use App\Libraries\BattleEngine\Core\BattleReport;

class Attack extends CombatMission
{
    /**
     * @param array<string, mixed> $fleetRow
     */
    public function attackMission(array $fleetRow): void
    {
        $this->combatMission($fleetRow);
    }

    protected function reportTitle(string $targetName, string $coords): string
    {
        return sprintf(__('game/attack.at_report_title'), $targetName, $coords);
    }

    /**
     * The debris of the battle may form a moon.
     *
     * @param array<string, mixed> $fleetRow
     * @param array<string, mixed> $targetPlanet
     * @param array<string, mixed> $targetUser
     */
    protected function afterBattle(array $fleetRow, BattleReport $report, array $targetPlanet, array $targetUser): void
    {
        $place = [self::int($fleetRow['fleet_end_galaxy']), self::int($fleetRow['fleet_end_system']), self::int($fleetRow['fleet_end_planet'])];
        $planets = new PlanetLib();

        // one moon per planet: the report announced a second one. None at a
        // planet that was given up either, it would stay behind alone
        if (self::int($targetPlanet['planet_type']) !== PlanetTypesEnumerator::PLANET || self::int($targetPlanet['planet_destroyed']) !== 0 || $planets->hasMoon(...$place)) {
            return;
        }

        $report->setMoonTarget(e(self::str($targetPlanet['planet_name'])), ...$place);

        $moon = $report->tryMoon();

        if (!is_array($moon)) {
            return;
        }

        // the moon gets the diameter rolled by the battle (bigger with more
        // debris) and, like every new moon, one field
        $planets->setNewMoon($place[0], $place[1], $place[2], self::int($targetUser['id']), '', 0, $moon['size']);
    }
}
