<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stolen / missing cable parts recorded separately from the line they belong to:
 * - cable_incidents: a part of a segment with its own length and geometry along the route.
 *   Theft confirmed by documents, suspected theft and an unexplained shortage are distinct
 *   statuses; none of them changes the line's segments, geometry or dismantling figures.
 * - cable_incident_reviews: every verification decision (who, when, why).
 * - documents.issued_by: the organisation that issued a document (police, prosecutor, commission…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cable_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('cable_line_id')->constrained('cable_lines')->restrictOnDelete();
            $table->foreignId('cable_segment_id')->constrained('cable_segments')->restrictOnDelete();
            // Type at the time of registration, so later changes of the line do not rewrite history
            $table->foreignId('cable_type_id')->nullable()->constrained('cable_types')->nullOnDelete();
            $table->string('status', 24)->index();
            $table->string('verification_status', 24)->index();
            $table->date('detected_on');
            $table->string('start_point')->nullable();
            $table->string('end_point')->nullable();
            $table->decimal('length_m', 12, 2);
            $table->json('geometry')->nullable();
            $table->decimal('geometry_length_m', 12, 2)->nullable();
            $table->decimal('bbox_min_lat', 10, 7)->nullable();
            $table->decimal('bbox_min_lng', 10, 7)->nullable();
            $table->decimal('bbox_max_lat', 10, 7)->nullable();
            $table->decimal('bbox_max_lng', 10, 7)->nullable();
            $table->string('geometry_source', 16)->nullable();
            $table->string('geometry_source_note')->nullable();
            $table->text('description')->nullable();
            $table->foreignId('responsible_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->boolean('is_demo')->default(false)->index();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['bbox_min_lat', 'bbox_max_lat', 'bbox_min_lng', 'bbox_max_lng'], 'cable_incidents_bbox_index');
        });

        Schema::create('cable_incident_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cable_incident_id')->constrained('cable_incidents')->cascadeOnDelete();
            $table->string('decision', 16);
            $table->string('status_before', 24);
            $table->string('status_after', 24);
            $table->text('comment')->nullable();
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->string('issued_by')->nullable()->after('document_date');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('issued_by');
        });
        Schema::dropIfExists('cable_incident_reviews');
        Schema::dropIfExists('cable_incidents');
    }
};
