<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Several cables laid in parallel along one route:
 * - cable_segments.parallel_cable_count — cables in the segment's route (route metres × count = cable metres);
 * - parallel_cable_instances — one row per cable: own type and dismantling status; condition and usage
 *   are NULL while they follow the segment (inspections record them per segment);
 * - dismantling_order_cables — which cables of a segment an order removes (one may stay in use);
 * - dismantling_events / cable_incidents — the cable a progress record or a missing part refers to;
 * - cable_lines.physical_length_m — aggregated cable metres, persisted only for listing and sorting.
 * Every existing segment gets its single cable; orders and progress records are linked to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cable_segments', function (Blueprint $table) {
            $table->unsignedSmallInteger('parallel_cable_count')->default(1)->after('measured_length_m');
        });

        Schema::table('cable_lines', function (Blueprint $table) {
            $table->decimal('physical_length_m', 14, 2)->nullable()->after('measured_length_m');
        });

        Schema::create('parallel_cable_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cable_segment_id')->constrained('cable_segments')->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('label', 100)->nullable();
            // null: the line's cable type
            $table->foreignId('cable_type_id')->nullable()->constrained('cable_types')->nullOnDelete();
            $table->unsignedSmallInteger('core_count')->nullable();
            $table->string('technical_condition', 32)->nullable();
            $table->string('usage_status', 32)->nullable();
            $table->string('dismantling_status', 32)->default('not_planned')->index();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['cable_segment_id', 'sequence']);
        });

        Schema::create('dismantling_order_cables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dismantling_order_id')->constrained('dismantling_orders')->cascadeOnDelete();
            $table->foreignId('parallel_cable_instance_id')->constrained('parallel_cable_instances')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['dismantling_order_id', 'parallel_cable_instance_id'], 'doc_order_cable_unique');
        });

        Schema::table('dismantling_events', function (Blueprint $table) {
            $table->foreignId('parallel_cable_instance_id')->nullable()->after('cable_segment_id')->constrained('parallel_cable_instances')->nullOnDelete();
        });

        Schema::table('cable_incidents', function (Blueprint $table) {
            $table->foreignId('parallel_cable_instance_id')->nullable()->after('cable_segment_id')->constrained('parallel_cable_instances')->nullOnDelete();
        });

        // Existing data: one cable per segment, following the segment's condition and carrying its dismantling status
        $now = now();
        DB::table('cable_segments')->orderBy('id')->chunkById(500, function ($segments) use ($now): void {
            DB::table('parallel_cable_instances')->insert($segments->map(fn ($s) => [
                'cable_segment_id' => $s->id,
                'sequence' => 1,
                'dismantling_status' => $s->dismantling_status,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        });

        DB::statement('INSERT INTO dismantling_order_cables (dismantling_order_id, parallel_cable_instance_id, created_at, updated_at)
            SELECT dos.dismantling_order_id, pci.id, dos.created_at, dos.updated_at
            FROM dismantling_order_segments dos JOIN parallel_cable_instances pci ON pci.cable_segment_id = dos.cable_segment_id');

        DB::statement('UPDATE dismantling_events de JOIN parallel_cable_instances pci ON pci.cable_segment_id = de.cable_segment_id
            SET de.parallel_cable_instance_id = pci.id WHERE de.cable_segment_id IS NOT NULL');

        DB::statement('UPDATE cable_lines cl SET physical_length_m = (
            SELECT SUM(COALESCE(cs.measured_length_m, cs.design_length_m) * cs.parallel_cable_count)
            FROM cable_segments cs WHERE cs.cable_line_id = cl.id AND cs.deleted_at IS NULL)');
    }

    public function down(): void
    {
        Schema::table('cable_incidents', fn (Blueprint $table) => $table->dropConstrainedForeignId('parallel_cable_instance_id'));
        Schema::table('dismantling_events', fn (Blueprint $table) => $table->dropConstrainedForeignId('parallel_cable_instance_id'));
        Schema::dropIfExists('dismantling_order_cables');
        Schema::dropIfExists('parallel_cable_instances');
        Schema::table('cable_lines', fn (Blueprint $table) => $table->dropColumn('physical_length_m'));
        Schema::table('cable_segments', fn (Blueprint $table) => $table->dropColumn('parallel_cable_count'));
    }
};
