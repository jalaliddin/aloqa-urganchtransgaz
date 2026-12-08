<?php

namespace Tests\Feature;

use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\CableType;
use App\Models\DismantlingExpenseCategory;
use App\Models\MaterialPrice;
use App\Models\MaterialType;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\User;
use App\Services\MetalCompositionService;

/**
 * Does dismantling pay off? 1 000 cable-m with lead 1 kg/m and copper 0.5 kg/m (aluminium checked: none).
 * Prices 10 000 so'm/kg lead, 60 000 so'm/kg copper → 40 000 so'm per metre; cost 20 000 000 → 20 000 so'm per metre.
 */
class FeasibilityTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private CableType $type;

    private CableLine $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        $this->type = CableType::query()->create(['code' => 'T-F', 'name' => 'TEST MKSB']);
        $this->composition($this->type, ['aluminium' => '0', 'lead' => '1', 'copper' => '0.5']);
        $this->line = $this->line($this->org, $this->manager, [
            ['design_length_m' => '600.00', 'laying_type' => 'underground'],
            ['design_length_m' => '400.00', 'laying_type' => 'underground'],
        ], ['cable_type_id' => $this->type->id]);
        // The cable is out of use (a precondition of any sale)
        CableSegment::query()->where('cable_line_id', $this->line->id)->update(['usage_status' => 'not_in_use']);
    }

    private function composition($scope, array $perMetre): void
    {
        $service = app(MetalCompositionService::class);
        $c = $service->submit($scope, ['items' => $this->compositionItems($perMetre), 'source_type' => 'brand_normative', 'source_reference' => 'TEST normativ'], $this->user('at_service'));
        $service->approve($c, $this->user('management'), null);
    }

    private function price(string $code, string $price, ?string $from = null): void
    {
        MaterialPrice::query()->create([
            'material_type_id' => MaterialType::query()->where('code', $code)->value('id'), 'price' => $price, 'currency' => 'UZS',
            'valid_from' => $from ?? now()->subDay()->toDateString(), 'source' => 'TEST birja kotirovkasi',
        ]);
    }

    private function id(string $model, string $code): int
    {
        return (int) $model::query()->where('code', $code)->value('id');
    }

    /** Estimate on the line with 20 000 000 so'm of cost lines; returns [estimate id, version url]. */
    private function estimate(): array
    {
        $this->login($this->manager);
        $data = $this->postJson('/api/estimates', ['title' => 'TEST', 'organization_id' => $this->org->id, 'selection' => ['line_ids' => [$this->line->id]]])->assertCreated()->json('data');
        $url = "/api/estimates/{$data['id']}/versions/{$data['version']['id']}";
        $line = fn (string $cat, string $unit, string $qty, string $price) => $this->postJson("{$url}/lines", [
            'category_id' => $this->id(DismantlingExpenseCategory::class, $cat), 'unit_id' => $this->id(MeasurementUnit::class, $unit),
            'description' => "TEST {$cat}", 'quantity' => $qty, 'unit_price' => $price, 'price_source' => 'TEST tarif',
        ])->assertCreated();
        $line('labour', 'man_day', '20', '500000');
        $line('vehicle', 'trip', '10', '1000000');

        return [$data['id'], $url];
    }

    public function test_one_metre_of_cable_value_against_cost_and_every_variant(): void
    {
        $this->price('lead', '10000');
        $this->price('copper', '60000');
        [, $url] = $this->estimate();
        $f = $this->putJson("{$url}/feasibility", [
            'contractor_price_per_m' => '35000', 'contractor_price_source' => 'TEST taklif',
            'exchange_commission_percent' => '1', 'exchange_own_costs' => '500000', 'exchange_buyer_margin_percent' => '20',
            'leave_annual_cost' => '1000000', 'leave_years' => 5,
        ])->assertOk()->json('data');

        // One metre: 40 000 so'm of material against 20 000 so'm of work
        $this->assertSame('1000.00', $f['remaining_m']);
        $this->assertSame('40000.00', $f['per_metre']['value_lo']);
        $this->assertTrue($f['per_metre']['value_complete']);
        $this->assertSame('20000.00', $f['per_metre']['cost_lo']);
        $this->assertSame('20000.00', $f['per_metre']['net']);
        $this->assertEquals(200.0, $f['per_metre']['coverage_percent']);
        $this->assertSame('profitable', $f['own_verdict']);

        // What each material pays of the cost; aluminium (checked: none) is not listed
        $materials = collect($f['materials'])->keyBy('code');
        $this->assertSame(['copper', 'lead'], $materials->keys()->all());
        $this->assertSame('0.5000', $materials['copper']['quantity_per_m']);
        $this->assertSame('30000.00', $materials['copper']['value_per_m']);
        $this->assertEquals(150.0, $materials['copper']['cost_share_percent']);
        $this->assertEquals(50.0, $materials['lead']['cost_share_percent']);
        $this->assertTrue($materials['lead']['recovery_assumed'], 'no recovery share entered: 100 % assumed and said so');
        $this->assertStringContainsString('100 %', implode(' ', $f['assumptions']));

        $v = collect($f['variants'])->keyBy('key');
        $this->assertSame('20000000.00', $v['own']['net_lo']);
        $this->assertTrue($v['own']['net_exact']);
        // Contractor: 35 000 × 1 000 = 35 000 000 → +5 000 000 (coverage 114 %)
        $this->assertSame('5000000.00', $v['contractor']['net_lo']);
        $this->assertSame('profitable', $v['contractor']['verdict']);
        // Exchange: a buyer can pay at most 40 M − 20 M; minus 20 % for him → 16 M; −1 % fee, −0.5 M our costs
        $this->assertSame('20000000.00', $v['exchange']['max_price_lo']);
        $this->assertSame('16000000.00', $v['exchange']['start_price']);
        $this->assertSame('16000.00', $v['exchange']['start_price_per_m']);
        $this->assertSame('15340000.00', $v['exchange']['net_lo']);
        $this->assertSame('-5000000.00', $v['leave']['net_lo']);
        $this->assertSame('own', $f['recommended']);

        // Break-even: prices may fall by half, recovery may drop to 50 %
        $this->assertEquals(-50.0, $f['break_even']['price_change_percent']);
        $this->assertSame('40000.00', $f['break_even']['max_cost_per_m']);
        $this->assertEquals(50.0, $f['break_even']['recovery_percent']);
        // Prices −30 %, costs +20 %: 28 M − 24 M
        $this->assertSame('4000000.00', $f['sensitivity']['rows'][0]['cells'][4]['net']);

        $this->assertSame('yes', $f['exchange']['answer']);
        $this->assertSame('1500.000', $f['exchange']['lot_metal_kg']);
        $this->assertCount(2, $f['segments']);
        $this->assertSame(['profitable', 'profitable'], array_column($f['segments'], 'verdict'));
        $text = implode(' ', $f['conclusions']);
        $this->assertStringContainsString("o'zini oqlaydi", $text);
        $this->assertStringContainsString('Mis 150 %', $text);
    }

    public function test_when_scrap_is_worth_less_than_the_work_leaving_or_not_selling_is_recommended(): void
    {
        $this->price('lead', '1000');
        $this->price('copper', '6000');
        [, $url] = $this->estimate();
        $f = $this->getJson("{$url}/feasibility")->assertOk()->json('data');

        // 4 000 so'm per metre of material against 20 000 so'm of work
        $this->assertSame('4000.00', $f['per_metre']['value_lo']);
        $this->assertSame('-16000.00', $f['per_metre']['net']);
        $this->assertSame('unprofitable', $f['own_verdict']);
        $v = collect($f['variants'])->keyBy('key');
        $this->assertSame('not_entered', $v['contractor']['verdict']);
        $this->assertSame('unprofitable', $v['exchange']['verdict'], 'no buyer pays for a lot worth less than its dismantling');
        $this->assertSame('no', $f['exchange']['answer']);
        $this->assertNull($f['exchange']['start_price'], 'no starting price for a lot nobody bids on');
        $this->assertSame('leave', $f['recommended']);
        $this->assertEquals(400.0, $f['break_even']['price_change_percent']);
        $this->assertEquals(500.0, $f['break_even']['recovery_percent'], 'over 100 %: never pays off whatever reaches the warehouse');
        $text = implode(' ', $f['conclusions']);
        $this->assertStringContainsString("o'zini oqlamaydi", $text);
        $this->assertStringContainsString("har metrdan 16 000 so'm zarar", $text, 'a loss is named once: no minus before "zarar"');
        $this->assertStringContainsString('Hatto materialning 100 %', $text);

        // Guarding the cable in place for years costs more than the loss: dismantling becomes the least loss
        $f = $this->putJson("{$url}/feasibility", ['leave_annual_cost' => '5000000', 'leave_years' => 5])->json('data');
        $this->assertSame('own', $f['recommended']);
        $this->assertStringContainsString('zarar eng kam', $f['recommendation']);
    }

    public function test_unknown_composition_or_price_is_a_lower_bound_never_zero(): void
    {
        $this->price('lead', '10000');
        // Copper has no price yet; aluminium becomes unknown on the line
        $this->composition($this->line, ['aluminium' => null]);
        [, $url] = $this->estimate();
        $f = $this->getJson("{$url}/feasibility")->json('data');

        $this->assertFalse($f['per_metre']['value_complete']);
        $this->assertSame('10000.00', $f['per_metre']['value_lo'], 'only lead is known: a lower bound');
        $this->assertNull($f['per_metre']['net']);
        $this->assertSame('indeterminate', $f['own_verdict'], 'unknown copper and aluminium may still cover the cost');
        $this->assertNull($f['recommended']);
        $this->assertSame('-10000.00', $f['per_metre']['net_lo'], 'the net is at least this');
        // Break-even from the known part only: an upper limit of what is needed, never "it can never pay off"
        $this->assertFalse($f['break_even']['value_complete']);
        $this->assertEquals(100.0, $f['break_even']['price_change_percent']);
        $this->assertFalse($f['sensitivity']['value_complete']);
        $this->assertSame('indeterminate', $f['sensitivity']['rows'][3]['cells'][2]['verdict'], 'a loss on known materials is not a proven loss');
        $text = implode(' ', $f['conclusions']);
        $this->assertStringContainsString("Faqat ma'lum materiallar hisobida", $text);
        $this->assertStringNotContainsString('Hatto materialning', $text);
        $this->assertFalse(collect($f['variants'])->firstWhere('key', 'exchange')['start_price_exact']);
        $missing = implode(' ', $f['missing']);
        $this->assertStringContainsString('Mis: narx kiritilmagan', $missing);
        $this->assertStringContainsString("Alyuminiy: tarkib noma'lum", $missing);

        // Known lead alone already covers the cost: the conclusion is certain whatever the unknowns are
        MaterialPrice::query()->create(['material_type_id' => MaterialType::query()->where('code', 'lead')->value('id'), 'price' => '30000', 'currency' => 'UZS', 'valid_from' => now()->toDateString(), 'source' => 'TEST']);
        $this->postJson("{$url}/calculate")->assertOk();
        $f = $this->getJson("{$url}/feasibility")->json('data');
        $this->assertSame('30000.00', $f['per_metre']['value_lo']);
        $this->assertSame('profitable', $f['own_verdict']);
    }

    public function test_prices_come_from_the_price_list_and_an_approved_estimate_does_not_move(): void
    {
        $this->price('lead', '10000');
        $this->price('copper', '60000');
        [$id, $url] = $this->estimate();
        $recovery = collect($this->getJson("/api/estimates/{$id}")->json('data.version.recovery'))->keyBy('code');
        $this->assertSame('10000.00', $recovery['lead']['unit_price']);
        $this->assertStringStartsWith("Narxlar ma'lumotnomasi", $recovery['lead']['price_source']);

        // A newer list price follows; a price entered by hand stays
        $this->price('lead', '12000', now()->toDateString());
        $this->putJson("/api/estimate-recovery/{$recovery['copper']['id']}", ['unit_price' => '55000', 'price_source' => 'TEST shartnoma', 'price_date' => now()->toDateString()])->assertOk();
        $this->price('copper', '70000', now()->toDateString());
        $this->postJson("{$url}/calculate")->assertOk();
        $recovery = collect($this->getJson("/api/estimates/{$id}")->json('data.version.recovery'))->keyBy('code');
        $this->assertSame('12000.00', $recovery['lead']['unit_price']);
        $this->assertSame('55000.00', $recovery['copper']['unit_price']);

        // Approved: the conclusion shown to management does not change with later prices
        $this->postJson("{$url}/submit")->assertOk();
        $this->login($this->user('at_service', $this->org));
        $this->postJson("{$url}/technical-check")->assertOk();
        $this->login($this->user('accountant'));
        $this->postJson("{$url}/price-check")->assertOk();
        $this->login($this->user('management'));
        $this->postJson("{$url}/approve")->assertOk();
        $before = $this->getJson("{$url}/feasibility")->json('data.per_metre');
        $this->price('lead', '99999', now()->toDateString());
        $this->assertSame($before, $this->getJson("{$url}/feasibility")->json('data.per_metre'));
        $this->putJson("{$url}/feasibility", ['contractor_price_per_m' => '1', 'contractor_price_source' => 'x'])->assertStatus(422)->assertJsonPath('code', 'estimate_locked');

        // Exports for management
        $this->get("{$url}/feasibility/export?format=pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get("{$url}/feasibility/export?format=xlsx")->assertOk();
        $row = collect($this->getJson('/api/reports/estimate_feasibility')->assertOk()->json('data'))->firstWhere('title', 'TEST');
        $this->assertSame("O'zini oqlaydi", $row['own_verdict']);
    }

    public function test_a_cable_still_in_use_makes_an_exchange_sale_conditional(): void
    {
        CableSegment::query()->where('cable_line_id', $this->line->id)->update(['usage_status' => 'in_use']);
        $this->price('lead', '10000');
        $this->price('copper', '60000');
        [, $url] = $this->estimate();
        $f = $this->getJson("{$url}/feasibility")->json('data');
        $this->assertSame('profitable', collect($f['variants'])->firstWhere('key', 'exchange')['verdict']);
        $this->assertSame('conditional', $f['exchange']['answer']);
        $this->assertSame('blocker', collect($f['exchange']['checklist'])->firstWhere('key', 'usage')['status']);
    }

    public function test_price_list_access_and_input_validation(): void
    {
        $lead = MaterialType::query()->where('code', 'lead')->value('id');
        $this->login($this->manager);
        $this->getJson('/api/material-prices')->assertOk()->assertJsonPath('can.manage', true)->assertJsonPath('can.manage_company', false);
        $this->login($this->user('at_service'));
        $this->getJson('/api/material-prices')->assertOk()->assertJsonPath('can.manage', false);
        $this->postJson('/api/material-prices', ['material_type_id' => $lead, 'price' => '1', 'valid_from' => now()->toDateString(), 'source' => 'TEST'])->assertForbidden();

        $this->login($this->user('accountant'));
        $this->postJson('/api/material-prices', ['material_type_id' => $lead, 'price' => '0', 'valid_from' => now()->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['price', 'source']);
        $this->postJson('/api/material-prices', ['material_type_id' => $lead, 'price' => '11500', 'valid_from' => now()->toDateString(), 'source' => 'TEST birja, 2026-12'])->assertCreated();
        $current = collect($this->getJson('/api/material-prices')->json('data'))->firstWhere('code', 'lead');
        $this->assertSame('11500.00', $current['current']['price']);
        $this->assertNull($current['current']['organization_id'], 'a central price without an organization is company-wide');

        $this->login($this->user('warehouse_keeper', $this->org));
        $this->getJson('/api/material-prices')->assertForbidden();

        [, $url] = $this->estimate();
        $this->putJson("{$url}/feasibility", ['contractor_price_per_m' => '35000'])->assertStatus(422)->assertJsonValidationErrors('contractor_price_source');
        $this->putJson("{$url}/feasibility", ['margin_percent' => '80'])->assertStatus(422)->assertJsonValidationErrors('margin_percent');
        $this->putJson("{$url}/feasibility", ['value_basis' => 'cable_whole'])->assertOk()
            ->assertJsonPath('data.value_basis', 'cable_whole')
            ->assertJsonPath('data.own_verdict', 'indeterminate');
    }

    public function test_each_mgqb_keeps_its_own_prices_and_its_estimates_use_them_first(): void
    {
        $lead = MaterialType::query()->where('code', 'lead')->value('id');
        $this->price('lead', '10000');
        $this->price('copper', '60000');
        $other = $this->org();
        $add = fn (array $extra) => $this->postJson('/api/material-prices', ['material_type_id' => $lead, 'price' => '12000', 'valid_from' => now()->subDay()->toDateString(), 'source' => 'TEST mahalliy xaridor taklifi', ...$extra]);

        // An MGQB enters prices for itself only: never for another MGQB, never company-wide
        $this->login($this->manager);
        $add([])->assertCreated()->assertJsonPath('data.organization_id', $this->org->id);
        $add(['organization_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors('organization_id');
        $list = $this->getJson('/api/material-prices')->assertOk();
        $list->assertJsonPath('selected_organization_id', $this->org->id);
        $row = collect($list->json('data'))->firstWhere('code', 'lead');
        $this->assertSame('12000.00', $row['current']['price'], 'its own price applies to it');
        $this->assertSame('10000.00', $row['company']['price'], 'the company-wide price is shown next to it');
        $this->getJson("/api/material-prices?organization_id={$other->id}")->assertForbidden();
        $this->getJson('/api/material-prices?organization_id=')->assertOk()->assertJsonPath('selected_organization_id', $this->org->id);

        // Its estimate takes its own price first, the company-wide one for the rest
        [$id, $url] = $this->estimate();
        $recovery = collect($this->getJson("/api/estimates/{$id}")->json('data.version.recovery'))->keyBy('code');
        $this->assertSame('12000.00', $recovery['lead']['unit_price']);
        $this->assertStringContainsString($this->org->short_name, $recovery['lead']['price_source']);
        $this->assertStringContainsString("kompaniya bo'yicha", $recovery['copper']['price_source']);
        $this->assertSame('42000.00', $this->getJson("{$url}/feasibility")->json('data.per_metre.value_lo'));

        // Another MGQB does not see these prices and its estimates do not use them
        $this->login($this->user('mgqb_manager', $other));
        $list = $this->getJson('/api/material-prices')->assertOk();
        $this->assertSame('10000.00', collect($list->json('data'))->firstWhere('code', 'lead')['current']['price']);
        $this->assertNotContains('12000.00', collect($list->json('history'))->pluck('price')->all());

        // The central office sees every MGQB, enters company-wide prices and prices for any MGQB
        $this->login($this->user('accountant'));
        $this->getJson('/api/material-prices')->assertOk()->assertJsonPath('selected_organization_id', null)->assertJsonPath('can.manage_company', true);
        $this->assertContains('12000.00', collect($this->getJson('/api/material-prices')->json('history'))->pluck('price')->all());
        $add(['organization_id' => $other->id, 'price' => '13000'])->assertCreated()->assertJsonPath('data.organization_id', $other->id);
        $add(['price' => '11000'])->assertCreated()->assertJsonPath('data.organization_id', null);
        $row = collect($this->getJson("/api/material-prices?organization_id={$other->id}")->json('data'))->firstWhere('code', 'lead');
        $this->assertSame('13000.00', $row['current']['price']);
        $this->assertSame('11000.00', $row['company']['price']);
    }
}
