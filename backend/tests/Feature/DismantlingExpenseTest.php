<?php

namespace Tests\Feature;

use App\Enums\AlertType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DocumentType;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\CableLine;
use App\Models\DismantlingExpense;
use App\Models\DismantlingExpenseCategory;
use App\Models\DismantlingOrder;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\User;
use App\Services\DismantlingWorkflow;

/** Dismantling expenses (v3): server-side amounts, workflow, allocation, cost per cable metre, visibility. */
class DismantlingExpenseTest extends FeatureTestCase
{
    private Organization $org;

    private User $manager;

    private User $accountant;

    private CableLine $line;

    private DismantlingOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->org();
        $this->manager = $this->user('mgqb_manager', $this->org);
        $this->accountant = $this->user('accountant');
        // Two 500 m segments; the second has two cables side by side (1 000 cable-m)
        $this->line = $this->line($this->org, $this->manager, [
            ['laying_type' => 'underground', 'design_length_m' => '500.00'],
            ['laying_type' => 'underground', 'design_length_m' => '500.00', 'parallel_cable_count' => 2],
        ]);
        $this->order = $this->startedOrder();
    }

    private function startedOrder(): DismantlingOrder
    {
        $workflow = app(DismantlingWorkflow::class);
        $this->inspectLine($this->line, $this->manager, $this->user('tech_commission', $this->org));
        $this->login($this->manager);
        $order = $workflow->create(['cable_line_id' => $this->line->id, 'segments' => $this->line->segments()->pluck('id')->map(fn ($id) => ['id' => $id])->all()], $this->manager);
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

    private function progress(int $segmentIndex, string $metres, ?int $cableIndex = null): void
    {
        $segment = $this->line->segments()->orderBy('sequence')->with('cables')->get()[$segmentIndex];
        app(DismantlingWorkflow::class)->recordEvent($this->order, array_filter([
            'type' => DismantlingEventType::Progress->value,
            'cable_segment_id' => $segment->id,
            'parallel_cable_instance_id' => $cableIndex !== null ? $segment->cables[$cableIndex]->id : null,
            'extracted_length_m' => $metres,
        ]), $this->manager);
        $this->order->refresh();
    }

    private function category(string $code): DismantlingExpenseCategory
    {
        return DismantlingExpenseCategory::query()->where('code', $code)->firstOrFail();
    }

    private function unit(string $code): int
    {
        return (int) MeasurementUnit::query()->where('code', $code)->value('id');
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return [
            'category_id' => $this->category('fuel')->id,
            'description' => 'TEST dizel yoqilg\'isi',
            'unit_id' => $this->unit('litre'),
            'quantity' => '12.5',
            'unit_price' => '1234.57',
            'expense_date' => now()->toDateString(),
            'allocation_method' => 'proportional',
            'responsible_person' => 'TEST brigadir',
            ...$overrides,
        ];
    }

    private function store(array $overrides = []): int
    {
        $this->login($this->manager);

        return $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload($overrides))->assertCreated()->json('data.id');
    }

    /** Draft → in review → approved by the accountant, with a supporting document. */
    private function approved(array $overrides = []): DismantlingExpense
    {
        $id = $this->store($overrides);
        $expense = DismantlingExpense::query()->findOrFail($id);
        $this->attachDocument($expense, DocumentType::FuelReceipt, $this->manager);
        $this->postJson("/api/expenses/{$id}/submit")->assertOk();
        $this->login($this->accountant);
        $this->postJson("/api/expenses/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        return $expense->refresh();
    }

    public function test_amount_is_quantity_times_unit_price_computed_on_the_server(): void
    {
        $this->login($this->manager);
        // 12.5 × 1 234.57 = 15 432.125 → 15 432.13; a client "amount" is ignored
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", [...$this->payload(), 'amount' => '1.00'])->assertCreated()
            ->assertJsonPath('data.amount', '15432.13')
            ->assertJsonPath('data.currency', 'UZS')
            ->assertJsonPath('data.status', 'draft');

        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload(['quantity' => '-1']))->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload(['expense_date' => now()->addDay()->toDateString()]))->assertStatus(422)->assertJsonValidationErrors('expense_date');
        // Fuel is not counted in "machine hours"
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload(['unit_id' => $this->unit('machine_hour')]))->assertStatus(422)->assertJsonValidationErrors('unit_id');
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload(['currency' => 'USD']))->assertStatus(422)->assertJsonValidationErrors('currency');
    }

    public function test_workflow_with_segregation_of_duties_and_immutable_approved_lines(): void
    {
        $id = $this->store();
        $this->putJson("/api/expenses/{$id}", ['quantity' => '10'])->assertOk()->assertJsonPath('data.amount', '12345.70');
        $this->postJson("/api/expenses/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'in_review');
        $this->putJson("/api/expenses/{$id}", ['quantity' => '11'])->assertStatus(422)->assertJsonPath('code', 'expense_locked');

        // The author cannot approve their own line, even with the permission
        $this->manager->givePermissionTo('expenses.approve');
        $this->login($this->manager->fresh());
        $this->postJson("/api/expenses/{$id}/approve")->assertStatus(422)->assertJsonPath('code', 'segregation_of_duties');
        $this->assertTrue(Alert::query()->where('type', AlertType::SegregationOfDuties->value)->where('subject_type', 'dismantling_expense')->exists());

        // No supporting document yet
        $this->login($this->accountant);
        $this->postJson("/api/expenses/{$id}/approve")->assertStatus(422)->assertJsonPath('code', 'expense_document_required');
        $this->attachDocument(DismantlingExpense::query()->find($id), DocumentType::FuelReceipt, $this->manager);
        $this->postJson("/api/expenses/{$id}/approve", ['comment' => 'Chek bilan solishtirildi'])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $this->accountant->name);
        $this->assertTrue(AuditLog::query()->where('event', 'expense_approved')->where('auditable_id', $id)->where('reason', 'Chek bilan solishtirildi')->exists());

        $this->login($this->manager);
        $this->putJson("/api/expenses/{$id}", ['quantity' => '1'])->assertStatus(422)->assertJsonPath('code', 'expense_locked');
        $this->postJson("/api/expenses/{$id}/cancel", ['reason' => 'TEST'])->assertStatus(422);

        // Cancelling a draft needs a reason and is audited
        $draft = $this->store();
        $this->postJson("/api/expenses/{$draft}/cancel")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/expenses/{$draft}/cancel", ['reason' => 'Takroriy yozuv'])->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_reason', 'Takroriy yozuv');
    }

    public function test_a_correction_is_a_separate_line_and_cannot_make_the_total_negative(): void
    {
        $this->progress(0, '500.00');
        $original = $this->approved(['quantity' => '10', 'unit_price' => '1000']);

        $this->login($this->manager);
        $correction = $this->postJson("/api/expenses/{$original->id}/corrections", [
            'description' => 'TEST: 2 litr ortiqcha yozilgan', 'quantity' => '-2', 'unit_price' => '1000',
            'expense_date' => now()->toDateString(), 'note' => 'Chek qayta tekshirildi',
        ])->assertCreated()
            ->assertJsonPath('data.amount', '-2000.00')
            ->assertJsonPath('data.corrects_expense_id', $original->id)
            ->assertJsonPath('data.category.code', 'fuel')
            ->json('data.id');
        $this->assertSame('10000.00', (string) $original->refresh()->amount, 'the approved line itself never changes');

        $this->attachDocument(DismantlingExpense::query()->find($correction), DocumentType::FuelReceipt, $this->manager);
        $this->postJson("/api/expenses/{$correction}/submit")->assertOk();
        $this->login($this->accountant);
        $this->postJson("/api/expenses/{$correction}/approve")->assertOk();

        $summary = $this->getJson("/api/dismantling-orders/{$this->order->id}/expenses")->assertOk()->json('summary');
        $this->assertSame('8000.00', $summary['approved_total']);

        // A storno larger than what is left is refused
        $this->login($this->manager);
        $tooMuch = $this->postJson("/api/expenses/{$original->id}/corrections", [
            'description' => 'TEST', 'quantity' => '-9', 'unit_price' => '1000', 'expense_date' => now()->toDateString(), 'note' => 'TEST',
        ])->assertCreated()->json('data.id');
        $this->attachDocument(DismantlingExpense::query()->find($tooMuch), DocumentType::FuelReceipt, $this->manager);
        $this->postJson("/api/expenses/{$tooMuch}/submit")->assertOk();
        $this->login($this->accountant);
        $this->postJson("/api/expenses/{$tooMuch}/approve")->assertStatus(422)->assertJsonPath('code', 'expense_negative_total');
    }

    public function test_proportional_allocation_follows_dismantled_cable_metres_and_adds_up_exactly(): void
    {
        [$first, $second] = $this->line->segments()->orderBy('sequence')->get()->all();

        // Nothing dismantled yet: the whole amount is unallocated (shown separately), not guessed
        $early = $this->approved(['quantity' => '1', 'unit_price' => '100.01']);
        $this->assertCount(0, $early->allocations);
        $this->assertSame('100.01', $this->getJson("/api/dismantling-orders/{$this->order->id}/expenses")->json('summary.unallocated_total'));
        $this->assertNull($this->getJson("/api/dismantling-orders/{$this->order->id}/expenses")->json('summary.cost_per_cable_m'), 'no metres: not computable, never 0');

        // 300 m on segment 1, 450 m over the two cables of segment 2 → 40 % / 60 %
        $this->progress(0, '300.00');
        $this->progress(1, '250.00', 0);
        $this->progress(1, '200.00', 1);
        $allocations = $early->refresh()->allocations->keyBy('cable_segment_id');
        $this->assertSame('40.00', (string) $allocations[$first->id]->amount);
        $this->assertSame('60.01', (string) $allocations[$second->id]->amount);
        $this->assertSame('450.00', (string) $allocations[$second->id]->basis_length_m);

        $this->login($this->accountant);
        $summary = $this->getJson("/api/dismantling-orders/{$this->order->id}/expenses")->json('summary');
        $this->assertSame('0.00', $summary['unallocated_total']);
        $this->assertSame('750.00', $summary['dismantled_length_m']);
        // 100.01 / 750 cable-m
        $this->assertSame('0.13', $summary['cost_per_cable_m']);
    }

    public function test_manual_and_direct_allocation_rules(): void
    {
        [$first, $second] = $this->line->segments()->orderBy('sequence')->with('cables')->get()->all();
        $this->login($this->manager);
        $url = "/api/dismantling-orders/{$this->order->id}/expenses";

        $this->postJson($url, $this->payload(['allocation_method' => 'manual', 'shares' => [
            ['cable_segment_id' => $first->id, 'share_percent' => '50'], ['cable_segment_id' => $second->id, 'share_percent' => '40'],
        ]]))->assertStatus(422)->assertJsonValidationErrors('shares');
        $this->postJson($url, $this->payload(['allocation_method' => 'manual', 'shares' => [
            ['cable_segment_id' => $first->id, 'share_percent' => '50'], ['cable_segment_id' => $first->id, 'share_percent' => '50'],
        ]]))->assertStatus(422)->assertJsonValidationErrors('shares.1.cable_segment_id');

        // Three thirds of 100.00: the cent lost to rounding goes to one share, the sum stays 100.00
        $id = $this->postJson($url, $this->payload(['quantity' => '1', 'unit_price' => '100', 'allocation_method' => 'manual', 'shares' => [
            ['cable_segment_id' => $first->id, 'share_percent' => '33.3333'],
            ['cable_segment_id' => $second->id, 'parallel_cable_instance_id' => $second->cables[0]->id, 'share_percent' => '33.3333'],
            ['cable_segment_id' => $second->id, 'parallel_cable_instance_id' => $second->cables[1]->id, 'share_percent' => '33.3334'],
        ]]))->assertCreated()->json('data.id');
        $amounts = DismantlingExpense::query()->find($id)->allocations->pluck('amount')->map(fn ($a) => (string) $a)->all();
        $this->assertSame(['33.33', '33.33', '33.34'], $amounts);

        // Direct: to one segment of this order only
        $foreign = $this->line($this->org, $this->manager)->segments()->value('id');
        $this->postJson($url, $this->payload(['allocation_method' => 'direct', 'cable_segment_id' => $foreign]))->assertStatus(422)->assertJsonValidationErrors('cable_segment_id');
        $this->postJson($url, $this->payload(['allocation_method' => 'direct', 'cable_segment_id' => $second->id]))->assertCreated()
            ->assertJsonPath('data.allocations.0.cable_segment_id', $second->id)
            ->assertJsonPath('data.allocations.0.amount', '15432.13');
    }

    public function test_amounts_are_visible_only_with_permission_and_within_the_organisation(): void
    {
        $id = $this->approved();

        foreach (['at_service', 'safety', 'warehouse_keeper'] as $role) {
            $this->login($this->user($role, $this->org));
            $this->getJson("/api/dismantling-orders/{$this->order->id}/expenses")->assertForbidden();
            $this->getJson("/api/expenses/{$id->id}")->assertForbidden();
            $this->getJson('/api/reports/dismantling_costs')->assertForbidden();
        }
        // The order itself stays visible, without any expense figures; expense documents are hidden
        $this->login($this->user('at_service', $this->org));
        $this->assertArrayNotHasKey('expenses_summary', $this->getJson("/api/dismantling-orders/{$this->order->id}")->assertOk()->json('data'));
        $this->assertSame(0, collect($this->getJson('/api/documents?per_page=100')->json('data'))->where('documentable_type', 'dismantling_expense')->count());
        $document = $id->documents()->first();
        $this->getJson("/api/documents/{$document->id}/download")->assertForbidden();

        // Another MGQB does not see this organisation's expenses
        $this->login($this->user('mgqb_manager', $this->org()));
        $this->getJson("/api/expenses/{$id->id}")->assertForbidden();
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload())->assertForbidden();

        $this->login($this->user('auditor'));
        $this->getJson("/api/dismantling-orders/{$this->order->id}")->assertOk()->assertJsonPath('data.expenses_summary.approved_total', '15432.13');
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload())->assertForbidden();
    }

    public function test_cost_report_has_a_column_per_category_and_filters(): void
    {
        [$first, $second] = $this->line->segments()->orderBy('sequence')->get()->all();
        $this->progress(0, '200.00');
        $this->progress(1, '300.00', 0);
        $this->approved(['quantity' => '100', 'unit_price' => '10']);
        $this->approved(['category_id' => $this->category('labour')->id, 'unit_id' => $this->unit('man_day'), 'quantity' => '4', 'unit_price' => '250000', 'allocation_method' => 'direct', 'cable_segment_id' => $second->id]);
        $this->login($this->manager);
        $this->postJson("/api/dismantling-orders/{$this->order->id}/expenses", $this->payload(['quantity' => '1', 'unit_price' => '500']))->assertCreated();

        $this->login($this->accountant);
        $report = $this->getJson('/api/reports/dismantling_costs')->assertOk();
        $keys = collect($report->json('report.columns'))->pluck('key');
        $this->assertTrue($keys->contains('c_labour') && $keys->contains('c_fuel') && $keys->contains('c_other'));
        $this->assertSame(['dismantling_order_id', 'cable_type_id', 'cable_segment_id', 'category_id'], $report->json('report.extra_filters'));
        $row = collect($report->json('data'))->firstWhere('number', $this->order->number);
        $this->assertSame('1000.00', $row['c_fuel']);
        $this->assertSame('1000000.00', $row['c_labour']);
        $this->assertSame('1001000.00', $row['approved_total']);
        $this->assertSame('500.00', $row['pending_total'], 'not approved: shown apart, not in the total');
        $this->assertSame('500.00', $row['dismantled_length_m']);
        $this->assertSame('2002.00', $row['cost_per_cable_m']);

        // Segment 2 only: its direct labour plus its 60 % of the fuel, over its 300 cable-m
        $row = $this->getJson("/api/reports/dismantling_costs?cable_segment_id={$second->id}")->json('data.0');
        $this->assertSame('1000600.00', $row['approved_total']);
        $this->assertSame('300.00', $row['dismantled_length_m']);
        $this->assertSame('3335.33', $row['cost_per_cable_m']);

        $row = $this->getJson("/api/reports/dismantling_costs?category_id={$this->category('fuel')->id}")->json('data.0');
        $this->assertSame('1000.00', $row['approved_total']);
        $this->assertSame('0.00', $row['c_labour']);

        $this->get('/api/reports/dismantling_costs/export?format=pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $csv = $this->get('/api/reports/dismantling_costs/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('1 kabel-metr tannarxi', $csv);
    }

    public function test_cost_per_metre_is_not_computable_without_dismantled_length(): void
    {
        $this->approved();
        $this->login($this->accountant);
        $row = collect($this->getJson('/api/reports/dismantling_costs')->json('data'))->firstWhere('number', $this->order->number);
        $this->assertNull($row['cost_per_cable_m']);
        $csv = $this->get('/api/reports/dismantling_costs/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString("hisoblab bo'lmaydi", $csv);
    }

    public function test_expense_dictionaries_are_extended_by_authorised_users(): void
    {
        $this->login($this->manager);
        $this->getJson('/api/expense-categories')->assertOk()->assertJsonFragment(['code' => 'labour']);
        $this->postJson('/api/expense-categories', ['code' => 'security', 'name' => 'Qo\'riqlash', 'is_active' => true])->assertForbidden();

        $this->login($this->accountant);
        $unit = $this->postJson('/api/measurement-units', ['code' => 'shift', 'name' => 'smena', 'is_active' => true])->assertCreated()->json('data.id');
        $category = $this->postJson('/api/expense-categories', ['code' => 'security', 'name' => "Qo'riqlash xizmati", 'default_unit_id' => $unit, 'unit_ids' => [$unit], 'is_active' => true])
            ->assertCreated()->json('data.id');

        $this->login($this->manager);
        $url = "/api/dismantling-orders/{$this->order->id}/expenses";
        $this->postJson($url, $this->payload(['category_id' => $category, 'unit_id' => $this->unit('litre')]))->assertStatus(422)->assertJsonValidationErrors('unit_id');
        $this->postJson($url, $this->payload(['category_id' => $category, 'unit_id' => $unit, 'quantity' => '3', 'unit_price' => '150000']))->assertCreated()
            ->assertJsonPath('data.category.code', 'security')
            ->assertJsonPath('data.amount', '450000.00');

        // A used unit keeps its name; deactivating is allowed
        $this->login($this->accountant);
        $this->putJson("/api/measurement-units/{$unit}", ['name' => 'navbat', 'is_active' => true])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->putJson("/api/measurement-units/{$unit}", ['name' => 'smena', 'is_active' => false])->assertOk();
    }
}
