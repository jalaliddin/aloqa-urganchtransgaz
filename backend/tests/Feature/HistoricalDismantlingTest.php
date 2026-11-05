<?php

namespace Tests\Feature;

use App\Enums\AlertType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DocumentType;
use App\Exports\ArrayExport;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\CableIncident;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\HistoricalDismantling;
use App\Models\Organization;
use App\Models\User;
use App\Services\CableBalanceService;
use App\Services\DismantlingWorkflow;
use App\Services\HistoricalDismantlingService;
use App\Services\IncidentService;
use App\Support\Decimal;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

/** v4: historical dismantling, the remaining-cable ledger and protection against counting a cable twice. */
class HistoricalDismantlingTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private User $approver;

    private CableLine $line;

    private CableSegment $segment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        $this->approver = $this->user('tech_commission', $this->org);
        // 1 000 m route, two cables side by side: 2 000 cable-m
        $this->line = $this->line($this->org, $this->manager, [[
            'design_length_m' => '1000.00', 'laying_type' => 'underground', 'parallel_cable_count' => 2, 'geometry' => $this->lineString(),
        ]]);
        $this->segment = $this->line->segments()->with('cables')->firstOrFail();
    }

    /** An approved historical record on the given cable. */
    private function approved(int $cableIndex, string $length, array $extra = []): HistoricalDismantling
    {
        $service = app(HistoricalDismantlingService::class);
        $record = $service->create([
            'cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $this->segment->cables[$cableIndex]->id,
            'dismantled_on' => '2019-03-15', 'physical_length_m' => $length, 'act_number' => 'DA-'.uniqid(), ...$extra,
        ], $this->manager);
        $this->attachDocument($record, DocumentType::DismantlingAct, $this->manager);

        return $service->approve($record->refresh(), $this->approver, $extra['resolution'] ?? null);
    }

    private function balance(): array
    {
        return app(CableBalanceService::class)->forSegment($this->segment->fresh());
    }

    public function test_documents_and_a_second_person_are_needed_before_a_record_reduces_the_cable(): void
    {
        [$first] = $this->segment->cables->all();
        $this->login($this->manager);
        $id = $this->postJson('/api/historical-dismantlings', [
            'cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $first->id,
            'dismantled_on' => '2018-06-01', 'date_precision' => 'month', 'from_m' => 0, 'to_m' => 700, 'physical_length_m' => '700',
            'act_number' => 'DA-17', 'act_date' => '2018-06-20', 'executor' => 'TEST brigada',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'documents_incomplete')
            ->assertJsonPath('data.route_length_m', '700.00')
            ->json('data.id');
        // Without approval the cable is not reduced: the record is "uncertain"
        $this->assertSame('2000.00', $this->balance()['remaining_m']);
        $this->assertSame('700.00', $this->balance()['uncertain_m']);

        $this->login($this->approver);
        $this->postJson("/api/historical-dismantlings/{$id}/approve")->assertStatus(422)->assertJsonPath('code', 'invalid_status');

        $record = HistoricalDismantling::query()->find($id);
        $this->attachDocument($record, DocumentType::DismantlingAct, $this->manager);
        $this->assertSame('pending_approval', $record->refresh()->status->value);

        // The author cannot approve their own record
        $this->manager->givePermissionTo('historical.approve');
        $this->login($this->manager->fresh());
        $this->postJson("/api/historical-dismantlings/{$id}/approve")->assertStatus(422)->assertJsonPath('code', 'segregation_of_duties');

        $this->login($this->approver);
        $this->postJson("/api/historical-dismantlings/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $balance = $this->balance();
        $this->assertSame('1300.00', $balance['remaining_m'], 'only the dismantled cable is reduced, not the whole trench');
        $this->assertSame(['300.00', '1000.00'], array_column($balance['cables'], 'remaining_m'));
        $this->assertSame('700.00', $balance['historical_m']);
        $this->assertTrue(AuditLog::query()->where('event', 'historical_dismantling_approved')->where('auditable_id', $id)->exists());

        // An approved record changes only by a revision with a reason and a document
        $this->login($this->manager);
        $this->putJson("/api/historical-dismantlings/{$id}", ['physical_length_m' => '650'])->assertStatus(422)->assertJsonPath('code', 'historical_locked');
        $this->login($this->approver);
        $doc = $record->documents()->first();
        $this->postJson("/api/historical-dismantlings/{$id}/revise", ['physical_length_m' => '650'])->assertStatus(422)->assertJsonValidationErrors(['reason', 'document_id']);
        $this->postJson("/api/historical-dismantlings/{$id}/revise", ['physical_length_m' => '650', 'to_m' => 650, 'reason' => "Dalolatnoma qayta o'lchandi", 'document_id' => $doc->id])
            ->assertOk()->assertJsonPath('data.physical_length_m', '650.00');
        $this->assertSame('1350.00', $this->balance()['remaining_m']);
        $this->assertSame('700.00', AuditLog::query()->where('event', 'historical_dismantling_revised')->sole()->old_values['physical_length_m']);
    }

    public function test_unknown_date_and_length_stay_unknown_and_never_reduce_the_balance(): void
    {
        $service = app(HistoricalDismantlingService::class);
        $record = $service->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $this->segment->cables[1]->id, 'date_precision' => 'unknown', 'dismantled_on' => '2000-01-01', 'information_source' => 'Faxriy xodim xotirasi'], $this->manager);
        $this->assertNull($record->dismantled_on, 'no placeholder date is invented');
        $this->assertNull($record->physical_length_m);
        $this->attachDocument($record, DocumentType::CompanyOrder, $this->manager);

        $this->login($this->approver);
        $this->postJson("/api/historical-dismantlings/{$record->id}/approve")->assertStatus(422)->assertJsonPath('code', 'length_unknown');
        $this->assertSame('2000.00', $this->balance()['remaining_m']);
        $this->assertSame(1, $this->balance()['pending_historical_count']);

        $this->postJson("/api/historical-dismantlings/{$record->id}/reject", ['reason' => "Tasdiqlovchi ma'lumot yo'q"])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(0, $this->balance()['pending_historical_count']);
    }

    public function test_overlapping_or_repeated_records_are_flagged_and_never_taken_twice(): void
    {
        [$first, $second] = $this->segment->cables->all();
        $this->approved(0, '700', ['from_m' => 0, 'to_m' => 700, 'act_number' => 'DA-1', 'act_date' => '2019-03-15']);

        // The same span of the same cable again
        $service = app(HistoricalDismantlingService::class);
        $overlap = $service->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $first->id, 'dismantled_on' => '2020-01-10', 'from_m' => 500, 'to_m' => 900, 'physical_length_m' => '400'], $this->manager);
        $this->assertSame(['overlap', 'exceeds'], array_column($overlap->review_flags, 'type'));
        $this->assertTrue(Alert::query()->where('type', AlertType::OverlappingDismantling->value)->where('subject_id', $overlap->id)->exists());
        $this->attachDocument($overlap, DocumentType::DismantlingAct, $this->manager);

        $this->login($this->approver);
        $this->postJson("/api/historical-dismantlings/{$overlap->id}/approve")->assertStatus(422)->assertJsonValidationErrors('resolution');
        $this->postJson("/api/historical-dismantlings/{$overlap->id}/approve", ['resolution' => 'Tekshirildi'])->assertStatus(422)->assertJsonPath('code', 'exceeds_cable_length');
        $this->assertSame('300.00', $this->balance()['cables'][0]['remaining_m']);

        // The same act on the other cable is a different cable: allowed, but flagged as a possible repeat
        $repeat = $service->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $second->id, 'dismantled_on' => '2019-03-15', 'physical_length_m' => '200', 'act_number' => 'DA-1', 'act_date' => '2019-03-15'], $this->manager);
        $this->assertSame([], $repeat->review_flags ?? [], 'another cable: no overlap with the first cable');

        // A record longer than the cable itself is refused outright
        $this->login($this->manager);
        $this->postJson('/api/historical-dismantlings', ['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $second->id, 'dismantled_on' => '2019-01-01', 'physical_length_m' => '1500'])
            ->assertStatus(422)->assertJsonValidationErrors('physical_length_m');
        // Several cables: the cable must be named
        $this->postJson('/api/historical-dismantlings', ['cable_segment_id' => $this->segment->id, 'dismantled_on' => '2019-01-01', 'physical_length_m' => '100'])
            ->assertStatus(422)->assertJsonValidationErrors('parallel_cable_instance_id');
    }

    public function test_ledger_identity_with_historical_platform_and_documented_loss(): void
    {
        [$first, $second] = $this->segment->cables->all();
        $this->approved(0, '700', ['from_m' => 0, 'to_m' => 700]);

        // Platform dismantling of the rest of cable 1 (200 of its remaining 300)
        $workflow = app(DismantlingWorkflow::class);
        $this->inspectLine($this->line, $this->manager, $this->user('tech_commission', $this->org));
        $this->login($this->manager);
        $order = $workflow->create(['cable_line_id' => $this->line->id, 'segments' => [['id' => $this->segment->id, 'cable_ids' => [$first->id]]]], $this->manager);
        $this->assertSame('300.00', (string) $order->planned_length_m, 'what was dismantled before the platform is not planned again');
        $workflow->transition($order, DismantlingOrderStatus::PendingReview, $this->manager);
        $workflow->transition($order, DismantlingOrderStatus::PendingAgreement, $this->manager);
        $safety = $this->user('safety', $this->org);
        foreach (['safety_agreement', 'operation_agreement'] as $kind) {
            $workflow->recordApproval($order, ['type' => $kind, 'decision' => 'approved'], $safety);
        }
        $this->attachDocument($order, DocumentType::WorkPermit, $this->manager);
        $workflow->transition($order, DismantlingOrderStatus::Approved, $this->user('management'));
        $workflow->transition($order, DismantlingOrderStatus::InProgress, $this->manager);
        $workflow->recordEvent($order, ['type' => DismantlingEventType::Progress->value, 'cable_segment_id' => $this->segment->id, 'extracted_length_m' => '200.00'], $this->manager);

        // A documented theft on cable 2, and an unconfirmed shortage on it
        $incidents = app(IncidentService::class);
        $stolen = $incidents->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $second->id, 'status' => 'suspected', 'detected_on' => now()->toDateString(), 'length_m' => '50.00'], $this->manager);
        CableIncident::query()->whereKey($stolen->id)->update(['status' => 'confirmed']);
        $incidents->create(['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $second->id, 'status' => 'shortage', 'detected_on' => now()->toDateString(), 'length_m' => '30.00'], $this->manager);

        $b = $this->balance();
        $this->assertSame('2000.00', $b['baseline_m']);
        $this->assertSame('700.00', $b['historical_m']);
        $this->assertSame('200.00', $b['platform_m']);
        $this->assertSame('50.00', $b['theft_m']);
        $this->assertSame('1050.00', $b['present_m']);
        $this->assertSame('30.00', $b['uncertain_m'], 'a shortage is not a confirmed loss: shown apart');
        // baseline = present + dismantled (historical + platform) + documented loss + other
        $this->assertSame('2000.00', Decimal::sum([$b['present_m'], $b['historical_m'], $b['platform_m'], $b['theft_m'], $b['other_m']]));
        $this->assertSame(['100.00', '950.00'], array_column($b['cables'], 'remaining_m'));

        // Taking more from cable 1 than is left (700 historical + 200 + 400 > 1 000) is flagged for review
        $workflow->recordEvent($order->refresh(), ['type' => DismantlingEventType::Progress->value, 'cable_segment_id' => $this->segment->id, 'extracted_length_m' => '400.00'], $this->manager);
        $alert = Alert::query()->where('type', AlertType::LengthDiscrepancy->value)->where('subject_type', 'parallel_cable')->sole();
        $this->assertStringContainsString('tarixiy demontaj', $alert->message);
        $this->assertSame('300.00', $this->balance()['cables'][0]['overrun_m']);

        $this->login($this->user('management'));
        $this->getJson("/api/cable-lines/{$this->line->id}/balance")->assertOk()
            ->assertJsonPath('data.totals.route_m', '1000.00')
            ->assertJsonPath('data.totals.cable_count', 2)
            ->assertJsonPath('data.totals.historical_m', '700.00');
        $kpis = $this->getJson('/api/dashboard')->json('data.balance');
        $this->assertSame('700.00', $kpis['historical_m']);
    }

    public function test_excel_import_reports_accepted_rejected_and_review_rows(): void
    {
        $this->approved(0, '300', ['from_m' => 0, 'to_m' => 300]);
        $this->login($this->manager);
        $this->get('/api/historical-dismantlings/template')->assertOk();

        $row = fn (array $v) => array_values(array_merge(array_fill_keys(HistoricalDismantlingService::IMPORT_COLUMNS, null), $v));
        $code = $this->segment->code;
        $file = UploadedFile::fake()->createWithContent('import.xlsx', Excel::raw(new ArrayExport('Tarixiy demontaj', HistoricalDismantlingService::IMPORT_COLUMNS, [
            $row(['reyestr_raqami' => $this->line->registry_number, 'uchastka_kodi' => $code, 'kabel_raqami' => 2, 'sana' => '15.03.2019', 'kabel_m' => 400, 'dalolatnoma_raqami' => 'DA-9']),
            $row(['reyestr_raqami' => $this->line->registry_number, 'uchastka_kodi' => $code, 'kabel_raqami' => 1, 'sana' => '01.04.2019', 'boshlanish_m' => 200, 'tugash_m' => 500, 'kabel_m' => 300]),
            $row(['reyestr_raqami' => 'KL-YOQ-0001', 'uchastka_kodi' => $code, 'kabel_m' => 10]),
            $row(['reyestr_raqami' => $this->line->registry_number, 'uchastka_kodi' => $code, 'kabel_raqami' => 3, 'kabel_m' => 10]),
            $row(['reyestr_raqami' => $this->line->registry_number, 'uchastka_kodi' => $code, 'kabel_raqami' => 2, 'sana' => '31-02-2019', 'kabel_m' => 10]),
            $row(['reyestr_raqami' => $this->line->registry_number, 'uchastka_kodi' => $code, 'kabel_raqami' => 2, 'sana' => '15.03.2019', 'kabel_m' => 400, 'dalolatnoma_raqami' => 'DA-9']),
        ]), \Maatwebsite\Excel\Excel::XLSX));

        // Dry run: nothing saved
        $report = $this->post('/api/historical-dismantlings/import', ['file' => $file, 'dry_run' => 1])->assertOk()->json('data');
        $this->assertSame(['accepted', 'review', 'rejected', 'rejected', 'rejected', 'rejected'], array_column($report['rows'], 'status'));
        $this->assertSame(1, HistoricalDismantling::query()->count());

        $report = $this->post('/api/historical-dismantlings/import', ['file' => $file])->assertOk()->json('data');
        $this->assertSame([1, 1, 4], [$report['accepted'], $report['review'], $report['rejected']]);
        $this->assertNotNull($report['batch_id']);
        // Imported rows are never approved automatically
        $this->assertSame(['documents_incomplete', 'documents_incomplete'], HistoricalDismantling::query()->where('import_batch_id', $report['batch_id'])->pluck('status')->map->value->all());
        $this->assertSame('2000.00', Decimal::sum([$this->balance()['remaining_m'], '300']));
    }

    public function test_historical_layer_and_organisation_isolation(): void
    {
        $record = $this->approved(1, '500', ['from_m' => 0, 'to_m' => 500, 'geometry' => $this->lineString(points: 2), 'geometry_source' => 'manual']);
        $this->login($this->user('management'));
        $this->getJson('/api/historical-dismantlings/features')->assertOk()
            ->assertJsonPath('features.0.properties.number', $record->number)
            ->assertJsonPath('features.0.properties.status', 'approved');

        $other = $this->user('mgqb_manager', $this->org());
        $this->login($other);
        $this->getJson("/api/historical-dismantlings/{$record->id}")->assertForbidden();
        $this->assertSame([], $this->getJson('/api/historical-dismantlings')->json('data'));
        $this->postJson('/api/historical-dismantlings', ['cable_segment_id' => $this->segment->id, 'parallel_cable_instance_id' => $this->segment->cables[0]->id, 'date_precision' => 'unknown'])->assertForbidden();
        $this->getJson("/api/cable-lines/{$this->line->id}/balance")->assertForbidden();
    }
}
