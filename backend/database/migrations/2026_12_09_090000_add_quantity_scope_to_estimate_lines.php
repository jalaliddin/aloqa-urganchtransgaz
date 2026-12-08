<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A quantity entered by hand (12 trips, 900 litres) is entered for a volume of work. When the volume changes — a
 * variant with another scope, a new version after registry changes — the quantity has to be looked at again: it is
 * never scaled silently. quantity_scope_m keeps the remaining cable-metres the quantity was entered (or confirmed) for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dismantling_estimate_lines', function (Blueprint $table) {
            $table->decimal('quantity_scope_m', 14, 2)->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('dismantling_estimate_lines', function (Blueprint $table) {
            $table->dropColumn('quantity_scope_m');
        });
    }
};
