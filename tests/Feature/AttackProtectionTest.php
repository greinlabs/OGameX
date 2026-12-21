<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use OGame\Models\User;
use OGame\Services\AttackProtectionService;
use Tests\IsolatedAccountTestCase;

class AttackProtectionTest extends IsolatedAccountTestCase
{
    public function testPlayerBecomesProtectedAfterFiveArrivedAttacksAndProtectionExpiresAfter24Hours(): void
    {
        $attackedPlayer = User::factory()->create();
        $protectionService = resolve(AttackProtectionService::class);

        for ($attack = 1; $attack <= 4; $attack++) {
            $this->assertTrue($protectionService->registerIncomingAttack(
                900000 + $attack,
                $this->currentUserId,
                $attackedPlayer->id
            ));
            $this->assertFalse($protectionService->isPlayerProtected($attackedPlayer->id));
        }

        $this->assertTrue($protectionService->registerIncomingAttack(
            900005,
            $this->currentUserId,
            $attackedPlayer->id
        ));
        $this->assertTrue($protectionService->isPlayerProtected($attackedPlayer->id));

        $this->assertFalse($protectionService->registerIncomingAttack(
            900006,
            $this->currentUserId,
            $attackedPlayer->id
        ));
        $this->assertSame(5, DB::table('received_attacks')->where('attacked_user_id', $attackedPlayer->id)->count());

        $this->travel(1)->days();
        $this->assertFalse($protectionService->isPlayerProtected($attackedPlayer->id));
    }

    public function testRepeatedProcessingOfTheSameMissionDoesNotCountTwice(): void
    {
        $attackedPlayer = User::factory()->create();
        $protectionService = resolve(AttackProtectionService::class);

        $this->assertTrue($protectionService->registerIncomingAttack(910001, $this->currentUserId, $attackedPlayer->id));
        $this->assertTrue($protectionService->registerIncomingAttack(910001, $this->currentUserId, $attackedPlayer->id));

        $this->assertSame(1, DB::table('received_attacks')->where('attacked_user_id', $attackedPlayer->id)->count());
    }

    public function testAttackAtExactly24HoursAgoIsOutsideTheProtectionWindow(): void
    {
        $attackedPlayer = User::factory()->create();
        $protectionService = resolve(AttackProtectionService::class);

        $this->assertTrue($protectionService->registerIncomingAttack(920001, $this->currentUserId, $attackedPlayer->id));
        DB::table('received_attacks')
            ->where('fleet_mission_id', 920001)
            ->update(['attacked_at' => now()->timestamp - 86400]);

        for ($attack = 2; $attack <= 5; $attack++) {
            $this->assertTrue($protectionService->registerIncomingAttack(
                920000 + $attack,
                $this->currentUserId,
                $attackedPlayer->id
            ));
        }

        $this->assertFalse($protectionService->isPlayerProtected($attackedPlayer->id));
    }
}
