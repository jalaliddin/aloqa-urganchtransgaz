<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each MGQB keeps its own material prices (local scrap buyers, its own contracts):
 * organization_id NULL = company-wide price entered centrally; a price of an organization applies to its estimates
 * and takes precedence over the company-wide one. An organization is never deleted while it has prices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_prices', function (Blueprint $table) {
            $table->foreignId('organization_id')->nullable()->after('material_type_id')->constrained('organizations')->restrictOnDelete();
            $table->index(['organization_id', 'material_type_id', 'valid_from'], 'mp_org_material_valid_index');
        });
    }

    public function down(): void
    {
        Schema::table('material_prices', function (Blueprint $table) {
            $table->dropIndex('mp_org_material_valid_index');
            $table->dropConstrainedForeignId('organization_id');
        });
    }
};
