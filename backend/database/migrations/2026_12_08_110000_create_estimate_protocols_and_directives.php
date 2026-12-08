<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision documents of an estimate:
 * - estimate_protocols — commission meeting protocol (bayonnoma) on whether dismantling pays off and which variant
 *   is chosen. Prepared from the feasibility analysis (kept as a snapshot), signed on paper; it becomes final when the
 *   estimate version is approved and the signed scan is attached;
 * - estimate_directives — order (buyruq) generated from a signed protocol; final when registered with its number,
 *   date and the signed scan.
 * Never deleted: a draft is cancelled with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_protocols', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('estimate_id')->constrained('dismantling_estimates')->restrictOnDelete();
            $table->foreignId('version_id')->constrained('dismantling_estimate_versions')->restrictOnDelete();
            // NULL = central office (consolidated estimate)
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->string('status', 20)->default('draft')->index();
            $table->date('meeting_date');
            $table->string('place')->nullable();
            // [{full_name, position, role: chair|member|secretary, opinion: agree|dissent, note}]
            $table->json('members');
            $table->text('agenda');
            $table->text('heard');
            // Feasibility analysis the protocol is based on (frozen with the protocol)
            $table->json('analysis');
            // own | contractor | exchange | leave
            $table->string('chosen_variant', 20)->nullable();
            $table->string('recommended_variant', 20)->nullable();
            $table->text('decision_reason')->nullable();
            $table->json('decisions');
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();

            $table->index(['estimate_id', 'status']);
        });

        Schema::create('estimate_directives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('protocol_id')->constrained('estimate_protocols')->restrictOnDelete();
            $table->foreignId('estimate_id')->constrained('dismantling_estimates')->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->string('status', 20)->default('draft')->index();
            // Registered number and date of the signed order (given by the office, not by the system)
            $table->string('number', 64)->nullable();
            $table->date('order_date')->nullable();
            $table->string('place')->nullable();
            $table->string('title');
            $table->text('preamble');
            // [{text, responsible, deadline}]
            $table->json('items');
            $table->text('basis');
            $table->string('signer_position')->nullable();
            $table->string('signer_name')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();

            $table->index(['protocol_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_directives');
        Schema::dropIfExists('estimate_protocols');
    }
};
