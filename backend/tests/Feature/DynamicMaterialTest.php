<?php

namespace Tests\Feature;

use App\Models\CableMetalComposition;
use App\Models\CableType;
use App\Models\MaterialType;
use App\Models\Organization;
use App\Models\User;
use App\Services\CableRegistryService;
use App\Services\MetalCompositionService;
use Illuminate\Database\Eloquent\Model;

/** Material types are a dictionary (v3): a new material works end to end without code changes. */
class DynamicMaterialTest extends FeatureTestCase
{
    private Organization $org;

    private User $at;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->at = $this->user('at_service');
        $this->admin = $this->user('super_admin');
    }

    /** @param array<string, ?string> $perMetre */
    private function approve(Model $scope, array $perMetre): CableMetalComposition
    {
        $service = app(MetalCompositionService::class);
        $composition = $service->submit($scope, ['items' => $this->compositionItems($perMetre), 'source_type' => 'brand_normative', 'source_reference' => 'TEST normativ'], $this->at);

        return $service->approve($composition, $this->user('management'), null);
    }

    public function test_an_administrator_adds_a_material_that_is_then_calculated_and_reported(): void
    {
        $this->login($this->at);
        $this->postJson('/api/material-types', ['code' => 'steel', 'name' => "Po'lat zirh", 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true])
            ->assertForbidden();

        $this->login($this->admin);
        $this->postJson('/api/material-types', ['code' => 'Steel armour', 'name' => 'X', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/material-types', ['code' => 'steel', 'name' => "Po'lat zirh", 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true, 'sort_order' => 55])
            ->assertCreated()->assertJsonPath('data.is_system', false);
        $this->postJson('/api/material-types', ['code' => 'steel', 'name' => 'Takror', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->assertContains('steel', collect($this->getJson('/api/meta')->json('data.material_types'))->pluck('code')->all());

        // 500 m route, two cables: 1 000 cable-m × 2 kg/m = 2 000 kg of steel
        $type = CableType::query()->create(['code' => 'T-ST', 'name' => 'TEST zirhli kabel']);
        $this->approve($type, ['steel' => '2', 'lead' => '1.5']);
        $line = $this->line($this->org, $this->at, [['laying_type' => 'underground', 'design_length_m' => '500.00', 'parallel_cable_count' => 2]], ['cable_type_id' => $type->id]);

        $this->login($this->user('management'));
        $content = $this->getJson("/api/cable-lines/{$line->id}/metal-content")->assertOk()->json('data');
        $this->assertSame('2000.000', $content['segments'][0]['materials']['steel']['theoretical']);
        $this->assertSame('1500.000', $content['segments'][0]['materials']['lead']['theoretical']);
        // Not entered for this type at any level: unknown, not zero
        $this->assertNull($content['segments'][0]['materials']['copper']['theoretical']);

        $report = $this->getJson('/api/reports/metal_content')->assertOk();
        $this->assertContains('m_steel', collect($report->json('report.columns'))->pluck('key')->all());
        $this->assertSame('2000.000', collect($report->json('data'))->firstWhere('registry_number', $line->registry_number)['m_steel']);
    }

    public function test_unit_is_fixed_once_the_material_has_data_and_inactive_types_are_not_offered(): void
    {
        $this->login($this->admin);
        $id = $this->postJson('/api/material-types', ['code' => 'zinc', 'name' => 'Rux', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true])->json('data.id');

        // Unused: the unit may still be corrected
        $this->putJson("/api/material-types/{$id}", ['name' => 'Rux', 'category' => 'metal', 'unit' => 'm', 'is_composition' => true, 'is_active' => true])->assertOk();
        $this->putJson("/api/material-types/{$id}", ['name' => 'Rux', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true])->assertOk();

        $this->approve(CableType::query()->create(['code' => 'T-Z', 'name' => 'TEST']), ['zinc' => '0.1']);
        $this->putJson("/api/material-types/{$id}", ['name' => 'Rux', 'category' => 'metal', 'unit' => 'm', 'is_composition' => true, 'is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors('unit');
        $this->getJson('/api/material-types')->assertOk();
        $this->assertTrue(collect($this->getJson('/api/material-types')->json('data'))->firstWhere('code', 'zinc')['in_use']);

        // System types keep their category
        $lead = MaterialType::query()->where('code', 'lead')->firstOrFail();
        $this->putJson("/api/material-types/{$lead->id}", ['name' => "Qo'rg'oshin", 'category' => 'scrap', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true])
            ->assertStatus(422)->assertJsonValidationErrors('category');

        // Deactivated: kept in history, but no new values can be entered
        $this->putJson("/api/material-types/{$id}", ['name' => 'Rux', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => false])->assertOk();
        $this->login($this->at);
        $type = CableType::query()->create(['code' => 'T-Z2', 'name' => 'TEST 2']);
        $this->postJson('/api/metal-compositions', [
            'scope_type' => 'cable_type', 'scope_id' => $type->id, 'items' => $this->compositionItems(['zinc' => '0.1']),
            'source_type' => 'brand_normative', 'source_reference' => 'TEST',
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.material_type_id');
    }

    public function test_a_parallel_cable_of_another_type_brings_its_own_composition(): void
    {
        $main = CableType::query()->create(['code' => 'T-A', 'name' => 'TEST A']);
        $other = CableType::query()->create(['code' => 'T-B', 'name' => 'TEST B']);
        $this->approve($main, ['lead' => '1', 'copper' => '0.5']);
        $this->approve($other, ['lead' => '0', 'copper' => '0.2']);
        $line = $this->line($this->org, $this->at, [['laying_type' => 'underground', 'design_length_m' => '100.00', 'parallel_cable_count' => 2]], ['cable_type_id' => $main->id]);
        $segment = $line->segments()->with('cables')->firstOrFail();
        app(CableRegistryService::class)->updateCable($segment->cables[1], ['cable_type_id' => $other->id], $this->at);

        $this->login($this->user('management'));
        $row = $this->getJson("/api/cable-lines/{$line->id}/metal-content")->json('data.segments.0');
        // Lead 100 × 1 + 100 × 0, copper 100 × 0.5 + 100 × 0.2
        $this->assertSame('100.000', $row['materials']['lead']['theoretical']);
        $this->assertSame('70.000', $row['materials']['copper']['theoretical']);
        $this->assertTrue($row['materials']['copper']['mixed'], 'cables differ: no single value per metre');
        $this->assertSame('20.000', $row['cables'][1]['materials']['copper']['theoretical']);

        // A per-cable composition overrides the cable's type for that cable only
        $this->approve($segment->cables[1], ['copper' => '0.3']);
        $row = $this->getJson("/api/cable-lines/{$line->id}/metal-content")->json('data.segments.0');
        $this->assertSame('80.000', $row['materials']['copper']['theoretical']);
        $this->assertSame('parallel_cable', $row['cables'][1]['materials']['copper']['scope']);
        $this->assertSame('cable_type', $row['cables'][1]['materials']['lead']['scope']);
    }
}
