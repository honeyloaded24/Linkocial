<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daisy_sms_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('activation_id', 128);
            $table->string('message_id', 128);
            $table->string('service', 64)->nullable();
            $table->text('sms_text')->nullable();
            $table->string('sms_code', 64)->nullable();
            $table->unsignedInteger('country')->nullable();
            $table->timestamp('received_at');
            $table->foreignId('virtual_number_order_id')->nullable()
                ->constrained('virtual_number_orders')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->string('processing_result', 32)->nullable();
            $table->timestamps();

            $table->unique(['activation_id', 'message_id'], 'daisy_webhook_activation_message_unique');
            $table->index(['activation_id', 'processed_at'], 'daisy_webhook_pending_activation_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daisy_sms_webhook_events');
    }
};
