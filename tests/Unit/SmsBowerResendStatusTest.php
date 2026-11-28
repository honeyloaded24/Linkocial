<?php

namespace Tests\Unit;

use App\Services\SmsBowerService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionProperty;
use Tests\TestCase;

class SmsBowerResendStatusTest extends TestCase
{
    protected function service(): SmsBowerService
    {
        $service = (new \ReflectionClass(SmsBowerService::class))->newInstanceWithoutConstructor();
        $property = new ReflectionProperty(SmsBowerService::class, 'apiKey');
        $property->setValue($service, 'test-api-key');

        return $service;
    }

    public function test_status_wait_retry_is_waiting_not_a_new_sms_code(): void
    {
        Http::fake([
            'smsbower.page/stubs/handler_api.php*' => Http::response('STATUS_WAIT_RETRY:285575', 200),
        ]);

        $result = $this->service()->checkOrder('activation-123');

        $this->assertSame(1, $result['status']);
        $this->assertSame('', $result['sms']);
        $this->assertSame('', $result['code']);
        $this->assertTrue($result['waiting_for_retry']);
    }

    public function test_status_ok_is_still_recognized_as_a_received_sms(): void
    {
        Http::fake([
            'smsbower.page/stubs/handler_api.php*' => Http::response('STATUS_OK:946281', 200),
        ]);

        $result = $this->service()->checkOrder('activation-123');

        $this->assertSame(3, $result['status']);
        $this->assertSame('946281', $result['sms']);
    }

    public function test_resend_sends_smsbower_documented_status_three_and_activation_id(): void
    {
        Http::fake([
            'smsbower.page/stubs/handler_api.php*' => Http::response('ACCESS_RETRY_GET', 200),
        ]);

        $result = $this->service()->resendOrder('activation-123');

        $this->assertSame(1, $result['success']);
        $this->assertSame('Waiting for the next SMS code.', $result['message']);

        Http::assertSent(function (Request $request) {
            return str_contains($request->url(), 'smsbower.page/stubs/handler_api.php')
                && ($request['api_key'] ?? null) === 'test-api-key'
                && ($request['action'] ?? null) === 'setStatus'
                && (string) ($request['id'] ?? '') === 'activation-123'
                && (string) ($request['status'] ?? '') === '3';
        });
    }
}
