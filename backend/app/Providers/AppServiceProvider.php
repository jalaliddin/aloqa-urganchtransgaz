<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Alert;
use App\Models\Approval;
use App\Models\CableIncident;
use App\Models\CableIncidentReview;
use App\Models\CableLine;
use App\Models\CableMetalComposition;
use App\Models\CableSegment;
use App\Models\CableType;
use App\Models\DismantlingEstimate;
use App\Models\DismantlingEstimateVersion;
use App\Models\DismantlingExpense;
use App\Models\DismantlingExpenseCategory;
use App\Models\DismantlingOrder;
use App\Models\Document;
use App\Models\EstimateDirective;
use App\Models\EstimateProtocol;
use App\Models\GasPipelineAsset;
use App\Models\HistoricalDismantling;
use App\Models\HistoricalImportBatch;
use App\Models\Inspection;
use App\Models\InspectionItem;
use App\Models\MaterialItem;
use App\Models\MaterialPrice;
use App\Models\MaterialReceipt;
use App\Models\MaterialType;
use App\Models\MeasurementUnit;
use App\Models\MetalMassCalculation;
use App\Models\Organization;
use App\Models\ParallelCableInstance;
use App\Models\Setting;
use App\Models\User;
use App\Models\WarehouseTransaction;
use App\Policies\EstimateDecisionPolicy;
use App\Services\MetalMassCalculator;
use App\Support\Rbac;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Stable, short type names in polymorphic columns, audit log and API
        // Protocols and orders share one policy (auto-discovery maps a model to a policy of its own name)
        Gate::policy(EstimateProtocol::class, EstimateDecisionPolicy::class);
        Gate::policy(EstimateDirective::class, EstimateDecisionPolicy::class);

        Relation::enforceMorphMap([
            'organization' => Organization::class,
            'user' => User::class,
            'gas_pipeline_asset' => GasPipelineAsset::class,
            'cable_line' => CableLine::class,
            'cable_segment' => CableSegment::class,
            'inspection' => Inspection::class,
            'inspection_item' => InspectionItem::class,
            'dismantling_order' => DismantlingOrder::class,
            'approval' => Approval::class,
            'material_receipt' => MaterialReceipt::class,
            'material_item' => MaterialItem::class,
            'warehouse_transaction' => WarehouseTransaction::class,
            'document' => Document::class,
            'setting' => Setting::class,
            'alert' => Alert::class,
            'cable_type' => CableType::class,
            'cable_metal_composition' => CableMetalComposition::class,
            'metal_mass_calculation' => MetalMassCalculation::class,
            'cable_incident' => CableIncident::class,
            'parallel_cable' => ParallelCableInstance::class,
            'material_type' => MaterialType::class,
            'dismantling_expense' => DismantlingExpense::class,
            'historical_dismantling' => HistoricalDismantling::class,
            'material_price' => MaterialPrice::class,
            'historical_import_batch' => HistoricalImportBatch::class,
            'dismantling_estimate' => DismantlingEstimate::class,
            'dismantling_estimate_version' => DismantlingEstimateVersion::class,
            'dismantling_expense_category' => DismantlingExpenseCategory::class,
            'measurement_unit' => MeasurementUnit::class,
            'cable_incident_review' => CableIncidentReview::class,
            'estimate_protocol' => EstimateProtocol::class,
            'estimate_directive' => EstimateDirective::class,
        ]);

        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Theoretical quantities depend on the physical length (route × cable count): keep the history.
        // Recorded after commit so a new cable count already has its cable rows.
        CableSegment::updated(function (CableSegment $segment): void {
            if (! $segment->wasChanged(['design_length_m', 'measured_length_m', 'parallel_cable_count'])) {
                return;
            }
            $previous = [
                'design_length_m' => $segment->getOriginal('design_length_m') !== null ? (string) $segment->getOriginal('design_length_m') : null,
                'measured_length_m' => $segment->getOriginal('measured_length_m') !== null ? (string) $segment->getOriginal('measured_length_m') : null,
                'parallel_cable_count' => $segment->getOriginal('parallel_cable_count'),
            ];
            DB::afterCommit(fn () => app(MetalMassCalculator::class)->recordLengthChange($segment->fresh(), $previous));
        });

        Gate::before(fn (User $user) => $user->hasRole(Rbac::SUPER_ADMIN) ? true : null);

        Password::defaults(fn () => Password::min(10)->letters()->numbers());

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?: $request->ip()));
    }
}
