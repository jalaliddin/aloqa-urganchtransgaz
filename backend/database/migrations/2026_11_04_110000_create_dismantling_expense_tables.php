<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dismantling expenses (v3):
 * - measurement_units, dismantling_expense_categories (+ allowed units) — dictionaries an administrator extends;
 * - dismantling_expenses — one expense line of an order: quantity × unit price, computed on the server;
 *   draft → in_review → approved | cancelled. An approved line is never edited: a correction is a new
 *   line that refers to it (negative quantity reverses part of it);
 * - dismantling_expense_allocations — how an expense is spread over segments / cables (sums to the expense).
 * Money is decimal, never float. Expenses are kept apart from metal and material values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('measurement_units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 64);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->timestamps();
        });

        Schema::create('dismantling_expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name');
            $table->foreignId('default_unit_id')->nullable()->constrained('measurement_units')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        // Units an expense of the category may use; none listed = any active unit
        Schema::create('dismantling_expense_category_units', function (Blueprint $table) {
            $table->foreignId('category_id')->constrained('dismantling_expense_categories')->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained('measurement_units')->cascadeOnDelete();
            $table->primary(['category_id', 'unit_id']);
        });

        Schema::create('dismantling_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('number', 32)->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('dismantling_order_id')->constrained('dismantling_orders')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('dismantling_expense_categories')->restrictOnDelete();
            $table->string('description', 500);
            $table->foreignId('unit_id')->constrained('measurement_units')->restrictOnDelete();
            $table->decimal('quantity', 16, 3);
            $table->decimal('unit_price', 18, 2);
            $table->char('currency', 3)->default('UZS');
            // quantity × unit price, rounded half-up to 2 decimals on the server
            $table->decimal('amount', 18, 2);
            $table->date('expense_date');
            // Direct allocation target (method "direct"); otherwise the order's segments
            $table->foreignId('cable_segment_id')->nullable()->constrained('cable_segments')->restrictOnDelete();
            $table->foreignId('parallel_cable_instance_id')->nullable()->constrained('parallel_cable_instances')->restrictOnDelete();
            // direct | proportional | manual
            $table->string('allocation_method', 16)->default('proportional');
            $table->string('responsible_person')->nullable();
            $table->text('note')->nullable();
            // draft | in_review | approved | cancelled
            $table->string('status', 16)->default('draft')->index();
            $table->foreignId('corrects_expense_id')->nullable()->constrained('dismantling_expenses')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();

            $table->index(['dismantling_order_id', 'status']);
            $table->index(['category_id', 'expense_date']);
        });

        Schema::create('dismantling_expense_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('dismantling_expenses')->cascadeOnDelete();
            $table->foreignId('cable_segment_id')->constrained('cable_segments')->restrictOnDelete();
            $table->foreignId('parallel_cable_instance_id')->nullable()
                ->constrained('parallel_cable_instances', indexName: 'dea_cable_foreign')->restrictOnDelete();
            // Share of the expense, % (manual input or derived from cable metres)
            $table->decimal('share_percent', 9, 4);
            $table->decimal('amount', 18, 2);
            // Basis of a proportional share: dismantled cable metres of that segment / cable
            $table->decimal('basis_length_m', 14, 2)->nullable();
            $table->timestamps();

            $table->unique(['expense_id', 'cable_segment_id', 'parallel_cable_instance_id'], 'dea_expense_target_unique');
        });

        $now = now();
        DB::table('measurement_units')->insert(array_map(fn ($row) => [...$row, 'created_at' => $now, 'updated_at' => $now], [
            ['code' => 'man_day', 'name' => 'kishi-kun', 'sort_order' => 10],
            ['code' => 'man_hour', 'name' => 'kishi-soat', 'sort_order' => 20],
            ['code' => 'machine_hour', 'name' => 'mashina-soat', 'sort_order' => 30],
            ['code' => 'trip', 'name' => 'reys', 'sort_order' => 40],
            ['code' => 'km', 'name' => 'km', 'sort_order' => 50],
            ['code' => 'litre', 'name' => 'litr', 'sort_order' => 60],
            ['code' => 'kg', 'name' => 'kg', 'sort_order' => 70],
            ['code' => 'pcs', 'name' => 'dona', 'sort_order' => 80],
            ['code' => 'set', 'name' => 'komplekt', 'sort_order' => 90],
            ['code' => 'day', 'name' => 'kun', 'sort_order' => 100],
            ['code' => 'service', 'name' => 'xizmat', 'sort_order' => 110],
            ['code' => 'm', 'name' => 'm', 'sort_order' => 120],
        ]));
        $unit = DB::table('measurement_units')->pluck('id', 'code');

        $categories = [
            ['labour', 'Ish haqi', 'man_day', ['man_day', 'man_hour', 'service']],
            ['vehicle', 'Avtotransport', 'trip', ['trip', 'km', 'machine_hour', 'day', 'service']],
            ['fuel', "Yoqilg'i-moylash materiallari (YoMM)", 'litre', ['litre', 'kg']],
            ['machinery', 'Maxsus texnika', 'machine_hour', ['machine_hour', 'day', 'service']],
            ['tools', 'Asbob-uskunalar', 'pcs', ['pcs', 'set', 'day', 'service']],
            ['spare_parts', 'Ehtiyot qismlar', 'pcs', ['pcs', 'set', 'kg']],
            ['consumables', 'Materiallar va sarflov materiallari', 'pcs', ['pcs', 'kg', 'm', 'litre', 'set']],
            ['travel', 'Xizmat safari va logistika', 'day', ['day', 'man_day', 'trip', 'km', 'service']],
            ['other', 'Boshqa xarajatlar', 'service', []],
        ];
        foreach ($categories as $i => [$code, $name, $default, $allowed]) {
            $id = DB::table('dismantling_expense_categories')->insertGetId([
                'code' => $code, 'name' => $name, 'default_unit_id' => $unit[$default], 'is_system' => true,
                'sort_order' => ($i + 1) * 10, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($allowed as $u) {
                DB::table('dismantling_expense_category_units')->insert(['category_id' => $id, 'unit_id' => $unit[$u]]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dismantling_expense_allocations');
        Schema::dropIfExists('dismantling_expenses');
        Schema::dropIfExists('dismantling_expense_category_units');
        Schema::dropIfExists('dismantling_expense_categories');
        Schema::dropIfExists('measurement_units');
    }
};
