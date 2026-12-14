<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('settings')->where('key', 'fv_min_amount')->exists();

        if (! $exists) {
            DB::table('settings')->insert([
                'name' => 'Mínimo de compra pedidos FV',
                'key' => 'fv_min_amount',
                'value' => '100000',
                'show' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'fv_min_amount')->delete();
    }
};
