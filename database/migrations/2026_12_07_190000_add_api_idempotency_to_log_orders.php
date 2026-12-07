<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_orders', function (Blueprint $table) {
            $table->string('api_idempotency_key', 128)->nullable();
            $table->string('api_request_hash', 64)->nullable();
            $table->unique(['user_id', 'api_idempotency_key'], 'log_user_api_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('log_orders', function (Blueprint $table) {
            $table->dropUnique('log_user_api_idempotency_unique');
            $table->dropColumn(['api_idempotency_key', 'api_request_hash']);
        });
    }
};
