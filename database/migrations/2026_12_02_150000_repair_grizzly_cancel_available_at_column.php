<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Repair deployments where the original Grizzly timestamp migration
        // was recorded as complete but the column is absent from the live table.
        if (Schema::hasTable('virtual_number_orders')
            && !Schema::hasColumn('virtual_number_orders', 'cancel_available_at')) {
            Schema::table('virtual_number_orders', function (Blueprint $table) {
                $table->timestamp('cancel_available_at')->nullable()->after('expires_at');
            });
        }
    }

    public function down(): void
    {
        // Intentionally retain the column: it is also owned by the original
        // add_cancel_available_at migration and contains provider eligibility data.
    }
};
