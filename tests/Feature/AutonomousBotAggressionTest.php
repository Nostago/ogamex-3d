<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\AutonomousBot;
use OGame\Models\BuildingQueue;
use OGame\Models\EspionageReport;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\ResearchQueue;
use OGame\Models\Resources;
use OGame\Models\UnitQueue;
use OGame\Models\User;
use OGame\Services\AutonomousBotService;
use Tests\IsolatedAccountTestCase;

class AutonomousBotAggressionTest extends IsolatedAccountTestCase
{
    public function testFleetBudgetStopsRepeatedEconomicSpendingUntilFirstFighterIsAffordable(): void
    {
        // The original prebuilt-yard tests did not exercise resource starvation.
        // Cycle three is an economy turn; before the fix it would spend the
        // remaining budget on another mine instead of saving for the first ship.
        $bot = $this->bot(['cycles' => 2]);
        $this->prepareShipyard();
        $this->planetSetObjectLevel('metal_mine', 3);
        $this->planetSetObjectLevel('crystal_mine', 3);
        $this->planetSetObjectLevel('deuterium_synthesizer', 1);
        $this->planetSetObjectLevel('solar_plant', 10);
        $this->planetService->update();

        $this->planetDeductResources(new Resources(
            (int)$this->planetService->metal()->get() - 2900,
            (int)$this->planetService->crystal()->get() - 900,
            max(0, (int)$this->planetService->deuterium()->get() - 1500)
        ));
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);

        $this->assertDatabaseHas('autonomous_bots', [
            'id' => $bot->id, 'last_action' => 'saving', 'last_object' => 'light_fighter',
        ]);
        $this->assertSame(0, BuildingQueue::where('planet_id', $this->currentPlanetId)->count());
        $this->assertSame(0, UnitQueue::where('planet_id', $this->currentPlanetId)->count());

        // Existing inventory and completed technologies are untouched. Once
        // income makes a legal purchase possible, the next fleet turn uses the
        // normal OGameX unit queue rather than a synthetic ship grant.
        $this->travel(2)->hours(); // Earn the missing resources through normal mine production.
        $bot->refresh();
        $bot->cycles = 8; // Decision nine is a fleet turn on the first planet again.
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('autonomous_bots', [
            'id' => $bot->id, 'last_action' => 'unit', 'last_object' => 'light_fighter',
        ]);
        $this->assertDatabaseHas('unit_queues', [
            'planet_id' => $this->currentPlanetId, 'object_id' => 204,
        ]);
    }

    public function testNoFleetSavingsLockWhenAutonomousShipbuildingIsDisabled(): void
    {
        $bot = $this->bot(['cycles' => 2, 'auto_shipbuilding' => false]);
        $this->prepareShipyard();
        $this->planetSetObjectLevel('metal_mine', 3);
        $this->planetSetObjectLevel('crystal_mine', 3);
        $this->planetSetObjectLevel('deuterium_synthesizer', 1);
        $this->planetSetObjectLevel('solar_plant', 10);
        $this->planetService->update();

        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('autonomous_bots', ['id' => $bot->id, 'last_action' => 'build']);
    }

    public function testBotCompletesPaidResearchAndBuildsItsFirstFightersWithoutLoggingIn(): void
    {
        $bot = $this->bot();
        $this->prepareShipyard();
        $this->playerSetResearchLevel('combustion_drive', 0);
        $this->playerSetResearchLevel('energy_technology', 1);
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $research = ResearchQueue::where('planet_id', $this->currentPlanetId)->where('object_id', 115)->firstOrFail();
        $this->assertSame(0, $research->processed);
        $this->travelTo(Date::createFromTimestamp($research->time_end + 1));
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('research_queues', ['id' => $research->id, 'processed' => 1]);
        $this->assertDatabaseHas('users_tech', ['user_id' => $this->currentUserId, 'combustion_drive' => 1]);
        $bot->refresh();
        $bot->cycles = 8; // A later fleet turn on the original equipped world.
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('unit_queues', ['planet_id' => $this->currentPlanetId, 'object_id' => 204]);
    }

    public function testRaidingBotBuildsFightersBeforeCompletingOptionalResearch(): void
    {
        $bot = $this->bot();
        $this->prepareShipyard();
        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('autonomous_bots', ['id' => $bot->id, 'last_action' => 'unit', 'last_object' => 'light_fighter', 'last_amount' => 10]);
        $this->assertDatabaseHas('unit_queues', ['planet_id' => $this->currentPlanetId, 'object_id' => 204, 'object_amount' => 10]);
        $this->assertSame(0, ResearchQueue::where('planet_id', $this->currentPlanetId)->count());
    }

    public function testStarterProbesAreCappedAtEightRatherThanAnEntireLargeProductionBatch(): void
    {
        $bot = $this->bot(['batch_size' => 100]);
        $this->prepareShipyard();
        $this->planetSetObjectLevel('shipyard', 3);
        $this->planetAddUnit('light_fighter', 20);
        $this->planetAddUnit('small_cargo', 5);
        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('unit_queues', ['planet_id' => $this->currentPlanetId, 'object_id' => 210, 'object_amount' => 8]);
    }

    public function testEconomyTurnsRotateAcrossBothColoniesAndAreNotSpentOnMoreShips(): void
    {
        $bot = $this->bot(['cycles' => 2]);
        $this->prepareShipyard();
        $second = $this->secondPlanetService;
        $this->assertNotNull($second);
        $second->addResources(new Resources(1000000, 1000000, 1000000));
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $bot->refresh();
        $bot->cycles = 6;
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(2, BuildingQueue::whereIn('planet_id', [$this->currentPlanetId, $second->getPlanetId()])->distinct('planet_id')->count('planet_id'));
        $this->assertSame(0, UnitQueue::whereIn('planet_id', [$this->currentPlanetId, $second->getPlanetId()])->count());
    }

    public function testOwnCompleteScoutReportAllowsAnEscortedRaidAgainstWeakDefenseOnTheSecondCycle(): void
    {
        [$bot, $report] = $this->raidFixture();
        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('autonomous_bots', ['id' => $bot->id, 'cycles' => 2, 'last_action' => 'raid']);
        $this->assertDatabaseHas('fleet_missions', ['user_id' => $this->currentUserId, 'mission_type' => 1, 'light_fighter' => 30, 'small_cargo' => 5]);
        $this->assertDatabaseHas('espionage_reports', ['id' => $report->id]);
    }

    public function testCustomCadenceAndStrengthThresholdControlARealRaid(): void
    {
        [$bot, $report] = $this->raidFixture();
        $report->forceFill(['ships' => ['light_fighter' => 14], 'defense' => []])->save();
        $bot->strategy = ['fleet' => 2, 'economy' => 1, 'research' => 1, 'raid_every' => 3, 'strength' => 3];
        $bot->save();
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true); // Decision two is not a raid turn anymore.
        $this->assertDatabaseMissing('fleet_missions', ['user_id' => $this->currentUserId, 'mission_type' => 1]);
        $service->tickDue(1, $bot->id, true); // Decision three rejects a less than threefold advantage.
        $this->assertSame('waiting', $bot->refresh()->last_action);
        $bot->cycles = 2;
        $bot->strategy = [...($bot->strategy ?? []), 'strength' => 2];
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('autonomous_bots', ['id' => $bot->id, 'last_action' => 'raid']);
        $this->assertDatabaseHas('fleet_missions', ['user_id' => $this->currentUserId, 'mission_type' => 1, 'light_fighter' => 30]);
    }

    public function testUnknownForcesMissingResearchAndSuperiorDefendersNeverAuthorizeAnAttack(): void
    {
        [$bot, $report] = $this->raidFixture();
        foreach ([
            ['ships' => null, 'defense' => [], 'research' => []],
            ['ships' => [], 'defense' => ['rocket_launcher' => 1], 'research' => null],
            ['ships' => [], 'defense' => ['rocket_launcher' => 100], 'research' => []],
            ['ships' => [], 'defense' => ['small_shield_dome' => 1], 'research' => []],
        ] as $snapshot) {
            $report->forceFill($snapshot)->save();
            $bot->refresh();
            $bot->cycles = 1;
            $bot->save();
            resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
            $this->assertSame(0, FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 1)->count());
        }
    }

    public function testEconomyProfileAndActiveHumanPlayersRemainExcludedFromArmedRaids(): void
    {
        [$bot, $report] = $this->raidFixture();
        $bot->profile = 'economy';
        $bot->cycles = 3;
        $bot->save();
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(0, FleetMission::where('user_id', $this->currentUserId)->count());
        // Even enabling inactive human targets cannot opt an active human in.
        AutonomousBot::where('user_id', $report->planet_user_id)->delete();
        User::whereKey($report->planet_user_id)->update(['time' => (int)Date::now()->timestamp]);
        $bot->refresh();
        $bot->profile = 'balanced';
        $bot->cycles = 1;
        $bot->raid_inactive_players = true;
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseMissing('fleet_missions', ['user_id' => $this->currentUserId]);
    }

    public function testActiveHumansAreRaidedOnlyWithTheirOwnOptionAndNeverAsBeginnersAdminsOrOnVacation(): void
    {
        [$bot, $report, $targetId] = $this->raidFixture();
        $human = (int)$report->planet_user_id;
        AutonomousBot::where('user_id', $human)->delete();
        User::whereKey($human)->update(['time' => (int)Date::now()->timestamp]);
        $attempt = function () use ($bot, $targetId): int {
            FleetMission::where('user_id', $this->currentUserId)->delete();
            $bot->refresh();
            $bot->cycles = 1;
            $bot->save();
            // Every scheduler run is a new process without remembered players.
            Cache::flush();
            $this->app->forgetInstance(PlayerServiceFactory::class);
            $this->app->forgetInstance(PlanetServiceFactory::class);
            resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
            return FleetMission::where('user_id', $this->currentUserId)->where('planet_id_to', $targetId)->where('mission_type', 1)->count();
        };
        $bot->update(['raid_inactive_players' => true]);
        $this->assertSame(0, $attempt());
        $bot->update(['raid_inactive_players' => false, 'raid_active_players' => true]);
        $this->assertSame(1, $attempt());

        $points = fn (int $player, int $general) => Highscore::updateOrCreate(['player_id' => $player], ['general' => $general, 'economy' => 0, 'research' => 0, 'military' => 0]);
        $points($this->currentUserId, 1000);
        $points($human, 199);
        $this->assertSame(0, $attempt(), 'beginner');
        $points($human, 1000);
        User::findOrFail($human)->assignRole('admin');
        $this->assertSame(0, $attempt(), 'administrator');
        User::findOrFail($human)->removeRole('admin');
        User::whereKey($human)->update(['vacation_mode' => true]);
        $this->assertSame(0, $attempt(), 'vacation');
        User::whereKey($human)->update(['vacation_mode' => false, 'time' => (int)Date::now()->subDays(8)->timestamp]);
        $this->assertSame(0, $attempt(), 'inactive without its option');
        User::whereKey($human)->update(['time' => (int)Date::now()->timestamp]);
        $this->assertSame(1, $attempt());
    }

    public function testAllNpcsTogetherRespectTheDailyLimitsForOneHuman(): void
    {
        [$bot, $report, $targetId] = $this->raidFixture();
        $bot->update(['raid_active_players' => true]);
        $human = (int)$report->planet_user_id;
        AutonomousBot::where('user_id', $human)->delete();
        User::whereKey($human)->update(['time' => (int)Date::now()->timestamp]);
        $other = resolve(AutonomousBotService::class)->create('Raider-'.random_int(1000, 9999), ['enabled' => false]);
        // Its own world must not be a target here.
        Planet::where('user_id', $other->user_id)->update(['destroyed' => 1]);
        $flights = [];
        for ($i = 0; $i < 12; $i++) {
            $flight = $this->flight($targetId, $i < 6 ? 1 : 6, 0);
            $flight->forceFill(['user_id' => $other->user_id, 'processed' => 1, 'time_departure' => (int)Date::now()->timestamp - 7200])->save();
            $flights[] = $flight;
        }
        $own = fn (int $type): int => FleetMission::where('user_id', $this->currentUserId)->where('planet_id_to', $targetId)->where('mission_type', $type)->count();
        $service = resolve(AutonomousBotService::class);
        $attempt = function () use ($bot, $service): void {
            $bot->refresh();
            $bot->cycles = 1;
            $bot->save();
            $service->tickDue(1, $bot->id, true);
        };
        $attempt();
        $this->assertSame(0, $own(1));
        // One raid less leaves room for exactly one more.
        $flights[0]->forceFill(['mission_type' => 6])->save();
        $attempt();
        $this->assertSame(1, $own(1));

        // Twelve scouts a day are enough as well.
        FleetMission::where('user_id', $this->currentUserId)->delete();
        foreach ($flights as $flight) {
            $flight->forceFill(['mission_type' => 6])->save();
        }
        Message::where('espionage_report_id', $report->id)->delete();
        $this->planetAddUnit('espionage_probe', 8);
        $attempt();
        $this->assertSame(0, $own(6));
        $flights[0]->delete();
        $attempt();
        $this->assertSame(1, $own(6));
    }

    public function testIncompleteOlderReportIsScoutedAgainWithEnoughAvailableProbes(): void
    {
        [$bot, $report] = $this->raidFixture();
        $report->forceFill(['research' => null, 'created_at' => Date::now()->subMinutes(6)])->save();
        $this->planetAddUnit('espionage_probe', 8);
        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('fleet_missions', ['user_id' => $this->currentUserId, 'mission_type' => 6, 'espionage_probe' => 8]);
        $this->assertDatabaseMissing('fleet_missions', ['user_id' => $this->currentUserId, 'mission_type' => 1]);
    }

    public function testARecentRaidAndSixAttacksInOneDayBlockFurtherRaidsOfThatPlanet(): void
    {
        [$bot, $report, $targetId] = $this->raidFixture();
        $past = $this->flight($targetId, 1, 0);
        $past->processed = 1;
        $past->time_departure = (int)Date::now()->timestamp - 60;
        $past->save();
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(1, FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 1)->count());
        $past->time_departure = (int)Date::now()->timestamp - 3600;
        $past->save();
        for ($i = 0; $i < 5; $i++) {
            $old = $this->flight($targetId, 1, 0);
            $old->processed = 1;
            $old->time_departure = (int)Date::now()->timestamp - 7200 - $i;
            $old->save();
        }
        $bot->refresh();
        $bot->cycles = 1;
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(6, FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 1)->count());
    }

    public function testShipsAwayOnMissionsCountTowardTheBuildTarget(): void
    {
        $bot = $this->bot(['ship_limit' => 20]);
        $this->prepareShipyard();
        $this->planetAddUnit('light_fighter', 15);
        $this->flight(null, 3, 4);
        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('unit_queues', ['planet_id' => $this->currentPlanetId, 'object_id' => 204, 'object_amount' => 1]);
    }

    public function testNpcProcessesItsOwnArrivalsWithoutABrowserAndThenRaids(): void
    {
        [$bot, $report, $targetId] = $this->raidFixture();
        // No usable report yet: the NPC has to complete the whole chain itself.
        Message::where('espionage_report_id', $report->id)->delete();
        Planet::whereKey($targetId)->update(['metal' => 60000, 'crystal' => 40000, 'time_last_update' => (int)Date::now()->timestamp]);
        $this->planetAddUnit('espionage_probe', 8);
        $this->playerSetResearchLevel('espionage_technology', 8);
        $service = resolve(AutonomousBotService::class);

        $service->tickDue(1, $bot->id, true);
        $scout = FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 6)->whereNull('parent_id')->firstOrFail();
        $this->travelTo(Date::createFromTimestamp($scout->time_arrival + 1));
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(1, $scout->refresh()->processed);
        $this->assertSame(1, Message::where('user_id', $this->currentUserId)->where('key', 'espionage_report')->count());

        $return = FleetMission::where('parent_id', $scout->id)->firstOrFail();
        $this->travelTo(Date::createFromTimestamp($return->time_arrival + 1));
        $bot->refresh();
        $bot->cycles = 1;
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(1, $return->refresh()->processed);
        $raid = FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 1)->whereNull('parent_id')->firstOrFail();
        $this->assertSame($targetId, $raid->planet_id_to);

        $this->travelTo(Date::createFromTimestamp($raid->time_arrival + 1));
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(1, $raid->refresh()->processed);
        $loot = FleetMission::where('parent_id', $raid->id)->firstOrFail();
        $this->assertGreaterThan(0, $loot->metal + $loot->crystal);
    }

    public function testArrivalsOfPausedNpcsAreProcessedAsWell(): void
    {
        $bot = $this->bot(['enabled' => false]);
        $this->planetAddUnit('light_fighter', 5);
        $flight = $this->flight($this->currentPlanetId, 1, 4);
        $flight->forceFill(['parent_id' => $this->flight(null, 1, 0)->id, 'time_arrival' => (int)Date::now()->timestamp - 5])->save();
        resolve(AutonomousBotService::class)->tickDue();
        $this->assertSame(1, $flight->refresh()->processed);
        $this->assertSame(0, $bot->refresh()->cycles);
    }

    public function testWholeFleetIsUsedWhenAStandardWingIsNotEnough(): void
    {
        [$bot, $report] = $this->raidFixture();
        $this->planetAddUnit('light_fighter', 160);
        $report->forceFill(['ships' => ['light_fighter' => 100], 'defense' => []])->save();
        resolve(AutonomousBotService::class)->tickDue(1, $bot->id, true);
        // 100 of 200 fighters are not clearly stronger than 100, 150 are.
        $this->assertDatabaseHas('fleet_missions', ['user_id' => $this->currentUserId, 'mission_type' => 1, 'light_fighter' => 150]);
    }

    public function testStrongTargetMakesRoomForScoutingTheNextOne(): void
    {
        [$bot, $report, $targetId] = $this->raidFixture();
        $report->forceFill(['ships' => ['light_fighter' => 5000], 'defense' => [], 'created_at' => Date::now()->subMinutes(40)])->save();
        $this->planetAddUnit('espionage_probe', 8);
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(0, FleetMission::where('user_id', $this->currentUserId)->where('planet_id_to', $targetId)->count());
        // After a few hours the old report no longer says anything about the target.
        $report->forceFill(['created_at' => Date::now()->subHours(4)])->save();
        FleetMission::where('user_id', $this->currentUserId)->delete();
        $bot->refresh();
        $bot->cycles = 1;
        $bot->save();
        $this->planetAddUnit('espionage_probe', 8);
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('fleet_missions', ['user_id' => $this->currentUserId, 'planet_id_to' => $targetId, 'mission_type' => 6]);
    }

    public function testPublicMilitaryPointsPreventHopelessScouting(): void
    {
        [$bot, $report, $targetId] = $this->raidFixture();
        Message::where('espionage_report_id', $report->id)->delete();
        $this->planetAddUnit('espionage_probe', 8);
        $points = fn (int $player, int $military) => Highscore::updateOrCreate(['player_id' => $player], ['general' => $military, 'economy' => 0, 'research' => 0, 'military' => $military]);
        $targetOwner = (int)Planet::findOrFail($targetId)->user_id;
        $points($this->currentUserId, 1000);
        $points($targetOwner, 1000);
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $scouts = FleetMission::where('user_id', $this->currentUserId)->where('planet_id_to', $targetId)->where('mission_type', 6);
        $this->assertSame(0, $scouts->count());

        $points($targetOwner, 100);
        $bot->refresh();
        $bot->cycles = 1;
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(1, $scouts->count());
    }

    public function testLaboratoryIsNotOrderedAgainAndAgainWhileResearchIsRunning(): void
    {
        $bot = $this->bot(['auto_shipbuilding' => false, 'auto_raid' => false, 'max_level' => 4]);
        $this->prepareShipyard();
        foreach (['metal_mine', 'crystal_mine', 'deuterium_synthesizer', 'solar_plant', 'robot_factory'] as $building) {
            $this->planetSetObjectLevel($building, 4);
        }
        $service = resolve(AutonomousBotService::class);
        $bot->cycles = 2;
        $bot->save();
        $service->tickDue(1, $bot->id, true); // Research turn.
        $this->assertSame(1, ResearchQueue::where('planet_id', $this->currentPlanetId)->where('processed', 0)->count());
        for ($i = 0; $i < 4; $i++) {
            $service->tickDue(1, $bot->id, true);
        }
        $this->assertSame(0, BuildingQueue::where('object_id', 31)->where('planet_id', $this->currentPlanetId)->count());
    }

    public function testMissingEnergyIsRepairedBeforeMoreWarshipsAreBuilt(): void
    {
        $bot = $this->bot(['ship_limit' => 500]);
        $this->prepareShipyard();
        $this->planetSetObjectLevel('metal_mine', 12);
        $this->planetSetObjectLevel('crystal_mine', 12);
        $this->planetSetObjectLevel('solar_plant', 10);
        $this->planetAddUnit('light_fighter', 400);
        $this->planetAddUnit('small_cargo', 25);
        $this->planetAddUnit('espionage_probe', 8);
        $this->planetService->update();
        // Enough for fighters, but the next power plant needs it as well.
        $this->planetDeductResources(new Resources((int)$this->planetService->metal()->get() - 3500, (int)$this->planetService->crystal()->get() - 3500, 0));
        $service = resolve(AutonomousBotService::class);
        $service->tickDue(1, $bot->id, true);
        $this->assertSame(0, UnitQueue::where('planet_id', $this->currentPlanetId)->count());
        $this->assertDatabaseHas('autonomous_bots', ['id' => $bot->id, 'last_action' => 'saving', 'last_object' => 'solar_plant']);
        $this->planetAddResources(new Resources(100000, 100000, 0));
        $bot->refresh();
        $bot->cycles = 2; // Economy turn of the same planet.
        $bot->save();
        $service->tickDue(1, $bot->id, true);
        $this->assertDatabaseHas('building_queues', ['planet_id' => $this->currentPlanetId, 'object_id' => 4, 'canceled' => 0]);

        // The power plant has been ordered, now it is the fleet's turn, but only once.
        $warships = UnitQueue::where('planet_id', $this->currentPlanetId)->whereIn('object_id', [204, 205]);
        for ($i = 0; $i < 2; $i++) {
            $this->travel(1)->minutes();
            $this->planetService->reloadPlanet();
            $this->planetDeductResources(new Resources((int)$this->planetService->metal()->get() - 3500, (int)$this->planetService->crystal()->get() - 3500, 0));
            $bot->refresh();
            $bot->cycles = 0;
            $bot->save();
            $service->tickDue(1, $bot->id, true);
            $this->assertSame(1, $warships->count());
            $warships->update(['processed' => 1]);
        }
    }

    /** @param array<string, bool|int|string> $overrides */
    private function bot(array $overrides = []): AutonomousBot
    {
        return AutonomousBot::create(['user_id' => $this->currentUserId, 'enabled' => true, 'profile' => 'balanced',
            'interval_seconds' => 120, 'max_level' => 25, 'ship_limit' => 100, 'batch_size' => 10,
            'auto_build' => true, 'auto_research' => true, 'auto_shipbuilding' => true, 'auto_raid' => true,
            'auto_fleet_save' => false, ...$overrides]);
    }

    private function prepareShipyard(): void
    {
        $this->planetAddResources(new Resources(1000000, 1000000, 1000000));
        $this->planetSetObjectLevel('shipyard', 2);
        $this->planetSetObjectLevel('robot_factory', 2);
        $this->planetSetObjectLevel('research_lab', 3);
        $this->playerSetResearchLevel('combustion_drive', 3);
        $this->playerSetResearchLevel('espionage_technology', 2);
    }

    /** @return array{AutonomousBot, EspionageReport, int} */
    private function raidFixture(): array
    {
        $this->travelTo(Date::createFromTimestamp(time()));
        $bot = $this->bot(['cycles' => 1, 'auto_build' => false, 'auto_research' => false, 'auto_shipbuilding' => false]);
        $this->prepareShipyard();
        $this->planetAddUnit('light_fighter', 40);
        $this->planetAddUnit('small_cargo', 5);
        $target = $this->createForeignPlanet();
        $owner = $target->getPlayer();
        $this->assertNotNull($owner);
        AutonomousBot::create(['user_id' => $owner->getId(), 'enabled' => false]);
        $coords = $target->getPlanetCoordinates();
        $report = new EspionageReport();
        $report->forceFill(['planet_galaxy' => $coords->galaxy, 'planet_system' => $coords->system, 'planet_position' => $coords->position,
            'planet_type' => 1, 'planet_user_id' => $owner->getId(), 'player_info' => [], 'resources' => ['metal' => 20000, 'energy' => -50000],
            'ships' => [], 'defense' => ['rocket_launcher' => 1], 'research' => [], 'buildings' => [], 'debris' => []])->save();
        $message = new Message();
        $message->forceFill(['user_id' => $this->currentUserId, 'key' => 'espionage_report', 'espionage_report_id' => $report->id])->save();
        return [$bot, $report, $target->getPlanetId()];
    }

    private function flight(int|null $targetId, int $type, int $fighters): FleetMission
    {
        $mission = new FleetMission();
        $mission->forceFill(['user_id' => $this->currentUserId, 'planet_id_from' => $this->currentPlanetId, 'planet_id_to' => $targetId,
            'galaxy_from' => 1, 'system_from' => 2, 'position_from' => 8, 'galaxy_to' => 1, 'system_to' => 2, 'position_to' => 5,
            'mission_type' => $type, 'light_fighter' => $fighters, 'time_departure' => (int)Date::now()->timestamp,
            'time_arrival' => (int)Date::now()->timestamp + 10000])->save();
        return $mission;
    }
}
