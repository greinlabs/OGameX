<?php

namespace OGame\Services;

class BotResourceAllocation
{
    public const GROUPS = [
        'attack_light' => [
            'section' => 'Attack ships',
            'label' => 'Light combat ships',
            'setting' => 'bot_attack_light_ships_percentage',
            'legacy_setting' => 'bot_attack_percentage',
            'type' => 'unit',
            'objects' => ['light_fighter'],
        ],
        'attack_heavy' => [
            'section' => 'Attack ships',
            'label' => 'Heavy combat ships',
            'setting' => 'bot_attack_heavy_ships_percentage',
            'legacy_setting' => 'bot_attack_percentage',
            'type' => 'unit',
            'objects' => [
                'heavy_fighter',
                'cruiser',
                'battle_ship',
                'battlecruiser',
                'bomber',
                'destroyer',
                'deathstar',
                'reaper',
            ],
        ],
        'attack_civil' => [
            'section' => 'Attack ships',
            'label' => 'Civilian ships',
            'setting' => 'bot_attack_civil_ships_percentage',
            'legacy_setting' => 'bot_attack_percentage',
            'type' => 'unit',
            'objects' => [
                'small_cargo',
                'large_cargo',
                'colony_ship',
                'recycler',
                'espionage_probe',
                'solar_satellite',
                'crawler',
                'pathfinder',
            ],
        ],
        'defense_light' => [
            'section' => 'Defense',
            'label' => 'Light defenses',
            'setting' => 'bot_defense_light_percentage',
            'legacy_setting' => 'bot_defense_percentage',
            'type' => 'unit',
            'objects' => ['rocket_launcher', 'light_laser', 'anti_ballistic_missile'],
        ],
        'defense_heavy' => [
            'section' => 'Defense',
            'label' => 'Heavy defenses',
            'setting' => 'bot_defense_heavy_percentage',
            'legacy_setting' => 'bot_defense_percentage',
            'type' => 'unit',
            'objects' => [
                'heavy_laser',
                'gauss_cannon',
                'ion_cannon',
                'plasma_turret',
                'small_shield_dome',
                'large_shield_dome',
                'interplanetary_missile',
            ],
        ],
        'research_basic' => [
            'section' => 'Research',
            'label' => 'Basic research',
            'setting' => 'bot_research_basic_percentage',
            'legacy_setting' => 'bot_research_percentage',
            'type' => 'research',
            'objects' => [
                'energy_technology',
                'laser_technology',
                'ion_technology',
                'espionage_technology',
                'computer_technology',
            ],
        ],
        'research_propulsion' => [
            'section' => 'Research',
            'label' => 'Propulsion research',
            'setting' => 'bot_research_propulsion_percentage',
            'legacy_setting' => 'bot_research_percentage',
            'type' => 'research',
            'objects' => ['combustion_drive', 'impulse_drive', 'hyperspace_drive'],
        ],
        'research_advanced' => [
            'section' => 'Research',
            'label' => 'Advanced research',
            'setting' => 'bot_research_advanced_percentage',
            'legacy_setting' => 'bot_research_percentage',
            'type' => 'research',
            'objects' => [
                'hyperspace_technology',
                'plasma_technology',
                'astrophysics',
                'intergalactic_research_network',
                'graviton_technology',
            ],
        ],
        'research_combat' => [
            'section' => 'Research',
            'label' => 'Combat research',
            'setting' => 'bot_research_combat_percentage',
            'legacy_setting' => 'bot_research_percentage',
            'type' => 'research',
            'objects' => ['weapon_technology', 'shielding_technology', 'armor_technology'],
        ],
        'mining_mines' => [
            'section' => 'Mining',
            'label' => 'Mines',
            'setting' => 'bot_mining_mines_percentage',
            'legacy_setting' => 'bot_mining_percentage',
            'type' => 'building',
            'objects' => ['metal_mine', 'crystal_mine', 'deuterium_synthesizer'],
        ],
        'mining_energy' => [
            'section' => 'Mining',
            'label' => 'Energy',
            'setting' => 'bot_mining_energy_percentage',
            'legacy_setting' => 'bot_mining_percentage',
            'type' => 'building',
            'objects' => ['solar_plant', 'fusion_plant'],
        ],
        'mining_storage' => [
            'section' => 'Mining',
            'label' => 'Storage',
            'setting' => 'bot_mining_storage_percentage',
            'legacy_setting' => 'bot_mining_percentage',
            'type' => 'building',
            'objects' => ['metal_store', 'crystal_store', 'deuterium_store'],
        ],
    ];

    /**
     * @return array<string, int>
     */
    public static function percentages(SettingsService $settingsService): array
    {
        $legacyValues = [
            'bot_attack_percentage' => (int)$settingsService->get(
                'bot_attack_percentage',
                $settingsService->get('bot_attack_defense_percentage', 30)
            ),
            'bot_defense_percentage' => (int)$settingsService->get('bot_defense_percentage', 0),
            'bot_research_percentage' => (int)$settingsService->get('bot_research_percentage', 10),
            'bot_mining_percentage' => (int)$settingsService->get('bot_mining_percentage', 10),
        ];
        $groupCounts = [];
        foreach (self::GROUPS as $group) {
            $groupCounts[$group['legacy_setting']] = ($groupCounts[$group['legacy_setting']] ?? 0) + 1;
        }

        $groupIndexes = [];
        $percentages = [];
        foreach (self::GROUPS as $id => $group) {
            $groupIndexes[$group['legacy_setting']] ??= 0;
            $index = $groupIndexes[$group['legacy_setting']]++;
            $configuredValue = $settingsService->get($group['setting'], '__missing__');
            if ($configuredValue !== '__missing__') {
                $percentages[$id] = min(100, max(0, (int)$configuredValue));
                continue;
            }

            $legacyValue = min(100, max(0, $legacyValues[$group['legacy_setting']]));
            $groupCount = $groupCounts[$group['legacy_setting']];
            $percentages[$id] = intdiv($legacyValue, $groupCount)
                + ($index < $legacyValue % $groupCount ? 1 : 0);
        }

        return $percentages;
    }
}
