<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    /**
     * Remove Fadded catalogue data and credentials without deleting order history.
     *
     * log_orders.log_product_id is nullableOnDelete, so removing the catalogue
     * rows detaches old orders while retaining their product_name, api_product_key,
     * amounts, delivery payloads, statuses, and timestamps.
     */
    public function up(): void
    {
        if (Schema::hasTable('log_products')
            && Schema::hasColumn('log_products', 'type')
            && Schema::hasColumn('log_products', 'api_product_key')) {
            DB::table('log_products')
                ->where('type', 'api')
                ->where(function ($query) {
                    $query->whereNull('api_product_key')
                        ->orWhere('api_product_key', 'not like', 'rakibsocials:%');
                })
                ->delete();
        }

        if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'key')) {
            DB::table('settings')
                ->whereIn('key', ['fadded_api_key', 'fadded_api_url'])
                ->delete();
        }

        Schema::dropIfExists('fadded_excluded_products');
    }

    /**
     * This removal is intentionally irreversible: deleted catalogue rows and
     * provider credentials cannot be reconstructed from historical orders.
     */
    public function down(): void
    {
        throw new \\LogicException('The Fadded integration removal migration cannot be rolled back safely.');
    }
};
