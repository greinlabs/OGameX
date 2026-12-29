<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameObjects\Models\Enums\GameObjectType;
use OGame\Models\BuildingQueue;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\PlanetMove;
use OGame\Models\ResearchQueue;
use OGame\Models\UnitQueue;
use OGame\Models\User;
use OGame\Services\BotResourceAllocation;
use OGame\Services\BotService;
use OGame\Services\MessageService;
use OGame\Services\ObjectService;
use OGame\Services\SettingsService;
use RuntimeException;
use Tests\IsolatedAccountTestCase;

class BotServiceTest extends IsolatedAccountTestCase
{
    public function testAdminCanForceRemoveBotAndItsPlanetData(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $move = PlanetMove::create([
            'planet_id' => $planet->id,
            'target_galaxy' => 1,
            'target_system' => 1,
            'target_position' => 1,
            'time_start' => now()->timestamp,
            'time_arrive' => now()->addDay()->timestamp,
        ]);
        DB::table('messages')->insert([
            'user_id' => $this->currentUserId,
            'key' => 'bot_removal_test',
            'subject' => 'Bot action',
            'action_planet_id' => $planet->id,
            'sender_user_id' => $bot->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        User::findOrFail($this->currentUserId)->assignRole('admin');

        $this->get(route('admin.botsettings.index'))
            ->assertOk()
            ->assertSee($bot->username)
            ->assertSee('Remove bot');

        $this->post(route('admin.botsettings.remove-bot'), ['user_id' => $bot->id])
            ->assertRedirect(route('admin.botsettings.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $bot->id]);
        $this->assertDatabaseMissing('planets', ['id' => $planet->id]);
        $this->assertDatabaseMissing('planet_moves', ['id' => $move->id]);
        $this->assertDatabaseHas('messages', [
            'user_id' => $this->currentUserId,
            'key' => 'bot_removal_test',
            'action_planet_id' => null,
            'sender_user_id' => null,
        ]);
    }

    public function testAdminCannotRemoveRegularPlayerThroughBotRemovalRoute(): void
    {
        User::findOrFail($this->currentUserId)->assignRole('admin');

        $this->post(route('admin.botsettings.remove-bot'), ['user_id' => $this->currentUserId])
            ->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $this->currentUserId]);
    }

    public function testManualSpawnUsesConfiguredLevelAndDoesNotLaunchAnAttack(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 5);
        $settings->set('bot_level_max', 5);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();

        $this->assertTrue((bool)$bot->is_bot);
        $this->assertSame(5, (int)$planet->metal_mine);
        $this->assertSame(0, FleetMission::where('user_id', $bot->id)->count());
    }

    public function testBotActivityMessagesIncludeCreationLevelsAndResourceSpending(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 1);
        $settings->set('bot_level_max', 1);
        $settings->set('registration_planet_amount', 1);
        $settings->set('bot_attack_percentage', 0);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 0);
        $settings->set('bot_mining_percentage', 100);
        User::findOrFail($this->currentUserId)->assignRole('admin');

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $coordinates = sprintf('[%d:%d:%d]', $planet->galaxy, $planet->system, $planet->planet);
        $creationMessage = Message::where('user_id', $this->currentUserId)
            ->where('key', 'bot_activity')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($bot->username, $creationMessage->params['bot_name']);
        $this->assertSame($coordinates, $creationMessage->params['coordinates']);
        $this->assertStringContainsString('Building levels:', $creationMessage->params['action']);
        foreach ([...ObjectService::getBuildingObjects(), ...ObjectService::getStationObjects()] as $building) {
            $this->assertStringContainsString(
                sprintf('%s: %d', $building->title, (int)$planet->{$building->machine_name}),
                $creationMessage->params['action']
            );
        }

        $planet->metal = 1000000;
        $planet->crystal = 1000000;
        $planet->deuterium = 1000000;
        $planet->save();
        $result = resolve(BotService::class)->forceResourceSpend();

        $this->assertGreaterThan(0, $result['produced']);
        $spendingMessage = Message::where('user_id', $this->currentUserId)
            ->where('key', 'bot_cycle_summary')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(1, Message::where('user_id', $this->currentUserId)
            ->where('key', 'bot_cycle_summary')
            ->count());
        $this->assertStringContainsString($bot->username, $spendingMessage->params['action']);
        $this->assertStringContainsString($coordinates, $spendingMessage->params['action']);
        $this->assertMatchesRegularExpression(
            '/Resources spent: Metal [\d,]+, Crystal [\d,]+, Deuterium [\d,]+\./',
            $spendingMessage->params['action']
        );
        $this->assertStringContainsString('Investments:', $spendingMessage->params['action']);
        $this->assertStringContainsString('Mining:', $spendingMessage->params['action']);
    }

    public function testBotActivityMessageFailureIsLoggedWithoutAbortingCreation(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        User::findOrFail($this->currentUserId)->assignRole('admin');
        $adminCount = User::role('admin')->count();
        $exception = new RuntimeException('Message persistence failed.');
        $messageService = Mockery::mock(MessageService::class);
        $messageService->shouldReceive('sendSystemMessageToPlayer')->times($adminCount)->andThrow($exception);
        $this->app->instance(MessageService::class, $messageService);
        Log::spy();

        $bot = resolve(BotService::class)->spawnBot();

        $this->assertDatabaseHas('users', ['id' => $bot->id]);
        Log::shouldHaveReceived('error')
            ->times($adminCount)
            ->with(
                'Bot activity notification failed',
                Mockery::on(static fn (array $context): bool => $context['error'] === $exception->getMessage()
                    && $context['exception'] === $exception)
            );
    }

    public function testSpawnedBotObjectsRespectTheirFullPrerequisiteHierarchy(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 15);
        $settings->set('bot_level_max', 15);

        $bot = resolve(BotService::class)->spawnBot();
        $player = resolve(PlayerServiceFactory::class)->make($bot->id, true);
        $planetService = $player->planets->current();

        foreach (ObjectService::getObjects() as $object) {
            $level = $object->type === GameObjectType::Research
                ? $player->getResearchLevel($object->machine_name)
                : $planetService->getObjectLevel($object->machine_name);

            if ($level > 0) {
                $this->assertTrue(
                    ObjectService::objectRequirementsMetRecursively($object->machine_name, $planetService),
                    sprintf('Bot has %s at level/amount %d without its full prerequisite chain.', $object->machine_name, $level)
                );
            }
        }
    }

    public function testFirstScheduledAttackRoundLaunchesImmediatelyWhenChanceIsGuaranteed(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_attack_enabled', 1);
        $settings->set('bot_attack_interval_days', 1);
        $settings->set('bot_attack_chance', 100);
        $settings->set('bot_last_attack_at', '');
        $settings->set('bot_resource_spend_interval_hours', 1);
        $settings->set('bot_last_production_at', now()->subHour()->timestamp);
        $settings->set('bot_level_min', 1);
        $settings->set('bot_level_max', 1);
        foreach (BotResourceAllocation::GROUPS as $group) {
            $settings->set($group['setting'], 0);
        }
        $settings->set('bot_mining_mines_percentage', 100);
        User::findOrFail($this->currentUserId)->assignRole('admin');

        $bot = resolve(BotService::class)->spawnBot();
        $botPlanet = Planet::where('user_id', $bot->id)->firstOrFail();
        $targetPlanet = Planet::findOrFail($this->currentPlanetId);
        $botPlanet->galaxy = $targetPlanet->galaxy;
        $botPlanet->system = $targetPlanet->system;
        $botPlanet->planet = $targetPlanet->planet === 1 ? 2 : 1;
        foreach (ObjectService::getShipObjects() as $ship) {
            $botPlanet->{$ship->machine_name} = 0;
        }
        $botPlanet->large_cargo = 1;
        $botPlanet->metal = 1000000;
        $botPlanet->crystal = 1000000;
        $botPlanet->deuterium = 1000000;
        $botPlanet->save();
        Planet::where('user_id', $this->currentUserId)
            ->where('id', '!=', $this->currentPlanetId)
            ->update(['destroyed' => now()->timestamp]);

        $botScore = (int)Highscore::where('player_id', $bot->id)->value('general');
        Highscore::updateOrCreate(
            ['player_id' => $this->currentUserId],
            ['general' => max(1, $botScore), 'economy' => 0, 'research' => 0, 'military' => 0]
        );

        $this->assertSame('1', $settings->get('bot_attack_enabled'));
        $this->assertSame('100', $settings->get('bot_attack_chance'));
        $result = resolve(BotService::class)->runScheduledCycle();

        $this->assertSame(1, $result['attacks'], json_encode($result));
        $this->assertSame(1, FleetMission::where('user_id', $bot->id)->where('mission_type', 1)->count());
        $this->assertGreaterThan(0, $result['produced'], json_encode($result));
        $this->assertSame(1, Message::where('user_id', $this->currentUserId)
            ->where('key', 'bot_cycle_summary')
            ->count());
        $summary = Message::where('user_id', $this->currentUserId)
            ->where('key', 'bot_cycle_summary')
            ->firstOrFail();
        $this->assertStringContainsString('Attacks launched (1)', $summary->params['action']);
        $this->assertStringContainsString(
            'Resource spending entries (',
            $summary->params['action']
        );
        $this->assertStringContainsString($bot->username, $summary->params['action']);
        $this->assertStringContainsString(
            sprintf('[%d:%d:%d]', $botPlanet->galaxy, $botPlanet->system, $botPlanet->planet),
            $summary->params['action']
        );
    }

    public function testSpawnScheduleRunsWithoutRunningTheAttackSchedule(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_spawn_enabled', 1);
        $settings->set('bot_spawn_interval', 86400);
        $settings->set('bot_last_spawn_at', now()->subDay()->timestamp);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_attack_enabled', 1);
        $settings->set('bot_attack_interval', 604800);
        $settings->set('bot_last_attack_at', now()->timestamp);
        $settings->set('bot_last_production_at', now()->timestamp);

        $result = resolve(BotService::class)->runScheduledCycle();

        $this->assertSame(1, $result['spawned']);
        $this->assertSame(0, $result['attacks']);
        $this->assertSame([], $result['errors']);
        $botIds = User::where('is_bot', true)->pluck('id');
        $this->assertSame(0, FleetMission::whereIn('user_id', $botIds)->count());
    }

    public function testHourlyProductionScheduleRunsWhenOneHourHasElapsed(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_attack_enabled', 0);
        $settings->set('bot_resource_spend_interval_hours', 1);
        $settings->set('bot_last_production_at', now()->subHour()->timestamp);
        $settings->set('bot_attack_percentage', 50);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 0);
        $settings->set('bot_mining_percentage', 0);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->metal = 100000;
        $planet->crystal = 100000;
        $planet->deuterium = 100000;
        $planet->save();
        $before = [
            'metal' => (float)$planet->metal,
            'crystal' => (float)$planet->crystal,
            'deuterium' => (float)$planet->deuterium,
        ];

        $result = resolve(BotService::class)->runScheduledCycle();
        $planet->refresh();

        $this->assertGreaterThan(0, $result['produced']);
        $this->assertSame([], $result['errors']);
        $this->assertTrue(
            $planet->metal < $before['metal']
            || $planet->crystal < $before['crystal']
            || $planet->deuterium < $before['deuterium']
        );
        $this->assertGreaterThanOrEqual(50000, $planet->metal);
        $this->assertGreaterThanOrEqual(50000, $planet->crystal);
        $this->assertGreaterThanOrEqual(50000, $planet->deuterium);
    }

    public function testProductionUsesSeparateAttackAndDefenseAllocations(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_attack_percentage', 50);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 0);
        $settings->set('bot_mining_percentage', 0);
        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $player = resolve(PlayerServiceFactory::class)->make($bot->id, true);
        $player->setResearchLevel('energy_technology', 1);
        $player->setResearchLevel('combustion_drive', 1);
        $planet->metal = 100000;
        $planet->crystal = 100000;
        $planet->deuterium = 100000;
        $planet->save();

        $result = resolve(BotService::class)->forceResourceSpend();
        $planet->refresh();

        $this->assertGreaterThan(0, $result['produced']);
        $this->assertSame([], $result['errors']);
        $this->assertGreaterThan(0, UnitQueue::where('planet_id', $planet->id)->where('processed', 0)->count());
        $defenseObjectIds = array_map(
            static fn ($object): int => $object->id,
            ObjectService::getDefenseObjects()
        );
        $this->assertSame(0, UnitQueue::where('planet_id', $planet->id)
            ->whereIn('object_id', $defenseObjectIds)
            ->where('processed', 0)
            ->count());
        $this->assertGreaterThanOrEqual(50000, $planet->metal);
        $this->assertGreaterThanOrEqual(50000, $planet->crystal);
        $this->assertGreaterThanOrEqual(50000, $planet->deuterium);
    }

    public function testConfiguredSpendingSubgroupOnlyBuildsItsOwnUnitTypes(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        foreach (BotResourceAllocation::GROUPS as $group) {
            $settings->set($group['setting'], 0);
        }
        $settings->set('bot_attack_light_ships_percentage', 100);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->shipyard = 1;
        $planet->research_lab = 1;
        $planet->metal = 1000000;
        $planet->crystal = 1000000;
        $planet->deuterium = 1000000;
        $planet->save();
        $player = resolve(PlayerServiceFactory::class)->make($bot->id, true);
        $player->setResearchLevel('energy_technology', 1);
        $player->setResearchLevel('combustion_drive', 1);

        $result = resolve(BotService::class)->forceResourceSpend();

        $this->assertSame([], $result['errors']);
        $lightFighterId = ObjectService::getObjectByMachineName('light_fighter')->id;
        $this->assertGreaterThan(0, UnitQueue::where('planet_id', $planet->id)
            ->where('object_id', $lightFighterId)
            ->where('processed', 0)
            ->count());
        $this->assertSame(1, UnitQueue::where('planet_id', $planet->id)->where('processed', 0)->count());
        $this->assertSame(0, BuildingQueue::where('planet_id', $planet->id)->where('processed', 0)->count());
        $this->assertSame(0, ResearchQueue::where('planet_id', $planet->id)->where('processed', 0)->count());
    }

    public function testAdminCanSaveSubgroupAllocationsWhenTheirCombinedTotalIsAtMostOneHundred(): void
    {
        User::findOrFail($this->currentUserId)->assignRole('admin');
        $payload = $this->validBotSettingsPayload();
        $payload['bot_attack_light_ships_percentage'] = 25;
        $payload['bot_defense_heavy_percentage'] = 75;

        $this->post(route('admin.botsettings.update'), $payload)
            ->assertRedirect(route('admin.botsettings.index'))
            ->assertSessionHas('success');

        $settings = resolve(SettingsService::class);
        $this->assertSame('25', $settings->get('bot_attack_light_ships_percentage'));
        $this->assertSame('75', $settings->get('bot_defense_heavy_percentage'));
    }

    public function testAdminCannotSaveSubgroupAllocationsAboveOneHundredPercent(): void
    {
        User::findOrFail($this->currentUserId)->assignRole('admin');
        $payload = $this->validBotSettingsPayload();
        $payload['bot_attack_light_ships_percentage'] = 51;
        $payload['bot_attack_heavy_ships_percentage'] = 50;

        $this->from(route('admin.botsettings.index'))
            ->post(route('admin.botsettings.update'), $payload)
            ->assertRedirect(route('admin.botsettings.index'))
            ->assertSessionHasErrors('bot_resource_allocation_total');

        $this->assertSame('', resolve(SettingsService::class)->get('bot_attack_light_ships_percentage'));
    }

    public function testForcedProductionDoesNotQueueResearchWithLockedPrerequisites(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 1);
        $settings->set('bot_level_max', 1);
        $settings->set('bot_attack_percentage', 0);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 100);
        $settings->set('bot_mining_percentage', 0);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->research_lab = 7;
        $planet->metal = 1000000;
        $planet->crystal = 1000000;
        $planet->deuterium = 1000000;
        $planet->save();
        $player = resolve(PlayerServiceFactory::class)->make($bot->id, true);
        $player->setResearchLevel('hyperspace_technology', 3);
        $player->setResearchLevel('hyperspace_drive', 0);
        $player->setResearchLevel('energy_technology', 0);
        $player->setResearchLevel('shielding_technology', 0);
        $planetService = $player->planets->current();

        $this->assertTrue(ObjectService::objectRequirementsMet('hyperspace_drive', $planetService));
        $this->assertFalse(ObjectService::objectRequirementsMetRecursively('hyperspace_drive', $planetService));

        $result = resolve(BotService::class)->forceResourceSpend();

        $this->assertSame([], $result['errors']);
        $this->assertSame(0, ResearchQueue::where('planet_id', $planet->id)
            ->where('object_id', ObjectService::getObjectByMachineName('hyperspace_drive')->id)
            ->where('processed', 0)
            ->count());
    }

    public function testForcedProductionDoesNotBuildUnitsWithAnUnlockedDirectRequirementButLockedPrerequisite(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 1);
        $settings->set('bot_level_max', 1);
        $settings->set('bot_attack_percentage', 100);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 0);
        $settings->set('bot_mining_percentage', 0);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->shipyard = 7;
        $planet->research_lab = 7;
        $planet->metal = 1000000;
        $planet->crystal = 1000000;
        $planet->deuterium = 1000000;
        $planet->save();

        $player = resolve(PlayerServiceFactory::class)->make($bot->id, true);
        $player->setResearchLevel('hyperspace_drive', 4);
        $player->setResearchLevel('hyperspace_technology', 0);
        $planetService = $player->planets->current();

        $this->assertTrue(ObjectService::objectRequirementsMet('battle_ship', $planetService));
        $this->assertFalse(ObjectService::objectRequirementsMetRecursively('battle_ship', $planetService));

        $result = resolve(BotService::class)->forceResourceSpend();

        $this->assertSame([], $result['errors']);
        $this->assertSame(0, UnitQueue::where('planet_id', $planet->id)
            ->where('object_id', ObjectService::getObjectByMachineName('battle_ship')->id)
            ->where('processed', 0)
            ->count());
    }

    public function testMineUpgradeFromProductionSpendingUsesTheBuildingQueue(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_attack_percentage', 0);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 0);
        $settings->set('bot_mining_percentage', 100);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->metal = 1000000;
        $planet->crystal = 1000000;
        $planet->deuterium = 1000000;
        $planet->save();

        $beforeLevels = [
            'metal_mine' => (int)$planet->metal_mine,
            'crystal_mine' => (int)$planet->crystal_mine,
            'deuterium_synthesizer' => (int)$planet->deuterium_synthesizer,
        ];

        $result = resolve(BotService::class)->produceForBots();
        $planet->refresh();

        $this->assertSame([], $result['errors']);
        $this->assertGreaterThan(0, $result['produced'], json_encode([
            'planet' => $planet->only(['metal', 'crystal', 'deuterium', 'metal_production', 'crystal_production', 'deuterium_production']),
            'fields' => $planet->only(['metal_mine', 'crystal_mine', 'deuterium_synthesizer', 'solar_plant']),
            'queue' => BuildingQueue::where('planet_id', $planet->id)->get()->toArray(),
        ]));
        $this->assertSame($beforeLevels['metal_mine'], $planet->metal_mine);
        $this->assertSame($beforeLevels['crystal_mine'], $planet->crystal_mine);
        $this->assertSame($beforeLevels['deuterium_synthesizer'], $planet->deuterium_synthesizer);
        $this->assertGreaterThan(0, BuildingQueue::where('planet_id', $planet->id)
            ->where('processed', 0)
            ->count());
    }

    public function testForcedSpendingUpdatesBotResourcesBeforeChoosingAnInvestment(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_attack_percentage', 0);
        $settings->set('bot_defense_percentage', 0);
        $settings->set('bot_research_percentage', 0);
        $settings->set('bot_mining_percentage', 100);
        $settings->set('registration_planet_amount', 1);

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->metal_mine = 1;
        $planet->crystal_mine = 1;
        $planet->deuterium_synthesizer = 1;
        $planet->solar_plant = 20;
        $planet->metal = 0;
        $planet->crystal = 0;
        $planet->deuterium = 0;
        $planet->time_last_update = (int)now()->subDays(30)->timestamp;
        $planet->save();

        $result = resolve(BotService::class)->forceResourceSpend();
        $planet->refresh();

        $this->assertSame([], $result['errors']);
        $this->assertGreaterThan(0, $result['produced']);
        $this->assertTrue(
            $planet->metal_mine > 1
            || $planet->crystal_mine > 1
            || $planet->deuterium_synthesizer > 1
            || BuildingQueue::where('planet_id', $planet->id)->where('processed', 0)->exists()
        );
    }

    public function testRandomResourcesCanBeGrantedToAllBotPlanets(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 2);
        $settings->set('bot_level_max', 5);
        $settings->set('bot_resource_grant_metal_min', 3000);
        $settings->set('bot_resource_grant_metal_max', 6000);
        $settings->set('bot_resource_grant_crystal_min', 7000);
        $settings->set('bot_resource_grant_crystal_max', 8000);
        $settings->set('bot_resource_grant_deuterium_min', 9000);
        $settings->set('bot_resource_grant_deuterium_max', 10000);
        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $planet->metal = 1000;
        $planet->crystal = 1000;
        $planet->deuterium = 1000;
        $planet->metal_max = 1000;
        $planet->crystal_max = 1000;
        $planet->deuterium_max = 1000;
        $planet->save();

        $result = resolve(BotService::class)->grantRandomResourcesToBots();
        $planet->refresh();

        $this->assertSame(1, $result['bots']);
        $this->assertGreaterThanOrEqual(1, $result['planets']);
        $this->assertSame([], $result['errors']);
        $this->assertGreaterThanOrEqual(4000, $planet->metal);
        $this->assertLessThanOrEqual(7000, $planet->metal);
        $this->assertGreaterThanOrEqual(8000, $planet->crystal);
        $this->assertLessThanOrEqual(9000, $planet->crystal);
        $this->assertGreaterThanOrEqual(10000, $planet->deuterium);
        $this->assertLessThanOrEqual(11000, $planet->deuterium);

        $afterFirstClick = [
            'metal' => (float)$planet->metal,
            'crystal' => (float)$planet->crystal,
            'deuterium' => (float)$planet->deuterium,
        ];

        $secondResult = resolve(BotService::class)->grantRandomResourcesToBots();
        $planet->refresh();

        $this->assertSame([], $secondResult['errors']);
        $this->assertGreaterThan($afterFirstClick['metal'], $planet->metal);
        $this->assertGreaterThan($afterFirstClick['crystal'], $planet->crystal);
        $this->assertGreaterThan($afterFirstClick['deuterium'], $planet->deuterium);
    }

    public function testResourceGrantRangeIsIndependentFromBotSpawnLevels(): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('bot_max_count', 10);
        $settings->set('bot_level_min', 5);
        $settings->set('bot_level_max', 5);
        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $settings->set('bot_resource_grant_' . $resource . '_min', 7000);
            $settings->set('bot_resource_grant_' . $resource . '_max', 7000);
        }

        $bot = resolve(BotService::class)->spawnBot();
        $planet = Planet::where('user_id', $bot->id)->firstOrFail();
        $before = [
            'metal' => (float)$planet->metal,
            'crystal' => (float)$planet->crystal,
            'deuterium' => (float)$planet->deuterium,
        ];

        $result = resolve(BotService::class)->grantRandomResourcesToBots();
        $planet->refresh();

        $this->assertSame([], $result['errors']);
        $this->assertSame(5, (int)$planet->metal_mine);
        $this->assertSame(7000.0, (float)$planet->metal - $before['metal']);
        $this->assertSame(7000.0, (float)$planet->crystal - $before['crystal']);
        $this->assertSame(7000.0, (float)$planet->deuterium - $before['deuterium']);
    }

    /**
     * @return array<string, int>
     */
    private function validBotSettingsPayload(): array
    {
        $payload = [
            'bot_spawn_interval_days' => 7,
            'bot_attack_interval_days' => 1,
            'bot_resource_spend_interval_hours' => 72,
            'bot_resource_grant_metal_min' => 3000,
            'bot_resource_grant_metal_max' => 25000,
            'bot_resource_grant_crystal_min' => 3000,
            'bot_resource_grant_crystal_max' => 25000,
            'bot_resource_grant_deuterium_min' => 3000,
            'bot_resource_grant_deuterium_max' => 25000,
            'bot_max_count' => 20,
            'bot_inactive_days' => 90,
            'bot_attack_chance' => 75,
            'bot_level_min' => 3,
            'bot_level_max' => 25,
        ];
        foreach (BotResourceAllocation::GROUPS as $group) {
            $payload[$group['setting']] = 0;
        }

        return $payload;
    }
}
