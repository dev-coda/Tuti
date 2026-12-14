<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $fv = DB::table('settings')->where('key', 'fv_min_amount')->first();
        $autonomous = DB::table('settings')->where('key', 'autonomous_min_amount')->exists();

        if ($fv && ! $autonomous) {
            DB::table('settings')->where('key', 'fv_min_amount')->update([
                'name' => 'Mínimo de compra pedidos autónomos',
                'key' => 'autonomous_min_amount',
                'updated_at' => now(),
            ]);

            return;
        }

        if (! $autonomous) {
            DB::table('settings')->insert([
                'name' => 'Mínimo de compra pedidos autónomos',
                'key' => 'autonomous_min_amount',
                'value' => $fv->value ?? '100000',
                'show' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($fv) {
            DB::table('settings')->where('key', 'fv_min_amount')->delete();
        }
    }

    public function down(): void
    {
        $autonomous = DB::table('settings')->where('key', 'autonomous_min_amount')->first();
        $fv = DB::table('settings')->where('key', 'fv_min_amount')->exists();

        if ($autonomous && ! $fv) {
            DB::table('settings')->where('key', 'autonomous_min_amount')->update([
                'name' => 'Mínimo de compra pedidos FV',
                'key' => 'fv_min_amount',
                'updated_at' => now(),
            ]);

            return;
        }

        if ($autonomous) {
            DB::table('settings')->where('key', 'autonomous_min_amount')->delete();
        }
    }
};
