<?php

namespace OGame\Services;

use Illuminate\Support\Facades\DB;
use OGame\Models\User;
use RuntimeException;

class AttackProtectionService
{
    private const ATTACK_LIMIT = 5;
    private const WINDOW_SECONDS = 86400;

    public function isPlayerProtected(int $userId, int|null $timestamp = null): bool
    {
        $timestamp ??= (int) now()->timestamp;

        return DB::table('received_attacks')
            ->where('attacked_user_id', $userId)
            ->where('attacked_at', '>', $timestamp - self::WINDOW_SECONDS)
            ->where('attacked_at', '<=', $timestamp)
            ->count() >= self::ATTACK_LIMIT;
    }

    public function registerIncomingAttack(int $fleetMissionId, int $attackerId, int $attackedUserId): bool
    {
        return DB::transaction(function () use ($fleetMissionId, $attackerId, $attackedUserId): bool {
            $attackedUser = User::query()->lockForUpdate()->find($attackedUserId);
            if ($attackedUser === null) {
                throw new RuntimeException("Attacked player {$attackedUserId} does not exist.");
            }

            $existingAttack = DB::table('received_attacks')
                ->where('fleet_mission_id', $fleetMissionId)
                ->exists();
            if ($existingAttack) {
                return true;
            }

            $now = (int) now()->timestamp;
            if ($this->isPlayerProtected($attackedUserId, $now)) {
                return false;
            }

            DB::table('received_attacks')->insert([
                'fleet_mission_id' => $fleetMissionId,
                'attacked_user_id' => $attackedUserId,
                'attacker_user_id' => $attackerId,
                'attacked_at' => $now,
            ]);

            return true;
        });
    }
}
