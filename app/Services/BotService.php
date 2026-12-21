<?php

namespace OGame\Services;

use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OGame\Facades\AppUtil;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameMessages\BotActivity;
use OGame\GameObjects\Models\Abstracts\GameObject;
use OGame\GameObjects\Models\Enums\GameObjectType;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\Enums\PlanetType;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;
use Throwable;

class BotService
{
    private const BOT_PREFIX = '[BOT]';

    public function __construct(
        private InitialUserDataService $initialUserDataService,
        private PlayerServiceFactory $playerServiceFactory,
        private PlanetServiceFactory $planetServiceFactory,
        private FleetMissionService $fleetMissionService,
        private SettingsService $settingsService,
        private MessageService $messageService
    ) {
    }

    public function runScheduledCycle(): array
    {
        $result = ['spawned' => 0, 'attacks' => 0, 'produced' => 0, 'errors' => []];
        $now = (int)now()->timestamp;
        $cycleLock = Cache::lock('ogamex-bot-cycle', 300);
        if (!$cycleLock->get()) {
            $result['errors'][] = 'Bot cycle is already running.';
            return $result;
        }

        try {
            $this->cleanupInactiveBots();

            $lastSpawn = (int)$this->settingsService->get('bot_last_spawn_at', 0);
            $spawnIntervalDays = (int)$this->settingsService->get('bot_spawn_interval_days', 0);
            $interval = $spawnIntervalDays > 0
                ? $spawnIntervalDays * 86400
                : (int)$this->settingsService->get('bot_spawn_interval', 86400);
            if (
                (bool)(int)$this->settingsService->get('bot_spawn_enabled', 0)
                && ($now - $lastSpawn) >= max(60, $interval)
            ) {
                try {
                    $this->spawnBot();
                    $result['spawned']++;
                    $this->settingsService->set('bot_last_spawn_at', $now);
                } catch (Throwable $e) {
                    Log::error('Scheduled bot spawn failed', ['exception' => $e]);
                    $result['errors'][] = 'Bot spawn failed.';
                }
            }

            $attackIntervalDays = (int)$this->settingsService->get('bot_attack_interval_days', 0);
            $attackInterval = max(60, $attackIntervalDays > 0
                ? $attackIntervalDays * 86400
                : (int)$this->settingsService->get('bot_attack_interval', 86400));
            $lastAttackSetting = $this->settingsService->get('bot_last_attack_at', '');
            $lastAttack = $lastAttackSetting === '' ? $now - $attackInterval : (int)$lastAttackSetting;
            if (
                (bool)(int)$this->settingsService->get('bot_attack_enabled', 1)
                && ($now - $lastAttack) >= $attackInterval
            ) {
                $attackResult = $this->runAttackRound();
                $result['attacks'] = $attackResult['attacks'];
                $result['errors'] = [...$result['errors'], ...$attackResult['errors']];
                $this->settingsService->set('bot_last_attack_at', $now);
            }

            $productionIntervalHours = (int)$this->settingsService->get('bot_resource_spend_interval_hours', 0);
            $legacyProductionDays = (int)$this->settingsService->get('bot_resource_spend_interval_days', 0);
            $productionInterval = $productionIntervalHours > 0
                ? $productionIntervalHours * 3600
                : ($legacyProductionDays > 0
                    ? $legacyProductionDays * 86400
                    : (int)$this->settingsService->get('bot_production_interval', 259200));
            $productionInterval = max(3600, $productionInterval);
            $lastProductionSetting = $this->settingsService->get('bot_last_production_at', '');
            $lastProduction = $lastProductionSetting === ''
                ? $now - $productionInterval
                : (int)$lastProductionSetting;
            if (($now - $lastProduction) >= $productionInterval) {
                $productionResult = $this->produceForBots();
                $result['produced'] = $productionResult['produced'];
                $result['errors'] = [...$result['errors'], ...$productionResult['errors']];
                $retryDelay = min($productionInterval, 3600);
                $lastProductionAt = $productionResult['errors'] === [] && $productionResult['produced'] > 0
                    ? $now
                    : $now - $productionInterval + $retryDelay;
                $this->settingsService->set('bot_last_production_at', $lastProductionAt);
            }
        } finally {
            $cycleLock->release();
        }

        return $result;
    }

    /**
     * Run one probabilistic attack round independently of the configured schedule.
     *
     * @return array{attacks: int, errors: array<string>}
     */
    public function runAttackRound(): array
    {
        $result = ['attacks' => 0, 'errors' => []];
        $chance = min(100, max(0, (int)$this->settingsService->get('bot_attack_chance', 75)));

        foreach (User::where('is_bot', true)->where('vacation_mode', false)->get() as $bot) {
            if (random_int(1, 100) > $chance) {
                continue;
            }

            try {
                if ($this->makeBotAttack($bot) !== null) {
                    $result['attacks']++;
                }
            } catch (Throwable $e) {
                Log::error('Bot attack round failed for bot', ['bot_id' => $bot->id, 'exception' => $e]);
                $result['errors'][] = 'Bot attack failed.';
            }
        }

        return $result;
    }

    /**
     * Spend the configured share of each bot planet's stored resources on units, buildings, and research.
     *
     * @return array{produced: int, errors: array<string>}
     */
    public function produceForBots(): array
    {
        $result = ['produced' => 0, 'errors' => []];
        $productionLock = Cache::lock('ogamex-bot-production', 300);
        if (!$productionLock->get()) {
            $result['errors'][] = 'Bot production is already running.';
            return $result;
        }

        try {
            $bots = User::where('is_bot', true)->where('vacation_mode', false)->get();
            foreach ($bots as $bot) {
                try {
                    $player = $this->playerServiceFactory->make($bot->id, true);
                    foreach ($player->planets->allPlanets() as $planetService) {
                        $planetId = $planetService->getPlanetId();
                        try {
                            $planet = Planet::whereKey($planetId)->first();
                            if ($planet === null || (int)$planet->destroyed !== 0) {
                                continue;
                            }

                            $planetService->setPlanet($planet);
                            $planetService->updateResourceProductionStats();
                            $planetService->updateResourceStorageStats();
                            $planetService->update();
                            $production = DB::transaction(function () use ($bot, $planetService, $planetId, $player): array {
                                $planet = Planet::whereKey($planetId)->lockForUpdate()->first();
                                if ($planet === null || (int)$planet->destroyed !== 0) {
                                    return [
                                        'produced' => 0,
                                        'spent' => ['metal' => 0, 'crystal' => 0, 'deuterium' => 0],
                                        'investments' => [],
                                    ];
                                }

                                $planetService->setPlanet($planet);
                                $available = $planetService->getResources();
                                $legacyMilitaryPercentage = (int)$this->settingsService->get('bot_attack_defense_percentage', 30);
                                $attackPercentage = min(100, max(0, (int)$this->settingsService->get('bot_attack_percentage', $legacyMilitaryPercentage)));
                                $defensePercentage = min(100, max(0, (int)$this->settingsService->get('bot_defense_percentage', 0)));
                                $researchPercentage = min(100, max(0, (int)$this->settingsService->get('bot_research_percentage', 10)));
                                $miningPercentage = min(100, max(0, (int)$this->settingsService->get('bot_mining_percentage', 10)));
                                $built = 0;
                                $investments = [];
                                foreach ([
                                    ['Attack ships', ObjectService::getShipObjects(), $attackPercentage],
                                    ['Defense', ObjectService::getDefenseObjects(), $defensePercentage],
                                ] as [$category, $objects, $percentage]) {
                                    $budget = new Resources(
                                        floor($available->metal->get() * ($percentage / 100)),
                                        floor($available->crystal->get() * ($percentage / 100)),
                                        floor($available->deuterium->get() * ($percentage / 100))
                                    );
                                    $objects = array_values(array_filter(
                                        $objects,
                                        fn (GameObject $object): bool => ObjectService::objectRequirementsMetRecursively($object->machine_name, $planetService)
                                            && ObjectService::objectCharacterClassMet($object->machine_name, $planetService)
                                    ));
                                    shuffle($objects);

                                    foreach ($objects as $object) {
                                        $price = $object->price->resources;
                                        $amount = $this->getAffordableUnitCount($budget, $price);
                                        if ($amount < 1) {
                                            continue;
                                        }

                                        $amount = random_int(max(1, (int)ceil($amount * 0.75)), $amount);
                                        try {
                                            $queuedAmount = resolve(UnitQueueService::class)->add($planetService, $object->id, $amount);
                                            if ($queuedAmount > 0) {
                                                $queuedCost = new Resources(
                                                    $price->metal->get() * $queuedAmount,
                                                    $price->crystal->get() * $queuedAmount,
                                                    $price->deuterium->get() * $queuedAmount
                                                );
                                                $budget->metal->set($budget->metal->get() - $queuedCost->metal->get());
                                                $budget->crystal->set($budget->crystal->get() - $queuedCost->crystal->get());
                                                $budget->deuterium->set($budget->deuterium->get() - $queuedCost->deuterium->get());
                                                $built += $queuedAmount;
                                                $investments[] = sprintf(
                                                    '%s: %s x %s',
                                                    $category,
                                                    $object->title,
                                                    AppUtil::formatNumber($queuedAmount)
                                                );
                                            }
                                        } catch (Throwable $e) {
                                            Log::warning('Bot unit production could not be queued', [
                                                'bot_id' => $bot->id,
                                                'planet_id' => $planetId,
                                                'object' => $object->machine_name,
                                                'exception' => $e,
                                            ]);
                                        }
                                    }
                                }

                                if ($miningPercentage > 0) {
                                    $miningBudget = new Resources(
                                        floor($available->metal->get() * ($miningPercentage / 100)),
                                        floor($available->crystal->get() * ($miningPercentage / 100)),
                                        floor($available->deuterium->get() * ($miningPercentage / 100))
                                    );
                                    $mineFields = ['metal_mine', 'crystal_mine', 'deuterium_synthesizer'];
                                    shuffle($mineFields);
                                    foreach ($mineFields as $mineField) {
                                        $buildingQueue = resolve(BuildingQueueService::class);
                                        $mine = ObjectService::getObjectByMachineName($mineField);
                                        $queueItems = $buildingQueue->retrieveQueueItems($planetService);
                                        $levelAfterQueue = $planetService->getObjectLevel($mineField);
                                        foreach ($queueItems as $queueItem) {
                                            if (ObjectService::getObjectById($queueItem->object_id)->machine_name === $mineField) {
                                                $levelAfterQueue = $queueItem->object_level_target;
                                            }
                                        }
                                        $minePrice = ObjectService::getObjectRawPrice($mineField, $levelAfterQueue + 1);
                                        if ($this->getAffordableUnitCount($miningBudget, $minePrice) < 1) {
                                            continue;
                                        }

                                        $queueCountBefore = $queueItems->where('object_id', $mine->id)->count();
                                        try {
                                            if (!ObjectService::objectRequirementsMetRecursively($mineField, $planetService)) {
                                                continue;
                                            }
                                            $buildingQueue->add($planetService, $mine->id);
                                            $queueCountAfter = $buildingQueue->retrieveQueueItems($planetService)
                                                ->where('object_id', $mine->id)
                                                ->count();
                                            if ($queueCountAfter > $queueCountBefore) {
                                                $built++;
                                                $investments[] = sprintf(
                                                    'Mining: %s level %d',
                                                    $mine->title,
                                                    $levelAfterQueue + 1
                                                );
                                                break;
                                            }
                                        } catch (Throwable $e) {
                                            Log::warning('Bot mine upgrade could not be queued', [
                                                'bot_id' => $bot->id,
                                                'planet_id' => $planetId,
                                                'object' => $mineField,
                                                'exception' => $e,
                                            ]);
                                        }
                                    }
                                }

                                if ($researchPercentage > 0) {
                                    $researchBudget = new Resources(
                                        floor($available->metal->get() * ($researchPercentage / 100)),
                                        floor($available->crystal->get() * ($researchPercentage / 100)),
                                        floor($available->deuterium->get() * ($researchPercentage / 100))
                                    );
                                    $researchObjects = array_values(array_filter(
                                        ObjectService::getResearchObjects(),
                                        fn (GameObject $research): bool => ObjectService::objectRequirementsMetRecursively(
                                            $research->machine_name,
                                            $planetService
                                        )
                                    ));
                                    shuffle($researchObjects);
                                    $researchQueue = resolve(ResearchQueueService::class);
                                    foreach ($researchObjects as $research) {
                                        $queueCountBefore = $researchQueue->activeResearchQueueItemCount($player, $research->id);
                                        $nextLevel = $player->getResearchLevel($research->machine_name) + $queueCountBefore + 1;
                                        $researchPrice = ObjectService::getObjectRawPrice($research->machine_name, $nextLevel);
                                        if ($this->getAffordableUnitCount($researchBudget, $researchPrice) < 1) {
                                            continue;
                                        }

                                        try {
                                            $researchQueue->add($player, $planetService, $research->id);
                                            $queueCountAfter = $researchQueue->activeResearchQueueItemCount($player, $research->id);
                                            if ($queueCountAfter > $queueCountBefore) {
                                                $built++;
                                                $investments[] = sprintf(
                                                    'Research: %s level %d',
                                                    $research->title,
                                                    $nextLevel
                                                );
                                                break;
                                            }
                                        } catch (Throwable $e) {
                                            Log::warning('Bot research could not be queued', [
                                                'bot_id' => $bot->id,
                                                'planet_id' => $planetId,
                                                'object' => $research->machine_name,
                                                'exception' => $e,
                                            ]);
                                        }
                                    }
                                }

                                if ($built > 0) {
                                    $planet->save();
                                }

                                $remaining = $planetService->getResources();
                                return [
                                    'produced' => $built,
                                    'spent' => [
                                        'metal' => max(0, $available->metal->get() - $remaining->metal->get()),
                                        'crystal' => max(0, $available->crystal->get() - $remaining->crystal->get()),
                                        'deuterium' => max(0, $available->deuterium->get() - $remaining->deuterium->get()),
                                    ],
                                    'investments' => $investments,
                                ];
                            }, 3);

                            $produced = $production['produced'];
                            if ($produced > 0) {
                                $result['produced'] += $produced;
                                User::whereKey($bot->id)->update([
                                    'bot_last_action_at' => now(),
                                    'time' => (string)now()->timestamp,
                                ]);
                            }
                            $spent = $production['spent'];
                            if (array_sum($spent) > 0) {
                                $coordinates = sprintf('[%d:%d:%d]', $planet->galaxy, $planet->system, $planet->planet);
                                $action = sprintf(
                                    'Resources spent: Metal %s, Crystal %s, Deuterium %s.',
                                    AppUtil::formatNumber($spent['metal']),
                                    AppUtil::formatNumber($spent['crystal']),
                                    AppUtil::formatNumber($spent['deuterium'])
                                );
                                $investments = $production['investments'];
                                if ($investments !== []) {
                                    $action .= "\nInvestments:\n- " . implode("\n- ", $investments);
                                }
                                Log::info('Bot resources spent', [
                                    'bot_id' => $bot->id,
                                    'bot_name' => $bot->username,
                                    'coordinates' => $coordinates,
                                    'resources_spent' => $spent,
                                    'investments' => $investments,
                                ]);
                                $this->notifyAdmins($bot->username, $coordinates, $action);
                            }
                        } catch (Throwable $e) {
                            Log::error('Bot production failed for planet', [
                                'bot_id' => $bot->id,
                                'planet_id' => $planetId,
                                'error' => $e->getMessage(),
                                'exception' => $e,
                            ]);
                            $result['errors'][] = 'Bot production failed.';
                        }
                    }
                } catch (Throwable $e) {
                    Log::error('Bot production failed', [
                        'bot_id' => $bot->id,
                        'error' => $e->getMessage(),
                        'exception' => $e,
                    ]);
                    $result['errors'][] = 'Bot production failed.';
                }
            }
        } finally {
            $productionLock->release();
        }

        return $result;
    }

    /**
     * Force one resource-spending cycle independently of the configured schedule.
     */
    public function forceResourceSpend(): array
    {
        return $this->produceForBots();
    }

    /**
     * Add randomized resources to every active bot planet, based on the configured grant range.
     *
     * @return array{bots: int, planets: int, resources_added: array{metal: float, crystal: float, deuterium: float}, errors: array<string>}
     */
    public function grantRandomResourcesToBots(): array
    {
        $result = [
            'bots' => 0,
            'planets' => 0,
            'resources_added' => ['metal' => 0, 'crystal' => 0, 'deuterium' => 0],
            'errors' => [],
        ];
        $grantLock = Cache::lock('ogamex-bot-resource-grant', 300);
        if (!$grantLock->get()) {
            $result['errors'][] = 'Bot resource grant is already running.';
            return $result;
        }

        try {
            $bots = User::where('is_bot', true)->where('vacation_mode', false)->get();
            foreach ($bots as $bot) {
                try {
                    $grantedForBot = false;
                    $player = $this->playerServiceFactory->make($bot->id, true);
                    $legacyMinimumGrant = (int)$this->settingsService->get('bot_resource_grant_min', 3000);
                    $legacyMaximumGrant = (int)$this->settingsService->get('bot_resource_grant_max', 25000);
                    $grantRanges = [];
                    foreach (['metal', 'crystal', 'deuterium'] as $resource) {
                        $minimum = max(0, (int)$this->settingsService->get(
                            'bot_resource_grant_' . $resource . '_min',
                            $legacyMinimumGrant
                        ));
                        $maximum = max($minimum, (int)$this->settingsService->get(
                            'bot_resource_grant_' . $resource . '_max',
                            $legacyMaximumGrant
                        ));
                        $grantRanges[$resource] = [$minimum, $maximum];
                    }
                    foreach ($player->planets->allPlanets() as $planetService) {
                        DB::transaction(function () use ($planetService, $grantRanges, &$result, &$grantedForBot): void {
                            $planet = Planet::whereKey($planetService->getPlanetId())->lockForUpdate()->first();
                            if ($planet === null || (int)$planet->destroyed !== 0) {
                                return;
                            }

                            $metal = random_int($grantRanges['metal'][0], $grantRanges['metal'][1]);
                            $crystal = random_int($grantRanges['crystal'][0], $grantRanges['crystal'][1]);
                            $deuterium = random_int($grantRanges['deuterium'][0], $grantRanges['deuterium'][1]);

                            $oldMetal = (float)$planet->metal;
                            $oldCrystal = (float)$planet->crystal;
                            $oldDeuterium = (float)$planet->deuterium;

                            $planet->metal = $oldMetal + $metal;
                            $planet->crystal = $oldCrystal + $crystal;
                            $planet->deuterium = $oldDeuterium + $deuterium;
                            $planet->save();

                            $result['resources_added']['metal'] += (float)$planet->metal - $oldMetal;
                            $result['resources_added']['crystal'] += (float)$planet->crystal - $oldCrystal;
                            $result['resources_added']['deuterium'] += (float)$planet->deuterium - $oldDeuterium;
                            $result['planets']++;
                            $grantedForBot = true;
                        });
                    }
                    if ($grantedForBot) {
                        $result['bots']++;
                        User::whereKey($bot->id)->update([
                            'bot_last_action_at' => now(),
                            'time' => (string)now()->timestamp,
                        ]);
                    }
                } catch (Throwable $e) {
                    Log::error('Random bot resource grant failed', ['bot_id' => $bot->id, 'exception' => $e]);
                    $result['errors'][] = 'Bot resource grant failed.';
                }
            }
        } finally {
            $grantLock->release();
        }

        return $result;
    }

    private function getAffordableUnitCount(Resources $budget, Resources $price): int
    {
        $limits = [];
        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $unitPrice = $price->{$resource}->get();
            if ($unitPrice > 0) {
                $limits[] = (int)floor($budget->{$resource}->get() / $unitPrice);
            }
        }

        return $limits === [] ? 0 : min($limits);
    }

    public function spawnBot(): User
    {
        $spawnLock = Cache::lock('ogamex-bot-spawn', 60);
        if (!$spawnLock->get()) {
            throw new Exception('Bot spawn is already running.');
        }

        try {
            $maxBots = max(0, (int)$this->settingsService->get('bot_max_count', 20));
            if ($maxBots === 0 || User::where('is_bot', true)->count() >= $maxBots) {
                throw new Exception('Bot limit reached.');
            }

            $bot = DB::transaction(function (): User {
                $name = $this->generateName();
                $bot = User::create([
                    'username' => $name,
                    'email' => strtolower(Str::random(20)) . '@bot.local',
                    'password' => Hash::make(Str::random(40)),
                    'lang' => 'en',
                ]);
                $bot->is_bot = true;
                $bot->first_login = false;
                $bot->bot_last_action_at = now();
                $bot->time = (string)now()->timestamp;
                $bot->register_ip = '127.0.0.1';
                $bot->save();

                $this->initialUserDataService->createFor($bot);

                $minLevel = max(0, (int)$this->settingsService->get('bot_level_min', 3));
                $maxLevel = max($minLevel, (int)$this->settingsService->get('bot_level_max', 25));
                $level = random_int($minLevel, $maxLevel);

                $planet = Planet::where('user_id', $bot->id)->first();
                if ($planet === null) {
                    throw new Exception('Bot planet could not be created.');
                }

                $planet->name = 'Bot Colony';
                $planet->metal = random_int(5000, 500000);
                $planet->crystal = random_int(3000, 300000);
                $planet->deuterium = random_int(1000, 150000);
                $objectLevels = [
                    'metal_mine' => random_int($minLevel, $level),
                    'crystal_mine' => random_int($minLevel, max($minLevel, (int)($level * 0.8))),
                    'deuterium_synthesizer' => random_int($minLevel, max($minLevel, (int)($level * 0.6))),
                    'solar_plant' => random_int($minLevel, max($minLevel, $level)),
                    'robot_factory' => random_int(1, min(10, max(1, $level))),
                    'shipyard' => random_int(1, min(12, max(1, (int)ceil($level / 2)))),
                    'research_lab' => random_int(1, min(12, max(1, (int)ceil($level / 2)))),
                ];

                $shipNames = ['light_fighter', 'heavy_fighter', 'cruiser', 'battle_ship', 'bomber', 'destroyer', 'small_cargo', 'large_cargo', 'recycler'];
                foreach ($shipNames as $shipName) {
                    $objectLevels[$shipName] = random_int(0, max(1, $level * 4));
                }

                $researchLevels = [];
                foreach (ObjectService::getResearchObjects() as $research) {
                    $researchLevels[$research->machine_name] = random_int(0, min($level, 12));
                }

                $generatedObjects = [
                    ...array_keys(array_filter($objectLevels, static fn (int $objectLevel): bool => $objectLevel > 0)),
                    ...array_keys(array_filter($researchLevels, static fn (int $researchLevel): bool => $researchLevel > 0)),
                ];
                foreach ($generatedObjects as $machineName) {
                    foreach (ObjectService::getRecursiveRequirements($machineName) as $requirementName => $requiredLevel) {
                        $requirement = ObjectService::getObjectByMachineName($requirementName);
                        if ($requirement->type === GameObjectType::Research) {
                            $researchLevels[$requirementName] = max($researchLevels[$requirementName] ?? 0, $requiredLevel);
                        } else {
                            $objectLevels[$requirementName] = max($objectLevels[$requirementName] ?? 0, $requiredLevel);
                        }
                    }
                }

                foreach ($objectLevels as $machineName => $objectLevel) {
                    $planet->{$machineName} = $objectLevel;
                }
                $planet->save();

                $player = $this->playerServiceFactory->make($bot->id, true);
                foreach ($researchLevels as $machineName => $researchLevel) {
                    $player->setResearchLevel($machineName, $researchLevel);
                }

                return $bot;
            });

            $bot = $bot->refresh();
        } finally {
            $spawnLock->release();
        }

        $planet = Planet::where('user_id', $bot->id)->first();
        if ($planet === null) {
            throw new Exception('Bot planet could not be created.');
        }
        $coordinates = sprintf('[%d:%d:%d]', $planet->galaxy, $planet->system, $planet->planet);
        $buildingLevels = [];
        foreach ([...ObjectService::getBuildingObjects(), ...ObjectService::getStationObjects()] as $building) {
            $buildingLevels[] = sprintf('%s: %d', $building->title, (int)$planet->{$building->machine_name});
        }
        $action = "Bot created. Building levels:\n- " . implode("\n- ", $buildingLevels);
        Log::info('Bot created', [
            'bot_id' => $bot->id,
            'bot_name' => $bot->username,
            'coordinates' => $coordinates,
            'building_levels' => $buildingLevels,
        ]);
        $this->notifyAdmins(
            $bot->username,
            $coordinates,
            $action
        );

        $player = $this->playerServiceFactory->make($bot->id, true);
        $highscoreService = resolve(HighscoreService::class);
        Highscore::updateOrCreate(['player_id' => $bot->id], [
            'general' => $highscoreService->getPlayerScore($player),
            'economy' => $highscoreService->getPlayerScoreEconomy($player),
            'research' => $highscoreService->getPlayerScoreResearch($player),
            'military' => $highscoreService->getPlayerScoreMilitary($player),
        ]);
        Cache::forget('highscore-player-count-0');
        Cache::forget('highscore-player-count-1');
        foreach (['general', 'economy', 'research', 'military'] as $type) {
            for ($page = 1; $page <= 100; $page++) {
                Cache::forget(sprintf('highscores-%s-%d-0', $type, $page));
                Cache::forget(sprintf('highscores-%s-%d-1', $type, $page));
            }
        }

        return $bot->refresh();
    }

    public function makeBotAttack(User $bot, PlanetService|null $originPlanet = null): FleetMission|null
    {
        $attackLock = Cache::lock('ogamex-bot-attack-' . $bot->id, 120);
        if (!$attackLock->get()) {
            return null;
        }

        try {
            $player = $this->playerServiceFactory->make($bot->id, true);
            $originPlanet ??= $player->planets->current();
            if ($originPlanet === null) {
                return null;
            }

            $candidates = Planet::query()
                ->where('destroyed', false)
                ->where('planet_type', PlanetType::Planet->value)
                ->where('user_id', '!=', $bot->id)
                ->inRandomOrder()
                ->limit(100)
                ->get();
            $targetUsers = User::query()
                ->whereIn('id', $candidates->pluck('user_id')->unique())
                ->get()
                ->keyBy('id');
            $attackProtectionService = resolve(AttackProtectionService::class);

            $units = new UnitCollection();
            foreach (ObjectService::getShipObjects() as $ship) {
                if ($ship->machine_name === 'solar_satellite') {
                    continue;
                }
                $available = (int)$originPlanet->getObjectAmount($ship->machine_name);
                if ($available > 0) {
                    $units->addUnit($ship, $available);
                }
            }
            if (count($units->units) === 0) {
                return null;
            }

            $fuelCapacity = $units->getTotalFuelCapacity($player);
            $availableDeuterium = $originPlanet->getResources()->deuterium->get();
            $target = null;
            $targetCoordinate = null;
            foreach ($candidates as $candidate) {
                $targetUser = $targetUsers->get($candidate->user_id);
                if (
                    $targetUser === null
                    || (bool)$targetUser->vacation_mode
                    || $attackProtectionService->isPlayerProtected($targetUser->id)
                ) {
                    continue;
                }

                $targetPlayer = $this->playerServiceFactory->make($targetUser->id, true);
                if ($targetPlayer->isNewbie($player) || $targetPlayer->isStrong($player)) {
                    continue;
                }

                $coordinate = new Coordinate($candidate->galaxy, $candidate->system, $candidate->planet);
                $consumption = $this->fleetMissionService->calculateConsumption($originPlanet, $units, $coordinate, 0, 100);
                if ($consumption > $fuelCapacity || $consumption > $availableDeuterium) {
                    continue;
                }

                $target = $candidate;
                $targetCoordinate = $coordinate;
                break;
            }
            if ($target === null || $targetCoordinate === null) {
                return null;
            }

            $mission = $this->fleetMissionService->createNewFromPlanet(
                $originPlanet,
                $targetCoordinate,
                PlanetType::Planet,
                1,
                $units,
                new Resources(),
                100
            );

            User::whereKey($bot->id)->update([
                'bot_last_action_at' => now(),
                'time' => (string)now()->timestamp,
            ]);
            $this->notifyAdmins(
                $bot->username,
                '[' . $target->galaxy . ':' . $target->system . ':' . $target->planet . ']',
                'Bot launched an attack.'
            );

            return $mission;
        } finally {
            $attackLock->release();
        }
    }

    public function cleanupInactiveBots(): int
    {
        // Bots are intentionally retained in this non-destructive cleanup so game
        // references and historical fleet data remain intact. Inactive bots are
        // detached from planets and put into vacation mode for later retention cleanup.
        $days = max(1, (int)$this->settingsService->get('bot_inactive_days', 90));
        $bots = User::where('is_bot', true)
            ->where(function ($query) use ($days) {
                $query->whereNull('bot_last_action_at')
                    ->orWhere('bot_last_action_at', '<', now()->subDays($days));
            })
            ->get();

        $removed = 0;
        foreach ($bots as $bot) {
            DB::transaction(function () use ($bot, &$removed) {
                Planet::where('user_id', $bot->id)->update([
                    'destroyed' => now()->timestamp,
                ]);
                $bot->vacation_mode = true;
                $bot->save();
                $removed++;
            });
        }
        return $removed;
    }

    private function notifyAdmins(string $botName, string $coordinates, string $action): void
    {
        foreach (User::role('admin')->get() as $admin) {
            try {
                $this->messageService->sendSystemMessageToPlayer(
                    $this->playerServiceFactory->make($admin->id, true),
                    BotActivity::class,
                    [
                        'bot_name' => $botName,
                        'coordinates' => $coordinates,
                        'action' => $action,
                    ]
                );
            } catch (Throwable $e) {
                Log::error('Bot activity notification failed', [
                    'admin_id' => $admin->id,
                    'bot_name' => $botName,
                    'coordinates' => $coordinates,
                    'action' => $action,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        }
    }

    private function generateName(): string
    {
        $names = ['Zoomer', 'Zork', 'Blaster', 'Nova', 'Raptor', 'Vortex', 'Orion', 'Cipher', 'NovaX', 'Kraken'];
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $name = self::BOT_PREFIX . ' ' . $names[array_rand($names)] . '-' . random_int(100, 999);
            if (!User::where('username', $name)->exists()) {
                return $name;
            }
        }
        return self::BOT_PREFIX . ' ' . Str::random(12);
    }
}
