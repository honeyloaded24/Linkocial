<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vtu_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('vtu_orders', 'provider_cost')) {
                $table->decimal('provider_cost', 12, 2)->nullable()->after('cost');
            }
            if (!Schema::hasColumn('vtu_orders', 'provider_transaction_id')) {
                $table->string('provider_transaction_id', 100)->nullable()->unique()->after('api_reference');
            }
            if (!Schema::hasColumn('vtu_orders', 'provider_cost_recorded_at')) {
                $table->timestamp('provider_cost_recorded_at')->nullable()->after('provider_transaction_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vtu_orders', function (Blueprint $table) {
            if (Schema::hasColumn('vtu_orders', 'provider_cost_recorded_at')) {
                $table->dropColumn('provider_cost_recorded_at');
            }
            if (Schema::hasColumn('vtu_orders', 'provider_transaction_id')) {
                $table->dropUnique(['provider_transaction_id']);
                $table->dropColumn('provider_transaction_id');
            }
            if (Schema::hasColumn('vtu_orders', 'provider_cost')) {
                $table->dropColumn('provider_cost');
            }
        });
    }
};
