<?php

namespace Tests\Feature;

use App\Enums\AlertType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DismantlingStatus;
use App\Enums\DocumentType;
use App\Enums\UsageStatus;
use App\Models\Alert;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\DismantlingOrder;
use App\Models\Organization;
use App\Models\User;
use App\Services\DismantlingWorkflow;
use App\Services\IncidentService;
use Illuminate\Validation\ValidationException;

class ParallelCableTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private CableLine $line;

    private CableSegment $segment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        // 1 000 m route with two cables laid side by side
        $this->line = $this->line($this->org, $this->manager, [[
            'design_length_m' => '1000.00', 'laying_type' => 'underground', 'parallel_cable_count' => 2, 'geometry' => $this->lineString(),
        ]]);
        $this->segment = $this->line->segments()->firstOrFail();
    }

    /** Order on the given cables, taken through the required agreements up to "in progress". */
    private function startedOrder(array $cableIds): DismantlingOrder
    {
        $workflow = app(DismantlingWorkflow::class);
        $this->inspectLine($this->line, $this->manager, $this->user('tech_commission', $this->org));
        $this->login($this->manager);

        $order = $workflow->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id, 'cable_ids' => $cableIds]]], $this->manager);
        $workflow->transition($order, DismantlingOrderStatus::PendingReview, $this->manager);
        $workflow->transition($order, DismantlingOrderStatus::PendingAgreement, $this->manager);
        $safety = $this->user('safety', $this->org);
        foreach (['safety_agreement', 'operation_agreement'] as $kind) {
            $workflow->recordApproval($order, ['type' => $kind, 'decision' => 'approved'], $safety);
        }
        $this->attachDocument($order, DocumentType::WorkPermit, $this->manager);
        $workflow->transition($order, DismantlingOrderStatus::Approved, $this->user('management'));

        return $workflow->transition($order, DismantlingOrderStatus::InProgress, $this->manager);
    }

    public function test_route_and_physical_cable_length_are_separate_figures(): void
    {
        $this->login($this->user('management'));

        $this->getJson("/api/cable-segments/{$this->segment->id}")->assertOk()
            ->assertJsonPath('data.route_length_m', '1000.00')
            ->assertJsonPath('data.parallel_cable_count', 2)
            ->assertJsonPath('data.physical_length_m', '2000.00');
        $this->getJson("/api/cable-lines/{$this->line->id}")->assertOk()
            ->assertJsonPath('data.physical_length_m', '2000.00')
            ->assertJsonCount(2, 'data.segments.0.cables');

        $kpis = $this->getJson('/api/dashboard')->json('data.kpis');
        $this->assertSame('1000.00', $kpis['route_length_m']);
        $this->assertSame('2000.00', $kpis['physical_length_m']);

        // The route is drawn once, not once per cable
        $this->getJson('/api/map/features')->assertOk()
            ->assertJsonCount(1, 'features')
            ->assertJsonPath('features.0.properties.parallel_cable_count', 2)
            ->assertJsonPath('features.0.properties.physical_length_m', '2000.00');
    }

    public function test_removing_one_of_two_parallel_cables_leaves_the_other_in_place(): void
    {
        [$first, $second] = $this->segment->cables()->get()->all();
        $order = $this->startedOrder([$first->id]);
        $this->assertSame('1000.00', (string) $order->planned_length_m, 'one cable planned: 1 000 cable-m, not the whole 2 000');

        $workflow = app(DismantlingWorkflow::class);
        $workflow->recordEvent($order, ['type' => DismantlingEventType::Progress->value, 'cable_segment_id' => $this->segment->id, 'extracted_length_m' => '600.00'], $this->manager);
        $this->assertSame($first->id, $order->events()->where('type', 'progress')->value('parallel_cable_instance_id'), 'single cable in the order is taken by default');
        $this->attachDocument($order, DocumentType::DismantlingAct, $this->manager);
        $workflow->transition($order->refresh(), DismantlingOrderStatus::Completed, $this->manager);

        $this->assertSame(DismantlingStatus::Completed, $first->refresh()->dismantling_status);
        $this->assertSame(DismantlingStatus::NotPlanned, $second->refresh()->dismantling_status);
        $this->assertSame(UsageStatus::InUse, $second->effectiveUsageStatus(), 'the remaining cable keeps its usage');
        $this->assertSame(DismantlingStatus::PartiallyCompleted, $this->segment->refresh()->dismantling_status);
        $this->assertSame(DismantlingStatus::PartiallyCompleted, $this->line->refresh()->dismantling_status);

        $this->login($this->user('management'));
        $kpis = $this->getJson('/api/dashboard')->json('data.kpis');
        $this->assertSame('600.00', $kpis['dismantled_length_m']);
        $this->assertSame('2000.00', $kpis['physical_length_m']);

        // The other cable can still be planned later
        $next = $workflow->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id]]], $this->manager);
        $this->assertSame([$second->id], $next->cables()->pluck('parallel_cable_instances.id')->all());
    }

    public function test_progress_names_the_cable_when_several_are_in_the_order(): void
    {
        [$first, $second] = $this->segment->cables()->get()->all();
        $order = $this->startedOrder([$first->id, $second->id]);
        $this->login($this->manager);

        $this->postJson("/api/dismantling-orders/{$order->id}/events", ['type' => 'progress', 'cable_segment_id' => $this->segment->id, 'extracted_length_m' => '300'])
            ->assertStatus(422)->assertJsonValidationErrors('parallel_cable_instance_id');

        $this->postJson("/api/dismantling-orders/{$order->id}/events", ['type' => 'progress', 'parallel_cable_instance_id' => $second->id, 'extracted_length_m' => '300'])
            ->assertOk()
            ->assertJsonPath('data.planned_length_m', '2000.00')
            ->assertJsonPath('data.segments.0.cables.1.extracted_length_m', '300.00');

        // More out of one cable than its route: flagged, it may belong to the other cable
        $this->postJson("/api/dismantling-orders/{$order->id}/events", ['type' => 'progress', 'parallel_cable_instance_id' => $second->id, 'extracted_length_m' => '800'])->assertOk();
        $alert = Alert::query()->where('type', AlertType::LengthDiscrepancy->value)->where('subject_type', 'parallel_cable')->sole();
        $this->assertSame($second->id, $alert->subject_id);
    }

    public function test_a_cable_belongs_to_one_active_order_while_its_neighbour_may_be_in_another(): void
    {
        [$first, $second] = $this->segment->cables()->get()->all();
        $workflow = app(DismantlingWorkflow::class);
        $workflow->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id, 'cable_ids' => [$first->id]]]], $this->manager);

        $this->login($this->manager);
        $this->postJson('/api/dismantling-orders', ['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id, 'cable_ids' => [$first->id]]]])
            ->assertStatus(422)->assertJsonValidationErrors('segments');
        $this->postJson('/api/dismantling-orders', ['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id, 'cable_ids' => [$second->id]]]])
            ->assertCreated()->assertJsonPath('data.planned_length_m', '1000.00');
    }

    public function test_cable_count_follows_the_segment_and_keeps_cables_with_history(): void
    {
        $this->login($this->manager);
        $this->putJson("/api/cable-segments/{$this->segment->id}", ['parallel_cable_count' => 3])->assertOk()
            ->assertJsonPath('data.physical_length_m', '3000.00');
        $this->assertSame([1, 2, 3], $this->segment->cables()->pluck('sequence')->all());

        // The third cable is in an order: it cannot simply disappear
        $third = $this->segment->cables()->where('sequence', 3)->firstOrFail();
        app(DismantlingWorkflow::class)->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id, 'cable_ids' => [$third->id]]]], $this->manager);
        $this->putJson("/api/cable-segments/{$this->segment->id}", ['parallel_cable_count' => 2])->assertStatus(422)->assertJsonValidationErrors('parallel_cable_count');

        // Per-cable details: its own type and label
        $this->putJson("/api/parallel-cables/{$third->id}", ['label' => 'Shimoliy kabel', 'core_count' => 7])->assertOk()
            ->assertJsonPath('data.cables.2.name', 'Shimoliy kabel')
            ->assertJsonPath('data.cables.2.core_count', 7);
        $this->putJson("/api/parallel-cables/{$third->id}", ['usage_status' => 'not_in_use'])->assertStatus(422);
    }

    public function test_missing_part_fits_the_cable_metres_of_the_segment(): void
    {
        [$first] = $this->segment->cables()->get()->all();
        $service = app(IncidentService::class);
        $base = ['cable_segment_id' => $this->segment->id, 'status' => 'shortage', 'detected_on' => now()->toDateString()];

        // 2 000 cable-m on the segment: 1 500 m missing over both cables is possible…
        $service->create([...$base, 'length_m' => '1500.00'], $this->manager);
        // …but one cable holds only its 1 000 m route
        $this->expectException(ValidationException::class);
        $service->create([...$base, 'length_m' => '1200.00', 'parallel_cable_instance_id' => $first->id], $this->manager);
    }
}
