<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Economic feasibility of dismantling:
 * - material_prices — price list of materials (scrap metals, whole cable) entered by accounting with source and date;
 *   append-only: a new price is a new row, history stays. Estimates take the price valid on the calculation date;
 * - dismantling_estimate_versions.feasibility — inputs of the variant comparison (own forces, contractor, exchange
 *   sale, leave in place). Frozen with the version, like the rest of an approved estimate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_type_id')->constrained('material_types')->restrictOnDelete();
            // Price of one unit of the material (kg for metals, m for whole cable)
            $table->decimal('price', 18, 2);
            $table->char('currency', 3)->default('UZS');
            $table->date('valid_from');
            $table->string('source');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();

            $table->index(['material_type_id', 'valid_from'], 'mp_material_valid_index');
        });

        Schema::table('dismantling_estimate_versions', function (Blueprint $table) {
            $table->json('feasibility')->nullable()->after('snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('dismantling_estimate_versions', function (Blueprint $table) {
            $table->dropColumn('feasibility');
        });
        Schema::dropIfExists('material_prices');
    }
};
