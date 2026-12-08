<?php

namespace Database\Seeders;

use App\Enums\ApprovalDecision;
use App\Enums\ApprovalType;
use App\Enums\ComplexityFlag;
use App\Enums\CompositionSourceType;
use App\Enums\DismantlingEventType;
use App\Enums\DismantlingOrderStatus;
use App\Enums\DocumentType;
use App\Enums\GeometrySource;
use App\Enums\IncidentReviewDecision;
use App\Enums\IncidentStatus;
use App\Enums\InspectionMemberRole;
use App\Enums\LaidYearPrecision;
use App\Enums\LayingType;
use App\Enums\MaterialUnit;
use App\Enums\OrganizationType;
use App\Enums\RiskLevel;
use App\Enums\TechnicalCondition;
use App\Enums\UsageStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CableIncident;
use App\Models\CableLine;
use App\Models\CableSegment;
use App\Models\CableType;
use App\Models\DismantlingEstimate;
use App\Models\DismantlingEstimateVersion;
use App\Models\DismantlingExpenseCategory;
use App\Models\DismantlingOrder;
use App\Models\Document;
use App\Models\GasPipelineAsset;
use App\Models\Inspection;
use App\Models\MaterialPrice;
use App\Models\MaterialType;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\User;
use App\Services\CableRegistryService;
use App\Services\DismantlingWorkflow;
use App\Services\DocumentService;
use App\Services\EstimateDecisionService;
use App\Services\EstimateService;
use App\Services\ExpenseService;
use App\Services\GeometryService;
use App\Services\HistoricalDismantlingService;
use App\Services\IncidentService;
use App\Services\InspectionService;
use App\Services\MaterialService;
use App\Services\MetalCompositionService;
use App\Services\MetalMassCalculator;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Development / demonstration data. Everything is explicitly marked DEMO:
 * organisation and user names, is_demo flags and geometry_source = demo.
 * Coordinates are synthetic and do NOT describe real cable routes.
 *
 * Data is created through the same services the API uses, so statuses,
 * audit log entries and alerts are consistent with real workflows.
 */
class DemoSeeder extends Seeder
{
    /** @var array<string, User> */
    private array $users = [];

    /** @var array<string, Organization> */
    private array $orgs = [];

    public function run(
        CableRegistryService $registry,
        InspectionService $inspections,
        DismantlingWorkflow $dismantling,
        MaterialService $materials,
        DocumentService $documents,
        GeometryService $geometry,
        MetalCompositionService $compositions,
        IncidentService $incidents,
    ): void {
        if (app()->isProduction() && ! env('ALLOW_DEMO_SEED')) {
            throw new RuntimeException('DemoSeeder production muhitida ishga tushirilmaydi.');
        }

        if (Organization::query()->where('code', 'DEMO-HQ')->exists()) {
            $this->command?->warn('DEMO ma\'lumotlar allaqachon mavjud — o\'tkazib yuborildi.');

            return;
        }

        mt_srand(20261022);
        $this->createOrganizationsAndUsers();
        $pipelines = $this->createPipelines();
        $types = $this->createCableTypes();
        $lines = $this->createLines($registry, $pipelines, $types);
        $this->describeParallelCables($registry, $types, $lines);
        $this->attachRegistryDocuments($documents, $lines);
        $this->createCompositions($compositions, $types, $lines);

        $this->runWorkflows($registry, $inspections, $dismantling, $materials, $documents, $lines);
        $this->createIncidents($incidents, $documents, $lines);
        $this->createHistorical($documents, $lines);
        $approved = $this->createEstimates($lines);
        $this->createDecisions($documents, $approved);

        Auth::guard('web')->logout();
        $this->command?->info('DEMO ma\'lumotlar yaratildi. Parol: '.$this->password());
    }

    private function password(): string
    {
        return (string) env('DEMO_PASSWORD', 'Demo12345');
    }

    private function createOrganizationsAndUsers(): void
    {
        $head = Organization::query()->create([
            'type' => OrganizationType::Head, 'code' => 'DEMO-HQ', 'name' => 'DEMO Boshqaruv (markaziy apparat)',
            'short_name' => 'DEMO Boshqaruv', 'is_demo' => true,
        ]);
        $this->orgs['head'] = $head;

        foreach ([1 => 'Shimoliy', 2 => 'Markaziy', 3 => 'Janubiy'] as $n => $label) {
            $this->orgs["mgqb{$n}"] = Organization::query()->create([
                'parent_id' => $head->id, 'type' => OrganizationType::Mgqb, 'code' => "DEMO-MGQB-{$n}",
                'name' => "DEMO MGQB-{$n} ({$label})", 'short_name' => "DEMO MGQB-{$n}", 'is_demo' => true,
            ]);
        }

        $people = [
            'admin' => ['DEMO Administrator', 'super_admin', 'head', 'Tizim administratori'],
            'rahbar' => ['DEMO Rahbariyat vakili', 'management', 'head', 'Bosh muhandis o\'rinbosari'],
            'at' => ['DEMO AT xizmati muhandisi', 'at_service', 'head', 'AT xizmati yetakchi muhandisi'],
            'mgqb1' => ['DEMO MGQB-1 mas\'uli', 'mgqb_manager', 'mgqb1', 'MGQB aloqa bo\'yicha mas\'ul'],
            'mgqb2' => ['DEMO MGQB-2 mas\'uli', 'mgqb_manager', 'mgqb2', 'MGQB aloqa bo\'yicha mas\'ul'],
            'brigadir' => ['DEMO Ish rahbari (brigadir)', 'mgqb_manager', 'mgqb1', 'Demontaj brigadasi rahbari'],
            'komissiya' => ['DEMO Texnik komissiya raisi', 'tech_commission', 'mgqb1', 'Komissiya raisi'],
            'xavfsizlik' => ['DEMO Sanoat xavfsizligi muhandisi', 'safety', 'mgqb1', 'Sanoat xavfsizligi muhandisi'],
            'ombor' => ['DEMO Ombor mudiri', 'warehouse_keeper', 'mgqb1', 'Moddiy javobgar shaxs'],
            'buxgalter' => ['DEMO Buxgalter', 'accountant', 'head', 'Bosh buxgalter o\'rinbosari'],
            'auditor' => ['DEMO Auditor', 'auditor', 'head', 'Ichki auditor'],
        ];

        foreach ($people as $key => [$name, $role, $org, $position]) {
            $user = User::query()->create([
                'organization_id' => $this->orgs[$org]->id,
                'name' => $name,
                'email' => "{$key}@demo.aloqa.local",
                'position' => $position,
                'password' => $this->password(),
                'is_active' => true,
            ]);
            $user->assignRole($role);
            $this->users[$key] = $user;
        }
    }

    /** @return array<string, GasPipelineAsset> */
    private function createPipelines(): array
    {
        $result = [];
        foreach ([1 => 720, 2 => 1020, 3 => 530] as $n => $diameter) {
            $result["mgqb{$n}"] = GasPipelineAsset::query()->create([
                'organization_id' => $this->orgs["mgqb{$n}"]->id,
                'code' => "DEMO-MGQ-{$n}",
                'name' => "DEMO magistral gaz quvuri MGQ-{$n}",
                'diameter_mm' => $diameter,
                'is_demo' => true,
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, GasPipelineAsset>  $pipelines
     * @param  array<string, CableType>  $types
     * @return array<string, CableLine>
     */
    private function createLines(CableRegistryService $registry, array $pipelines, array $types): array
    {
        $this->actAs('at');
        $centres = ['mgqb1' => [60.40, 41.85], 'mgqb2' => [60.63, 41.55], 'mgqb3' => [61.00, 41.30]];
        $brands = ['MKSB 4x4x1.2', 'MKPAB 7x4x1.05', 'TZG 4x4x1.2', 'KSPP 1x4x0.9'];
        $years = [[1964, LaidYearPrecision::Decade], [1972, LaidYearPrecision::Exact], [null, LaidYearPrecision::Unknown], [1981, LaidYearPrecision::Approximate]];
        $lines = [];
        $n = 0;

        foreach ($centres as $orgKey => [$lng, $lat]) {
            for ($i = 1; $i <= 4; $i++) {
                $n++;
                [$year, $precision] = $years[($n - 1) % 4];
                $segmentCount = 1 + ($n % 3);
                $segments = [];
                $start = [$lng + ($i - 2.5) * 0.06, $lat + (($i % 2) ? 0.03 : -0.03)];

                for ($s = 1; $s <= $segmentCount; $s++) {
                    $path = $this->demoPath($start, 4 + ($s % 3) * 2);
                    $start = end($path);
                    $complex = ($n === 4 && $s === 1) || ($n === 7 && $s === 2);
                    $segments[] = [
                        'name' => "{$s}-uchastka",
                        'location_description' => "DEMO hudud {$n}.{$s}",
                        'laying_type' => $complex ? LayingType::NearBuilding->value : ($s === 2 ? LayingType::RoadCrossing->value : LayingType::Underground->value),
                        'depth_m' => $complex ? '2.40' : '0.90',
                        'design_length_m' => (string) (int) round((float) app(GeometryService::class)->lengthMeters(['type' => 'LineString', 'coordinates' => $path]) / 10) * 10,
                        'technical_condition' => [TechnicalCondition::Satisfactory, TechnicalCondition::Poor, TechnicalCondition::Unknown][$s % 3]->value,
                        'usage_status' => UsageStatus::Unknown->value,
                        'risk_level' => $complex ? RiskLevel::High->value : RiskLevel::Low->value,
                        'complexity_flags' => $complex ? [ComplexityFlag::UnderBuilding->value, ComplexityFlag::NearGasPipeline->value] : null,
                        // Every third line keeps its last segment without geometry to demonstrate "geometriya kiritilmagan"
                        'geometry' => ($n % 3 === 0 && $s === $segmentCount) ? null : ['type' => 'LineString', 'coordinates' => $path],
                        'geometry_source' => GeometrySource::Demo->value,
                        // Two cables side by side in one trench: route length once, cable metres twice
                        'parallel_cable_count' => ($n === 2 && $s === 2) || $n === 8 ? 2 : 1,
                    ];
                }

                $design = array_sum(array_map(fn ($seg) => (float) $seg['design_length_m'], $segments));
                $line = $registry->createLine([
                    'name' => "DEMO aloqa kabeli liniyasi №{$n}",
                    'cable_code' => sprintf('DEMO-KAB-%03d', $n),
                    'cable_type' => 'Simmetrik aloqa kabeli',
                    'brand' => $brands[$n % 4],
                    'cable_type_id' => $types[$brands[$n % 4]]->id,
                    'core_count' => [16, 28, 16, 4][$n % 4],
                    'laid_year' => $year,
                    'laid_year_precision' => $precision->value,
                    'organization_id' => $this->orgs[$orgKey]->id,
                    'balance_holder_id' => $this->orgs[$orgKey]->id,
                    'gas_pipeline_asset_id' => $pipelines[$orgKey]->id,
                    'object_name' => "DEMO KS-{$n} — DEMO GTS-{$n}",
                    'start_point' => "DEMO KS-{$n}",
                    'end_point' => "DEMO GTS-{$n}",
                    'design_length_m' => number_format($design, 2, '.', ''),
                    'inventory_number' => sprintf('DEMO-INV-%05d', 1000 + $n),
                    'initial_cost' => number_format(12000000 + $n * 850000, 2, '.', ''),
                    'accumulated_depreciation' => number_format(11500000 + $n * 800000, 2, '.', ''),
                    'residual_value' => number_format(500000 + $n * 50000, 2, '.', ''),
                    'notes' => 'DEMO yozuv: koordinatalar shartli, haqiqiy trassa emas.',
                    'segments' => $segments,
                ], $this->users['at']);
                $line->forceFill(['is_demo' => true])->saveQuietly();
                $lines["L{$n}"] = $line;
            }
        }

        return $lines;
    }

    /**
     * DEMO cable types. kg/m values below are illustrative only — not real normative data.
     *
     * @return array<string, CableType>
     */
    private function createCableTypes(): array
    {
        $types = [];
        foreach (['MKSB 4x4x1.2' => 16, 'MKPAB 7x4x1.05' => 28, 'TZG 4x4x1.2' => 16, 'KSPP 1x4x0.9' => 4] as $brand => $cores) {
            $types[$brand] = CableType::query()->create([
                'code' => 'DEMO-'.str_replace([' ', '.'], ['-', ''], $brand),
                'name' => $brand,
                'brand' => strtok($brand, ' '),
                'core_count' => $cores,
                'description' => 'DEMO kabel turi — tarkib qiymatlari namunaviy, haqiqiy normativ emas.',
                'is_demo' => true,
                'created_by' => $this->users['at']->id,
            ]);
        }

        return $types;
    }

    /**
     * Type-level kg/m entered by the AT service and approved by management (two people).
     * TZG has unknown aluminium (NULL ≠ 0); KSPP has no composition at all.
     *
     * @param  array<string, CableType>  $types
     * @param  array<string, CableLine>  $lines
     */
    private function createCompositions(MetalCompositionService $service, array $types, array $lines): void
    {
        // Steel armour: ferrous scrap, added the way an administrator adds a material (no code change)
        MaterialType::query()->firstOrCreate(['code' => 'steel'], [
            'name' => "Qora metall (po'lat zirh)", 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'is_active' => true,
            'sort_order' => 55, 'notes' => "DEMO: zirhli kabellardagi po'lat lenta / sim.",
        ]);
        $material = MaterialType::query()->pluck('id', 'code');
        // 0 = checked, the cable has none; null = not known yet (never treated as 0)
        $items = fn (array $values) => collect($values)->map(fn ($qty, $code) => ['material_type_id' => $material[$code], 'quantity_per_m' => $qty])->values()->all();
        $values = [
            'MKSB 4x4x1.2' => ['aluminium' => '0', 'lead' => '1.8500', 'copper' => '0.3620', 'steel' => '0.9500'],
            'MKPAB 7x4x1.05' => ['aluminium' => '0.4210', 'lead' => '0', 'copper' => '0.5480', 'steel' => '1.1000'],
            'TZG 4x4x1.2' => ['aluminium' => null, 'lead' => '1.2040', 'copper' => '0.3620', 'steel' => '0'],
        ];

        foreach ($values as $brand => $kg) {
            $this->actAs('at');
            $composition = $service->submit($types[$brand], [
                'items' => $items($kg),
                'effective_from' => now()->subYear()->startOfYear()->toDateString(),
                'source_type' => CompositionSourceType::BrandNormative->value,
                'source_reference' => 'DEMO qiymat — haqiqiy normativ emas',
            ], $this->users['at']);
            $composition->forceFill(['is_demo' => true])->saveQuietly();
            $this->actAs('rahbar');
            $service->approve($composition, $this->users['rahbar'], 'DEMO: namunaviy qiymat tasdiqlandi.');
        }

        // A measured value for one segment, waiting for a second person's approval
        $this->actAs('mgqb1');
        $segment = $lines['L2']->segments()->orderBy('sequence')->first();
        $pending = $service->submit($segment, [
            'items' => $items(['aluminium' => '0.4380', 'lead' => '0', 'copper' => '0.5310']),
            'source_type' => CompositionSourceType::Measurement->value,
            'source_reference' => 'DEMO: 1 m namunani tortish natijasi',
            'note' => 'DEMO: uchastkada boshqa partiya kabeli yotqizilgani aniqlangan.',
        ], $this->users['mgqb1']);
        $pending->forceFill(['is_demo' => true])->saveQuietly();
    }

    /**
     * Line 8 has two cables in every trench; the second one is of another brand,
     * so its composition follows its own type, not the line's.
     *
     * @param  array<string, CableType>  $types
     * @param  array<string, CableLine>  $lines
     */
    private function describeParallelCables(CableRegistryService $registry, array $types, array $lines): void
    {
        $this->actAs('at');
        foreach ($lines['L8']->segments()->with('cables')->get() as $segment) {
            $registry->updateCable($segment->cables[0], ['label' => 'Asosiy kabel'], $this->users['at']);
            $registry->updateCable($segment->cables[1], [
                'label' => 'Zaxira kabel', 'cable_type_id' => $types['TZG 4x4x1.2']->id, 'core_count' => 16,
                'notes' => 'DEMO: keyinroq yotqizilgan parallel kabel.',
            ], $this->users['at']);
        }
    }

    /**
     * Expenses of the completed order: approved lines with supporting documents (entered by the MGQB,
     * approved by the accountant) and one line still in review, so cost per cable metre can be shown.
     */
    private function createExpenses(DocumentService $documents, DismantlingOrder $order): void
    {
        $service = app(ExpenseService::class);
        $category = DismantlingExpenseCategory::query()->pluck('id', 'code');
        $unit = MeasurementUnit::query()->pluck('id', 'code');
        $lines = [
            ['labour', 'man_day', '24', '320000', 'DEMO: 4 kishilik brigada, 6 ish kuni', DocumentType::Timesheet, true],
            ['vehicle', 'trip', '6', '450000', 'DEMO: kabel g\'altaklarini omborga tashish', DocumentType::Waybill, true],
            ['fuel', 'litre', '180', '11800', 'DEMO: ekskavator va avtomobil uchun dizel', DocumentType::FuelReceipt, true],
            ['machinery', 'machine_hour', '14', '380000', 'DEMO: ekskavator ijarasi', DocumentType::ServiceAct, false],
        ];
        foreach ($lines as $i => [$code, $u, $qty, $price, $text, $docType, $approve]) {
            $this->actAs('mgqb1');
            $expense = $service->create($order, [
                'category_id' => $category[$code], 'unit_id' => $unit[$u], 'quantity' => $qty, 'unit_price' => $price,
                'description' => $text, 'expense_date' => now()->subMonths(2)->addDays($i * 5)->toDateString(),
                'allocation_method' => 'proportional', 'responsible_person' => $this->users['brigadir']->name,
            ], $this->users['mgqb1']);
            $expense->forceFill(['is_demo' => true])->saveQuietly();
            $this->attach($documents, $expense, $docType, 'DEMO '.$docType->label(), 'mgqb1');
            $service->submit($expense, $this->users['mgqb1']);
            if ($approve) {
                $this->actAs('buxgalter');
                $service->approve($expense, $this->users['buxgalter'], 'DEMO: hujjat bilan solishtirildi.');
            }
        }
    }

    /**
     * Dismantling done before the platform: approved (with a drawn part for the map's historical layer),
     * waiting for approval, and one whose date and length are unknown (never guessed).
     *
     * @param  array<string, CableLine>  $lines
     */
    private function createHistorical(DocumentService $documents, array $lines): void
    {
        $service = app(HistoricalDismantlingService::class);
        $geometry = app(GeometryService::class);
        $records = [];

        // L8 (two cables): the reserve cable was removed over the first part of segment 1 in 2019
        $segment = $lines['L8']->segments()->orderBy('sequence')->with('cables')->firstOrFail();
        $part = ['type' => 'LineString', 'coordinates' => array_slice($segment->geometry['coordinates'], 0, 2)];
        $length = (string) round((float) $geometry->lengthMeters($part));
        $this->actAs('at');
        $records['approved'] = $service->create([
            'cable_segment_id' => $segment->id, 'parallel_cable_instance_id' => $segment->cables[1]->id,
            'dismantled_on' => '2019-04-01', 'date_precision' => 'month', 'from_m' => 0, 'to_m' => $length, 'physical_length_m' => $length,
            'geometry' => $part, 'geometry_source' => 'demo', 'executor' => 'DEMO MGQB-2 brigadasi', 'information_source' => 'DEMO arxiv buyrug\'i',
            'act_number' => 'DEMO-TD-2019-04', 'act_date' => '2019-04-28', 'order_number' => 'DEMO-B-2019-61', 'order_date' => '2019-03-20',
            'warehouse_document' => 'DEMO OK-2019-117', 'notes' => 'DEMO: zaxira kabelning bir qismi platformagacha olingan; asosiy kabel joyida.',
        ], $this->users['at']);

        // L1: part of a segment, documents attached, waiting for a second person
        $segment = $lines['L1']->segments()->orderBy('sequence')->with('cables')->firstOrFail();
        $records['pending'] = $service->create([
            'cable_segment_id' => $segment->id, 'parallel_cable_instance_id' => $segment->cables[0]->id,
            'dismantled_on' => '2016-01-01', 'date_precision' => 'year', 'physical_length_m' => '120',
            'information_source' => 'DEMO buxgalteriya hisobdan chiqarish dalolatnomasi', 'act_number' => 'DEMO-HCh-2016-3',
        ], $this->users['at']);

        // L6: told by a former employee — no date, no length, no documents
        $segment = $lines['L6']->segments()->orderBy('sequence')->with('cables')->firstOrFail();
        $records['unknown'] = $service->create([
            'cable_segment_id' => $segment->id, 'parallel_cable_instance_id' => $segment->cables[0]->id,
            'date_precision' => 'unknown', 'information_source' => 'DEMO: sobiq xodim ma\'lumoti, hujjat izlanmoqda',
        ], $this->users['at']);

        $this->attach($documents, $records['approved'], DocumentType::DismantlingAct, 'DEMO 2019 demontaj dalolatnomasi (skan)', 'at');
        $this->attach($documents, $records['pending'], DocumentType::WriteOff, 'DEMO hisobdan chiqarish dalolatnomasi', 'at');
        $this->actAs('rahbar');
        $service->approve($records['approved']->refresh(), $this->users['rahbar'], null);
        foreach ($records as $record) {
            $record->forceFill(['is_demo' => true])->saveQuietly();
        }
    }

    /**
     * Estimate A (whole line 2, approved after technical and price checks) and its variant B (one segment, draft).
     *
     * @param  array<string, CableLine>  $lines
     */
    /** @return DismantlingEstimateVersion the approved version of estimate A */
    private function createEstimates(array $lines): DismantlingEstimateVersion
    {
        $service = app(EstimateService::class);
        $category = DismantlingExpenseCategory::query()->pluck('id', 'code');
        $unit = MeasurementUnit::query()->pluck('id', 'code');
        $line = $lines['L2'];

        // Price list (DEMO values, not real quotations): estimates take the price valid on the calculation date
        $this->actAs('buxgalter');
        $material = MaterialType::query()->pluck('id', 'code');
        // No list price for whole cable: its price per metre depends on the brand and is entered per estimate
        foreach (['copper' => '95000', 'lead' => '14000', 'aluminium' => '18000', 'steel' => '2800'] as $code => $price) {
            MaterialPrice::query()->create([
                'material_type_id' => $material[$code], 'price' => $price, 'currency' => 'UZS', 'valid_from' => now()->startOfMonth()->toDateString(),
                'source' => 'DEMO narx — haqiqiy birja kotirovkasi emas', 'created_by' => $this->users['buxgalter']->id, 'is_demo' => true,
            ]);
        }
        // MGQB-2 sells steel scrap to its own local buyer: its price applies to MGQB-2 estimates before the company-wide one
        $this->actAs('mgqb2');
        MaterialPrice::query()->create([
            'material_type_id' => $material['steel'], 'organization_id' => $this->orgs['mgqb2']->id, 'price' => '3100', 'currency' => 'UZS',
            'valid_from' => now()->startOfMonth()->toDateString(), 'source' => 'DEMO: mahalliy qora metall qabul qiluvchining taklifi',
            'created_by' => $this->users['mgqb2']->id, 'is_demo' => true,
        ]);

        $this->actAs('mgqb1');
        $estimate = $service->create([
            'title' => 'DEMO: '.$line->registry_number.' liniyasini demontaj qilish', 'variant_label' => 'A: butun liniya',
            'organization_id' => $line->organization_id, 'selection' => ['line_ids' => [$line->id]],
            'description' => 'DEMO smeta — narxlar namunaviy, haqiqiy tarif emas.',
        ], $this->users['mgqb1']);
        $version = $estimate->currentVersion;
        foreach ([
            ['labour', 'man_day', 'Brigada ish haqi (qazish, kabelni chiqarish)', 'per_physical_metre', '0.0300', null, '320000', 'DEMO norma: 1 kishi-kun / 33 kabel-m'],
            ['vehicle', 'trip', "Kabel g'altaklarini omborga tashish", 'manual', null, '12', '450000', null],
            ['machinery', 'machine_hour', 'Ekskavator', 'per_route_metre', '0.0200', null, '380000', 'DEMO norma: 1 mashina-soat / 50 trassa-m'],
            ['fuel', 'litre', "Dizel yoqilg'isi", 'manual', null, '900', null, null],
        ] as $i => [$code, $u, $text, $method, $norm, $qty, $price, $normSource]) {
            $service->saveLine($version, [
                'category_id' => $category[$code], 'unit_id' => $unit[$u], 'description' => $text, 'quantity_method' => $method,
                'norm_value' => $norm, 'norm_source' => $normSource, 'quantity' => $qty, 'unit_price' => $price,
                'price_source' => $price ? 'DEMO tarif, 2026' : null, 'price_date' => $price ? now()->startOfYear()->toDateString() : null, 'sort_order' => $i,
            ]);
        }
        // Fuel price not known yet: shown as "narx kiritilmagan" — then entered before submission
        $fuel = $version->lines()->where('category_id', $category['fuel'])->first();
        $service->saveLine($version, ['unit_price' => '11800', 'price_source' => 'DEMO yoqilg\'i cheki o\'rtachasi', 'price_date' => now()->toDateString()], $fuel);
        // Share of the material expected to reach the warehouse (losses in cutting and sorting)
        foreach (['copper' => '95', 'lead' => '90'] as $code => $percent) {
            $row = $version->recovery()->whereHas('materialType', fn ($q) => $q->where('code', $code))->first();
            $service->updateRecovery($row, ['expected_recovery_percent' => $percent]);
        }
        $service->updateFeasibility($version->refresh(), [
            'contractor_price_per_m' => '21000', 'contractor_price_source' => 'DEMO pudratchi tijorat taklifi',
            'exchange_commission_percent' => '1', 'exchange_own_costs' => '4000000', 'exchange_buyer_margin_percent' => '15',
            'leave_annual_cost' => '1500000', 'leave_years' => 5,
        ], $this->users['mgqb1']);

        $service->submit($version->refresh(), $this->users['mgqb1']);
        $this->actAs('at');
        $service->checkTechnical($version->refresh(), $this->users['at'], 'DEMO: uzunlik va kabellar soni reyestr bilan solishtirildi.');
        $this->actAs('buxgalter');
        $service->checkPrices($version->refresh(), $this->users['buxgalter'], 'DEMO: tariflar namunaviy.');
        $this->actAs('rahbar');
        $service->approve($version->refresh(), $this->users['rahbar'], 'DEMO: rahbariyatga taqdim etildi.');
        $order = DismantlingOrder::query()->where('cable_line_id', $line->id)->first();
        if ($order) {
            $estimate->orders()->sync([$order->id]);
        }

        // Variant B: only the first segment, still a draft
        $this->actAs('mgqb1');
        $variant = $service->copyAsVariant($version->refresh(), [
            'variant_label' => 'B: faqat 1-uchastka', 'selection' => ['segment_ids' => [$line->segments()->orderBy('sequence')->value('id')]],
        ], $this->users['mgqb1']);
        // A thin cable with little copper and some steel: its scrap does not pay for the work (draft for discussion)
        $thin = $lines['L7'];
        $this->actAs('at');
        $composition = app(MetalCompositionService::class)->submit($thin, [
            'items' => collect(['aluminium' => '0', 'lead' => '0', 'copper' => '0.0310', 'steel' => '0.1800'])
                ->map(fn ($qty, $code) => ['material_type_id' => $material[$code], 'quantity_per_m' => $qty])->values()->all(),
            'source_type' => 'measurement', 'source_reference' => 'DEMO: 1 m namunani tortish natijasi',
        ], $this->users['at']);
        $composition->forceFill(['is_demo' => true])->saveQuietly();
        $this->actAs('rahbar');
        app(MetalCompositionService::class)->approve($composition, $this->users['rahbar'], 'DEMO');
        // MGQB-2 prepares its own estimate with its own norms, rates and prices
        $this->actAs('mgqb2');
        $low = $service->create([
            'title' => 'DEMO: '.$thin->registry_number.' (kam metalli kabel)', 'variant_label' => "A: o'z kuchimiz bilan",
            'organization_id' => $thin->organization_id, 'selection' => ['line_ids' => [$thin->id]],
            'description' => 'DEMO: qora metall va oz miqdordagi mis demontaj xarajatini qoplaydimi?',
        ], $this->users['mgqb2']);
        $lowVersion = $low->currentVersion;
        foreach ([
            ['labour', 'man_day', 'Brigada ish haqi', 'per_physical_metre', '0.0300', 'DEMO norma: 1 kishi-kun / 33 kabel-m', '320000'],
            ['machinery', 'machine_hour', 'Ekskavator', 'per_route_metre', '0.0200', 'DEMO norma: 1 mashina-soat / 50 trassa-m', '380000'],
        ] as $i => [$code, $u, $text, $method, $norm, $normSource, $price]) {
            $service->saveLine($lowVersion, [
                'category_id' => $category[$code], 'unit_id' => $unit[$u], 'description' => $text, 'quantity_method' => $method,
                'norm_value' => $norm, 'norm_source' => $normSource, 'unit_price' => $price, 'price_source' => 'DEMO tarif, 2026',
                'price_date' => now()->startOfYear()->toDateString(), 'sort_order' => $i,
            ]);
        }
        foreach (['copper' => '90', 'steel' => '85'] as $code => $percent) {
            $row = $lowVersion->recovery()->whereHas('materialType', fn ($q) => $q->where('code', $code))->first();
            $service->updateRecovery($row, ['expected_recovery_percent' => $percent]);
        }
        $service->updateFeasibility($lowVersion->refresh(), ['exchange_commission_percent' => '1', 'exchange_own_costs' => '2000000', 'leave_annual_cost' => '400000', 'leave_years' => 5], $this->users['mgqb2']);
        DismantlingEstimate::query()->whereKey([$estimate->id, $variant->id, $low->id])->update(['is_demo' => true]);

        return $version->refresh();
    }

    /**
     * Estimate A, approved: the commission protocol drafted from its figures, signed (DEMO scan attached), and the
     * order drafted from it — left as a draft, its number is given when the signed paper is registered.
     */
    private function createDecisions(DocumentService $documents, DismantlingEstimateVersion $version): void
    {
        $service = app(EstimateDecisionService::class);
        $this->actAs('mgqb1');
        $protocol = $service->createProtocol($version, [
            'meeting_date' => now()->subDays(2)->toDateString(),
            'members' => [
                ['full_name' => 'DEMO Komissiya raisi', 'position' => 'MGQB boshlig\'ining birinchi o\'rinbosari', 'role' => 'chair', 'opinion' => 'agree', 'note' => null],
                ['full_name' => $this->users['buxgalter']->name, 'position' => 'Bosh buxgalter o\'rinbosari', 'role' => 'member', 'opinion' => 'agree', 'note' => null],
                ['full_name' => $this->users['at']->name, 'position' => 'AT xizmati yetakchi muhandisi', 'role' => 'member', 'opinion' => 'agree', 'note' => null],
                ['full_name' => $this->users['mgqb1']->name, 'position' => 'MGQB aloqa bo\'yicha mas\'ul', 'role' => 'secretary', 'opinion' => 'agree', 'note' => null],
            ],
        ], $this->users['mgqb1']);
        $this->attach($documents, $protocol, DocumentType::CommissionProtocol, 'DEMO komissiya bayonnomasi (imzolangan skan)', 'mgqb1');
        $service->signProtocol($protocol->refresh(), $this->users['mgqb1']);
        $directive = $service->createDirective($protocol->refresh(), $this->users['mgqb1']);
        $protocol->forceFill(['is_demo' => true])->saveQuietly();
        $directive->forceFill(['is_demo' => true])->saveQuietly();
    }

    /** @param array<string, CableLine> $lines */
    private function attachRegistryDocuments(DocumentService $documents, array $lines): void
    {
        foreach ([1, 2, 3, 5, 6, 9] as $n) {
            $this->attach($documents, $lines["L{$n}"], DocumentType::TechnicalPassport, 'DEMO texnik pasport', 'at');
        }
        $this->attach($documents, $lines['L1'], DocumentType::OldScheme, 'DEMO eski sxema (skan)', 'at');
    }

    /** @param array<string, CableLine> $lines */
    private function runWorkflows(
        CableRegistryService $registry,
        InspectionService $inspections,
        DismantlingWorkflow $dismantling,
        MaterialService $materials,
        DocumentService $documents,
        array $lines,
    ): void {
        $u = $this->users;
        $members = [
            ['user_id' => $u['komissiya']->id, 'full_name' => $u['komissiya']->name, 'position' => $u['komissiya']->position, 'role' => InspectionMemberRole::Chair->value],
            ['user_id' => $u['at']->id, 'full_name' => $u['at']->name, 'position' => $u['at']->position, 'role' => InspectionMemberRole::Member->value],
            ['user_id' => null, 'full_name' => 'DEMO Tashqi mutaxassis', 'position' => 'Aloqa operatori vakili', 'role' => InspectionMemberRole::Member->value],
        ];

        // ── 1. Approved inspection of lines 1, 2 and 4 (MGQB-1) ─────────────────
        $this->actAs('mgqb1');
        $segmentIds = CableSegment::query()->whereIn('cable_line_id', [$lines['L1']->id, $lines['L2']->id, $lines['L4']->id])->pluck('id')->all();
        $inv1 = $inspections->create([
            'organization_id' => $this->orgs['mgqb1']->id,
            'title' => 'DEMO: 1-, 2- va 4-liniyalarni inventarizatsiya qilish',
            'planned_start' => now()->subMonths(5)->toDateString(),
            'planned_end' => now()->subMonths(4)->toDateString(),
            'segment_ids' => $segmentIds,
            'members' => $members,
        ], $u['mgqb1']);
        $inspections->start($inv1, $u['mgqb1']);

        foreach ($inv1->items()->with('segment')->get() as $index => $item) {
            $recorded = (float) $item->recorded_length_m;
            $discrepant = $index === 1;
            $notInUse = $item->segment->cable_line_id !== $lines['L4']->id;
            $measured = $discrepant ? $recorded - max(60, $recorded * 0.08) : $recorded + 2;

            if ($discrepant) {
                $this->attach($documents, $item, DocumentType::CommissionProtocol, 'DEMO o\'lchov bayonnomasi', 'mgqb1');
            }
            if ($notInUse) {
                $this->attach($documents, $item, DocumentType::Photo, 'DEMO foto: kabel uchlari ajratilgan', 'mgqb1', photo: true);
            }

            $inspections->recordItem($item, [
                'inspected_on' => now()->subMonths(4)->toDateString(),
                'measured_length_m' => number_format($measured, 2, '.', ''),
                'difference_reason' => $discrepant ? 'DEMO: trassaning bir qismi avval boshqa loyiha doirasida demontaj qilingan.' : null,
                'technical_condition' => TechnicalCondition::Poor->value,
                'usage_status' => $notInUse ? UsageStatus::NotInUse->value : UsageStatus::InUse->value,
                'usage_evidence' => $notInUse ? 'DEMO: aloqa uzeli bilan ulanish yo\'q, kabel uchlari ajratilgan (foto ilova).' : null,
                'risk_level' => $item->segment->risk_level->value,
                'complexity_flags' => $item->segment->complexity_flags ?? [],
                'findings' => 'DEMO ko\'rik natijasi.',
            ], $u['mgqb1']);
        }
        $inspections->submit($inv1->refresh(), $u['mgqb1']);
        $this->actAs('komissiya');
        $inspections->approve($inv1->refresh(), $u['komissiya'], 'DEMO: komissiya xulosasi tasdiqlandi.');
        $inv1->forceFill(['is_demo' => true])->saveQuietly();

        // ── 2. Completed dismantling of line 1 with warehouse intake ────────────
        $this->actAs('mgqb1');
        $dm1 = $this->order($dismantling, $lines['L1'], 'DEMO-IR-01', $u['brigadir'], -4);
        $dismantling->transition($dm1, DismantlingOrderStatus::PendingReview, $u['mgqb1']);
        $dismantling->transition($dm1, DismantlingOrderStatus::PendingAgreement, $u['mgqb1']);
        $this->recordAgreements($dismantling, $documents, $dm1);
        $this->actAs('rahbar');
        $dismantling->transition($dm1, DismantlingOrderStatus::Approved, $u['rahbar'], 'DEMO: barcha kelishuvlar mavjud.');
        $this->actAs('mgqb1');
        $dismantling->transition($dm1, DismantlingOrderStatus::InProgress, $u['mgqb1']);

        $this->actAs('brigadir');
        // Progress per segment, so expenses can be spread by the cable metres of each segment
        // 60 % and then 38 % of each segment (2 % left in the ground is a plan/fact difference)
        foreach ($dm1->refresh()->segments()->orderBy('sequence')->get() as $segment) {
            foreach ([[-3, 0.6], [-2, 0.38]] as [$m, $part]) {
                $dismantling->recordEvent($dm1, [
                    'type' => DismantlingEventType::Progress->value,
                    'occurred_at' => now()->addMonths($m)->toDateTimeString(),
                    'cable_segment_id' => $segment->id,
                    'extracted_length_m' => number_format((float) $segment->pivot->planned_length_m * $part, 2, '.', ''),
                    'description' => "DEMO: {$segment->code} — kabel chiqarildi va g'altakka o'raldi.",
                ], $u['brigadir']);
            }
        }
        $act = $this->attach($documents, $dm1, DocumentType::DismantlingAct, 'DEMO demontaj dalolatnomasi', 'mgqb1');
        $this->actAs('mgqb1');
        $dismantling->transition($dm1, DismantlingOrderStatus::Completed, $u['mgqb1']);

        // Quantities per the dismantling act — recorded separately from the theoretical figure
        $theory = app(MetalMassCalculator::class)->orderBalance($dm1->refresh())['materials'];
        $share = ['aluminium' => 0.985, 'lead' => 1, 'copper' => 0.99];
        $actItems = collect($theory)
            ->filter(fn ($m, $code) => isset($share[$code]) && $m['theoretical'] !== null)
            ->map(fn ($m, $code) => ['material_type_id' => $m['material_type_id'], 'quantity' => number_format((float) $m['theoretical'] * $share[$code], 3, '.', '')])
            ->values()->all();
        $dismantling->recordActMasses($dm1, ['items' => $actItems, 'document_id' => $act->id], $u['mgqb1']);
        $dm1->refresh()->load('actMaterials');
        $actQty = fn (string $code) => (string) ($dm1->actMaterials->firstWhere('material_type_id', $theory[$code]['material_type_id'])?->quantity ?? '0');
        // Demo history: align actual dates with the back-dated progress records
        $dm1->forceFill(['actual_start' => now()->subMonths(3)->subDays(5)->toDateString(), 'actual_end' => now()->subMonth()->addDays(3)->toDateString()])->saveQuietly();

        $this->actAs('ombor');
        $dismantled = (float) $dm1->refresh()->actual_length_m;
        $material = MaterialType::query()->pluck('id', 'code');
        $receipt = $materials->receive([
            'dismantling_order_id' => $dm1->id,
            'number' => 'DEMO-OK-0001',
            'receipt_date' => now()->subDays(20)->toDateString(),
            'warehouse_name' => 'DEMO markaziy ombor',
            'handed_over_by' => $u['brigadir']->id,
            'notes' => 'DEMO kirim.',
            'items' => [
                [
                    'material_type_id' => $material['cable_whole'], 'unit' => MaterialUnit::M->value,
                    'handed_over_quantity' => number_format($dismantled, 3, '.', ''),
                    'accepted_quantity' => number_format($dismantled - 120, 3, '.', ''),
                    'measured_on' => now()->subDays(20)->toDateString(), 'storage_location' => 'DEMO A-3 stellaj',
                    'description' => 'G\'altakdagi kabel',
                ],
                [
                    'material_type_id' => $material['aluminium'], 'unit' => MaterialUnit::Kg->value,
                    'handed_over_quantity' => $actQty('aluminium'),
                    // ~4 % below the act: shown as a discrepancy needing review, not equalised
                    'accepted_quantity' => number_format((float) $actQty('aluminium') * 0.96, 3, '.', ''),
                    'measured_on' => now()->subDays(20)->toDateString(), 'storage_location' => 'DEMO metall maydoncha',
                    'description' => 'Alyuminiy qobiq (tarozi)',
                ],
                [
                    'material_type_id' => $material['copper'], 'unit' => MaterialUnit::Kg->value,
                    'handed_over_quantity' => $actQty('copper'),
                    'accepted_quantity' => number_format((float) $actQty('copper') * 0.997, 3, '.', ''),
                    'measured_on' => now()->subDays(20)->toDateString(), 'storage_location' => 'DEMO metall maydoncha',
                    'description' => 'Mis tomirlar (tarozi)',
                ],
                [
                    'material_type_id' => $material['scrap_metal'], 'unit' => MaterialUnit::Kg->value,
                    'handed_over_quantity' => '420.000', 'accepted_quantity' => '418.500',
                    'measured_on' => now()->subDays(20)->toDateString(), 'storage_location' => 'DEMO metall maydoncha',
                    'description' => 'Po\'lat zirh qoldiqlari (tarozi)',
                ],
            ],
        ], $u['ombor']);
        $receipt->forceFill(['is_demo' => true])->saveQuietly();
        $this->attach($documents, $receipt, DocumentType::WarehouseReceipt, 'DEMO ombor kirim orderi', 'ombor');
        $dm1->forceFill(['is_demo' => true])->saveQuietly();
        $this->createExpenses($documents, $dm1);

        // ── 3. Line 2: waiting for the operation agreement ───────────────────────
        $this->actAs('mgqb1');
        $dm2 = $this->order($dismantling, $lines['L2'], 'DEMO-IR-02', $u['brigadir'], 1);
        $dismantling->transition($dm2, DismantlingOrderStatus::PendingReview, $u['mgqb1']);
        $dismantling->transition($dm2, DismantlingOrderStatus::PendingAgreement, $u['mgqb1']);
        $this->actAs('xavfsizlik');
        $dismantling->recordApproval($dm2, [
            'type' => ApprovalType::SafetyAgreement->value, 'decision' => ApprovalDecision::Approved->value,
            'reference_number' => 'DEMO-SX-02', 'reference_date' => now()->subDays(3)->toDateString(),
            'comment' => 'DEMO: sanoat xavfsizligi talablari bilan kelishildi.',
        ], $u['xavfsizlik']);
        // Attempt without all agreements → refused and recorded as an alert (demonstrates the control)
        $this->actAs('rahbar');
        try {
            $dismantling->transition($dm2, DismantlingOrderStatus::Approved, $u['rahbar']);
        } catch (BusinessRuleException) {
        }
        $dm2->forceFill(['is_demo' => true])->saveQuietly();

        // ── 4. Line 4 (complex, under a building): left in place by decision ────
        $this->actAs('mgqb1');
        $dm4 = $this->order($dismantling, $lines['L4'], 'DEMO-IR-04', $u['brigadir'], 2);
        $dismantling->transition($dm4, DismantlingOrderStatus::PendingReview, $u['mgqb1']);
        $dismantling->transition($dm4, DismantlingOrderStatus::LeaveInPlacePending, $u['mgqb1'], 'DEMO: uchastka turar-joy binosi ostidan o\'tadi, demontaj xavfli.');
        $this->actAs('rahbar');
        $decision = $this->attach($documents, $dm4, DocumentType::LeaveInPlaceDecision, 'DEMO joyida qoldirish qarori', 'rahbar');
        $dismantling->recordApproval($dm4, [
            'type' => ApprovalType::LeaveInPlaceDecision->value, 'decision' => ApprovalDecision::Approved->value,
            'reference_number' => 'DEMO-Q-04', 'reference_date' => now()->subDays(10)->toDateString(),
            'comment' => 'DEMO: bino poydevoriga zarar yetkazish xavfi sababli kabel joyida qoldiriladi, uchlari izolyatsiya qilinadi.',
            'document_id' => $decision->id,
        ], $u['rahbar']);
        $dismantling->transition($dm4, DismantlingOrderStatus::LeftInPlace, $u['rahbar'], 'DEMO: qaror asosida.');
        $dm4->forceFill(['is_demo' => true])->saveQuietly();

        // ── 5. Inspection in progress (line 3) and one awaiting approval (MGQB-2) ─
        $this->actAs('mgqb1');
        $inv2 = $inspections->create([
            'organization_id' => $this->orgs['mgqb1']->id,
            'title' => 'DEMO: 3-liniya texnik ko\'rigi',
            'planned_start' => now()->subDays(5)->toDateString(),
            'planned_end' => now()->addDays(10)->toDateString(),
            'segment_ids' => $lines['L3']->segments()->pluck('id')->all(),
            'members' => $members,
        ], $u['mgqb1']);
        $inspections->start($inv2, $u['mgqb1']);
        $first = $inv2->items()->first();
        $inspections->recordItem($first, [
            'inspected_on' => now()->subDays(2)->toDateString(),
            'measured_length_m' => $first->recorded_length_m,
            'technical_condition' => TechnicalCondition::Satisfactory->value,
            'usage_status' => UsageStatus::InUse->value,
            'risk_level' => RiskLevel::Low->value,
        ], $u['mgqb1']);
        $inv2->forceFill(['is_demo' => true])->saveQuietly();

        $this->actAs('mgqb2');
        $inv3 = $inspections->create([
            'organization_id' => $this->orgs['mgqb2']->id,
            'title' => 'DEMO: 5-liniya inventarizatsiyasi',
            'planned_start' => now()->subDays(20)->toDateString(),
            'segment_ids' => $lines['L5']->segments()->pluck('id')->all(),
            'members' => [['user_id' => $u['mgqb2']->id, 'full_name' => $u['mgqb2']->name, 'position' => null, 'role' => InspectionMemberRole::Chair->value]],
        ], $u['mgqb2']);
        $inspections->start($inv3, $u['mgqb2']);
        foreach ($inv3->items as $item) {
            $inspections->recordItem($item, [
                'inspected_on' => now()->subDays(7)->toDateString(),
                'measured_length_m' => $item->recorded_length_m,
                'technical_condition' => TechnicalCondition::Satisfactory->value,
                'usage_status' => UsageStatus::InUse->value,
                'risk_level' => RiskLevel::Low->value,
            ], $u['mgqb2']);
        }
        $inspections->submit($inv3->refresh(), $u['mgqb2']);
        $inv3->forceFill(['is_demo' => true])->saveQuietly();

        // ── 6. A draft dismantling order in MGQB-2 ───────────────────────────────
        $dm6 = $this->order($dismantling, $lines['L6'], 'DEMO-IR-06', null, 3);
        $dm6->forceFill(['is_demo' => true])->saveQuietly();
    }

    private function order(DismantlingWorkflow $dismantling, CableLine $line, string $plan, ?User $supervisor, int $startInMonths): DismantlingOrder
    {
        return $dismantling->create([
            'cable_line_id' => $line->id,
            'segments' => $line->segments()->pluck('id')->map(fn ($id) => ['id' => $id])->all(),
            'work_plan_number' => $plan,
            'order_number' => 'DEMO-B-'.substr($plan, -2),
            'order_date' => now()->addMonths($startInMonths - 1)->toDateString(),
            'brigade_name' => 'DEMO aloqa brigadasi №1',
            'work_supervisor_id' => $supervisor?->id,
            'planned_start' => now()->addMonths($startInMonths)->toDateString(),
            'planned_end' => now()->addMonths($startInMonths + 1)->toDateString(),
            'notes' => 'DEMO topshiriq.',
        ], Auth::user());
    }

    private function recordAgreements(DismantlingWorkflow $dismantling, DocumentService $documents, DismantlingOrder $order): void
    {
        $this->actAs('xavfsizlik');
        foreach ([ApprovalType::SafetyAgreement, ApprovalType::OperationAgreement] as $type) {
            $dismantling->recordApproval($order, [
                'type' => $type->value, 'decision' => ApprovalDecision::Approved->value,
                'reference_number' => 'DEMO-K-'.$order->id.'-'.$type->value, 'reference_date' => now()->subMonths(4)->toDateString(),
                'external_party' => $type === ApprovalType::OperationAgreement ? 'DEMO ekspluatatsiya xizmati' : null,
                'comment' => 'DEMO kelishuv.',
            ], $this->users['xavfsizlik']);
        }

        if ($order->is_complex) {
            $this->actAs('komissiya');
            $dismantling->recordApproval($order, [
                'type' => ApprovalType::SpecialistReview->value, 'decision' => ApprovalDecision::Approved->value,
                'reference_number' => 'DEMO-MK-'.$order->id, 'comment' => 'DEMO: murakkab uchastka ko\'rikdan o\'tkazildi.',
            ], $this->users['komissiya']);
        }

        $this->attach($documents, $order, DocumentType::WorkPermit, 'DEMO naryad-dopusk', 'xavfsizlik');
    }

    private function attach(DocumentService $documents, Model $attachable, DocumentType $type, string $title, string $as, bool $photo = false, ?string $issuedBy = null): Document
    {
        $path = tempnam(sys_get_temp_dir(), 'demo');
        if ($photo) {
            $image = imagecreatetruecolor(640, 400);
            imagefill($image, 0, 0, imagecolorallocate($image, 233, 236, 239));
            imagestring($image, 5, 220, 190, 'DEMO FOTO', imagecolorallocate($image, 201, 42, 42));
            imagepng($image, $path);
            $file = new UploadedFile($path, 'demo-foto.png', 'image/png', null, true);
        } else {
            file_put_contents($path, Pdf::loadHTML('<h2 style="font-family: DejaVu Sans">DEMO HUJJAT</h2><p style="font-family: DejaVu Sans">'.e($title).'<br>Bu hujjat namunaviy (demo) ma\'lumot, haqiqiy hujjat emas.</p>')->output());
            $file = new UploadedFile($path, 'demo-hujjat.pdf', 'application/pdf', null, true);
        }

        return $documents->store($file, $attachable, [
            'type' => $type->value,
            'title' => $title,
            'number' => 'DEMO-'.mt_rand(100, 999),
            'document_date' => now()->subDays(mt_rand(1, 120))->toDateString(),
            'issued_by' => $issuedBy,
        ], $this->users[$as]);
    }

    /**
     * DEMO stolen / missing parts. Their geometry is a piece of the (equally synthetic) DEMO segment
     * route — no new coordinates are made up. One per status, on segments with no extracted cable.
     *
     * @param  array<string, CableLine>  $lines
     */
    private function createIncidents(IncidentService $service, DocumentService $documents, array $lines): void
    {
        $part = function (CableLine $line, int $sequence): array {
            $segment = $line->segments()->where('sequence', $sequence)->firstOrFail();
            $geometry = ['type' => 'LineString', 'coordinates' => array_slice($segment->geometry['coordinates'], 1, 3)];
            $length = (string) max(10, (int) floor((float) app(GeometryService::class)->lengthMeters($geometry) / 10) * 10);

            return [$segment, $geometry, $length];
        };

        // Confirmed theft: act, appeal and the authorities' reply attached, verified by the commission
        [$segment, $geometry, $length] = $part($lines['L2'], 2);
        $this->actAs('mgqb1');
        $confirmed = $service->create([
            'cable_segment_id' => $segment->id, 'status' => IncidentStatus::Suspected->value,
            'detected_on' => now()->subDays(40)->toDateString(), 'length_m' => $length,
            'start_point' => 'DEMO 3-tayanch', 'end_point' => 'DEMO 5-tayanch',
            'description' => 'DEMO: patrul paytida kabelning bir qismi qazib olingani aniqlandi.',
            'geometry' => $geometry, 'geometry_source' => GeometrySource::Demo->value, 'geometry_source_note' => 'DEMO trassa qismi',
        ], $this->users['mgqb1']);
        $this->attach($documents, $confirmed, DocumentType::IncidentAct, 'DEMO hodisa dalolatnomasi', 'mgqb1');
        $this->attach($documents, $confirmed, DocumentType::AuthorityAppeal, 'DEMO IIBga murojaat xati', 'mgqb1', issuedBy: 'DEMO MGQB-1');
        $this->attach($documents, $confirmed, DocumentType::AuthorityResponse, 'DEMO IIB javob xati', 'mgqb1', issuedBy: 'DEMO tuman IIB');
        $this->actAs('komissiya');
        $service->review($confirmed, IncidentReviewDecision::Confirm, 'DEMO: dalolatnoma va IIB javobi asosida tasdiqlandi.', $this->users['komissiya']);

        // Suspicion still without documents: shown with a "documents missing" warning
        [$segment, $geometry, $length] = $part($lines['L7'], 1);
        $this->actAs('mgqb2');
        $service->create([
            'cable_segment_id' => $segment->id, 'status' => IncidentStatus::Suspected->value,
            'detected_on' => now()->subDays(6)->toDateString(), 'length_m' => $length,
            'description' => "DEMO: trassada yangi qazilgan joy ko'rindi, kabel holati aniqlanmoqda.",
            'geometry' => $geometry, 'geometry_source' => GeometrySource::Demo->value, 'geometry_source_note' => 'DEMO trassa qismi',
        ], $this->users['mgqb2']);

        // Shortage found by counting, location along the route not yet known (no geometry)
        $segment = $lines['L10']->segments()->orderBy('sequence')->firstOrFail();
        $this->actAs('at');
        $service->create([
            'cable_segment_id' => $segment->id, 'status' => IncidentStatus::Shortage->value,
            'detected_on' => now()->subDays(15)->toDateString(), 'length_m' => '120',
            'description' => 'DEMO: inventarizatsiyada hisobdagidan 120 m kam kabel aniqlandi; sababi aniqlashtirilmoqda.',
        ], $this->users['at']);

        CableIncident::query()->update(['is_demo' => true]);
    }

    private function actAs(string $key): void
    {
        Auth::guard('web')->setUser($this->users[$key]);
    }

    /**
     * Synthetic random-walk path (NOT a real route).
     *
     * @param  array{0: float, 1: float}  $start
     * @return list<array{0: float, 1: float}>
     */
    private function demoPath(array $start, int $vertices): array
    {
        $path = [$start];
        $heading = mt_rand(0, 360);
        for ($i = 1; $i < $vertices; $i++) {
            $heading += mt_rand(-35, 35);
            $step = mt_rand(250, 650) / 111000; // metres → degrees (approx.)
            [$lng, $lat] = end($path);
            $path[] = [round($lng + $step * cos(deg2rad($heading)) / cos(deg2rad($lat)), 6), round($lat + $step * sin(deg2rad($heading)), 6)];
        }

        return $path;
    }
}
