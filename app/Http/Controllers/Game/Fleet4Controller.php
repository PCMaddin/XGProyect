<?php

declare(strict_types=1);

namespace App\Http\Controllers\Game;

use App\Libraries\Missions\CombatMission;
use App\Services\Game\SystemEspionageService;
use App\Services\Game\DeepSpaceDebrisService;
use App\Support\FleetShips;
use App\Services\Game\FleetRoute;
use App\Services\Game\PlayerClassService;
use App\Enums\Module;
use App\Services\FormatService;
use App\Services\Game\Formulas\FleetsService;
use App\Services\Game\Formulas\OfficerService;
use App\Services\SettingsService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use App\Exceptions\NoFreeSlot;
use App\Exceptions\NoLongerOnPlanet;
use App\Services\Game\FleetSlots;
use App\Services\Game\PlanetStock;
use Illuminate\Support\Facades\DB;
use App\Core\Concerns\PreparesSql;
use App\Core\Enumerators\MissionsEnumerator as Missions;
use App\Core\Enumerators\PlanetTypesEnumerator as PlanetTypes;
use App\Core\Enumerators\ShipsEnumerator as Ships;
use App\Core\GameObjects\GameObjectRegistry;
use App\Libraries\Functions;
use App\Libraries\Game\Fleets;
use App\Libraries\NoobsProtectionLib;
use App\Libraries\Premium\Premium;
use App\Libraries\Research\Researches;
use App\Libraries\Users;

/**
 * Fleet wizard step 4: the commit step. Validates the whole request built up by
 * steps 1-3, and on success writes the fleet row and deducts ships/resources.
 * Errors show a message page; anything else redirects back to the fleet list.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.StaticAccess")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength")
 * @SuppressWarnings("PHPMD.TooManyMethods")
 * @SuppressWarnings("PHPMD.TooManyFields")
 */
class Fleet4Controller extends BaseController
{
    use PreparesSql;

    public const REDIRECT_TARGET = 'game.php?page=movement';

    /** the share of its remaining flight a joining fleet may delay a group */
    private const MAX_GROUP_DELAY = 0.3;

    /** @var array<string, mixed> */
    private array $user = [];

    /** @var array<string, mixed> */
    private array $planet = [];

    private Fleets $fleets;

    private Researches $research;

    private Premium $premium;

    private Users $userLibrary;

    private GameObjectRegistry $registry;

    /** @var array<string, int> */
    private array $cleanInput = [];

    /** @var array<string, int|string> */
    private array $fleetData = [
        'fleet_owner' => 0,
        'fleet_mission' => 0,
        'fleet_amount' => 0,
        'fleet_array' => '',
        'fleet_start_time' => 0,
        'fleet_start_galaxy' => 0,
        'fleet_start_system' => 0,
        'fleet_start_planet' => 0,
        'fleet_start_type' => 0,
        'fleet_end_time' => 0,
        'fleet_end_stay' => 0,
        'fleet_end_galaxy' => 0,
        'fleet_end_system' => 0,
        'fleet_end_planet' => 0,
        'fleet_end_type' => 0,
        'fleet_resource_metal' => 0,
        'fleet_resource_crystal' => 0,
        'fleet_resource_deuterium' => 0,
        'fleet_fuel' => 0,
        'fleet_target_owner' => 0,
        'fleet_group' => 0,
    ];

    /** @var array<string, mixed> */
    private array $targetData = [];

    /** the plunder priority an admiral chose */
    private string $lootPriority = '';

    private bool $ownPlanet = false;

    private bool $occupiedPlanet = false;

    private int $fleetStorage = 0;

    /** @var array<string, int> */
    private array $fleetShips = [];

    public function __construct(
        private FormatService $formatService,
        private FleetsService $fleetsService,
        private OfficerService $officerService,
        private SettingsService $settingsService,
    ) {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        Functions::moduleMessage(Functions::isModuleAccesible(Module::Fleet));

        $this->user = Users::getInstance()->getUserData();
        $this->planet = Users::getInstance()->getPlanetData();
        $this->userLibrary = new Users();
        $this->registry = app(GameObjectRegistry::class);

        $userId = $this->userInt('id');
        $rows = $userId > 0 ? array_map(
            fn (object $row): array => get_object_vars($row),
            DB::select(
                $this->prepareSql('SELECT f.* FROM `' . FLEETS . '` f WHERE f.`fleet_owner` = ?;'),
                [$userId]
            )
        ) : [];

        $this->fleets = new Fleets($rows, $userId);
        $this->research = new Researches([$this->user]);
        $this->premium = new Premium([$this->user]);

        return $this->buildPage($request);
    }

    private function buildPage(Request $request): RedirectResponse
    {
        // a fleet is only sent by the POST of the previous step
        if (!$request->isMethod('post')) {
            return redirect('game.php?page=fleet1');
        }

        $this->setInputsData($request);

        // the target, the ships or the planet changed since the third step
        // (another tab), or a mission it did not offer
        if (!FleetRoute::matches($this->sessionFleetData(), $this->planetInt('planet_id'), $this->cleanInput['mission'])) {
            return redirect('game.php?page=fleet1');
        }

        $this->getTarget();

        if ($this->runValidations()) {
            try {
                $this->sendFleet();
            } catch (NoFreeSlot) {
                $this->showMessage((string) __('game/fleet.fl_no_slots'));
            } catch (NoLongerOnPlanet) {
                $this->showMessage((string) __('game/fleet.fl_gone_meanwhile'));
            }
        }

        return redirect(self::REDIRECT_TARGET);
    }

    private function setInputsData(Request $request): void
    {
        if ($request->request->count() === 0) {
            $this->redirectTo('game.php?page=fleet1');
        }

        $expTime = $this->research->getCurrentResearch()->research_astrophysics;

        $this->cleanInput = [
            'mission' => $this->rangeInt($request, 'mission', 1, 15),
            'resource1' => $this->rangeInt($request, 'resource1', 0, $this->planetInt('planet_metal')),
            'resource2' => $this->rangeInt($request, 'resource2', 0, $this->planetInt('planet_crystal')),
            'resource3' => $this->rangeInt($request, 'resource3', 0, $this->planetInt('planet_deuterium')),
            'expeditiontime' => $this->rangeInt($request, 'expeditiontime', $expTime <= 0 ? 0 : 1, $expTime),
            'holdingtime' => $this->rangeInt($request, 'holdingtime', 0, 32),
        ];
        $this->lootPriority = is_string($request->input('loot_priority')) ? $request->input('loot_priority') : '';
    }

    private function getTarget(): void
    {
        $target = $this->sessionTarget();
        $galaxy = $this->asInt($target['galaxy'] ?? 0);
        $system = $this->asInt($target['system'] ?? 0);
        $planet = $this->asInt($target['planet'] ?? 0);
        $type = $this->asInt($target['type'] ?? 0);
        $targetType = $type !== 2 ? $type : 1;

        $row = DB::selectOne(
            $this->prepareSql(
                'SELECT p.`planet_user_id`, p.`planet_debris_metal`, p.`planet_debris_crystal`,
                    p.`planet_invisible_start_time`, p.`planet_destroyed`,
                    u.`id`, u.`authlevel`, u.`onlinetime`, u.`ally_id`, pr.`preference_vacation_mode`
                FROM `' . PLANETS . '` p
                INNER JOIN `' . USERS . '` u ON u.`id` = p.`planet_user_id`
                INNER JOIN `' . PREFERENCES . '` pr ON pr.`preference_user_id` = u.`id`
                WHERE p.`planet_galaxy` = ? AND p.`planet_system` = ? AND p.`planet_planet` = ? AND p.`planet_type` = ?;'
            ),
            [$galaxy, $system, $planet, $targetType]
        );

        if (is_object($row)) {
            $this->targetData = get_object_vars($row);
            $this->occupiedPlanet = true;
            $this->ownPlanet = $this->asInt($this->targetData['planet_user_id'] ?? 0) === $this->userInt('id');

            if ($this->asInt($this->targetData['planet_destroyed'] ?? 0) !== 0) {
                $this->redirectTo(self::REDIRECT_TARGET);
            }

            $this->fleetData['fleet_target_owner'] = $this->asInt($this->targetData['planet_user_id'] ?? 0);
        }

        $this->fleetData['fleet_start_galaxy'] = $this->planetInt('planet_galaxy');
        $this->fleetData['fleet_start_system'] = $this->planetInt('planet_system');
        $this->fleetData['fleet_start_planet'] = $this->planetInt('planet_planet');
        $this->fleetData['fleet_start_type'] = $this->planetInt('planet_type');
        $this->fleetData['fleet_end_galaxy'] = $galaxy;
        $this->fleetData['fleet_end_system'] = $system;
        $this->fleetData['fleet_end_planet'] = $planet;
        $this->fleetData['fleet_end_type'] = $type;
    }

    private function runValidations(): bool
    {
        return $this->validateAdmin() &&
            $this->validateOwnVacations() &&
            $this->validateTargetVacations() &&
            $this->validateAcs() &&
            $this->validateShips() &&
            $this->validateMission() &&
            $this->validateNoobProtection() &&
            $this->validateFleets() &&
            $this->validateResources() &&
            $this->validateTime();
    }

    private function validateAdmin(): bool
    {
        if ($this->ownPlanet || !$this->occupiedPlanet) {
            return true;
        }

        if (
            $this->settingsService->getInt('adm_attack') !== 0 &&
            $this->asInt($this->targetData['authlevel'] ?? 0) >= 1 &&
            $this->userInt('authlevel') === 0
        ) {
            $this->showMessage((string) __('game/fleet.fl_admins_cannot_be_attacked'));
        }

        return true;
    }

    private function validateOwnVacations(): bool
    {
        if ($this->userLibrary->isOnVacations($this->user)) {
            $this->showMessage((string) __('game/fleet.fl_vacation_mode_active'));
        }

        $this->fleetData['fleet_owner'] = $this->userInt('id');

        return true;
    }

    private function validateTargetVacations(): bool
    {
        if ($this->ownPlanet || !$this->occupiedPlanet) {
            return true;
        }

        if ($this->userLibrary->isOnVacations($this->targetData) && $this->cleanInput['mission'] !== Missions::RECYCLE) {
            $this->showMessage((string) __('game/fleet.fl_in_vacation_player'));
        }

        return true;
    }

    private function validateAcs(): bool
    {
        $target = $this->sessionTarget();
        $group = $this->asInt($target['group'] ?? 0);

        if ($this->cleanInput['mission'] !== Missions::ACS) {
            return true;
        }

        // bugfix: the target of the group came from the form; a fleet to a
        // planet next door fought at the group's far away target
        if ($group > 0 && $this->isTargetOfGroup($group, $target) && $this->invitedTo($group)) {
            $this->fleetData['fleet_group'] = $group;

            return true;
        }

        return false;
    }

    private function validateShips(): bool
    {
        $fleet = $this->sessionShips();

        if ($fleet === []) {
            return false;
        }

        $planetShips = $this->loadPlanetShips();
        $objects = $this->registry->names();
        $totalShips = 0;

        foreach ($fleet as $shipId => $amount) {
            $column = $objects[$shipId] ?? '';

            if ($column === '' || !isset($planetShips[$column]) || $amount > $this->asInt($planetShips[$column])) {
                return false;
            }

            $totalShips += $amount;
            $this->fleetStorage += $this->fleetsService->getMaxStorage(
                ($this->registry->findShip($shipId)?->getCapacity() ?? 0),
                $this->research->getCurrentResearch()->research_hyperspace_technology,
                $shipId,
                app(PlayerClassService::class)->currentBonuses()
            ) * $amount;
            $this->fleetShips[$column] = $amount;
        }

        $this->fleetData['fleet_amount'] = $totalShips;
        $this->fleetData['fleet_array'] = FleetShips::encode($fleet);

        return true;
    }

    private function validateMission(): bool
    {
        $fleet = $this->sessionShips();
        $mission = $this->cleanInput['mission'];

        if ($mission === 0) {
            $this->redirectTo('game.php?page=fleet1');
        }

        if (!$this->isMissionShipValid($mission, $fleet)) {
            return false;
        }

        $this->applyMissionMessages($mission, $fleet);

        if ($mission === Missions::EXPEDITION) {
            $this->validateExpedition();
        } elseif ($mission === Missions::RECYCLE && $this->inDeepSpace()) {
            // the debris in deep space belongs to nobody
        } elseif ($mission !== Missions::COLONIZE && !$this->occupiedPlanet) {
            return false;
        }

        $this->fleetData['fleet_mission'] = $mission;
        $this->applyLootPriority($mission);

        return true;
    }

    /**
     * The admiral sets the plunder priority of an attack.
     */
    private function applyLootPriority(int $mission): void
    {
        if (
            in_array($mission, [Missions::ATTACK, Missions::ACS], true) &&
            CombatMission::isLootPriority($this->lootPriority) &&
            $this->officerService->bonuses($this->premium->getCurrentPremium()->toArray(), time())->admiral
        ) {
            $this->fleetData['fleet_loot_priority'] = $this->lootPriority;
        }
    }

    /**
     * Missions that are outright impossible for the ship mix / ownership.
     *
     * @param  array<int, int>  $fleet
     */
    private function isMissionShipValid(int $mission, array $fleet): bool
    {
        return match ($mission) {
            Missions::ATTACK, Missions::ACS => !$this->ownPlanet,
            Missions::SPY => array_keys(array_filter($fleet)) === [Ships::SHIP_ESPIONAGE_PROBE] && !$this->ownPlanet,
            Missions::COLONIZE => isset($fleet[Ships::SHIP_COLONY_SHIP]),
            Missions::EXPEDITION => $this->asInt($this->sessionTarget()['planet'] ?? 0) === MAX_PLANET_IN_SYSTEM + 1 && !$this->inDeepSpace(),
            Missions::RECYCLE => $this->inDeepSpace()
                ? isset($fleet[Ships::SHIP_PATHFINDER]) && $this->deepSpaceDebris() > 0
                : !$this->isEmptyDebris(),
            Missions::DESTROY => !$this->ownPlanet &&
                $this->occupiedPlanet &&
                $this->asInt($this->sessionTarget()['type'] ?? 0) === PlanetTypes::MOON &&
                isset($fleet[Ships::SHIP_DEATHSTAR]),
            default => true,
        };
    }

    /**
     * Missions whose failure shows a message page instead of a silent bounce.
     *
     * @param  array<int, int>  $fleet
     */
    private function applyMissionMessages(int $mission, array $fleet): void
    {
        if ($mission === Missions::DEPLOY && !$this->ownPlanet) {
            $this->showMessage($this->formatService->colorRed((string) __('game/fleet.fl_deploy_only_your_planets')));
        }

        if ($mission === Missions::STAY && !$this->isStayAllowed()) {
            $this->showMessage($this->formatService->colorRed((string) __('game/fleet.fl_stay_not_on_enemy')));
        }

        if ($mission === Missions::COLONIZE && isset($fleet[Ships::SHIP_COLONY_SHIP]) && $this->occupiedPlanet) {
            $this->showMessage($this->formatService->colorRed((string) __('game/fleet.fl_planet_populed')));
        }
    }

    /**
     * Bugfix: two players without an alliance counted as allies, so anyone
     * could hold at anyone's planet by posting the mission (the third step
     * does not offer it).
     */
    private function isStayAllowed(): bool
    {
        if ($this->userInt('ally_id') !== 0 && $this->asInt($this->targetData['ally_id'] ?? 0) === $this->userInt('ally_id')) {
            return true;
        }

        $targetUserId = $this->asInt($this->targetData['planet_user_id'] ?? 0);
        $buddyRow = DB::selectOne(
            $this->prepareSql(
                'SELECT COUNT(*) AS buddies FROM `' . BUDDY . '`
                WHERE ((`buddy_sender` = ? AND `buddy_receiver` = ?) OR (`buddy_sender` = ? AND `buddy_receiver` = ?))
                    AND `buddy_status` = 1;'
            ),
            [$this->planetInt('planet_user_id'), $targetUserId, $targetUserId, $this->planetInt('planet_user_id')]
        );

        return (is_object($buddyRow) ? $this->asInt(get_object_vars($buddyRow)['buddies'] ?? 0) : 0) >= 1;
    }

    /**
     * Debris in deep space (position 16), which only pathfinders reach.
     */
    private function inDeepSpace(): bool
    {
        return $this->asInt($this->sessionTarget()['planet'] ?? 0) === MAX_PLANET_IN_SYSTEM + 1 &&
            $this->asInt($this->sessionTarget()['type'] ?? 0) === PlanetTypes::DEBRIS;
    }

    private function deepSpaceDebris(): float
    {
        $debris = app(DeepSpaceDebrisService::class)->get(
            $this->asInt($this->sessionTarget()['galaxy'] ?? 0),
            $this->asInt($this->sessionTarget()['system'] ?? 0)
        );

        return $debris['metal'] + $debris['crystal'];
    }

    private function isEmptyDebris(): bool
    {
        if ($this->targetData === []) {
            return true;
        }

        return $this->asInt($this->targetData['planet_debris_metal'] ?? 0) === 0 &&
            $this->asInt($this->targetData['planet_debris_crystal'] ?? 0) === 0 &&
            time() > ($this->asInt($this->targetData['planet_invisible_start_time'] ?? 0) + DEBRIS_LIFE_TIME);
    }

    private function validateExpedition(): void
    {
        $maxExpeditions = $this->maxExpeditions();

        if ($maxExpeditions <= 0) {
            $this->showMessage($this->formatService->colorRed((string) __('game/fleet.fl_expedition_tech_required')));
        }

        if ($maxExpeditions <= $this->fleets->getExpeditionsCount()) {
            $this->showMessage($this->formatService->colorRed((string) __('game/fleet.fl_expedition_fleets_limit')));
        }
    }

    private function validateNoobProtection(): bool
    {
        if ($this->ownPlanet || !$this->occupiedPlanet || $this->userLibrary->isInactive($this->targetData)) {
            return true;
        }

        $noob = new NoobsProtectionLib();
        $points = $noob->returnPoints($this->userInt('id'), $this->asInt($this->targetData['id'] ?? 0));
        $userPoints = $this->asInt($points['user_points'] ?? 0);
        $targetPoints = $this->asInt($points['target_points'] ?? 0);
        $mission = $this->cleanInput['mission'];

        $disallowWeak = [Missions::ATTACK, Missions::ACS, Missions::SPY, Missions::DESTROY];
        $disallowStrong = [Missions::ATTACK, Missions::ACS, Missions::STAY, Missions::SPY, Missions::DESTROY];

        if ($noob->isWeak($userPoints, $targetPoints) && in_array($mission, $disallowWeak, true)) {
            $this->showMessage($this->formatService->customColor((string) __('game/fleet.fl_week_player'), 'lime'));
        }

        if ($noob->isStrong($userPoints, $targetPoints) && in_array($mission, $disallowStrong, true)) {
            $this->showMessage($this->formatService->colorRed((string) __('game/fleet.fl_strong_player')));
        }

        return true;
    }

    private function validateFleets(): bool
    {
        if ($this->maxFleets() <= $this->fleets->getFleetsCount()) {
            $this->showMessage((string) __('game/fleet.fl_no_slots'));
        }

        return true;
    }

    private function maxFleets(): int
    {
        return $this->fleetsService->getMaxFleets(
            $this->research->getCurrentResearch()->research_computer_technology,
            $this->officerService->bonuses($this->premium->getCurrentPremium()->toArray(), time()),
            app(PlayerClassService::class)->currentBonuses()
        );
    }

    private function maxExpeditions(): int
    {
        return $this->fleetsService->getMaxExpeditions(
            $this->research->getCurrentResearch()->research_astrophysics,
            app(PlayerClassService::class)->currentBonuses(),
            $this->officerService->bonuses($this->premium->getCurrentPremium()->toArray(), time())
        );
    }

    private function validateResources(): bool
    {
        $metal = max(0, $this->cleanInput['resource1']);
        $crystal = max(0, $this->cleanInput['resource2']);
        $deuterium = max(0, $this->cleanInput['resource3']);

        if ($metal + $crystal + $deuterium < 1 && $this->cleanInput['mission'] === Missions::TRANSPORT) {
            $this->showMessage($this->formatService->customColor((string) __('game/fleet.fl_empty_transport'), 'lime'));
        }

        $consumption = $this->sessionFloat('consumption');
        $storageNeeded = $metal + $crystal + $deuterium;

        $stockMetal = (float) $this->planetInt('planet_metal');
        $stockCrystal = (float) $this->planetInt('planet_crystal');
        $stockDeuterium = (float) $this->planetInt('planet_deuterium') - $consumption;

        if (!($stockMetal >= $metal && $stockCrystal >= $crystal && $stockDeuterium >= $deuterium)) {
            $this->showMessage($this->formatService->colorRed(
                (string) __('game/fleet.fl_no_enought_deuterium') . $this->formatService->prettyNumber((int) $consumption)
            ));
        }

        if ($storageNeeded > $this->fleetStorage) {
            $this->showMessage($this->formatService->colorRed(
                (string) __('game/fleet.fl_no_enought_cargo_capacity') . $this->formatService->prettyNumber($storageNeeded - $this->fleetStorage)
            ));
        }

        $this->fleetData['fleet_resource_metal'] = $metal;
        $this->fleetData['fleet_resource_crystal'] = $crystal;
        $this->fleetData['fleet_resource_deuterium'] = $deuterium;
        $this->fleetData['fleet_fuel'] = (int) $consumption;

        return true;
    }

    private function validateTime(): bool
    {
        $duration = (int) floor($this->fleetsService->missionDuration(
            $this->sessionFloat('speed'),
            $this->sessionFloat('fleet_speed') * $this->classSpeedFactor(),
            $this->sessionInt('distance'),
            Functions::fleetSpeedFactor()
        ));

        $baseTime = time();
        $startTime = $duration + $baseTime;
        $stayDuration = 0;
        $stayTime = 0;

        if ($this->cleanInput['mission'] === Missions::EXPEDITION) {
            // at least an hour out there, also when the form names none
            $stayDuration = max(1, $this->cleanInput['expeditiontime']) * 3600;
            $stayTime = $startTime + $stayDuration;
        }

        if ($this->cleanInput['mission'] === Missions::STAY) {
            $stayDuration = $this->cleanInput['holdingtime'] * 3600;
            $stayTime = $startTime + $stayDuration;
        }

        $this->fleetData['fleet_start_time'] = $startTime;
        $this->fleetData['fleet_end_time'] = $stayDuration + (2 * $duration) + $baseTime;
        $this->fleetData['fleet_end_stay'] = $stayTime;

        return true;
    }

    /**
     * Alliance classes: researchers fly expeditions 10 % faster, warriors
     * fly 10 % faster to the planets of their alliance's members.
     */
    private function classSpeedFactor(): float
    {
        $bonuses = PlayerClassService::bonusesFromRow($this->user);

        if ($this->cleanInput['mission'] === Missions::EXPEDITION) {
            return $bonuses->expeditionSpeedFactor();
        }

        $allyId = $this->userInt('ally_id');

        if ($allyId !== 0 && !$this->ownPlanet && $this->asInt($this->targetData['ally_id'] ?? 0) === $allyId) {
            return $bonuses->allySpeedFactor();
        }

        return 1.0;
    }

    /**
     * Align this fleet with the other fleets already flying in the ACS group:
     * the later ones wait. One at a time: two guests at the same moment both
     * added their delay to the way home of the others.
     *
     * Only a fleet accepted into the group: a transport with the group's
     * number in its form put off the attack of strangers.
     */
    private function syncAcsGroupTimes(int $group): void
    {
        DB::table('acs')->where('acs_id', $group)->lockForUpdate()->value('acs_id');

        $startTime = $this->asInt($this->fleetData['fleet_start_time']);
        $groupStart = $this->asInt(DB::table('fleets')->where('fleet_group', $group)->max('fleet_start_time'));

        if ($groupStart >= $startTime) {
            $this->fleetData['fleet_start_time'] = $groupStart;
            $this->fleetData['fleet_end_time'] = $this->asInt($this->fleetData['fleet_end_time']) + $groupStart - $startTime;

            return;
        }

        $wait = $startTime - $groupStart;

        // as in the original: else one guest puts the attack off for days
        if ($groupStart > 0 && $wait > self::MAX_GROUP_DELAY * ($groupStart - time())) {
            $this->showMessage((string) __('game/fleet.fl_acs_too_slow'));
        }

        DB::update(
            $this->prepareSql(
                'UPDATE `' . FLEETS . '` SET `fleet_start_time` = ?, `fleet_end_time` = `fleet_end_time` + ?
                WHERE `fleet_group` = ? AND `fleet_mess` = 0;'
            ),
            [$startTime, $wait, $group]
        );
    }

    private function sendFleet(): void
    {
        DB::transaction(function (): void {
            app(FleetSlots::class)->claim(
                $this->userInt('id'),
                $this->maxFleets(),
                $this->asInt($this->fleetData['fleet_mission']) === Missions::EXPEDITION ? $this->maxExpeditions() : null
            );

            $group = $this->asInt($this->fleetData['fleet_group']);

            if ($group !== 0) {
                $this->syncAcsGroupTimes($group);
            }

            $assignments = array_map(fn (string $column): string => '`' . $column . '` = ?', array_keys($this->fleetData));

            DB::insert(
                $this->prepareSql(
                    'INSERT INTO `' . FLEETS . '` SET ' . implode(', ', $assignments) . ", `fleet_creation` = '" . time() . "';"
                ),
                array_values($this->fleetData)
            );

            // taken only if all of it is still there: two requests at once
            // must not send the same ships and cargo twice
            app(PlanetStock::class)->take($this->planetInt('planet_id'), $this->fleetShips, [
                'metal' => $this->asInt($this->fleetData['fleet_resource_metal']),
                'crystal' => $this->asInt($this->fleetData['fleet_resource_crystal']),
                'deuterium' => $this->asInt($this->fleetData['fleet_resource_deuterium']) + $this->asInt($this->fleetData['fleet_fuel']),
            ]);

            // the system espionage skips targets spied on recently
            if ($this->asInt($this->fleetData['fleet_mission']) === Missions::SPY) {
                app(SystemEspionageService::class)->recordAt(
                    $this->userInt('id'),
                    $this->asInt($this->fleetData['fleet_end_galaxy']),
                    $this->asInt($this->fleetData['fleet_end_system']),
                    $this->asInt($this->fleetData['fleet_end_planet']),
                    $this->asInt($this->fleetData['fleet_end_type']),
                    time()
                );
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function loadPlanetShips(): array
    {
        $planetId = $this->planetInt('planet_id');

        $row = $planetId > 0 ? DB::selectOne(
            $this->prepareSql(
                'SELECT
                    s.`ship_small_cargo_ship`, s.`ship_big_cargo_ship`, s.`ship_light_fighter`,
                    s.`ship_heavy_fighter`, s.`ship_cruiser`, s.`ship_battleship`, s.`ship_colony_ship`,
                    s.`ship_recycler`, s.`ship_espionage_probe`, s.`ship_bomber`, s.`ship_solar_satellite`,
                    s.`ship_destroyer`, s.`ship_deathstar`, s.`ship_battlecruiser`,
                    s.`ship_crawler`, s.`ship_reaper`, s.`ship_pathfinder`
                FROM `' . SHIPS . '` AS s
                WHERE s.`ship_planet_id` = ?;'
            ),
            [$planetId]
        ) : null;

        return is_object($row) ? get_object_vars($row) : [];
    }

    /**
     * Bugfix: the group came from the form, so a fleet could join any ACS
     * group whose number and target it knew, without an invitation.
     */
    private function invitedTo(int $group): bool
    {
        return DB::table('acs_members')->where('acs_group_id', $group)->where('acs_user_id', $this->userInt('id'))->exists();
    }

    /**
     * @param array<string, mixed> $target
     */
    private function isTargetOfGroup(int $group, array $target): bool
    {
        return DB::table('acs')
            ->where('acs_id', $group)
            ->where('acs_galaxy', $this->asInt($target['galaxy'] ?? 0))
            ->where('acs_system', $this->asInt($target['system'] ?? 0))
            ->where('acs_planet', $this->asInt($target['planet'] ?? 0))
            ->where('acs_planet_type', $this->asInt($target['type'] ?? 0))
            ->exists();
    }

    /**
     * @return array<int, int>
     */
    private function sessionShips(): array
    {
        $data = $this->sessionFleetData();

        if (!isset($data['fleetarray']) || !is_string($data['fleetarray'])) {
            $this->redirectTo('game.php?page=fleet1');
        }

        $decoded = unserialize(base64_decode(str_rot13($data['fleetarray'])), ['allowed_classes' => false]);

        if (!is_array($decoded)) {
            return [];
        }

        $ships = [];

        foreach ($decoded as $shipId => $amount) {
            if (is_numeric($shipId)) {
                $ships[(int) $shipId] = $this->asInt($amount);
            }
        }

        return $ships;
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionFleetData(): array
    {
        $data = session('fleet_data');

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionTarget(): array
    {
        $data = $this->sessionFleetData();

        return isset($data['target']) && is_array($data['target']) ? $data['target'] : [];
    }

    private function sessionInt(string $key): int
    {
        return $this->asInt($this->sessionFleetData()[$key] ?? 0);
    }

    private function sessionFloat(string $key): float
    {
        $value = $this->sessionFleetData()[$key] ?? 0;

        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function showMessage(string $message): void
    {
        Functions::message($message, self::REDIRECT_TARGET, 3);
    }

    private function redirectTo(string $route): never
    {
        throw new HttpResponseException(redirect($route));
    }

    private function rangeInt(Request $request, string $key, int $min, int $max): int
    {
        if (!$request->has($key) || !is_numeric($request->post($key))) {
            return 0;
        }

        $value = $request->integer($key);

        return $value >= $min && $value <= $max ? $value : 0;
    }

    private function planetInt(string $key): int
    {
        $value = $this->planet[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function userInt(string $key): int
    {
        $value = $this->user[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
