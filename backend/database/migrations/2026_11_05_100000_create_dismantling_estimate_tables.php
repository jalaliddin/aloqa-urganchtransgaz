<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-dismantling estimates for management ("SMETA / TAXMINIY HISOB-KITOB"):
 * - dismantling_estimates — one variant (scope idea), of an MGQB or central (organization_id NULL);
 * - dismantling_estimate_versions — selection, calculation snapshot, checks and approval; an approved version
 *   never changes, a new calculation is a new version;
 * - dismantling_estimate_lines — cost lines (category, unit, quantity — manual or norm × metres, unit price);
 *   a NULL price is "narx kiritilmagan", never 0;
 * - warehouse_recovery_estimates — expected materials per type; value only when a price was entered.
 * Kept apart from actual expenses and warehouse receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dismantling_estimates', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->string('title');
            $table->string('variant_label', 120)->nullable();
            // NULL = consolidated estimate of the central office over several MGQBs
            $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
            $table->text('description')->nullable();
            // Reasons for plan/fact differences, by comparison key
            $table->json('variance_notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });

        Schema::create('dismantling_estimate_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->constrained('dismantling_estimates')->cascadeOnDelete();
            $table->unsignedSmallInteger('version_no');
            // draft | in_review | approved | returned | superseded
            $table->string('status', 16)->default('draft')->index();
            // {organization_ids, line_ids, segment_ids, cable_ids}
            $table->json('selection');
            // Lengths per cable, compositions, formulas and warnings at calculation time
            $table->json('snapshot')->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->char('currency', 3)->default('UZS');
            $table->text('notes')->nullable();
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('technical_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('technical_checked_at')->nullable();
            $table->text('technical_comment')->nullable();
            $table->foreignId('prices_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('prices_checked_at')->nullable();
            $table->text('prices_comment')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('approval_comment')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->text('return_reason')->nullable();
            $table->timestamps();

            $table->unique(['estimate_id', 'version_no'], 'dev_estimate_version_unique');
        });

        Schema::table('dismantling_estimates', function (Blueprint $table) {
            $table->foreignId('current_version_id')->nullable()->after('organization_id')
                ->constrained('dismantling_estimate_versions', indexName: 'de_current_version_foreign')->nullOnDelete();
        });

        Schema::create('dismantling_estimate_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('dismantling_estimate_versions')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('dismantling_expense_categories')->restrictOnDelete();
            $table->string('description', 500);
            $table->foreignId('unit_id')->constrained('measurement_units')->restrictOnDelete();
            // manual | per_physical_metre | per_route_metre
            $table->string('quantity_method', 24)->default('manual');
            // Norm per metre for the norm methods (e.g. 0.004 kishi-kun per cable-metre) and its source
            $table->decimal('norm_value', 16, 6)->nullable();
            $table->string('norm_source')->nullable();
            // Entered (manual) or computed (norm × metres); NULL = not known
            $table->decimal('quantity', 16, 3)->nullable();
            // NULL = "narx kiritilmagan" (never treated as 0)
            $table->decimal('unit_price', 18, 2)->nullable();
            $table->string('price_source')->nullable();
            $table->date('price_date')->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->string('basis', 500)->nullable();
            $table->foreignId('responsible_organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->text('note')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('warehouse_recovery_estimates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('dismantling_estimate_versions')->cascadeOnDelete();
            $table->foreignId('material_type_id')->constrained('material_types')->restrictOnDelete();
            $table->string('unit', 8);
            // remaining cable metres × quantity per metre; NULL when any part is unknown
            $table->decimal('theoretical_quantity', 18, 3)->nullable();
            $table->decimal('theoretical_known_part', 18, 3)->default(0);
            // Share expected to reach the warehouse, entered by the user (never assumed)
            $table->decimal('expected_recovery_percent', 6, 2)->nullable();
            $table->decimal('expected_warehouse_quantity', 18, 3)->nullable();
            $table->decimal('unit_price', 18, 2)->nullable();
            $table->char('price_currency', 3)->nullable();
            $table->string('price_source')->nullable();
            $table->date('price_date')->nullable();
            $table->decimal('value', 18, 2)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['version_id', 'material_type_id'], 'wre_version_material_unique');
        });

        // Orders that carry out an estimate, for plan / fact comparison
        Schema::create('dismantling_estimate_orders', function (Blueprint $table) {
            $table->foreignId('estimate_id')->constrained('dismantling_estimates')->cascadeOnDelete();
            $table->foreignId('dismantling_order_id')->constrained('dismantling_orders')->cascadeOnDelete();
            $table->primary(['estimate_id', 'dismantling_order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dismantling_estimate_orders');
        Schema::dropIfExists('warehouse_recovery_estimates');
        Schema::dropIfExists('dismantling_estimate_lines');
        Schema::table('dismantling_estimates', function (Blueprint $table) {
            $table->dropForeign('de_current_version_foreign');
            $table->dropColumn('current_version_id');
        });
        Schema::dropIfExists('dismantling_estimate_versions');
        Schema::dropIfExists('dismantling_estimates');
    }
};
