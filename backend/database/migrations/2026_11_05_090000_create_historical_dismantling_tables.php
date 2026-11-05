<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dismantling done before the platform (legacy), and other justified reductions of a cable.
 * Each record concerns one parallel cable; only an approved record with a known length reduces the
 * cable's remaining length (CableBalanceService). Records are never deleted: rejected / revised with audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historical_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name');
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_accepted')->default(0);
            $table->unsignedInteger('rows_rejected')->default(0);
            $table->unsignedInteger('rows_review')->default(0);
            // Per-row outcome: [{row, status, messages, record_id}]
            $table->json('report')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('historical_dismantlings', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('cable_line_id')->constrained('cable_lines')->restrictOnDelete();
            $table->foreignId('cable_segment_id')->constrained('cable_segments')->restrictOnDelete();
            $table->foreignId('parallel_cable_instance_id')->constrained('parallel_cable_instances')->restrictOnDelete();
            // dismantled (before the platform) | other_reduction (destroyed, removed by others, …)
            $table->string('kind', 24)->default('dismantled');
            // documents_incomplete | pending_approval | approved | rejected
            $table->string('status', 24)->default('documents_incomplete')->index();
            $table->date('dismantled_on')->nullable();
            // exact | month | year | unknown
            $table->string('date_precision', 8)->default('exact');
            // Span along the segment's route (chainage from its start), when known
            $table->decimal('from_m', 12, 2)->nullable();
            $table->decimal('to_m', 12, 2)->nullable();
            $table->decimal('route_length_m', 12, 2)->nullable();
            // Cable metres removed from this cable; NULL = not known (never reduces the balance)
            $table->decimal('physical_length_m', 12, 2)->nullable();
            $table->string('start_point')->nullable();
            $table->string('end_point')->nullable();
            $table->json('geometry')->nullable();
            $table->decimal('geometry_length_m', 12, 2)->nullable();
            $table->decimal('bbox_min_lat', 10, 7)->nullable();
            $table->decimal('bbox_min_lng', 10, 7)->nullable();
            $table->decimal('bbox_max_lat', 10, 7)->nullable();
            $table->decimal('bbox_max_lng', 10, 7)->nullable();
            $table->string('geometry_source', 24)->nullable();
            $table->string('geometry_source_note')->nullable();
            $table->foreignId('cable_type_id')->nullable()->constrained('cable_types')->nullOnDelete();
            $table->string('executor')->nullable();
            $table->string('information_source')->nullable();
            $table->string('act_number', 100)->nullable();
            $table->date('act_date')->nullable();
            $table->string('order_number', 100)->nullable();
            $table->date('order_date')->nullable();
            $table->string('warehouse_document')->nullable();
            $table->text('notes')->nullable();
            // overlap / duplicate findings that need a reviewer's decision
            $table->json('review_flags')->nullable();
            $table->text('review_resolution')->nullable();
            $table->foreignId('import_batch_id')->nullable()->constrained('historical_import_batches')->nullOnDelete();
            $table->unsignedInteger('import_row')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('reject_reason')->nullable();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();

            $table->index(['parallel_cable_instance_id', 'status'], 'hd_cable_status_index');
            $table->index(['bbox_min_lat', 'bbox_max_lat', 'bbox_min_lng', 'bbox_max_lng'], 'hd_bbox_index');
        });

        // More units for estimates and expenses (spec: soat, ish kuni, tonna, m²)
        $now = now();
        foreach ([['hour', 'soat', 15], ['work_day', 'ish kuni', 105], ['ton', 'tonna', 75], ['m2', 'm²', 125]] as [$code, $name, $sort]) {
            DB::table('measurement_units')->insertOrIgnore(['code' => $code, 'name' => $name, 'is_active' => true, 'sort_order' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('historical_dismantlings');
        Schema::dropIfExists('historical_import_batches');
        DB::table('measurement_units')->whereIn('code', ['hour', 'work_day', 'ton', 'm2'])->delete();
    }
};
