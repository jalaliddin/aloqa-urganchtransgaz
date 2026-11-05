<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Material types become a dictionary instead of three fixed metals:
 * - material_types — aluminium, lead, copper and any type an administrator adds later (also used by the warehouse);
 * - cable_material_compositions — the lines of a composition version: material, quantity per metre, unit.
 *   No line = inherited from the less specific level; a line with NULL = unknown at this level; 0 = checked, none;
 * - dismantling_act_materials — quantities per material according to the dismantling act;
 * - material_items.material_type_id and metal_mass_calculations.materials (per material) replace fixed columns.
 * Existing values are carried over unchanged (an unknown stays unknown).
 */
return new class extends Migration
{
    private const METALS = ['aluminium', 'lead', 'copper'];

    public function up(): void
    {
        Schema::create('material_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name');
            // metal | cable | scrap | other
            $table->string('category', 16)->index();
            // Unit of a quantity (MaterialUnit: kg, m, pcs); in a cable composition it is per metre of cable
            $table->string('unit', 8);
            // Counted in the per-metre composition of cables (theoretical quantity)
            $table->boolean('is_composition')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->boolean('is_system')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('material_types')->insert(array_map(fn ($row) => [...$row, 'is_system' => true, 'created_at' => $now, 'updated_at' => $now], [
            ['code' => 'cable_whole', 'name' => 'Kabel (butun)', 'category' => 'cable', 'unit' => 'm', 'is_composition' => false, 'sort_order' => 10],
            ['code' => 'cable_piece', 'name' => "Kabel bo'lagi", 'category' => 'cable', 'unit' => 'm', 'is_composition' => false, 'sort_order' => 20],
            ['code' => 'aluminium', 'name' => 'Alyuminiy', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'sort_order' => 30],
            ['code' => 'lead', 'name' => "Qo'rg'oshin", 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'sort_order' => 40],
            ['code' => 'copper', 'name' => 'Mis', 'category' => 'metal', 'unit' => 'kg', 'is_composition' => true, 'sort_order' => 50],
            ['code' => 'scrap_metal', 'name' => 'Boshqa metall chiqindi', 'category' => 'scrap', 'unit' => 'kg', 'is_composition' => false, 'sort_order' => 60],
            ['code' => 'other', 'name' => 'Boshqa materiallar', 'category' => 'other', 'unit' => 'pcs', 'is_composition' => false, 'sort_order' => 70],
        ]));
        $typeId = DB::table('material_types')->pluck('id', 'code');

        // ── Composition lines ───────────────────────────────────────────────
        Schema::create('cable_material_compositions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('composition_id')->constrained('cable_metal_compositions')->cascadeOnDelete();
            $table->foreignId('material_type_id')->constrained('material_types')->restrictOnDelete();
            $table->decimal('quantity_per_m', 14, 6)->nullable();
            $table->string('unit', 8);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['composition_id', 'material_type_id'], 'cmc_composition_material_unique');
        });

        Schema::table('cable_metal_compositions', function (Blueprint $table) {
            $table->date('effective_from')->nullable()->after('note');
        });

        foreach (DB::table('cable_metal_compositions')->get() as $version) {
            DB::table('cable_material_compositions')->insert(array_map(fn ($metal) => [
                'composition_id' => $version->id,
                'material_type_id' => $typeId[$metal],
                'quantity_per_m' => $version->{$metal.'_kg_per_m'},
                'unit' => 'kg',
                'created_at' => $version->created_at,
                'updated_at' => $version->updated_at,
            ], self::METALS));
        }

        Schema::table('cable_metal_compositions', function (Blueprint $table) {
            $table->dropColumn(['aluminium_kg_per_m', 'lead_kg_per_m', 'copper_kg_per_m']);
        });

        // ── Dismantling act quantities ──────────────────────────────────────
        Schema::create('dismantling_act_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dismantling_order_id')->constrained('dismantling_orders')->cascadeOnDelete();
            $table->foreignId('material_type_id')->constrained('material_types')->restrictOnDelete();
            $table->decimal('quantity', 16, 3);
            $table->string('unit', 8);
            $table->timestamps();

            $table->unique(['dismantling_order_id', 'material_type_id'], 'dam_order_material_unique');
        });

        foreach (DB::table('dismantling_orders')->whereNotNull('act_masses_recorded_at')->get() as $order) {
            foreach (self::METALS as $metal) {
                if ($order->{'act_'.$metal.'_kg'} !== null) {
                    DB::table('dismantling_act_materials')->insert([
                        'dismantling_order_id' => $order->id, 'material_type_id' => $typeId[$metal],
                        'quantity' => $order->{'act_'.$metal.'_kg'}, 'unit' => 'kg', 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }

        Schema::table('dismantling_orders', function (Blueprint $table) {
            $table->dropColumn(['act_aluminium_kg', 'act_lead_kg', 'act_copper_kg']);
        });

        // ── Warehouse items reference the dictionary ────────────────────────
        Schema::table('material_items', function (Blueprint $table) {
            $table->foreignId('material_type_id')->nullable()->after('cable_segment_id')->constrained('material_types')->restrictOnDelete();
        });
        foreach ($typeId as $code => $id) {
            DB::table('material_items')->where('material_type', $code)->update(['material_type_id' => $id]);
        }
        DB::table('material_items')->whereNull('material_type_id')->update(['material_type_id' => $typeId['other']]);
        Schema::table('material_items', function (Blueprint $table) {
            $table->foreignId('material_type_id')->nullable(false)->change();
            $table->dropColumn('material_type');
        });

        // ── Calculation history per material ────────────────────────────────
        Schema::table('metal_mass_calculations', function (Blueprint $table) {
            $table->json('materials')->nullable()->after('length_m');
        });
        foreach (DB::table('metal_mass_calculations')->get() as $calc) {
            $materials = [];
            foreach (self::METALS as $metal) {
                $materials[$metal] = ['material_type_id' => $typeId[$metal], 'unit' => 'kg', 'theoretical' => $calc->{$metal.'_kg'}];
            }
            DB::table('metal_mass_calculations')->where('id', $calc->id)->update(['materials' => json_encode($materials)]);
        }
        Schema::table('metal_mass_calculations', function (Blueprint $table) {
            $table->dropColumn(['aluminium_kg', 'lead_kg', 'copper_kg']);
        });
    }

    public function down(): void
    {
        Schema::table('metal_mass_calculations', function (Blueprint $table) {
            $table->decimal('aluminium_kg', 16, 3)->nullable();
            $table->decimal('lead_kg', 16, 3)->nullable();
            $table->decimal('copper_kg', 16, 3)->nullable();
            $table->dropColumn('materials');
        });
        Schema::table('material_items', function (Blueprint $table) {
            $table->string('material_type', 32)->default('other');
            $table->dropConstrainedForeignId('material_type_id');
        });
        Schema::table('dismantling_orders', function (Blueprint $table) {
            $table->decimal('act_aluminium_kg', 16, 3)->nullable();
            $table->decimal('act_lead_kg', 16, 3)->nullable();
            $table->decimal('act_copper_kg', 16, 3)->nullable();
        });
        Schema::dropIfExists('dismantling_act_materials');
        Schema::table('cable_metal_compositions', function (Blueprint $table) {
            $table->decimal('aluminium_kg_per_m', 12, 6)->nullable();
            $table->decimal('lead_kg_per_m', 12, 6)->nullable();
            $table->decimal('copper_kg_per_m', 12, 6)->nullable();
            $table->dropColumn('effective_from');
        });
        Schema::dropIfExists('cable_material_compositions');
        Schema::dropIfExists('material_types');
    }
};
