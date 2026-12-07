<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_tool_orders') && !Schema::hasColumn('ai_tool_orders', 'api_request_hash')) {
            Schema::table('ai_tool_orders', function (Blueprint $table) {
                $table->string('api_request_hash', 64)->nullable()->after('idempotency_key');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_tool_orders') && Schema::hasColumn('ai_tool_orders', 'api_request_hash')) {
            Schema::table('ai_tool_orders', function (Blueprint $table) {
                $table->dropColumn('api_request_hash');
            });
        }
    }
};
