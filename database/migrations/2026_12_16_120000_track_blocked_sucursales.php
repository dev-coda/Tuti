<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remember when Dynamics reports every sucursal as Locked, and mark individual
     * zone rows that must stay (an order still points at them) but can no longer be chosen.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('all_sucursales_blocked')->default(false)->after('is_locked');
        });

        Schema::table('zones', function (Blueprint $table) {
            $table->boolean('is_blocked')->default(false)->after('is_placeholder');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('all_sucursales_blocked');
        });

        Schema::table('zones', function (Blueprint $table) {
            $table->dropColumn('is_blocked');
        });
    }
};
