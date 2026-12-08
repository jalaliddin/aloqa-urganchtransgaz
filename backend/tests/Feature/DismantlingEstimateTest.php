<?php

namespace Tests\Feature;

use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\CableIncident;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\CableType;
use App\Models\DismantlingEstimate;
use App\Models\DismantlingExpenseCategory;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\User;
use App\Services\DismantlingWorkflow;
use App\Services\HistoricalDismantlingService;
use App\Services\IncidentService;
use App\Services\MetalCompositionService;

/** v4: pre-dismantling estimate — remaining cable only, separate cost and material parts, snapshot, workflow. */
class DismantlingEstimateTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private CableType $type;

    private CableLine $line;

    private CableSegment $segment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        $this->type = CableType::query()->create(['code' => 'T-EST', 'name' => 'TEST MKSB']);
        // Lead 1 kg/m, copper 0.5 kg/m, aluminium not known
        $this->approveComposition($this->type, ['aluminium' => null, 'lead' => '1', 'copper' => '0.5']);
        $this->line = $this->line($this->org, $this->manager, [[
            'design_length_m' => '1000.00', 'laying_type' => 'underground', 'parallel_cable_count' => 2,
        ]], ['cable_type_id' => $this->type->id]);
        $this->segment = $this->line->segments()->with('cables')->firstOrFail();

        // 700 m of cable 1 dismantled before the platform (approved), 50 m of cable 2 stolen (documented)
        $historical = app(HistoricalDismantlingService::class);
        $record = $historical->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $this->segment->cables[0]->id, 'dismantled_on' => '2019-03-15', 'physical_length_m' => '700'], $this->manager);
        $this->attachDocument($record, DocumentType::DismantlingAct, $this->manager);
        $historical->approve($record->refresh(), $this->user('tech_commission', $this->org));
        $stolen = app(IncidentService::class)->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $this->segment->cables[1]->id, 'status' => 'suspected', 'detected_on' => now()->toDateString(), 'length_m' => '50.00'], $this->manager);
        CableIncident::query()->whereKey($stolen->id)->update(['status' => 'confirmed']);
    }

    private function approveComposition($scope, array $perMetre): void
    {
        $service = app(MetalCompositionService::class);
        $c = $service->submit($scope, ['items' => $this->compositionItems($perMetre), 'source_type' => 'brand_normative', 'source_reference' => 'TEST normativ'], $this->user('at_service'));
        $service->approve($c, $this->user('management'), null);
    }

    private function id(string $model, string $code): int
    {
        return (int) $model::query()->where('code', $code)->value('id');
    }

    /** Estimate on the line with a labour line (norm × cable-m, no price yet) and a priced vehicle line. */
    private function estimate(): array
    {
        $this->login($this->manager);
        $data = $this->postJson('/api/estimates', [
            'title' => 'TEST: 1-liniya demontaji', 'variant_label' => 'A: butun liniya', 'organization_id' => $this->org->id,
            'selection' => ['line_ids' => [$this->line->id]],
        ])->assertCreated()->json('data');
        $url = "/api/estimates/{$data['id']}/versions/{$data['version']['id']}";
        $this->postJson("{$url}/lines", [
            'category_id' => $this->id(DismantlingExpenseCategory::class, 'labour'), 'description' => 'Brigada ish haqi', 'unit_id' => $this->id(MeasurementUnit::class, 'man_day'),
            'quantity_method' => 'per_physical_metre', 'norm_value' => '0.004', 'norm_source' => 'TEST norma № 1',
        ])->assertCreated();
        $data = $this->postJson("{$url}/lines", [
            'category_id' => $this->id(DismantlingExpenseCategory::class, 'vehicle'), 'description' => 'Kabel tashish', 'unit_id' => $this->id(MeasurementUnit::class, 'trip'),
            'quantity' => '6', 'unit_price' => '450000', 'price_source' => 'TEST tarif 2026',
        ])->assertCreated()->json('data');

        return [$data, $url];
    }

    public function test_only_the_remaining_cable_is_planned_and_unknowns_are_never_zero(): void
    {
        [$data, $url] = $this->estimate();
        $t = $data['version']['snapshot']['totals'];
        $this->assertSame('1000.00', $t['route_m']);
        $this->assertSame(2, $t['cable_count']);
        $this->assertSame('2000.00', $t['baseline_m']);
        $this->assertSame('700.00', $t['historical_m']);
        $this->assertSame('50.00', $t['theft_m']);
        // 300 m left of cable 1 + 950 m of cable 2
        $this->assertSame('1250.00', $t['remaining_m']);

        $lines = collect($data['version']['lines'])->keyBy('description');
        $this->assertSame('5.000', $lines['Brigada ish haqi']['quantity'], '0.004 × 1 250 cable-m');
        $this->assertNull($lines['Brigada ish haqi']['amount'], 'no price: no amount, never 0');
        $this->assertSame('2700000.00', $lines['Kabel tashish']['amount']);

        $s = $data['version']['summary'];
        $this->assertNull($s['cost_total']);
        $this->assertSame('2700000.00', $s['cost_known_part']);
        $this->assertNull($s['cost_per_cable_m']);
        $this->assertSame(1, $s['unpriced_lines']);
        $vehicle = collect($s['by_category'])->firstWhere('code', 'vehicle');
        $this->assertSame('2160.00', $vehicle['per_cable_m']);

        $recovery = collect($data['version']['recovery'])->keyBy('code');
        $this->assertSame('1250.000', $recovery['cable_whole']['theoretical_quantity']);
        $this->assertSame('1250.000', $recovery['lead']['theoretical_quantity']);
        $this->assertSame('625.000', $recovery['copper']['theoretical_quantity']);
        $this->assertNull($recovery['aluminium']['theoretical_quantity'], 'unknown composition stays unknown');
        $this->assertNull($recovery['lead']['value'], 'no price: no money value');
        $warnings = collect($data['version']['snapshot']['warnings'])->pluck('message')->join(' ');
        $this->assertStringContainsString('Alyuminiy', $warnings);
        $this->assertStringContainsString('narx kiritilmagan', $warnings);

        // Prices entered: totals, cost per cable-metre and the material value
        $labour = $lines['Brigada ish haqi']['id'];
        $this->putJson("/api/estimate-lines/{$labour}", ['unit_price' => '320000'])->assertStatus(422)->assertJsonValidationErrors('price_source');
        $data = $this->putJson("/api/estimate-lines/{$labour}", ['unit_price' => '320000', 'price_source' => 'TEST stavka'])->assertOk()->json('data');
        $this->assertSame('4300000.00', $data['version']['summary']['cost_total']);
        $this->assertSame('3440.00', $data['version']['summary']['cost_per_cable_m']);

        $copper = $recovery['copper']['id'];
        $this->putJson("/api/estimate-recovery/{$copper}", ['expected_recovery_percent' => '90', 'unit_price' => '85000'])->assertStatus(422)->assertJsonValidationErrors('price_source');
        $data = $this->putJson("/api/estimate-recovery/{$copper}", ['expected_recovery_percent' => '90', 'unit_price' => '85000', 'price_source' => 'Buxgalteriya xati', 'price_date' => now()->toDateString()])->assertOk()->json('data');
        $copperRow = collect($data['version']['recovery'])->firstWhere('code', 'copper');
        $this->assertSame('562.500', $copperRow['expected_warehouse_quantity']);
        $this->assertSame('47812500.00', $copperRow['value']);
        $this->assertNull($data['version']['summary']['net_result'], 'not checked by accounting yet: no net result');
        // Lead (1 250 kg expected) has no price: the material side is incomplete, so no net result either
        $this->assertFalse($data['version']['summary']['recovery_value_complete']);
        // Valuing the whole cable as well as its metals would count the same material twice
        $cable = collect($data['version']['recovery'])->firstWhere('code', 'cable_whole')['id'];
        $data = $this->putJson("/api/estimate-recovery/{$cable}", ['expected_recovery_percent' => '100', 'unit_price' => '1000', 'price_source' => 'Buxgalteriya xati', 'price_date' => now()->toDateString()])->assertOk()->json('data');
        $this->assertTrue($data['version']['summary']['recovery_double_valued']);
        $this->assertStringContainsString('ikki marta', $data['version']['summary']['net_result_reason']);
    }

    public function test_review_approval_and_frozen_snapshot(): void
    {
        [$data, $url] = $this->estimate();
        $labour = collect($data['version']['lines'])->firstWhere('description', 'Brigada ish haqi')['id'];
        $this->putJson("/api/estimate-lines/{$labour}", ['unit_price' => '320000', 'price_source' => 'TEST stavka'])->assertOk();
        $this->postJson("{$url}/submit")->assertOk()->assertJsonPath('data.version.status', 'in_review');

        // The preparer cannot check or approve their own estimate
        $this->manager->givePermissionTo('estimates.check_technical');
        $this->login($this->manager->fresh());
        $this->postJson("{$url}/technical-check")->assertStatus(422)->assertJsonPath('code', 'segregation_of_duties');

        $this->login($this->user('at_service', $this->org));
        $this->postJson("{$url}/technical-check", ['comment' => 'Uzunlik va kabellar tekshirildi'])->assertOk();
        $this->login($this->user('management'));
        $this->postJson("{$url}/approve")->assertStatus(422)->assertJsonPath('code', 'checks_missing');
        $this->login($this->user('accountant'));
        $this->postJson("{$url}/price-check", ['comment' => 'Tariflar tasdiqlandi'])->assertOk();
        $this->login($this->user('management'));
        $approved = $this->postJson("{$url}/approve", ['comment' => 'Rahbariyatga taqdim etildi'])->assertOk()->json('data');
        $this->assertSame('approved', $approved['version']['status']);
        $this->assertTrue(AuditLog::query()->where('event', 'estimate_approved')->exists());

        // Approved: nothing changes any more
        $this->login($this->manager);
        $this->postJson("{$url}/lines", ['category_id' => $this->id(DismantlingExpenseCategory::class, 'fuel'), 'description' => 'Yoqilg\'i', 'unit_id' => $this->id(MeasurementUnit::class, 'litre'), 'quantity' => '10'])
            ->assertStatus(422)->assertJsonPath('code', 'estimate_locked');

        // Registry, composition and the remaining cable change later…
        $this->approveComposition($this->type, ['aluminium' => '0.2', 'lead' => '2', 'copper' => '0.5']);
        $this->login($this->manager);
        $this->putJson("/api/cable-segments/{$this->segment->id}", ['design_length_m' => '1200'])->assertOk();

        // …the approved version presented to management does not
        $id = $approved['id'];
        $v1 = $this->getJson("/api/estimates/{$id}?version={$approved['version']['id']}")->json('data.version');
        $this->assertSame('1250.00', $v1['snapshot']['totals']['remaining_m']);
        $this->assertSame('1250.000', collect($v1['recovery'])->firstWhere('code', 'lead')['theoretical_quantity']);
        $this->assertSame('4300000.00', $v1['summary']['cost_total']);

        // A new version is calculated on today's data
        $v2 = $this->postJson("/api/estimates/{$id}/versions")->assertCreated()->json('data.version');
        $this->assertSame(2, $v2['version_no']);
        $this->assertSame('1650.00', $v2['snapshot']['totals']['remaining_m'], '(1 200 − 700) + (1 200 − 50)');
        $this->assertSame('3300.000', collect($v2['recovery'])->firstWhere('code', 'lead')['theoretical_quantity']);
        $this->postJson("/api/estimates/{$id}/versions")->assertStatus(422)->assertJsonPath('code', 'open_version');

        // Exports for management
        $this->get("/api/estimates/{$id}/versions/{$approved['version']['id']}/export?format=pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("/api/estimates/{$id}/versions/{$approved['version']['id']}/export?format=xlsx")->assertOk();
    }

    public function test_variants_comparison_plan_vs_fact_and_access(): void
    {
        [$data, $url] = $this->estimate();
        $id = $data['id'];
        // Variant B: only the second cable
        $this->login($this->manager);
        $b = $this->postJson("{$url}/variant", ['variant_label' => 'B: faqat 2-kabel', 'selection' => ['cable_ids' => [$this->segment->cables[1]->id]]])->assertCreated()->json('data');
        $this->assertSame('950.00', $b['version']['snapshot']['totals']['remaining_m']);
        $this->assertCount(2, $b['version']['lines'], 'cost lines are copied into the variant');

        $compare = $this->getJson('/api/estimates-compare?ids[]='.$id.'&ids[]='.$b['id'])->assertOk()->json('data');
        $this->assertSame(['1250.00', '950.00'], array_column(array_column($compare, 'totals'), 'remaining_m'));

        // Plan vs fact: a linked order (nothing done yet)
        $this->inspectLine($this->line, $this->manager, $this->user('tech_commission', $this->org));
        $order = app(DismantlingWorkflow::class)->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id]]], $this->manager);
        $this->assertSame('1250.00', (string) $order->planned_length_m, 'the order plans the remaining cable too');
        $pf = $this->putJson("/api/estimates/{$id}/orders", ['order_ids' => [$order->id]])->assertOk()->json('data');
        $this->assertSame('1250.00', $pf['length']['plan']);
        $this->assertSame('0.00', $pf['length']['fact']);
        $pf = $this->putJson("/api/estimates/{$id}/variance-notes", ['key' => 'length', 'note' => 'Ish hali boshlanmagan'])->json('data');
        $this->assertSame('Ish hali boshlanmagan', $pf['length']['note']);

        // Reports for management
        $this->login($this->user('management'));
        $rows = collect($this->getJson('/api/reports/estimates')->assertOk()->json('data'))->keyBy('number');
        $this->assertSame('1250.00', $rows[$data['number']]['remaining_m']);
        $this->assertNull($rows[$data['number']]['cost_total'], 'unpriced line: no complete total');
        $this->getJson('/api/reports/estimate_vs_fact')->assertOk();
        $this->getJson('/api/reports/warehouse_forecast')->assertOk();
        $this->getJson('/api/reports/cable_balance')->assertOk();
        $this->assertSame(2, $this->getJson('/api/dashboard')->json('data.estimates.active_count'));

        // Another MGQB sees nothing; an MGQB cannot prepare a consolidated estimate; no amounts without permission
        $this->login($this->user('mgqb_manager', $this->org()));
        $this->getJson("/api/estimates/{$id}")->assertForbidden();
        $this->assertSame([], $this->getJson('/api/estimates')->json('data'));
        $this->login($this->manager);
        $this->postJson('/api/estimates', ['title' => 'TEST umumiy', 'selection' => ['line_ids' => [$this->line->id]]])->assertStatus(422)->assertJsonValidationErrors('organization_id');
        $this->login($this->user('warehouse_keeper', $this->org));
        $this->getJson('/api/estimates')->assertForbidden();
        $this->assertNull($this->getJson('/api/dashboard')->json('data.estimates'));
    }

    public function test_route_norms_count_only_the_route_that_still_has_cable(): void
    {
        [$data, $url] = $this->estimate();
        // Cable 1: 300 of 1 000 m left; cable 2: 950 of 1 000 m. One trench: 1 000 × 0.95 = 950 route-m still to dig
        $this->assertSame('1000.00', $data['version']['snapshot']['totals']['route_m']);
        $this->assertSame('950.00', $data['version']['snapshot']['totals']['work_route_m']);
        $data = $this->postJson("{$url}/lines", [
            'category_id' => $this->id(DismantlingExpenseCategory::class, 'machinery'), 'description' => 'Ekskavator', 'unit_id' => $this->id(MeasurementUnit::class, 'machine_hour'),
            'quantity_method' => 'per_route_metre', 'norm_value' => '0.02', 'norm_source' => 'TEST norma № 2', 'unit_price' => '380000', 'price_source' => 'TEST tarif',
        ])->assertCreated()->json('data');
        $line = collect($data['version']['lines'])->firstWhere('description', 'Ekskavator');
        $this->assertSame('19.000', $line['quantity'], '0.02 × 950, not × 1 000');
        $this->assertSame('7220000.00', $line['amount']);
        $this->assertSame('0,02 mashina-soat × 950 trassa-m = 19 mashina-soat', $line['formula']);
        $this->assertSame("6 reys (qo'lda kiritilgan)", collect($data['version']['lines'])->firstWhere('description', 'Kabel tashish')['formula']);
        $this->assertStringContainsString('ish trassasi 950', collect($data['version']['snapshot']['warnings'])->pluck('message')->join(' '));
    }

    public function test_a_hand_entered_quantity_is_reviewed_when_the_volume_changes(): void
    {
        [$data, $url] = $this->estimate();
        $vehicle = collect($data['version']['lines'])->firstWhere('description', 'Kabel tashish');
        $this->assertSame('1250.00', $vehicle['quantity_scope_m'], '6 trips were entered for 1 250 cable-m');
        $this->assertFalse($vehicle['needs_review']);

        // Variant B: only cable 2 (950 m). The norm line follows the volume by itself; the 6 trips are not scaled silently
        $b = $this->postJson("{$url}/variant", ['variant_label' => 'B: faqat 2-kabel', 'selection' => ['cable_ids' => [$this->segment->cables[1]->id]]])->assertCreated()->json('data');
        $lines = collect($b['version']['lines'])->keyBy('description');
        $this->assertSame('3.800', $lines['Brigada ish haqi']['quantity'], '0.004 × 950');
        $this->assertFalse($lines['Brigada ish haqi']['needs_review']);
        $this->assertSame('6.000', $lines['Kabel tashish']['quantity']);
        $this->assertTrue($lines['Kabel tashish']['needs_review']);
        $this->assertStringContainsString('boshqa hajm uchun (1 250 kabel-m)', collect($b['version']['snapshot']['warnings'])->pluck('message')->join(' '));

        $bUrl = "/api/estimates/{$b['id']}/versions/{$b['version']['id']}";
        $this->putJson("/api/estimate-lines/{$lines['Brigada ish haqi']['id']}", ['unit_price' => '320000', 'price_source' => 'TEST stavka'])->assertOk();
        $this->postJson("{$bUrl}/submit")->assertStatus(422)->assertJsonPath('code', 'manual_quantity_review');

        // Looked at and saved for this volume: 5 trips for 950 cable-m
        $b = $this->putJson("/api/estimate-lines/{$lines['Kabel tashish']['id']}", ['quantity' => '5'])->assertOk()->json('data');
        $vehicle = collect($b['version']['lines'])->firstWhere('description', 'Kabel tashish');
        $this->assertSame('950.00', $vehicle['quantity_scope_m']);
        $this->assertFalse($vehicle['needs_review']);
        $this->postJson("{$bUrl}/submit")->assertOk();
    }

    public function test_a_cable_left_in_place_is_not_planned(): void
    {
        $this->segment->cables[1]->forceFill(['dismantling_status' => 'left_in_place'])->save();
        $this->login($this->manager);
        $data = $this->postJson('/api/estimates', ['title' => 'TEST', 'organization_id' => $this->org->id, 'selection' => ['segment_ids' => [$this->segment->id]]])->assertCreated()->json('data');
        $this->assertSame('300.00', $data['version']['snapshot']['totals']['remaining_m']);
        $this->assertSame('300.00', $data['version']['snapshot']['totals']['work_route_m'], 'only cable 1 is left to dig out: 1 000 × 0.3');
        $this->assertStringContainsString('joyida qoldirish', collect($data['version']['snapshot']['warnings'])->pluck('message')->join(' '));
        $this->assertNotNull(DismantlingEstimate::query()->find($data['id'])->currentVersion->snapshot);
    }
}
