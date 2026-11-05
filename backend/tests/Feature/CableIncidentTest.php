<?php

namespace Tests\Feature;

use App\Enums\AlertType;
use App\Enums\DismantlingEventType;
use App\Enums\DocumentType;
use App\Enums\IncidentReviewDecision;
use App\Enums\IncidentStatus;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\CableIncident;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\CableType;
use App\Models\DismantlingEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\DismantlingWorkflow;
use App\Services\IncidentService;
use App\Services\MetalCompositionService;

class CableIncidentTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private CableLine $line;

    private CableSegment $segment;

    /** Route of the TEST segment: (60.60, 41.50) → (60.61, 41.505) → (60.62, 41.51) */
    private array $route;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        $this->route = $this->lineString();
        $this->line = $this->line($this->org, $this->manager, [['design_length_m' => '1000.00', 'laying_type' => 'underground', 'geometry' => $this->route]]);
        $this->segment = $this->line->segments()->firstOrFail();
    }

    /** A piece of the first route edge (exactly on the route). */
    private function onRoute(): array
    {
        return ['type' => 'LineString', 'coordinates' => [[60.60, 41.50], [60.605, 41.5025]]];
    }

    private function payload(array $overrides = []): array
    {
        return [
            'cable_line_id' => $this->line->id,
            'cable_segment_id' => $this->segment->id,
            'status' => 'suspected',
            'detected_on' => now()->subDay()->toDateString(),
            'length_m' => '300.00',
            'description' => 'TEST: kabel qismi yo\'qolgan',
            ...$overrides,
        ];
    }

    private function incident(array $overrides = [], ?User $by = null): CableIncident
    {
        $data = $this->payload($overrides);
        unset($data['cable_line_id']);

        return app(IncidentService::class)->create($data, $by ?? $this->manager);
    }

    public function test_part_is_recorded_against_its_line_with_geometry_along_the_route(): void
    {
        $type = CableType::query()->create(['code' => 'T-1', 'name' => 'TEST MKSB', 'brand' => 'MKSB']);
        $this->line->update(['cable_type_id' => $type->id]);
        $this->login($this->manager);

        $response = $this->postJson('/api/incidents', $this->payload(['geometry' => $this->onRoute(), 'geometry_source' => 'gps', 'geometry_source_note' => 'TEST GPS']))
            ->assertCreated()
            ->assertJsonPath('data.status', 'suspected')
            ->assertJsonPath('data.verification_status', 'pending')
            ->assertJsonPath('data.line.registry_number', $this->line->registry_number)
            ->assertJsonPath('data.segment.code', $this->segment->code)
            ->assertJsonPath('data.cable_type.name', 'TEST MKSB')
            ->assertJsonPath('data.organization_id', $this->org->id)
            ->assertJsonPath('data.has_geometry', true)
            ->assertJsonPath('data.geometry_source', 'gps');
        $this->assertMatchesRegularExpression('/^HD-\d{4}-\d{4}$/', $response->json('data.number'));

        // The main line keeps its own route; the change is audited
        $this->assertSame($this->route['coordinates'], $this->segment->refresh()->geometry['coordinates']);
        $this->assertTrue(AuditLog::query()->where('auditable_type', 'cable_incident')->where('event', 'created')->exists());

        // Shown on the map as its own layer
        $this->getJson('/api/map/incidents')->assertOk()
            ->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.properties.status', 'suspected')
            ->assertJsonPath('features.0.properties.registry_number', $this->line->registry_number);
    }

    public function test_geometry_must_follow_the_route_of_its_segment(): void
    {
        $this->login($this->manager);

        $away = ['type' => 'LineString', 'coordinates' => [[60.60, 41.52], [60.605, 41.5225]]];
        $this->postJson('/api/incidents', $this->payload(['geometry' => $away, 'geometry_source' => 'manual']))
            ->assertStatus(422)->assertJsonValidationErrors('geometry');

        // No made-up coordinates: a source is required…
        $this->postJson('/api/incidents', $this->payload(['geometry' => $this->onRoute()]))
            ->assertStatus(422)->assertJsonValidationErrors('geometry_source');

        // …and a segment without a route cannot carry a drawn part
        $bare = $this->line($this->org, $this->manager)->segments()->firstOrFail();
        $this->postJson('/api/incidents', $this->payload(['cable_line_id' => $bare->cable_line_id, 'cable_segment_id' => $bare->id, 'geometry' => $this->onRoute(), 'geometry_source' => 'manual']))
            ->assertStatus(422)->assertJsonValidationErrors('geometry');

        // Without geometry the record is kept and listed as such
        $this->postJson('/api/incidents', $this->payload())->assertCreated()->assertJsonPath('data.has_geometry', false);
    }

    public function test_recorded_lengths_never_exceed_the_segment(): void
    {
        $this->login($this->manager);

        $this->postJson('/api/incidents', $this->payload(['length_m' => '1200.00']))->assertStatus(422)->assertJsonValidationErrors('length_m');
        $this->postJson('/api/incidents', $this->payload(['length_m' => '700.00']))->assertCreated();
        $this->postJson('/api/incidents', $this->payload(['length_m' => '400.00']))->assertStatus(422)->assertJsonValidationErrors('length_m');
        $this->postJson('/api/incidents', $this->payload(['length_m' => '300.00']))->assertCreated();
    }

    public function test_theft_is_confirmed_only_by_another_person_on_the_basis_of_a_document(): void
    {
        // A registration may not claim a verified status; the attempt is recorded
        $this->login($this->manager);
        $this->postJson('/api/incidents', $this->payload(['status' => 'confirmed']))->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertTrue(Alert::query()->where('type', AlertType::UnauthorizedStatusChange->value)->exists());

        $commission = $this->user('tech_commission', $this->org);
        $incident = $this->incident(by: $commission);

        // The registrant cannot verify their own record
        $this->login($commission);
        $this->postJson("/api/incidents/{$incident->id}/review", ['decision' => 'confirm', 'comment' => 'TEST tasdiq'])
            ->assertStatus(422)->assertJsonPath('code', 'segregation_of_duties');
        $this->assertTrue(Alert::query()->where('type', AlertType::SegregationOfDuties->value)->exists());

        // A user without the verification right cannot verify at all
        $this->login($this->manager);
        $this->postJson("/api/incidents/{$incident->id}/review", ['decision' => 'confirm', 'comment' => 'TEST tasdiq'])->assertForbidden();

        // Another verifier: a photo alone is not a supporting document
        $verifier = $this->login($this->user('management'));
        $this->attachDocument($incident, DocumentType::Photo, $commission);
        $this->postJson("/api/incidents/{$incident->id}/review", ['decision' => 'confirm', 'comment' => 'TEST tasdiq'])
            ->assertStatus(422)->assertJsonPath('code', 'basis_document_missing');
        $this->assertSame(IncidentStatus::Suspected, $incident->refresh()->status);

        $this->attachDocument($incident, DocumentType::IncidentAct, $commission);
        $this->postJson("/api/incidents/{$incident->id}/review", ['decision' => 'confirm', 'comment' => 'Dalolatnoma asosida'])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.verified_by', $verifier->name)
            ->assertJsonPath('data.reviews.0.decision', 'confirm')
            ->assertJsonPath('data.reviews.0.comment', 'Dalolatnoma asosida')
            ->assertJsonPath('data.basis_documents_count', 1);
        $this->assertTrue(AuditLog::query()->where('event', 'incident_reviewed')->where('auditable_id', $incident->id)->exists());

        // A verified record is no longer edited directly
        $this->login($commission);
        $this->putJson("/api/incidents/{$incident->id}", ['description' => 'TEST'])->assertForbidden();
    }

    public function test_a_returned_record_goes_back_to_review_after_correction_and_may_be_dismissed(): void
    {
        $incident = $this->incident();
        $verifier = $this->user('management');

        $this->login($verifier);
        $this->postJson("/api/incidents/{$incident->id}/review", ['decision' => 'return', 'comment' => 'Uzunlikni aniqlashtiring'])
            ->assertOk()->assertJsonPath('data.verification_status', 'returned')->assertJsonPath('data.status', 'suspected');

        $this->login($this->manager);
        $this->putJson("/api/incidents/{$incident->id}", ['length_m' => '250.00', 'status' => 'shortage'])
            ->assertOk()->assertJsonPath('data.verification_status', 'pending')->assertJsonPath('data.status', 'shortage');

        $this->login($verifier);
        $this->postJson("/api/incidents/{$incident->id}/review", ['decision' => 'dismiss', 'comment' => "O'lchov xatosi aniqlandi"])
            ->assertOk()->assertJsonPath('data.status', 'dismissed');

        // A dismissed record no longer counts as missing anywhere
        $this->getJson('/api/map/incidents')->assertJsonCount(0, 'features');
        $this->assertSame(0, $this->getJson('/api/dashboard')->json('data.incidents.shortage.count'));
    }

    public function test_missing_parts_are_never_counted_as_dismantled_or_received(): void
    {
        $incident = $this->incident(['length_m' => '300.00']);
        $this->attachDocument($incident, DocumentType::IncidentAct, $this->manager);
        app(IncidentService::class)->review($incident, IncidentReviewDecision::Confirm, 'TEST tasdiq', $this->user('management'));

        $this->login($this->user('management'));
        $dashboard = $this->getJson('/api/dashboard')->assertOk()->json('data');
        $this->assertSame('0.00', $dashboard['kpis']['dismantled_length_m']);
        $this->assertSame([], $dashboard['kpis']['materials_received']);
        $this->assertSame('300.00', $dashboard['incidents']['confirmed']['length_m']);

        $row = collect($this->getJson('/api/reports/by_organization')->json('data'))->firstWhere('organization_id', $this->org->id);
        $this->assertSame('0.00', $row['dismantled_length_m']);
        $this->assertSame('300.00', $row['stolen_length_m']);
        $this->assertSame('0.00', $row['unconfirmed_missing_length_m']);
    }

    public function test_overlap_of_dismantled_and_missing_length_is_flagged(): void
    {
        // 800 m extracted on the 1000 m segment by a dismantling order…
        $order = app(DismantlingWorkflow::class)->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id]]], $this->manager);
        DismantlingEvent::query()->create([
            'dismantling_order_id' => $order->id, 'type' => DismantlingEventType::Progress, 'occurred_at' => now(),
            'cable_segment_id' => $this->segment->id, 'extracted_length_m' => '800.00', 'user_id' => $this->manager->id,
        ]);

        // …plus 300 m recorded as stolen is more than the segment: checked, not silently summed
        $this->incident(['length_m' => '300.00']);

        $alert = Alert::query()->where('type', AlertType::QuantityMixing->value)->sole();
        $this->assertSame('cable_segment', $alert->subject_type);
        $this->assertStringContainsString('ikki marta', $alert->message);
    }

    public function test_other_organisations_cannot_see_or_record_incidents(): void
    {
        $incident = $this->incident();
        $other = $this->org();
        $this->login($this->user('mgqb_manager', $other));

        $this->getJson("/api/incidents/{$incident->id}")->assertForbidden();
        $this->getJson('/api/incidents')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/map/incidents')->assertJsonCount(0, 'features');
        $this->postJson('/api/incidents', $this->payload())->assertStatus(422)->assertJsonValidationErrors('cable_line_id');
        $this->getJson("/api/documents?documentable_type=cable_incident&documentable_id={$incident->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_documents_of_an_incident_keep_their_details_and_missing_ones_are_flagged(): void
    {
        $incident = $this->incident();
        $this->login($this->manager);

        $this->post('/api/documents', [
            'file' => $this->pdfUpload(), 'documentable_type' => 'cable_incident', 'documentable_id' => $incident->id,
            'type' => 'authority_response', 'title' => 'TEST IIB javobi', 'number' => '17/245', 'document_date' => now()->subDay()->toDateString(),
            'issued_by' => 'TEST tuman IIB', 'description' => 'TEST izoh',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.issued_by', 'TEST tuman IIB')->assertJsonPath('data.number', '17/245');

        // A record without any supporting document is flagged after the grace period, then closed once one arrives
        $bare = $this->incident(['length_m' => '100.00']);
        $bare->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();
        $this->artisan('app:scan-missing-documents')->assertSuccessful();
        $alert = Alert::query()->where('type', AlertType::MissingDocument->value)->where('subject_type', 'cable_incident')->sole();
        $this->assertSame($bare->id, $alert->subject_id);

        $this->attachDocument($bare, DocumentType::ComparisonAct, $this->manager);
        $this->artisan('app:scan-missing-documents')->assertSuccessful();
        $this->assertSame('resolved', $alert->refresh()->status->value);
    }

    public function test_metal_of_a_part_is_reported_separately_with_unknown_kept_unknown(): void
    {
        $type = CableType::query()->create(['code' => 'T-2', 'name' => 'TEST TZG', 'brand' => 'TZG']);
        $service = app(MetalCompositionService::class);
        $composition = $service->submit($type, [
            'items' => $this->compositionItems(['aluminium' => null, 'lead' => '1.2', 'copper' => '0.4']),
            'source_type' => 'brand_normative', 'source_reference' => 'TEST normativ',
        ], $this->manager);
        $service->approve($composition, $this->user('management'), null);
        $this->line->update(['cable_type_id' => $type->id]);

        $incident = $this->incident(['length_m' => '250.00']);
        // A later change of the line's type does not rewrite what was missing
        $this->line->update(['cable_type_id' => CableType::query()->create(['code' => 'T-3', 'name' => 'TEST yangi'])->id]);

        $this->login($this->user('management'));
        $this->getJson("/api/incidents/{$incident->id}")->assertOk()
            ->assertJsonPath('data.metal.materials.lead.theoretical', '300.000')
            ->assertJsonPath('data.metal.materials.copper.theoretical', '100.000')
            ->assertJsonPath('data.metal.materials.aluminium.theoretical', null);

        $report = $this->getJson('/api/reports/incident_metals')->assertOk();
        $this->assertSame('300.000', $report->json('data.0.m_lead'));
        $this->assertNull($report->json('data.0.m_aluminium'));

        $summary = collect($this->getJson('/api/incidents/summary')->assertOk()->json('data'))->keyBy('status');
        $this->assertSame('250.00', $summary['suspected']['length_m']);
        $this->assertFalse($summary['suspected']['materials']['aluminium']['complete']);
        $this->assertNull($summary['suspected']['materials']['aluminium']['known']);
        $this->assertSame('300.000', $summary['suspected']['materials']['lead']['known']);
        $this->assertSame(0, $summary['confirmed']['count']);

        $rows = $this->getJson('/api/reports/incidents')->assertOk()->json('data');
        $this->assertSame($incident->number, $rows[0]['number']);
        $this->assertFalse($rows[0]['has_basis']);
        $this->assertSame('Geometriya kiritilmagan', $rows[0]['location']);
    }

    public function test_incident_reports_need_the_incident_right(): void
    {
        $keeper = $this->user('warehouse_keeper', $this->org);
        $keeper->givePermissionTo('reports.view');
        $this->login($keeper);

        $keys = array_column($this->getJson('/api/reports')->assertOk()->json('data'), 'key');
        $this->assertNotContains('incidents', $keys);
        $this->assertContains('registry', $keys);
        $this->getJson('/api/reports/incidents')->assertForbidden();
        $this->getJson('/api/incidents')->assertForbidden();
    }

    public function test_inventory_shortage_alone_never_becomes_a_theft(): void
    {
        $this->inspectLine($this->line, $this->manager, $this->user('tech_commission', $this->org));

        $this->assertSame(0, CableIncident::query()->count());
    }
}
