<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('log_orders', 'provider_order_id')) {
                $table->string('provider_order_id')->nullable()->index();
            }
            if (!Schema::hasColumn('log_orders', 'provider_charge')) {
                $table->decimal('provider_charge', 12, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('log_orders', function (Blueprint $table) {
            if (Schema::hasColumn('log_orders', 'provider_charge')) {
                $table->dropColumn('provider_charge');
            }
            if (Schema::hasColumn('log_orders', 'provider_order_id')) {
                $table->dropIndex(['provider_order_id']);
                $table->dropColumn('provider_order_id');
            }
        });
    }
};
