<?php

namespace OGame\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use OGame\Factories\GameMissionFactory;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\AutonomousBot;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use Throwable;

/** NPC decisions, never a second mission or battle engine. Reports are limited to the NPC's inbox. */
class AutonomousBotFleetService
{
    /** Reports stay usable for an attack this long; afterwards the target is scouted again. */
    private const int REPORT_FRESH_SECONDS = 1800;

    /** A target that was too strong or too poor is not scouted again before this time has passed. */
    private const int REPORT_REJECTED_SECONDS = 10800;

    /** All NPCs together may raid and scout one human player this often within 24 hours. */
    private const int HUMAN_RAIDS_PER_DAY = 6;
    private const int HUMAN_SCOUTS_PER_DAY = 12;

    /** @var array<string, array{attack: int, shield: int, structural_integrity: int}> Fixed base values per unit. */
    private array $unitProperties = [];

    /**
     * Process arrived flights that involve an NPC, using the original mission engine.
     *
     * OGameX otherwise only does this in the GlobalGame middleware when a player
     * opens a page. An NPC never does, so its probes and fleets would stay in the
     * air forever and block every later raid.
     */
    public function settleArrivals(int|null $onlyBot = null): int
    {
        $npcIds = AutonomousBot::when($onlyBot !== null, fn ($query) => $query->whereKey($onlyBot))->pluck('user_id');
        $due = FleetMission::where('processed', 0)->where('time_arrival', '<=', (int)Date::now()->timestamp)
            ->where(fn ($query) => $query->whereIn('user_id', $npcIds)
                ->orWhereIn('planet_id_to', Planet::select('id')->whereIn('user_id', $npcIds)))
            ->orderBy('time_arrival')->get(['id', 'user_id', 'planet_id_to']);
        $targetOwners = Planet::whereIn('id', $due->pluck('planet_id_to')->filter())->pluck('user_id', 'id');
        $players = $due->map(fn (FleetMission $mission): int => (int)($npcIds->contains($mission->user_id)
            ? $mission->user_id
            : $targetOwners[$mission->planet_id_to]))->unique();
        foreach ($players as $userId) {
            try {
                resolve(PlayerServiceFactory::class)->make($userId, true)->updateFleetMissions();
            } catch (Throwable $error) {
                // One broken flight must not stop the remaining NPCs.
                Log::warning('Autonomous NPC arrivals not processed', ['user_id' => $userId, 'reason' => $error->getMessage()]);
            }
        }
        return $players->count();
    }

    public function protect(AutonomousBot $bot, PlayerService $player): bool
    {
        if (!$bot->auto_fleet_save) {
            return false;
        }
        $now = (int)Date::now()->timestamp;
        if ($bot->fleet_save_mission_id !== null) {
            // The same row lock is used by original mission processing. Never cancel a processed leg twice.
            $mission = FleetMission::whereKey($bot->fleet_save_mission_id)->where('user_id', $player->getId())->lockForUpdate()->first();
            if ($mission !== null && !$mission->processed) {
                $nextAttack = FleetMission::where('planet_id_to', $mission->planet_id_from)->where('user_id', '!=', $player->getId())
                    ->where('processed', 0)->whereNull('parent_id')->whereIn('mission_type', [1, 2, 9])
                    ->whereBetween('time_arrival', [$now, $now + 2 * $bot->interval_seconds + 120])->max('time_arrival');
                if ($nextAttack !== null) {
                    $bot->fleet_save_until = max((int)$bot->fleet_save_until, (int)$nextAttack + 120);
                }
            }
            if ($now >= (int)$bot->fleet_save_until) {
                if ($mission !== null && !$mission->processed && $mission->parent_id === null) {
                    $this->missions($player)->cancelMission($mission);
                    $mission->refresh();
                    if ($mission->canceled) {
                        $bot->last_action = 'fleet_return';
                    }
                }
                $bot->fleet_save_mission_id = null;
                $bot->fleet_save_until = null;
                return $bot->last_action === 'fleet_return';
            }
            return true;
        }
        $threat = FleetMission::whereIn('planet_id_to', $player->planets->allIds())->where('user_id', '!=', $player->getId())
            ->where('processed', 0)->whereNull('parent_id')->whereIn('mission_type', [1, 2, 9])
            ->whereBetween('time_arrival', [$now, $now + 2 * $bot->interval_seconds + 120])->orderBy('time_arrival')->first();
        if ($threat === null) {
            return false;
        }
        $planet = $player->planets->getById((int)$threat->planet_id_to);
        $planet->update();
        $units = new UnitCollection();
        foreach (ObjectService::getShipObjects() as $ship) {
            if (!in_array($ship->machine_name, ['solar_satellite', 'crawler'], true) && $planet->getObjectAmount($ship->machine_name) > 0) {
                $units->addUnit($ship, $planet->getObjectAmount($ship->machine_name));
            }
        }
        if ($units->getAmount() < 1) {
            return false;
        }
        $missions = $this->missions($player);
        foreach ($player->planets->all() as $destination) {
            if ($destination->getPlanetId() === $planet->getPlanetId()) {
                continue;
            }
            if (FleetMission::where('planet_id_to', $destination->getPlanetId())->where('user_id', '!=', $player->getId())->where('processed', 0)->whereNull('parent_id')->whereIn('mission_type', [1, 2, 9])->exists()) {
                continue;
            }
            $target = $destination->getPlanetCoordinates();
            $missionObject = GameMissionFactory::getMissionById(4, []);
            $duration = $missions->calculateFleetMissionDuration($planet, $target, $units, $missionObject, 1);
            if ($duration <= $threat->time_arrival - $now + 120) {
                continue;
            }
            if ($this->dispatch($bot, $player, $planet, $target, $destination->getPlanetType(), 4, $units, 'fleet_save', 1, 0, true)) {
                $bot->fleet_save_until = $threat->time_arrival + 120;
                return true;
            }
        }
        // A one-world NPC can use the original expedition mission if Astrophysics permits it.
        $source = $planet->getPlanetCoordinates();
        if ($player->getResearchLevel('astrophysics') > 0 && $this->dispatch($bot, $player, $planet, new Coordinate($source->galaxy, $source->system, 16), PlanetType::Planet, 15, $units, 'fleet_save', 1, 1, true)) {
            $bot->fleet_save_until = $threat->time_arrival + 120;
            return true;
        }
        $bot->last_action = 'save_blocked';
        return true;
    }

    public function raid(AutonomousBot $bot, PlayerService $player, PlanetService $planet): bool
    {
        if (!$bot->auto_raid || $this->missions($player)->getActiveFleetMissionsSentByCurrentPlayer()->whereIn('mission_type', [1, 6])->isNotEmpty()) {
            return false;
        }
        $now = (int)Date::now()->timestamp;
        $source = $planet->getPlanetCoordinates();
        $npcIds = AutonomousBot::where('user_id', '!=', $player->getId())->pluck('user_id');
        $targets = Planet::where('galaxy', $source->galaxy)->whereBetween('system', [max(1, $source->system - 20), min(499, $source->system + 20)])
            ->where('planet_type', 1)->where('destroyed', 0)->where('user_id', '!=', $player->getId());
        if (!$bot->raid_inactive_players && !$bot->raid_active_players) {
            $targets->whereIn('user_id', $npcIds);
        }
        $reports = $this->ownReports($player, $source->galaxy);
        $raids = FleetMission::where('user_id', $player->getId())->whereNull('parent_id')->whereIn('mission_type', [1, 2])
            ->where('canceled', 0)->where('time_departure', '>=', $now - 86400)->get(['planet_id_to', 'time_departure'])->groupBy('planet_id_to');
        // The game rebuilds its object catalog on every lookup, so everything
        // that does not depend on the target is calculated once.
        $escorts = $this->escorts($bot, $player, $planet);
        $probes = min(8, $planet->getObjectAmount('espionage_probe'));
        $candidates = $targets->orderByRaw('ABS(system - ?)', [$source->system])->orderBy('id')->limit(100)->get(['id', 'user_id', 'system', 'planet']);
        [$raidedIds, $scoutedIds] = $this->protectedHumans($player, $candidates->pluck('user_id')->unique()->diff($npcIds), $npcIds);
        $strongerIds = $this->publiclyTooStrong($bot, $player, $candidates->pluck('user_id')->unique());
        foreach ($candidates as $targetRow) {
            // Bound repeated raids by this NPC, including successful outbound
            // legs whose returning fleet has already landed.
            $recentRaids = $raids->get($targetRow->id, new Collection());
            if ($recentRaids->count() >= 6 || $recentRaids->max('time_departure') >= $now - 1800 || $raidedIds->contains($targetRow->user_id)) {
                continue;
            }
            $report = $reports->get($targetRow->system.':'.$targetRow->planet.':'.$targetRow->user_id);
            $age = $report === null ? null : $now - (int)$report->created_at?->timestamp;
            $complete = $report !== null && $this->isComplete($report);
            // Unknown forces are never treated as zero and no live enemy
            // inventories or technologies are inspected.
            $units = $complete ? $this->selectEscort($bot, $escorts, $report) : null;
            if ($complete && $age <= self::REPORT_FRESH_SECONDS) {
                if ($units !== null && $this->isRaidable($bot, $player, $targetRow->id, $npcIds)
                    && $this->loadCargoShips($bot, $player, $planet, $units, $this->expectedLoot($report))
                    && $this->dispatch($bot, $player, $planet, new Coordinate($source->galaxy, $targetRow->system, $targetRow->planet), PlanetType::Planet, 1, $units, 'raid')) {
                    return true;
                }
                continue;
            }
            // Incomplete reports may be refreshed, but not on every tick. A target
            // that was not worth attacking makes room for scouting the next ones.
            if ($age !== null && $age < ($complete && $units === null ? self::REPORT_REJECTED_SECONDS : 300)) {
                continue;
            }
            // Eight probes can reveal research at equal espionage levels. A large
            // fleet shoots all of them down, so hopeless targets are left alone.
            if ($probes < 1 || $strongerIds->contains($targetRow->user_id) || $scoutedIds->contains($targetRow->user_id)) {
                continue;
            }
            $scouts = new UnitCollection();
            $scouts->addUnit(ObjectService::getShipObjectByMachineName('espionage_probe'), $probes);
            if ($this->isRaidable($bot, $player, $targetRow->id, $npcIds)
                && $this->dispatch($bot, $player, $planet, new Coordinate($source->galaxy, $targetRow->system, $targetRow->planet), PlanetType::Planet, 6, $scouts, 'scout')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Players whose military points in the public highscore already rule out an attack.
     *
     * @param Collection<int, int> $userIds
     * @return Collection<int, int>
     */
    private function publiclyTooStrong(AutonomousBot $bot, PlayerService $player, Collection $userIds): Collection
    {
        $own = Highscore::where('player_id', $player->getId())->value('military');
        // New players are not listed yet. Nothing is known about them either way.
        return $own === null ? new Collection() : Highscore::whereIn('player_id', $userIds)
            ->where('military', '>', $own / AutonomousBotStrategy::settings($bot)['strength'])->pluck('player_id');
    }

    /**
     * Newest espionage report per target from this NPC's own inbox.
     *
     * @return Collection<string, EspionageReport>
     */
    private function ownReports(PlayerService $player, int $galaxy): Collection
    {
        return EspionageReport::where('planet_galaxy', $galaxy)->where('planet_type', 1)
            ->where('created_at', '>=', Date::now()->subSeconds(self::REPORT_REJECTED_SECONDS))
            ->whereIn('id', Message::select('espionage_report_id')->where('user_id', $player->getId())->where('key', 'espionage_report'))
            ->orderBy('id')->get()->toBase()
            ->keyBy(fn (EspionageReport $report): string => $report->planet_system.':'.$report->planet_position.':'.$report->planet_user_id);
    }

    /** Fleet and defense must be known; research as well once anything there can shoot. */
    private function isComplete(EspionageReport $report): bool
    {
        return is_array($report->ships) && is_array($report->defense) && (!$this->isArmed($report) || is_array($report->research));
    }

    private function isArmed(EspionageReport $report): bool
    {
        return array_sum($report->ships ?? []) > 0 || array_sum($report->defense ?? []) > 0;
    }

    /**
     * Human players that reached the daily limit of NPC raids or scouts.
     *
     * @param Collection<int, int> $humanIds
     * @param Collection<int, int> $npcIds
     * @return array{Collection<int, int>, Collection<int, int>}
     */
    private function protectedHumans(PlayerService $player, Collection $humanIds, Collection $npcIds): array
    {
        $owners = Planet::whereIn('user_id', $humanIds)->pluck('user_id', 'id');
        $flights = $owners->isEmpty() ? new Collection() : FleetMission::whereIn('planet_id_to', $owners->keys())
            ->whereIn('user_id', [...$npcIds, $player->getId()])->whereNull('parent_id')->where('canceled', 0)
            ->whereIn('mission_type', [1, 2, 6])->where('time_departure', '>=', (int)Date::now()->timestamp - 86400)
            ->get(['planet_id_to', 'mission_type'])->toBase();
        $reached = fn (bool $scouts, int $limit): Collection => $flights
            ->filter(fn (FleetMission $flight): bool => ($flight->mission_type === 6) === $scouts)
            ->countBy(fn (FleetMission $flight): int => (int)$owners[$flight->planet_id_to])
            ->filter(fn (int $count): bool => $count >= $limit)->keys();
        return [$reached(false, self::HUMAN_RAIDS_PER_DAY), $reached(true, self::HUMAN_SCOUTS_PER_DAY)];
    }

    /** @param Collection<int, int> $npcIds */
    private function isRaidable(AutonomousBot $bot, PlayerService $player, int $planetId, Collection $npcIds): bool
    {
        $owner = resolve(PlanetServiceFactory::class)->make($planetId, true)?->getPlayer();
        if ($owner === null || $owner->getId() === $player->getId() || $owner->isAdmin() || $owner->isInVacationMode()) {
            return false;
        }
        if ($npcIds->contains($owner->getId())) {
            return true;
        }
        // Beginners are recognised by the same rule that marks them in the galaxy view.
        return $owner->isInactive() ? $bot->raid_inactive_players : $bot->raid_active_players && !$owner->isNewbie($player);
    }

    /** Half of the reported resources; energy is not loot. */
    private function expectedLoot(EspionageReport $report): float
    {
        return array_sum(array_intersect_key($report->resources ?? [], array_flip(['metal', 'crystal', 'deuterium']))) / 2;
    }

    /**
     * Possible attack fleets from this planet, smallest first, with their combined strength.
     *
     * @return list<array{units: UnitCollection, power: float, durability: float, strongestShot: float}>
     */
    private function escorts(AutonomousBot $bot, PlayerService $player, PlanetService $planet): array
    {
        $ships = [];
        foreach (ObjectService::getMilitaryShipObjects() as $ship) {
            $stock = $planet->getObjectAmount($ship->machine_name);
            if ($stock > 0) {
                $attack = $ship->properties->attack->calculate($player)->totalValue;
                $durability = $ship->properties->structural_integrity->calculate($player)->totalValue / 10 + $ship->properties->shield->calculate($player)->totalValue;
                $ships[] = [$ship, $stock, $attack, $durability];
            }
        }
        $escorts = [];
        foreach ([0, 0.5, 0.75, 1] as $share) {
            $escort = ['units' => new UnitCollection(), 'power' => 0.0, 'durability' => 0.0, 'strongestShot' => 0.0];
            foreach ($ships as [$ship, $stock, $attack, $durability]) {
                $amount = min($stock, max(3 * $bot->batch_size, (int)ceil($stock * $share)));
                $escort['units']->addUnit($ship, $amount);
                $escort['power'] += $attack * $amount;
                $escort['durability'] += $durability * $amount;
                $escort['strongestShot'] = max($escort['strongestShot'], $attack);
            }
            $escorts[] = $escort;
        }
        return $escorts;
    }

    /**
     * Smallest escort that clearly beats the reported forces, or null when the
     * target is not worth it or too strong for the fleet at home.
     *
     * @param list<array{units: UnitCollection, power: float, durability: float, strongestShot: float}> $escorts
     */
    private function selectEscort(AutonomousBot $bot, array $escorts, EspionageReport $report): UnitCollection|null
    {
        $armed = $this->isArmed($report);
        if ($this->expectedLoot($report) < 500 || ($armed && $bot->profile === 'economy')) {
            return null;
        }
        if (!$armed) {
            return clone $escorts[0]['units'];
        }
        $enemy = $this->reportedStrength($report);
        if ($enemy === null) {
            return null;
        }
        $margin = AutonomousBotStrategy::settings($bot)['strength'];
        foreach ($escorts as $escort) {
            // Require an ample margin in both damage and durability, and a shot
            // that can penetrate the largest known shield. Rapid fire and random
            // combat effects remain solely the original battle engine's decision.
            if ($escort['power'] > 0 && $escort['power'] >= $margin * $enemy['power']
                && $escort['durability'] >= $margin * $enemy['durability'] && $escort['strongestShot'] > $enemy['strongestShield']) {
                return clone $escort['units'];
            }
        }
        return null;
    }

    /** Add the transporters needed for the loot. False when there is nothing to send at all. */
    private function loadCargoShips(AutonomousBot $bot, PlayerService $player, PlanetService $planet, UnitCollection $units, float $loot): bool
    {
        foreach (['large_cargo', 'small_cargo'] as $key) {
            $cargo = ObjectService::getShipObjectByMachineName($key);
            $missing = max(0, $loot - $units->getTotalCargoCapacity($player));
            $needed = (int)ceil($missing / max(1, $cargo->properties->capacity->calculate($player)->totalValue));
            $amount = min($planet->getObjectAmount($key), max($bot->batch_size, $needed));
            if ($amount > 0) {
                $units->addUnit($cargo, $amount);
            }
        }
        return $units->getAmount() > 0;
    }

    /**
     * Conservative reading of the NPC's own report, not a battle simulation or a guaranteed outcome.
     *
     * @return array{power: float, durability: float, strongestShield: float}|null
     */
    private function reportedStrength(EspionageReport $report): array|null
    {
        if (!is_array($report->research) || !is_array($report->ships) || !is_array($report->defense)) {
            return null;
        }
        $enemy = ['power' => 0.0, 'durability' => 0.0, 'strongestShield' => 0.0];
        foreach (array_merge($report->ships, $report->defense) as $key => $amount) {
            if (!is_numeric($amount) || (float)$amount < 0 || !is_finite((float)$amount) || (!isset($this->unitProperties()[$key]) && (int)$amount > 0)) {
                return null;
            }
            if ((int)$amount === 0) {
                continue;
            }
            $properties = $this->unitProperties()[$key];
            $stats = [];
            foreach (['attack' => 'weapon_technology', 'shield' => 'shielding_technology', 'structural_integrity' => 'armor_technology'] as $property => $research) {
                $level = $report->research[$research] ?? 0;
                if (!is_numeric($level) || (float)$level < 0 || !is_finite((float)$level)) {
                    return null;
                }
                // Same raw properties and 10%-per-level formula as OGameX;
                // only the NPC's retained report supplies the opposing levels.
                $raw = $properties[$property];
                $stats[$property] = $raw + intdiv($raw * (int)$level, 10);
            }
            $enemy['power'] += $stats['attack'] * (int)$amount;
            $enemy['durability'] += ($stats['structural_integrity'] / 10 + $stats['shield']) * (int)$amount;
            $enemy['strongestShield'] = max($enemy['strongestShield'], $stats['shield']);
        }
        return $enemy;
    }

    /** @return array<string, array{attack: int, shield: int, structural_integrity: int}> */
    private function unitProperties(): array
    {
        if ($this->unitProperties === []) {
            foreach (ObjectService::getUnitObjects() as $object) {
                $this->unitProperties[$object->machine_name] = ['attack' => $object->properties->attack->rawValue,
                    'shield' => $object->properties->shield->rawValue, 'structural_integrity' => $object->properties->structural_integrity->rawValue];
            }
        }
        return $this->unitProperties;
    }

    private function missions(PlayerService $player): FleetMissionService
    {
        return resolve(FleetMissionService::class, ['player' => $player, 'messageService' => new MessageService($player)]);
    }

    private function dispatch(AutonomousBot $bot, PlayerService $player, PlanetService $planet, Coordinate $target, PlanetType $type, int $missionId, UnitCollection $units, string $action, float $speed = 10, int $holding = 0, bool $saveResources = false): bool
    {
        $missions = $this->missions($player);
        if ($player->getFleetSlotsInUse() >= $player->getFleetSlotsMax() || !GameMissionFactory::getMissionById($missionId, [])->isMissionPossible($planet, $target, $type, $units)->possible) {
            return false;
        }
        $fuel = (int)ceil($missions->calculateConsumption($planet, $units, $target, $holding, $speed));
        if ($fuel > $planet->deuterium()->get() || $fuel > $units->getTotalFuelCapacity($player)) {
            return false;
        }
        $cargo = new Resources();
        if ($saveResources) {
            $capacity = $units->getTotalCargoCapacity($player);
            $metal = min($capacity, (int)$planet->metal()->get());
            $crystal = min($capacity - $metal, (int)$planet->crystal()->get());
            $deuterium = min($capacity - $metal - $crystal, max(0, (int)$planet->deuterium()->get() - $fuel));
            $cargo = new Resources($metal, $crystal, $deuterium);
        }
        $mission = $missions->createNewFromPlanet($planet, $target, $type, $missionId, $units, $cargo, $speed, $holding);
        if ($saveResources) {
            $bot->fleet_save_mission_id = $mission->id;
        }
        $bot->last_action = $action;
        $bot->last_amount = $units->getAmount();
        return true;
    }
}
