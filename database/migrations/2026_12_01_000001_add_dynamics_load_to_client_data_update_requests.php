<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_data_update_requests', function (Blueprint $table) {
            $table->timestamp('downloaded_at')->nullable()->after('read_at');
            $table->string('dynamics_status', 20)->nullable()->after('downloaded_at');
            $table->timestamp('dynamics_loaded_at')->nullable()->after('dynamics_status');
            $table->text('dynamics_message')->nullable()->after('dynamics_loaded_at');
            $table->foreignId('dynamics_loaded_by')->nullable()->after('dynamics_message')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_data_update_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dynamics_loaded_by');
            $table->dropColumn([
                'downloaded_at',
                'dynamics_status',
                'dynamics_loaded_at',
                'dynamics_message',
            ]);
        });
    }
};
