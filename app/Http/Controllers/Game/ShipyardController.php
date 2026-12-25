<?php

declare(strict_types=1);

namespace App\Http\Controllers\Game;

use App\Enums\Module;
use App\Core\Enumerators\PlanetTypesEnumerator;
use App\Services\Game\PlayerClassService;
use App\Services\FormatService;
use App\Services\Game\Formulas\DevelopmentsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;
use App\Core\Concerns\PreparesSql;
use App\Core\Enumerators\BuildingsEnumerator as Buildings;
use App\Core\Enumerators\DefensesEnumerator as Defenses;
use App\Core\Enumerators\ShipsEnumerator as Ships;
use App\Core\GameObjects\GameObjectRegistry;
use App\Services\Game\Formulas\FormulasService;
use App\Libraries\Functions;
use App\Libraries\Users;

/**
 * Shipyard: build ships (and, via the Defenses subclass, defences/missiles).
 *
 * @SuppressWarnings("PHPMD.StaticAccess")
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyMethods")
 */
class ShipyardController extends BaseController
{
    use PreparesSql;

    protected string $page = 'shipyard';

    protected string $langFile = 'ships';

    /** @var array<int, int> */
    protected array $allowedStructures = [
        Ships::SHIP_SMALL_CARGO_SHIP,
        Ships::SHIP_BIG_CARGO_SHIP,
        Ships::SHIP_LIGHT_FIGHTER,
        Ships::SHIP_HEAVY_FIGHTER,
        Ships::SHIP_CRUISER,
        Ships::SHIP_BATTLESHIP,
        Ships::SHIP_COLONY_SHIP,
        Ships::SHIP_RECYCLER,
        Ships::SHIP_ESPIONAGE_PROBE,
        Ships::SHIP_BOMBER,
        Ships::SHIP_SOLAR_SATELLITE,
        Ships::SHIP_DESTROYER,
        Ships::SHIP_DEATHSTAR,
        Ships::SHIP_BATTLECRUISER,
        Ships::SHIP_CRAWLER,
        Ships::SHIP_REAPER,
        Ships::SHIP_PATHFINDER,
    ];

    /** @var array<int, int> */
    protected array $missiles = [];

    /** @var array<string, mixed> */
    private array $user = [];

    /** @var array<string, mixed> */
    private array $planet = [];

    /** @var array<string, float> */
    private array $resourcesConsumed = ['metal' => 0, 'crystal' => 0, 'deuterium' => 0];

    private bool $buildingInProgress = false;

    private GameObjectRegistry $registry;

    private Users $userLibrary;

    public function __construct(
        private FormatService $formatService,
        private DevelopmentsService $developmentsService,
        private FormulasService $formulasService,
    ) {
    }

    public function __invoke(Request $request): View | RedirectResponse
    {
        Functions::moduleMessage(Functions::isModuleAccesible(Module::Shipyard));

        $this->user = Users::getInstance()->getUserData();
        $this->planet = Users::getInstance()->getPlanetData();
        $this->registry = app(GameObjectRegistry::class);
        $this->userLibrary = new Users();

        $this->setUpShipyard();

        $redirect = $this->runAction($request);

        if ($redirect !== null) {
            return $redirect;
        }

        return view('shipyard.view', [
            'message' => $this->buildingInProgress ? $this->formatService->colorRed((string) __('game/shipyard.sy_building_shipyard')) : '',
            'list_of_items' => $this->buildListOfItems(),
            'build_button' => $this->getBuildItemsButton(),
            'building_list' => $this->buildItemsQueue(),
        ]);
    }

    private function setUpShipyard(): void
    {
        if ($this->planetInt($this->objectName(21)) === 0) {
            Functions::message((string) __('game/shipyard.sy_shipyard_required'));
        }

        $this->setAllowedStructures();
        $this->detectFacilityInProgress();
    }

    private function runAction(Request $request): ?RedirectResponse
    {
        $items = $request->input('fmenge');

        // building ships and defenses only by POST
        if (!$request->isMethod('post') || !is_array($items)) {
            return null;
        }

        // the page hides the button; nobody attacks on vacation, so nothing
        // is built, and not while the shipyard itself is
        if ($this->buildingInProgress || $this->userLibrary->isOnVacations($this->user)) {
            return redirect('game.php?page=' . $this->page);
        }

        DB::transaction(fn () => $this->order($items));

        return redirect('game.php?page=' . $this->page);
    }

    /**
     * One order at a time per planet, from the stock and the queue as they
     * are then: two at once, or one item under two spellings of its number
     * ("407" and "0407"), brought a second shield dome or more missiles
     * than the silo holds.
     *
     * @param  array<mixed>  $items
     */
    private function order(array $items): void
    {
        $now = DB::table('planets')
            ->join('defenses', 'defense_planet_id', '=', 'planet_id')
            ->where('planet_id', $this->planetInt('planet_id'))
            ->lockForUpdate()
            ->first(['planet_metal', 'planet_crystal', 'planet_deuterium', 'planet_b_hangar_id', 'defenses.*']);
        $this->planet = (array) $now + $this->planet;
        $this->resourcesConsumed = [
            'metal' => (float) $this->planetInt('planet_metal'),
            'crystal' => (float) $this->planetInt('planet_crystal'),
            'deuterium' => (float) $this->planetInt('planet_deuterium'),
        ];

        $queue = '';
        $total = 0;

        foreach ($items as $item => $amount) {
            $itemId = $this->asInt($item);
            $requested = $this->asInt($amount);

            if ((string) $item !== (string) $itemId || !in_array($itemId, $this->allowedStructures, true) || $requested <= 0 || $this->isShieldDomeAvailable($itemId)) {
                continue;
            }

            $buildable = $this->getMaxBuildableItems($itemId, $requested);

            if ($buildable <= 0) {
                continue;
            }

            $needed = $this->getItemNeededResourcesByAmount($itemId, $buildable);
            $this->resourcesConsumed['metal'] -= $needed['metal'];
            $this->resourcesConsumed['crystal'] -= $needed['crystal'];
            $this->resourcesConsumed['deuterium'] -= $needed['deuterium'];
            $queue .= $itemId . ',' . $buildable . ';';
            $total += $buildable;
        }

        if ($total > 0) {
            $cost = [
                'metal' => (float) $this->planetInt('planet_metal') - $this->resourcesConsumed['metal'],
                'crystal' => (float) $this->planetInt('planet_crystal') - $this->resourcesConsumed['crystal'],
                'deuterium' => (float) $this->planetInt('planet_deuterium') - $this->resourcesConsumed['deuterium'],
            ];

            // paid from what is there now, never written back from what was
            // read: that undid a fleet's cargo sent meanwhile
            DB::update(
                $this->prepareSql(
                    'UPDATE `' . PLANETS . '` AS p SET
                        p.`planet_b_hangar_id` = CONCAT(p.`planet_b_hangar_id`, ?),
                        p.`planet_metal` = p.`planet_metal` - ?, p.`planet_crystal` = p.`planet_crystal` - ?, p.`planet_deuterium` = p.`planet_deuterium` - ?
                    WHERE p.`planet_id` = ? AND p.`planet_metal` >= ? AND p.`planet_crystal` >= ? AND p.`planet_deuterium` >= ?;'
                ),
                [$queue, $cost['metal'], $cost['crystal'], $cost['deuterium'], $this->planetInt('planet_id'), $cost['metal'], $cost['crystal'], $cost['deuterium']]
            );
        }
    }

    /**
     * The price of one unit, each resource in green, or in red with the
     * amount missing as its title.
     */
    private function priceText(int $itemId): string
    {
        $titles = [
            'metal' => __('game/global.metal'),
            'crystal' => __('game/global.crystal'),
            'deuterium' => __('game/global.deuterium'),
            'energy_max' => __('game/global.energy'),
        ];
        $text = (string) __('game/buildings.require');

        foreach ($this->developmentsService->developmentPrice($itemId, 0, false) as $resource => $cost) {
            if ($cost <= 0 || !isset($titles[$resource])) {
                continue;
            }

            $available = (float) $this->planetInt('planet_' . $resource);
            $text .= $titles[$resource] . ': ';
            $text .= $cost > $available
                ? '<b style="color:red;"> <t title="-' . $this->formatService->prettyNumber($cost - $available) . '"><span class="noresources">'
                    . $this->formatService->prettyNumber($cost) . '</span></t></b> '
                : '<b style="color:lime;">' . $this->formatService->prettyNumber($cost) . '</b> ';
        }

        return $text;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildListOfItems(): array
    {
        return array_map(fn (int $itemId): array => [
            'element' => $itemId,
            'element_name' => __('game/' . $this->langFile . '.' . $this->objectName($itemId)),
            'element_description' => $this->getItemDescription($itemId),
            'element_price' => $this->priceText($itemId),
            'building_time' => '<br>' . __('game/shipyard.sy_time') . $this->formatService->prettyTime($this->getItemTime($itemId)),
            'element_nbre' => $this->getItemAmountWithFormat($itemId),
            'add_element' => $this->getItemInsertBlock($itemId),
        ], array_values($this->allowedStructures));
    }

    private function getItemDescription(int $itemId): string
    {
        $description = $this->descriptionText($this->objectName($itemId));

        if ($itemId === Defenses::DEFENSE_INTERPLANETARY_MISSILE) {
            return strtr($description, ['%s' => (string) $this->formulasService->missileRange($this->userInt('research_impulse_drive'))]);
        }

        return $description;
    }

    private function getItemTime(int $itemId): int
    {
        return $this->developmentsService->developmentTime(
            $itemId,
            0,
            $this->planetInt($this->objectName(Buildings::BUILDING_HANGAR)),
            $this->planetInt($this->objectName(Buildings::BUILDING_NANO_FACTORY)),
            0,
            false
        );
    }

    private function getItemAmountWithFormat(int $itemId): string
    {
        $amount = $this->getItemAmount($itemId);

        return $amount === 0
            ? ''
            : ' (' . __('game/shipyard.sy_available') . $this->formatService->prettyNumber($amount) . ')';
    }

    private function getItemInsertBlock(int $itemId): string
    {
        if ($this->buildingInProgress || $this->userLibrary->isOnVacations($this->user)) {
            return '';
        }

        if ($this->isShieldDomeAvailable($itemId)) {
            return $this->formatService->colorRed((string) __('game/shipyard.sy_protection_shield_only_one'));
        }

        return view('shipyard.shipyard_build_box', ['item_id' => $itemId, 'tab_index' => $itemId])->render();
    }

    private function getItemAmount(int $itemId): int
    {
        return $this->planetInt($this->objectMapName($itemId));
    }

    private function getBuildItemsButton(): string
    {
        if ($this->buildingInProgress || $this->userLibrary->isOnVacations($this->user)) {
            return '';
        }

        return view('shipyard.shipyard_build_button')->render();
    }

    private function buildItemsQueue(): string
    {
        $queue = explode(';', $this->planetStr('planet_b_hangar_id'));

        if ($queue[0] === '') {
            return '';
        }

        $queueTime = 0;
        $times = '';
        $names = '';
        $amounts = '';

        foreach ($queue as $entry) {
            if ($entry === '') {
                continue;
            }

            [$rawId, $rawAmount] = array_pad(explode(',', $entry), 2, '0');
            $id = (int) $rawId;
            $amount = (int) $rawAmount;
            $itemTime = $this->getItemTime($id);
            $type = str_contains($this->objectName($id), 'ship') ? 'ships' : 'defenses';

            $times .= $itemTime . ',';
            $names .= '\'' . html_entity_decode((string) __('game/' . $type . '.' . $this->objectName($id)), ENT_COMPAT, 'utf-8') . '\',';
            $amounts .= $amount . ',';
            $queueTime += $itemTime * $amount;
        }

        return view('shipyard.shipyard_script', [
            'a' => $amounts,
            'b' => $names,
            'c' => $times,
            'b_hangar_id_plus' => $this->planetInt('planet_b_hangar'),
            'current_page' => $this->page,
            'pretty_time_b_hangar' => $this->formatService->prettyTime((float) ($queueTime - $this->planetInt('planet_b_hangar'))),
        ])->render();
    }

    private function setAllowedStructures(): void
    {
        $levels = [];

        foreach ($this->objectMap() as $id => $column) {
            $levels[$id] = $this->planetInt($column) !== 0 ? $this->planetInt($column) : $this->userInt($column);
        }

        // crawlers, reapers and pathfinders belong to a player class; crawlers
        // work on planets only
        $class = app(PlayerClassService::class)->current();
        $onMoon = $this->planetInt('planet_type') === PlanetTypesEnumerator::MOON;

        $this->allowedStructures = array_filter(
            $this->allowedStructures,
            fn (int $value): bool => $this->developmentsService->isDevelopmentAllowed($value, $levels) &&
                $class->canBuild($value) &&
                !($onMoon && $value === Ships::SHIP_CRAWLER)
        );
    }

    private function detectFacilityInProgress(): void
    {
        // the order under way; the old column was never filled any more, so
        // the shipyard went on building while it was itself rebuilt
        $running = DB::table('building_queues')->where('planet_id', $this->planetInt('planet_id'))->where('position', 1)->value('building_id');

        $this->buildingInProgress = in_array($this->asInt($running), [
            Buildings::BUILDING_ROBOT_FACTORY,
            Buildings::BUILDING_NANO_FACTORY,
            Buildings::BUILDING_HANGAR,
        ], true);
    }

    private function getMaxBuildableItems(int $itemId, int $requested): int
    {
        if (in_array($itemId, [Defenses::DEFENSE_SMALL_SHIELD_DOME, Defenses::DEFENSE_LARGE_SHIELD_DOME], true)) {
            $requested = min($requested, $this->getShieldDomeItemLimit($itemId));
        }

        if ($this->isMissile($itemId)) {
            $requested = min($requested, $this->getMissilesItemLimit($itemId));
        }

        $requested = min($requested, $this->getMaxBuildableItemsByResource($itemId), MAX_FLEET_OR_DEFS_PER_ROW);

        if ($this->isMissile($itemId)) {
            $this->missiles[$itemId] = ($this->missiles[$itemId] ?? 0) + $requested;
        }

        return $requested;
    }

    private function getMaxBuildableItemsByResource(int $itemId): int
    {
        $buildable = [];

        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $price = $this->price($itemId, $resource);

            if ($price !== 0) {
                $buildable[] = (int) floor($this->resourcesConsumed[$resource] / $price);
            }
        }

        return $buildable === [] ? 0 : max(min($buildable), 0);
    }

    private function getShieldDomeItemLimit(int $itemId): int
    {
        return $this->isShieldDomeAvailable($itemId) ? 0 : 1;
    }

    private function getMissilesItemLimit(int $itemId): int
    {
        $this->calculateMissilesAmount();

        $siloSize = $this->planetInt($this->objectName(44)) * 10;
        $takenSpace = $this->missiles[Defenses::DEFENSE_ANTI_BALLISTIC_MISSILE]
            + ($this->missiles[Defenses::DEFENSE_INTERPLANETARY_MISSILE] * 2);
        $available = $siloSize - $takenSpace;

        if ($itemId === Defenses::DEFENSE_INTERPLANETARY_MISSILE) {
            return (int) floor($available / 2);
        }

        return $available;
    }

    /**
     * @return array<string, float>
     */
    private function getItemNeededResourcesByAmount(int $itemId, int $amount): array
    {
        return [
            'metal' => (float) ($this->price($itemId, 'metal') * $amount),
            'crystal' => (float) ($this->price($itemId, 'crystal') * $amount),
            'deuterium' => (float) ($this->price($itemId, 'deuterium') * $amount),
        ];
    }

    private function isShieldDomeAvailable(int $itemId): bool
    {
        if (!in_array($itemId, [Defenses::DEFENSE_SMALL_SHIELD_DOME, Defenses::DEFENSE_LARGE_SHIELD_DOME], true)) {
            return false;
        }

        return $this->planetInt($this->objectName($itemId)) >= 1 ||
            str_contains($this->planetStr('planet_b_hangar_id'), $itemId . ',');
    }

    private function calculateMissilesAmount(): void
    {
        // once per request: counted again for the second type of missile, the
        // silo was full with what it holds already
        if ($this->missiles !== []) {
            return;
        }

        $queue = $this->processQueueToArray();

        foreach ([Defenses::DEFENSE_ANTI_BALLISTIC_MISSILE, Defenses::DEFENSE_INTERPLANETARY_MISSILE] as $missile) {
            $this->missiles[$missile] = $this->planetInt($this->objectName($missile)) + ($queue[$missile] ?? 0);
        }
    }

    /**
     * @return array<int, int>
     */
    private function processQueueToArray(): array
    {
        $result = [];

        foreach (explode(';', $this->planetStr('planet_b_hangar_id')) as $entry) {
            if ($entry === '') {
                continue;
            }

            [$rawId, $rawAmount] = array_pad(explode(',', $entry), 2, '0');
            $result[(int) $rawId] = ($result[(int) $rawId] ?? 0) + (int) $rawAmount;
        }

        return $result;
    }

    private function isMissile(int $itemId): bool
    {
        return in_array($itemId, [Defenses::DEFENSE_ANTI_BALLISTIC_MISSILE, Defenses::DEFENSE_INTERPLANETARY_MISSILE], true);
    }

    private function descriptionText(string $key): string
    {
        $descriptions = trans('game/shipyard.descriptions');

        if (is_array($descriptions) && isset($descriptions[$key]) && is_scalar($descriptions[$key])) {
            return (string) $descriptions[$key];
        }

        return '';
    }

    private function price(int $itemId, string $resource): int
    {
        if (!$this->registry->has($itemId)) {
            return 0;
        }

        return (int) ($this->registry->get($itemId)->getPrice()->toArray()[$resource] ?? 0);
    }

    private function objectName(int $itemId): string
    {
        return ($this->registry->names()[$itemId] ?? '');
    }

    private function objectMapName(int $itemId): string
    {
        return $this->asString($this->objectMap()[$itemId] ?? '');
    }

    /**
     * @return array<int, string>
     */
    private function objectMap(): array
    {
        return $this->registry->names();
    }

    private function planetInt(string $key): int
    {
        $value = $this->planet[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    private function planetStr(string $key): string
    {
        $value = $this->planet[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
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

    private function asString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
