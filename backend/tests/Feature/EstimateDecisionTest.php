<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\CableType;
use App\Models\DismantlingExpenseCategory;
use App\Models\MaterialPrice;
use App\Models\MaterialType;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\User;
use App\Services\EstimateDecisionService;
use App\Services\MetalCompositionService;

/**
 * From the analysis to a decision on paper: commission protocol (bayonnoma) → order (buyruq).
 * 1 000 cable-m, lead 1 kg/m and copper 0.5 kg/m at 10 000 / 60 000 so'm → 40 000 so'm per metre against 20 000 of work.
 */
class EstimateDecisionTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private CableLine $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        $type = CableType::query()->create(['code' => 'T-D', 'name' => 'TEST MKSB']);
        $service = app(MetalCompositionService::class);
        $c = $service->submit($type, ['items' => $this->compositionItems(['aluminium' => '0', 'lead' => '1', 'copper' => '0.5']), 'source_type' => 'brand_normative', 'source_reference' => 'TEST'], $this->user('at_service'));
        $service->approve($c, $this->user('management'), null);
        $this->line = $this->line($this->org, $this->manager, [['design_length_m' => '1000.00', 'laying_type' => 'underground']], ['cable_type_id' => $type->id]);
        CableSegment::query()->where('cable_line_id', $this->line->id)->update(['usage_status' => 'not_in_use']);
        foreach (['lead' => '10000', 'copper' => '60000'] as $code => $price) {
            MaterialPrice::query()->create(['material_type_id' => MaterialType::query()->where('code', $code)->value('id'), 'price' => $price, 'currency' => 'UZS', 'valid_from' => now()->subDay()->toDateString(), 'source' => 'TEST']);
        }
    }

    /** @return array{0: int, 1: string} estimate id and version url */
    private function estimate(): array
    {
        $this->login($this->manager);
        $data = $this->postJson('/api/estimates', ['title' => 'TEST demontaj', 'organization_id' => $this->org->id, 'selection' => ['line_ids' => [$this->line->id]]])->assertCreated()->json('data');
        $url = "/api/estimates/{$data['id']}/versions/{$data['version']['id']}";
        $id = fn (string $model, string $code) => (int) $model::query()->where('code', $code)->value('id');
        $this->postJson("{$url}/lines", [
            'category_id' => $id(DismantlingExpenseCategory::class, 'labour'), 'unit_id' => $id(MeasurementUnit::class, 'man_day'),
            'description' => 'TEST', 'quantity' => '40', 'unit_price' => '500000', 'price_source' => 'TEST tarif',
        ])->assertCreated();

        return [$data['id'], $url];
    }

    private function approve(string $url): void
    {
        $this->login($this->manager);
        $this->postJson("{$url}/submit")->assertOk();
        $this->login($this->user('at_service', $this->org));
        $this->postJson("{$url}/technical-check")->assertOk();
        $this->login($this->user('accountant'));
        $this->postJson("{$url}/price-check")->assertOk();
        $this->login($this->user('management'));
        $this->postJson("{$url}/approve")->assertOk();
    }

    private function attach(string $type, int $id, string $documentType): void
    {
        $this->post('/api/documents', [
            'file' => $this->pdfUpload('skan.pdf'), 'documentable_type' => $type, 'documentable_id' => $id, 'type' => $documentType, 'title' => 'Imzolangan nusxa',
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    /** @return list<array<string, string>> */
    private function commission(): array
    {
        return [
            ['full_name' => 'TEST Rais', 'position' => 'Bosh muhandis', 'role' => 'chair', 'opinion' => 'agree'],
            ['full_name' => "TEST A'zo", 'position' => 'Bosh buxgalter', 'role' => 'member', 'opinion' => 'agree'],
            ['full_name' => 'TEST Kotib', 'position' => "AT xizmati mas'uli", 'role' => 'secretary', 'opinion' => 'agree'],
        ];
    }

    public function test_a_protocol_is_drafted_from_the_analysis_signed_and_an_order_is_generated_from_it(): void
    {
        [$id, $url] = $this->estimate();

        // Drafted from the figures: the recommended variant and its decision points
        $p = $this->postJson("{$url}/protocols", ['meeting_date' => now()->toDateString(), 'place' => 'Urganch sh.'])->assertCreated()->json('data');
        $this->assertStringStartsWith('BN-', $p['number']);
        $this->assertSame('draft', $p['status']);
        $this->assertSame('own', $p['recommended_variant']);
        $this->assertSame('own', $p['chosen_variant']);
        $this->assertStringContainsString("o'z kuchi bilan (xo'jalik usulida) demontaj qilinsin", $p['decisions'][0]);
        $this->assertStringContainsString($this->line->registry_number, $p['decisions'][0]);
        $this->assertSame(EstimateDecisionService::DIRECTIVE_POINT, end($p['decisions']));
        $this->assertStringContainsString("ma'lumot berdi", $p['heard']);
        $this->assertStringContainsString("40 000 so'm", $p['heard'], 'the figures of the estimate, not invented ones');
        $this->assertSame(['version', 'members', 'document'], array_keys($p['issues']));
        $pid = $p['id'];
        $this->postJson("{$url}/protocols")->assertStatus(422)->assertJsonPath('code', 'protocol_exists');

        // Not signable yet: the estimate is not approved, the commission is incomplete, no signed scan
        $this->postJson("/api/estimate-protocols/{$pid}/sign")->assertStatus(422)->assertJsonPath('code', 'protocol_incomplete');

        // Another variant rewrites the decision points; departing from the recommendation needs a reason
        $p = $this->putJson("/api/estimate-protocols/{$pid}", ['members' => $this->commission(), 'chosen_variant' => 'leave'])->assertOk()->json('data');
        $this->assertStringContainsString('joyida qoldirilsin', $p['decisions'][0]);
        $this->approve($url);
        $this->login($this->manager);
        $this->attach('estimate_protocol', $pid, 'commission_protocol');
        $this->postJson("/api/estimate-protocols/{$pid}/sign")->assertStatus(422)->assertJsonValidationErrors('decision_reason');
        $this->putJson("/api/estimate-protocols/{$pid}", ['chosen_variant' => 'own'])->assertOk();

        // A dissenting member must state the opinion
        $members = $this->commission();
        $members[1]['opinion'] = 'dissent';
        $this->putJson("/api/estimate-protocols/{$pid}", ['members' => $members])->assertOk();
        $this->postJson("/api/estimate-protocols/{$pid}/sign")->assertStatus(422)->assertJsonValidationErrors('members');
        $members[1]['note'] = 'Pudratchi orqali arzonroq bo\'lishi mumkin';
        $this->putJson("/api/estimate-protocols/{$pid}", ['members' => $members])->assertOk();
        $this->assertSame([], $this->getJson("/api/estimates/{$id}/decisions")->json('data.0.issues'), 'nothing left on the checklist');

        $p = $this->postJson("/api/estimate-protocols/{$pid}/sign")->assertOk()->json('data');
        $this->assertSame('signed', $p['status']);
        $this->assertTrue($p['can']['create_directive']);
        $this->putJson("/api/estimate-protocols/{$pid}", ['place' => 'x'])->assertStatus(422)->assertJsonPath('code', 'protocol_locked');
        $this->get("/api/estimate-protocols/{$pid}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

        // The order: the protocol's decisions become its items; the protocol point itself does not
        $d = $this->postJson("/api/estimate-protocols/{$pid}/directive")->assertCreated()->json('data');
        $this->assertSame('draft', $d['status']);
        $this->assertNull($d['number'], 'the number is given when the signed order is registered');
        $this->assertStringContainsString("o'z kuchi bilan demontaj qilish to'g'risida", $d['title']);
        $this->assertStringContainsString($p['number'], $d['preamble']);
        $texts = collect($d['items'])->pluck('text');
        $this->assertNotContains(EstimateDecisionService::DIRECTIVE_POINT, $texts->all());
        $this->assertSame(EstimateDecisionService::CONTROL_ITEM, $texts->last());
        $this->assertStringContainsString("o'z kuchi bilan", $texts->first());
        $this->postJson("/api/estimate-protocols/{$pid}/directive")->assertStatus(422)->assertJsonPath('code', 'directive_exists');

        $did = $d['id'];
        $this->postJson("/api/estimate-directives/{$did}/issue", ['number' => '45-b', 'order_date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['signer_name', 'document']);
        $items = $d['items'];
        $items[0]['responsible'] = "MGQB aloqa bo'yicha mas'uli";
        $items[0]['deadline'] = now()->addMonth()->toDateString();
        $this->putJson("/api/estimate-directives/{$did}", ['signer_name' => 'TEST Boshliq', 'items' => $items])->assertOk();
        $this->attach('estimate_directive', $did, 'company_order');
        $this->get("/api/estimate-directives/{$did}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->postJson("/api/estimate-directives/{$did}/issue", ['number' => '45-b', 'order_date' => now()->subYears(2)->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('order_date');
        $d = $this->postJson("/api/estimate-directives/{$did}/issue", ['number' => '45-b', 'order_date' => now()->toDateString()])->assertOk()->json('data');
        $this->assertSame('issued', $d['status']);
        $this->assertSame('45-b', $d['number']);
        $this->putJson("/api/estimate-directives/{$did}", ['title' => 'Boshqa sarlavha'])->assertStatus(422)->assertJsonPath('code', 'directive_locked');
        $this->get("/api/estimate-directives/{$did}/pdf")->assertOk();

        $list = $this->getJson("/api/estimates/{$id}/decisions")->assertOk()->json('data');
        $this->assertSame('issued', $list[0]['directives'][0]['status']);
        foreach (['estimate_protocol_created', 'estimate_protocol_signed', 'estimate_directive_created', 'estimate_directive_issued'] as $event) {
            $this->assertTrue(AuditLog::query()->where('event', $event)->exists(), $event);
        }
    }

    public function test_a_protocol_drafted_before_the_figures_changed_is_refreshed_before_signing(): void
    {
        [, $url] = $this->estimate();
        $pid = $this->postJson("{$url}/protocols", ['members' => $this->commission()])->assertCreated()->json('data.id');

        // Work grows after the draft: 40 → 60 man-days, so 30 000 so'm per metre instead of 20 000
        $this->postJson("{$url}/lines", [
            'category_id' => DismantlingExpenseCategory::query()->where('code', 'labour')->value('id'),
            'unit_id' => MeasurementUnit::query()->where('code', 'man_day')->value('id'),
            'description' => "TEST qo'shimcha", 'quantity' => '20', 'unit_price' => '500000', 'price_source' => 'TEST tarif',
        ])->assertCreated();
        $this->approve($url);
        $this->login($this->manager);
        $this->attach('estimate_protocol', $pid, 'commission_protocol');
        $this->postJson("/api/estimate-protocols/{$pid}/sign")->assertStatus(422)->assertJsonValidationErrors('analysis');

        $p = $this->postJson("/api/estimate-protocols/{$pid}/refresh")->assertOk()->json('data');
        $this->assertSame('30000.00', $p['analysis']['per_metre']['cost_lo']);
        $this->assertArrayNotHasKey('analysis', $p['issues']);
        $this->postJson("/api/estimate-protocols/{$pid}/sign")->assertOk()->assertJsonPath('data.status', 'signed');
    }

    public function test_protocols_follow_the_estimate_scope_and_a_draft_is_cancelled_not_deleted(): void
    {
        [$id, $url] = $this->estimate();
        $pid = $this->postJson("{$url}/protocols")->assertCreated()->json('data.id');

        // Another MGQB sees nothing; a viewer without decisions.manage only reads
        $this->login($this->user('mgqb_manager', $this->org()));
        $this->getJson("/api/estimates/{$id}/decisions")->assertForbidden();
        $this->putJson("/api/estimate-protocols/{$pid}", ['place' => 'x'])->assertForbidden();
        $this->get("/api/estimate-protocols/{$pid}/pdf")->assertForbidden();
        $this->login($this->user('at_service', $this->org));
        $this->getJson("/api/estimates/{$id}/decisions")->assertOk()->assertJsonPath('can.create', false)->assertJsonPath('data.0.can.update', false);
        $this->putJson("/api/estimate-protocols/{$pid}", ['place' => 'x'])->assertForbidden();
        $this->postJson("{$url}/protocols")->assertForbidden();

        // No order from a draft; a draft is cancelled with a reason, then a new protocol may be drafted
        $this->login($this->manager);
        $this->postJson("/api/estimate-protocols/{$pid}/directive")->assertStatus(422)->assertJsonPath('code', 'protocol_not_signed');
        $this->postJson("/api/estimate-protocols/{$pid}/cancel", ['reason' => ''])->assertStatus(422);
        $this->postJson("/api/estimate-protocols/{$pid}/cancel", ['reason' => 'Komissiya tarkibi o\'zgardi'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("{$url}/protocols")->assertCreated();
        $this->assertCount(2, $this->getJson("/api/estimates/{$id}/decisions")->json('data'));

        // The central office prepares protocols for any MGQB
        $this->login($this->user('management'));
        $this->getJson("/api/estimates/{$id}/decisions")->assertOk()->assertJsonPath('can.create', true);
    }
}
