<?php

namespace OGame\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use OGame\Factories\PlayerServiceFactory;
use OGame\Http\Controllers\OGameController;
use OGame\Models\Planet;
use OGame\Models\User;
use OGame\Services\BotResourceAllocation;
use OGame\Services\BotService;
use OGame\Services\SettingsService;
use Throwable;

class BotSettingsController extends OGameController
{
    public function index(SettingsService $settingsService): View
    {
        $bots = User::where('is_bot', true)->with('highscore')->orderBy('username')->get();
        $botLocations = Planet::whereIn('user_id', $bots->modelKeys())
            ->where('destroyed', 0)
            ->orderByRaw('CASE WHEN id = user_id THEN 1 ELSE 0 END DESC')
            ->get(['id', 'user_id', 'galaxy', 'system', 'planet', 'name'])
            ->groupBy('user_id');

        $spawnSeconds = (int)$settingsService->get('bot_spawn_interval', 604800);
        $attackSeconds = (int)$settingsService->get('bot_attack_interval', 86400);
        $productionSeconds = (int)$settingsService->get('bot_production_interval', 259200);
        $legacyProductionDays = (int)$settingsService->get('bot_resource_spend_interval_days', 0);
        $legacyGrantMin = (int)$settingsService->get('bot_resource_grant_min', 3000);
        $legacyGrantMax = (int)$settingsService->get('bot_resource_grant_max', 25000);
        $allocationPercentages = BotResourceAllocation::percentages($settingsService);
        $allocationGroups = [];
        foreach (BotResourceAllocation::GROUPS as $id => $group) {
            $allocationGroups[$group['section']][] = [
                'label' => $group['label'],
                'setting' => $group['setting'],
                'percentage' => $allocationPercentages[$id],
            ];
        }

        return view('ingame.admin.botsettings')->with([
            'bot_spawn_enabled' => (bool)(int)$settingsService->get('bot_spawn_enabled', 0),
            'bot_spawn_interval_days' => (int)$settingsService->get('bot_spawn_interval_days', max(1, (int)round($spawnSeconds / 86400))),
            'bot_max_count' => (int)$settingsService->get('bot_max_count', 20),
            'bot_inactive_days' => (int)$settingsService->get('bot_inactive_days', 90),
            'bot_attack_enabled' => (bool)(int)$settingsService->get('bot_attack_enabled', 1),
            'bot_attack_interval_days' => (int)$settingsService->get('bot_attack_interval_days', max(1, (int)round($attackSeconds / 86400))),
            'bot_attack_chance' => (int)$settingsService->get('bot_attack_chance', 75),
            'bot_resource_spend_interval_hours' => max(1, (int)$settingsService->get(
                'bot_resource_spend_interval_hours',
                max(1, $legacyProductionDays > 0
                    ? $legacyProductionDays * 24
                    : (int)round($productionSeconds / 3600))
            )),
            'bot_resource_grant_metal_min' => (int)$settingsService->get('bot_resource_grant_metal_min', $legacyGrantMin),
            'bot_resource_grant_metal_max' => (int)$settingsService->get('bot_resource_grant_metal_max', $legacyGrantMax),
            'bot_resource_grant_crystal_min' => (int)$settingsService->get('bot_resource_grant_crystal_min', $legacyGrantMin),
            'bot_resource_grant_crystal_max' => (int)$settingsService->get('bot_resource_grant_crystal_max', $legacyGrantMax),
            'bot_resource_grant_deuterium_min' => (int)$settingsService->get('bot_resource_grant_deuterium_min', $legacyGrantMin),
            'bot_resource_grant_deuterium_max' => (int)$settingsService->get('bot_resource_grant_deuterium_max', $legacyGrantMax),
            'bot_allocation_groups' => $allocationGroups,
            'bot_level_min' => (int)$settingsService->get('bot_level_min', 3),
            'bot_level_max' => (int)$settingsService->get('bot_level_max', 25),
            'bots' => $bots,
            'botLocations' => $botLocations,
        ]);
    }

    public function update(Request $request, SettingsService $settingsService): RedirectResponse
    {
        $allocationRules = [];
        foreach (BotResourceAllocation::GROUPS as $group) {
            $allocationRules[$group['setting']] = ['required', 'integer', 'min:0', 'max:100'];
        }

        $validated = $request->validate([
            'bot_spawn_interval_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'bot_attack_interval_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'bot_resource_spend_interval_hours' => ['required', 'integer', 'min:1', 'max:87600'],
            'bot_resource_grant_metal_min' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'bot_resource_grant_metal_max' => ['required', 'integer', 'min:0', 'max:1000000000', 'gte:bot_resource_grant_metal_min'],
            'bot_resource_grant_crystal_min' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'bot_resource_grant_crystal_max' => ['required', 'integer', 'min:0', 'max:1000000000', 'gte:bot_resource_grant_crystal_min'],
            'bot_resource_grant_deuterium_min' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'bot_resource_grant_deuterium_max' => ['required', 'integer', 'min:0', 'max:1000000000', 'gte:bot_resource_grant_deuterium_min'],
            'bot_max_count' => ['required', 'integer', 'min:0', 'max:1000'],
            'bot_inactive_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'bot_attack_chance' => ['required', 'integer', 'min:0', 'max:100'],
            'bot_level_min' => ['required', 'integer', 'min:0', 'max:100'],
            'bot_level_max' => ['required', 'integer', 'min:1', 'max:100', 'gte:bot_level_min'],
        ] + $allocationRules);

        $allocationTotal = array_sum(array_map(
            static fn (array $group): int => (int)$validated[$group['setting']],
            BotResourceAllocation::GROUPS
        ));
        if ($allocationTotal > 100) {
            throw ValidationException::withMessages([
                'bot_resource_allocation_total' => 'The combined bot resource allocation cannot exceed 100%.',
            ]);
        }

        $spawnDays = (int)request('bot_spawn_interval_days', 7);
        $attackDays = (int)request('bot_attack_interval_days', 1);
        $productionHours = (int)request('bot_resource_spend_interval_hours', 72);

        $settingsService->set('bot_spawn_enabled', request('bot_spawn_enabled', 0));
        $settingsService->set('bot_spawn_interval_days', $spawnDays);
        $settingsService->set('bot_spawn_interval', $spawnDays * 86400);
        $settingsService->set('bot_max_count', (int)request('bot_max_count', 20));
        $settingsService->set('bot_inactive_days', (int)request('bot_inactive_days', 90));
        $settingsService->set('bot_attack_enabled', request('bot_attack_enabled', 0));
        $settingsService->set('bot_attack_interval_days', $attackDays);
        $settingsService->set('bot_attack_interval', $attackDays * 86400);
        $settingsService->set('bot_attack_chance', (int)request('bot_attack_chance', 75));
        $settingsService->set('bot_resource_spend_interval_hours', $productionHours);
        $settingsService->set('bot_production_interval', $productionHours * 3600);
        foreach (['metal', 'crystal', 'deuterium'] as $resource) {
            $settingsService->set(
                'bot_resource_grant_' . $resource . '_min',
                (int)request('bot_resource_grant_' . $resource . '_min', 3000)
            );
            $settingsService->set(
                'bot_resource_grant_' . $resource . '_max',
                (int)request('bot_resource_grant_' . $resource . '_max', 25000)
            );
        }
        foreach (BotResourceAllocation::GROUPS as $group) {
            $settingsService->set($group['setting'], (int)$validated[$group['setting']]);
        }
        $settingsService->set('bot_level_min', (int)request('bot_level_min', 3));
        $settingsService->set('bot_level_max', (int)request('bot_level_max', 25));

        return redirect()->route('admin.botsettings.index')->with('success', __('Changes saved!'));
    }

    public function runBotSpawn(BotService $botService): RedirectResponse
    {
        try {
            $bot = $botService->spawnBot();
            return redirect()->route('admin.botsettings.index')->with('success', __('t_ingame.admin.bot_spawn_success', ['bot' => $bot->username]));
        } catch (Throwable $exception) {
            Log::error('Manual bot spawn failed', ['exception' => $exception]);
            return redirect()->route('admin.botsettings.index')->with('error', __('t_ingame.admin.bot_spawn_error'));
        }
    }

    public function runBotAttackRound(BotService $botService): RedirectResponse
    {
        try {
            $result = $botService->runAttackRound();
            if ($result['errors'] !== []) {
                return redirect()->route('admin.botsettings.index')->with('error', __('t_ingame.admin.bot_attack_error'));
            }
            return redirect()->route('admin.botsettings.index')->with('success', __('t_ingame.admin.bot_attack_success', ['attacks' => $result['attacks']]));
        } catch (Throwable $exception) {
            Log::error('Manual bot attack round failed', ['exception' => $exception]);
            return redirect()->route('admin.botsettings.index')->with('error', __('t_ingame.admin.bot_attack_error'));
        }
    }

    public function runBotResourceSpend(BotService $botService): RedirectResponse
    {
        try {
            $result = $botService->forceResourceSpend();
            if ($result['errors'] !== []) {
                return redirect()->route('admin.botsettings.index')->with(
                    'error',
                    'Bot resource spending could not be completed: ' . implode(' ', array_unique($result['errors']))
                );
            }
            if ($result['produced'] === 0) {
                return redirect()->route('admin.botsettings.index')->with(
                    'error',
                    'No bot construction could be queued. Check that bots are active, have enough resources, a non-zero spending allocation, and available queues and prerequisites.'
                );
            }
            return redirect()->route('admin.botsettings.index')->with('success', sprintf('Bot resource spending forced: %d items/levels produced.', $result['produced']));
        } catch (Throwable $exception) {
            Log::error('Manual bot resource spending failed', ['exception' => $exception]);
            return redirect()->route('admin.botsettings.index')->with('error', 'Bot resource spending could not be completed.');
        }
    }

    public function grantBotRandomResources(BotService $botService): RedirectResponse
    {
        try {
            $result = $botService->grantRandomResourcesToBots();
            if ($result['errors'] !== []) {
                return redirect()->route('admin.botsettings.index')->with('error', 'Random bot resources could not be granted.');
            }
            return redirect()->route('admin.botsettings.index')->with(
                'success',
                sprintf('Random resources granted to %d bots across %d planets.', $result['bots'], $result['planets'])
            );
        } catch (Throwable $exception) {
            Log::error('Manual random bot resource grant failed', ['exception' => $exception]);
            return redirect()->route('admin.botsettings.index')->with('error', 'Random bot resources could not be granted.');
        }
    }

    public function removeBot(Request $request, PlayerServiceFactory $playerServiceFactory): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
        ]);
        $bot = User::where('is_bot', true)->findOrFail((int)$validated['user_id']);
        $username = $bot->username;

        DB::transaction(function () use ($playerServiceFactory, $bot): void {
            $playerServiceFactory->make($bot->id, true)->delete();
        });

        return redirect()->route('admin.botsettings.index')
            ->with('success', "Bot \"{$username}\" was removed.");
    }
}
