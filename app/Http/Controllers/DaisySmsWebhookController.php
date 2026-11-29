<?php

namespace App\Http\Controllers;

use App\Services\DaisySmsWebhookProcessor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class DaisySmsWebhookController extends Controller
{
    protected function webhookToken(): string
    {
        return hash_hmac('sha256', 'linkocial-daisysms-webhook', (string) config('app.key'));
    }

    public function showWebhookUrl()
    {
        return response()->json([
            'webhook_url' => url('/api/webhooks/daisysms/' . $this->webhookToken()),
            'provider' => 'DaisySMS',
        ]);
    }

    public function handle(Request $request, string $token, DaisySmsWebhookProcessor $processor)
    {
        if (!hash_equals($this->webhookToken(), $token)) {
            Log::warning('DaisySMS webhook rejected: invalid endpoint token.', [
                'ip' => $request->ip(),
            ]);
            return response()->json(['error' => 'Unauthorized webhook.'], 404);
        }
        try {
            $data = $request->validate([
                'activationId' => ['required', 'integer', 'min:1'],
                'messageId' => ['required', 'integer', 'min:1'],
                'service' => ['nullable', 'string', 'max:64'],
                'text' => ['nullable', 'string', 'max:10000'],
                'code' => ['nullable', 'string', 'max:64'],
                'country' => ['nullable', 'integer', 'min:0'],
                'receivedAt' => ['required', 'date_format:Y-m-d H:i:s'],
            ]);
        } catch (ValidationException $exception) {
            Log::warning('DaisySMS webhook rejected: invalid payload.', [
                'validation_errors' => array_keys($exception->errors()),
                'ip' => $request->ip(),
            ]);
            return response()->json(['error' => 'Invalid DaisySMS webhook payload.'], 422);
        }

        $receivedAt = Carbon::createFromFormat('Y-m-d H:i:s', $data['receivedAt'], 'UTC');

        $inserted = DB::table('daisy_sms_webhook_events')->insertOrIgnore([
            'activation_id' => (string) $data['activationId'],
            'message_id' => (string) $data['messageId'],
            'service' => $data['service'] ?? null,
            'sms_text' => $data['text'] ?? null,
            'sms_code' => isset($data['code']) ? trim($data['code']) : null,
            'country' => $data['country'] ?? null,
            'received_at' => $receivedAt->format('Y-m-d H:i:s'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Log::info('DaisySMS webhook received.', [
            'activation_id' => (string) $data['activationId'],
            'message_id' => (string) $data['messageId'],
            'inserted' => (bool) $inserted,
            'received_at' => $receivedAt->format('Y-m-d H:i:s'),
        ]);

        if ($inserted) {
            $event = DB::table('daisy_sms_webhook_events')
                ->where('activation_id', (string) $data['activationId'])
                ->where('message_id', (string) $data['messageId'])
                ->first();

            if ($event) {
                $processor->processEvent((int) $event->id);
            }
        }

        // Return 2xx even for duplicate deliveries. DaisySMS retries non-2xx
        // responses up to eight times, and the unique event key is idempotent.
        return response()->json(['success' => true], 200);
    }
}
