<?php

namespace Tests\Feature;

use OGame\Factories\PlanetServiceFactory;
use OGame\Models\Planet;
use Tests\IsolatedAccountTestCase;

class AdminPlanetFieldsTest extends IsolatedAccountTestCase
{
    public function testAdminCanSetEffectiveFieldCapacityWhilePreservingBuildingBonuses(): void
    {
        $this->artisan('ogamex:admin:assign-role', ['username' => $this->currentUsername]);

        $planetModel = Planet::query()->findOrFail($this->planetService->getPlanetId());
        $planetModel->field_max = 100;
        $planetModel->terraformer = 2;
        $planetModel->save();

        $this->post(route('admin.developershortcuts.update-fields'), [
            'planet_id' => $planetModel->id,
            'field_count' => 300,
        ])->assertRedirect()->assertSessionHas('status');

        $this->assertSame(289, (int)Planet::query()->findOrFail($planetModel->id)->field_max);
        $planet = resolve(PlanetServiceFactory::class)->make($planetModel->id, true);
        $this->assertNotNull($planet);
        $this->assertSame(300, $planet->getPlanetFieldMax());
    }

    public function testAdminCanSetMoonFieldCapacity(): void
    {
        $this->artisan('ogamex:admin:assign-role', ['username' => $this->currentUsername]);
        $moon = resolve(PlanetServiceFactory::class)->createMoonForPlanet($this->planetService, 2_000_000, 20);

        $this->post(route('admin.developershortcuts.update-fields'), [
            'planet_id' => $moon->getPlanetId(),
            'field_count' => 100,
        ])->assertRedirect()->assertSessionHas('status');

        $updatedMoon = resolve(PlanetServiceFactory::class)->make($moon->getPlanetId(), true);
        $this->assertNotNull($updatedMoon);
        $this->assertSame(100, $updatedMoon->getPlanetFieldMax());
    }

    public function testAdminCannotSetCapacityBelowOccupiedFields(): void
    {
        $this->artisan('ogamex:admin:assign-role', ['username' => $this->currentUsername]);

        $planetModel = Planet::query()->findOrFail($this->planetService->getPlanetId());
        $planetModel->field_max = 100;
        $planetModel->metal_mine = 5;
        $planetModel->save();

        $planet = resolve(PlanetServiceFactory::class)->make($planetModel->id, true);
        $this->assertNotNull($planet);
        $occupiedFields = $planet->getBuildingCount();
        $this->assertGreaterThan(0, $occupiedFields);

        $this->post(route('admin.developershortcuts.update-fields'), [
            'planet_id' => $planetModel->id,
            'field_count' => $occupiedFields - 1,
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame(100, (int)Planet::query()->findOrFail($planetModel->id)->field_max);
    }

    public function testNonAdminCannotChangePlanetFieldCapacity(): void
    {
        $planetModel = Planet::query()->findOrFail($this->planetService->getPlanetId());
        $originalFieldMax = (int)$planetModel->field_max;

        $this->post(route('admin.developershortcuts.update-fields'), [
            'planet_id' => $planetModel->id,
            'field_count' => 300,
        ])->assertRedirect('/overview');

        $this->assertSame($originalFieldMax, (int)Planet::query()->findOrFail($planetModel->id)->field_max);
    }
}
