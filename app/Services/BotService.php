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
use OGame\GameMessages\BotCycleSummary;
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
        $attackActivities = [];
        $spendingActivities = [];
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
                $attackResult = $this->runAttackRound(false);
                $result['attacks'] = $attackResult['attacks'];
                $result['errors'] = [...$result['errors'], ...$attackResult['errors']];
                $attackActivities = [...$attackActivities, ...$attackResult['activities']];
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
                $productionResult = $this->produceForBots(false);
                $result['produced'] = $productionResult['produced'];
                $result['errors'] = [...$result['errors'], ...$productionResult['errors']];
                $spendingActivities = [...$spendingActivities, ...$productionResult['activities']];
                $retryDelay = min($productionInterval, 3600);
                $lastProductionAt = $productionResult['errors'] === [] && $productionResult['produced'] > 0
                    ? $now
                    : $now - $productionInterval + $retryDelay;
                $this->settingsService->set('bot_last_production_at', $lastProductionAt);
            }
        } finally {
            $cycleLock->release();
        }

        $this->notifyBotCycleSummary($attackActivities, $spendingActivities, $result['errors']);

        return $result;
    }

    /**
     * Run one probabilistic attack round independently of the configured schedule.
     *
     * @return array{attacks: int, errors: array<string>, activities: array<string>}
     */
    public function runAttackRound(bool $sendSummary = true): array
    {
        $result = ['attacks' => 0, 'errors' => [], 'activities' => []];
        $chance = min(100, max(0, (int)$this->settingsService->get('bot_attack_chance', 75)));

        foreach (User::where('is_bot', true)->where('vacation_mode', false)->get() as $bot) {
            if (random_int(1, 100) > $chance) {
                continue;
            }

            try {
                $mission = $this->makeBotAttack($bot);
                if ($mission !== null) {
                    $result['attacks']++;
                    $result['activities'][] = sprintf(
                        '%s launched an attack from [%d:%d:%d] to [%d:%d:%d].',
                        $bot->username,
                        $mission->galaxy_from,
                        $mission->system_from,
                        $mission->position_from,
                        $mission->galaxy_to,
                        $mission->system_to,
                        $mission->position_to
                    );
                }
            } catch (Throwable $e) {
                Log::error('Bot attack round failed for bot', ['bot_id' => $bot->id, 'exception' => $e]);
                $result['errors'][] = 'Bot attack failed.';
            }
        }

        if ($sendSummary) {
            $this->notifyBotCycleSummary($result['activities'], [], $result['errors']);
        }

        return $result;
    }

    /**
     * Spend the configured share of each bot planet's stored resources on units, buildings, and research.
     *
     * @return array{produced: int, errors: array<string>, activities: array<string>}
     */
    public function produceForBots(bool $sendSummary = true): array
    {
        $result = ['produced' => 0, 'errors' => [], 'activities' => []];
        $productionLock = Cache::lock('ogamex-bot-production', 300);
        if (!$productionLock->get()) {
            $result['errors'][] = 'Bot production is already running.';
            if ($sendSummary) {
                $this->notifyBotCycleSummary([], [], $result['errors']);
            }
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
                                $allocationPercentages = BotResourceAllocation::percentages($this->settingsService);
                                $built = 0;
                                $investments = [];
                                foreach (BotResourceAllocation::GROUPS as $groupId => $group) {
                                    $percentage = $allocationPercentages[$groupId];
                                    if ($percentage <= 0) {
                                        continue;
                                    }

                                    $budget = new Resources(
                                        floor($available->metal->get() * ($percentage / 100)),
                                        floor($available->crystal->get() * ($percentage / 100)),
                                        floor($available->deuterium->get() * ($percentage / 100))
                                    );

                                    $investment = match ($group['type']) {
                                        'unit' => $this->queueUnitInvestment($bot, $planetService, $planetId, $group, $budget),
                                        'building' => $this->queueBuildingInvestment($bot, $planetService, $planetId, $group, $budget),
                                        'research' => $this->queueResearchInvestment($bot, $player, $planetService, $planetId, $group, $budget),
                                    };
                                    if ($investment !== null) {
                                        $built += $investment['produced'];
                                        $investments[] = $investment['description'];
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
                                $result['activities'][] = sprintf(
                                    'Bot %s at %s:\n%s',
                                    $bot->username,
                                    $coordinates,
                                    $action
                                );
                                Log::info('Bot resources spent', [
                                    'bot_id' => $bot->id,
                                    'bot_name' => $bot->username,
                                    'coordinates' => $coordinates,
                                    'resources_spent' => $spent,
                                    'investments' => $investments,
                                ]);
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

        if ($sendSummary) {
            $this->notifyBotCycleSummary([], $result['activities'], $result['errors']);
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

    /**
     * @param array{section: string, label: string, setting: string, legacy_setting: string, type: string, objects: list<string>} $group
     * @return array{produced: int, description: string}|null
     */
    private function queueUnitInvestment(
        User $bot,
        PlanetService $planetService,
        int $planetId,
        array $group,
        Resources $budget
    ): array|null {
        $candidates = [];
        foreach ($group['objects'] as $machineName) {
            $object = ObjectService::getObjectByMachineName($machineName);
            if (($object->type !== GameObjectType::Ship && $object->type !== GameObjectType::Defense)
                || !ObjectService::objectRequirementsMetRecursively($machineName, $planetService)
                || !ObjectService::objectCharacterClassMet($machineName, $planetService)
            ) {
                continue;
            }

            if ($this->getAffordableUnitCount($budget, $object->price->resources) > 0) {
                $candidates[] = $object;
            }
        }
        shuffle($candidates);

        foreach ($candidates as $object) {
            $maximumAmount = $this->getAffordableUnitCount($budget, $object->price->resources);
            $requestedAmount = random_int(max(1, (int)ceil($maximumAmount * 0.75)), $maximumAmount);
            try {
                $queuedAmount = resolve(UnitQueueService::class)->add($planetService, $object->id, $requestedAmount);
                if ($queuedAmount > 0) {
                    return [
                        'produced' => $queuedAmount,
                        'description' => sprintf(
                            '%s: %s - %s x %s',
                            $group['section'],
                            $group['label'],
                            $object->title,
                            AppUtil::formatNumber($queuedAmount)
                        ),
                    ];
                }
            } catch (Throwable $exception) {
                Log::warning('Bot unit production could not be queued', [
                    'bot_id' => $bot->id,
                    'planet_id' => $planetId,
                    'object' => $object->machine_name,
                    'exception' => $exception,
                ]);
            }
        }

        return null;
    }

    /**
     * @param array{section: string, label: string, setting: string, legacy_setting: string, type: string, objects: list<string>} $group
     * @return array{produced: int, description: string}|null
     */
    private function queueBuildingInvestment(
        User $bot,
        PlanetService $planetService,
        int $planetId,
        array $group,
        Resources $budget
    ): array|null {
        $buildingQueue = resolve(BuildingQueueService::class);
        $queueItems = $buildingQueue->retrieveQueueItems($planetService);
        $candidates = [];
        foreach ($group['objects'] as $machineName) {
            $object = ObjectService::getObjectByMachineName($machineName);
            if ($object->type !== GameObjectType::Building
                || !ObjectService::objectRequirementsMetRecursively($machineName, $planetService)
            ) {
                continue;
            }

            $levelAfterQueue = $planetService->getObjectLevel($machineName);
            foreach ($queueItems as $queueItem) {
                if (ObjectService::getObjectById($queueItem->object_id)->machine_name === $machineName) {
                    $levelAfterQueue = $queueItem->object_level_target;
                }
            }
            $nextLevel = $levelAfterQueue + 1;
            $price = ObjectService::getObjectRawPrice($machineName, $nextLevel);
            if ($this->getAffordableUnitCount($budget, $price) > 0) {
                $candidates[] = ['object' => $object, 'level' => $nextLevel];
            }
        }
        shuffle($candidates);

        foreach ($candidates as $candidate) {
            $object = $candidate['object'];
            $queueCountBefore = $queueItems->where('object_id', $object->id)->count();
            try {
                $buildingQueue->add($planetService, $object->id);
                $queueCountAfter = $buildingQueue->retrieveQueueItems($planetService)
                    ->where('object_id', $object->id)
                    ->count();
                if ($queueCountAfter > $queueCountBefore) {
                    return [
                        'produced' => 1,
                        'description' => sprintf(
                            '%s: %s - %s level %d',
                            $group['section'],
                            $group['label'],
                            $object->title,
                            $candidate['level']
                        ),
                    ];
                }
            } catch (Throwable $exception) {
                Log::warning('Bot building could not be queued', [
                    'bot_id' => $bot->id,
                    'planet_id' => $planetId,
                    'object' => $object->machine_name,
                    'exception' => $exception,
                ]);
            }
        }

        return null;
    }

    /**
     * @param array{section: string, label: string, setting: string, legacy_setting: string, type: string, objects: list<string>} $group
     * @return array{produced: int, description: string}|null
     */
    private function queueResearchInvestment(
        User $bot,
        PlayerService $player,
        PlanetService $planetService,
        int $planetId,
        array $group,
        Resources $budget
    ): array|null {
        $researchQueue = resolve(ResearchQueueService::class);
        $candidates = [];
        foreach ($group['objects'] as $machineName) {
            $research = ObjectService::getObjectByMachineName($machineName);
            if ($research->type !== GameObjectType::Research
                || !ObjectService::objectRequirementsMetRecursively($machineName, $planetService)
            ) {
                continue;
            }

            $queueCount = $researchQueue->activeResearchQueueItemCount($player, $research->id);
            $nextLevel = $player->getResearchLevel($machineName) + $queueCount + 1;
            $price = ObjectService::getObjectRawPrice($machineName, $nextLevel);
            if ($this->getAffordableUnitCount($budget, $price) > 0) {
                $candidates[] = ['object' => $research, 'level' => $nextLevel, 'queue_count' => $queueCount];
            }
        }
        shuffle($candidates);

        foreach ($candidates as $candidate) {
            $research = $candidate['object'];
            try {
                $researchQueue->add($player, $planetService, $research->id);
                $queueCountAfter = $researchQueue->activeResearchQueueItemCount($player, $research->id);
                if ($queueCountAfter > $candidate['queue_count']) {
                    return [
                        'produced' => 1,
                        'description' => sprintf(
                            '%s: %s - %s level %d',
                            $group['section'],
                            $group['label'],
                            $research->title,
                            $candidate['level']
                        ),
                    ];
                }
            } catch (Throwable $exception) {
                Log::warning('Bot research could not be queued', [
                    'bot_id' => $bot->id,
                    'planet_id' => $planetId,
                    'object' => $research->machine_name,
                    'exception' => $exception,
                ]);
            }
        }

        return null;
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

    /**
     * @param array<string> $attacks
     * @param array<string> $spending
     * @param array<string> $errors
     */
    private function notifyBotCycleSummary(array $attacks, array $spending, array $errors): void
    {
        $sections = [];
        if ($attacks !== []) {
            $sections[] = sprintf(
                "Attacks launched (%d):\n- %s",
                count($attacks),
                implode("\n- ", $attacks)
            );
        }
        if ($spending !== []) {
            $sections[] = sprintf(
                "Resource spending entries (%d):\n- %s",
                count($spending),
                implode("\n- ", $spending)
            );
        }
        if ($errors !== []) {
            $sections[] = "Errors:\n- " . implode("\n- ", array_unique($errors));
        }
        if ($sections === []) {
            return;
        }

        $action = implode("\n\n", $sections);
        foreach (User::role('admin')->get() as $admin) {
            try {
                $this->messageService->sendSystemMessageToPlayer(
                    $this->playerServiceFactory->make($admin->id, true),
                    BotCycleSummary::class,
                    ['action' => $action]
                );
            } catch (Throwable $exception) {
                Log::error('Bot cycle summary notification failed', [
                    'admin_id' => $admin->id,
                    'action' => $action,
                    'error' => $exception->getMessage(),
                    'exception' => $exception,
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
