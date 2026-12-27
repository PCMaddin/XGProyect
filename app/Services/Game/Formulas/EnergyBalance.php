<?php

declare(strict_types=1);

namespace App\Services\Game\Formulas;

use App\Core\GameObjects\GameObjectRegistry;
use App\Services\Game\PlayerClassService;
use App\Support\Concerns\ReadsMixedValues;
use App\Support\OfficerBonuses;

/**
 * The energy a planet makes and uses with the levels and settings it has
 * now. The mines ran by the balance stored with the last update instead:
 * switched off, looked at, and switched on again they ran at full power
 * without any energy until the next look.
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
class EnergyBalance
{
    use ReadsMixedValues;

    private const LAST_MINE = 3;
    private const FUSION_REACTOR = 12;

    public function __construct(
        private GameObjectRegistry $registry,
        private ProductionService $production,
        private ClassProductionService $classes,
        private OfficerService $officers,
    ) {
    }

    /**
     * @param array<string, mixed> $planet with its buildings and ships
     * @param array<string, mixed> $user   with research, premium and classes
     *
     * @return array{max: float, used: float} what is used counts below zero
     */
    public function balance(array $planet, array $user, int $now): array
    {
        $names = $this->registry->names();
        $engineer = 1 + OfficerBonuses::fromRow($user, $now)->energyBonus();
        $max = $used = $base = 0.0;

        foreach ($this->registry->producers() as $id => $producer) {
            $formula = $producer->getProduction();

            // without deuterium the reactor stands still
            if ($formula === null || ($id == self::FUSION_REACTOR && $planet['planet_deuterium'] == 0)) {
                continue;
            }

            $energy = $formula->calculateEnergy(
                self::asInt($planet[$names[$id]] ?? 0),
                self::asFloat($planet['planet_' . $names[$id] . '_percent'] ?? 0),
                self::asFloat($planet['planet_temp_max'] ?? 0),
                self::asInt($user['research_energy_technology'] ?? 0)
            );

            if ($id <= self::LAST_MINE) {
                $used += $this->production->productionAmount($energy, 1, 0, true);

                continue;
            }

            $max += $this->production->productionAmount($energy, $engineer, 0, true);
            $base += $this->production->productionAmount($energy, 1, 0, true);
        }

        $extras = $this->classes->extras(
            ['metal' => 0.0, 'crystal' => 0.0, 'deuterium' => 0.0],
            $base,
            self::asInt($planet['ship_crawler'] ?? 0),
            self::asInt($planet['building_metal_mine'] ?? 0) + self::asInt($planet['building_crystal_mine'] ?? 0) + self::asInt($planet['building_deuterium_sintetizer'] ?? 0),
            self::asInt($planet['planet_ship_crawler_percent'] ?? 10),
            PlayerClassService::bonusesFromRow($user),
            $this->officers->isOfficerActive(self::asInt($user['premium_officier_geologist'] ?? 0), $now)
        );

        return ['max' => $max + $extras['energyMax'], 'used' => $used - $extras['energyUsed']];
    }
}
