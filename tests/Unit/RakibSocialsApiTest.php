<?php

namespace Tests\Unit;

use App\Models\Setting;
use App\Services\RakibSocialsApi;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RakibSocialsApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Setting::clearCache();
        config([
            'services.rakibsocials.url' => 'https://rakibsocials.com/api/v1',
            'services.rakibsocials.key' => 'test-rakib-api-key',
        ]);
    }

    public function test_successful_purchase_accepts_credentials_and_optional_metadata(): void
    {
        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'keys' => ['  credential-one  ', 'credential-two'],
            ], 201),
        ]);

        $result = app(RakibSocialsApi::class)->buy(123, 2);

        $this->assertTrue($result['success']);
        $this->assertSame([
            ['content' => 'credential-one', 'details' => 'credential-one'],
            ['content' => 'credential-two', 'details' => 'credential-two'],
        ], $result['data']['items']);
        $this->assertNull($result['provider_order_id']);
        $this->assertNull($result['charge']);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://rakibsocials.com/api/v1/buy'
                && $request->method() === 'POST'
                && $request['product'] === 123
                && $request['quantity'] === 2
                && $request->hasHeader('Authorization', 'Bearer test-rakib-api-key');
        });
    }

    public function test_successful_purchase_preserves_provider_order_metadata(): void
    {
        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'order_id' => 77213,
                'product' => 'Facebook 2025',
                'quantity' => 1,
                'charge' => '7000.00',
                'keys' => ['credential-one'],
            ], 201),
        ]);

        $result = app(RakibSocialsApi::class)->buy(456, 1);

        $this->assertTrue($result['success']);
        $this->assertSame('77213', $result['provider_order_id']);
        $this->assertSame(7000.0, $result['charge']);
        $this->assertSame('Facebook 2025', $result['provider_product']);
    }

    public function test_incomplete_or_mismatched_credentials_are_ambiguous_not_successful(): void
    {
        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'order_id' => 77214,
                'quantity' => 2,
                'keys' => ['only-one-credential'],
            ], 201),
        ]);

        $result = app(RakibSocialsApi::class)->buy(123, 2);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['ambiguous']);
        $this->assertSame('INCOMPLETE_DELIVERY', $result['code']);
        $this->assertSame('77214', (string) $result['provider_order_id']);
        $this->assertStringContainsString('not been refunded', $result['customer_message']);
    }

    public function test_http_408_and_server_errors_are_ambiguous(): void
    {
        Http::fakeSequence()
            ->push(['error' => 'timeout', 'detail' => 'Request timed out'], 408)
            ->push(['error' => 'server_error', 'detail' => 'Temporary failure'], 500);

        $api = app(RakibSocialsApi::class);

        foreach ([408, 500] as $expectedStatus) {
            $result = $api->buy(123, 1);

            $this->assertFalse($result['success']);
            $this->assertTrue($result['ambiguous']);
            $this->assertSame($expectedStatus, $result['status']);
            $this->assertStringContainsString('not been refunded', $result['customer_message']);
        }
    }

    public function test_documented_client_error_is_a_definitive_failure(): void
    {
        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'error' => 'insufficient_balance',
                'detail' => 'Provider balance is insufficient.',
            ], 402),
        ]);

        $result = app(RakibSocialsApi::class)->buy(123, 1);

        $this->assertFalse($result['success']);
        $this->assertFalse($result['ambiguous']);
        $this->assertSame(402, $result['status']);
        $this->assertStringContainsString('refunded', $result['customer_message']);
    }

    public function test_connection_exception_is_ambiguous(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $result = app(RakibSocialsApi::class)->buy(123, 1);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['ambiguous']);
        $this->assertSame('CONNECTION_ERROR', $result['code']);
        $this->assertStringContainsString('not been refunded', $result['customer_message']);
    }
    public function test_successful_purchase_extracts_details_from_account_objects_and_ignores_links(): void
    {
        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'order_id' => 164248,
                'quantity' => 1,
                'keys' => [[
                    'details' => "username@example.com\\tpassword123\\t19715777746",
                    'link' => '19715777746',
                ]],
            ], 201),
        ]);

        $result = app(RakibSocialsApi::class)->buy(123, 1);

        $this->assertTrue($result['success']);
        $this->assertSame([[
            'content' => "username@example.com\\tpassword123\\t19715777746",
            'details' => "username@example.com\\tpassword123\\t19715777746",
        ]], $result['data']['items']);
        $this->assertStringNotContainsString('19715777746', $result['data']['items'][0]['content']);
    }

    public function test_empty_account_details_are_ambiguous_even_when_link_is_present(): void
    {
        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'order_id' => 164249,
                'quantity' => 1,
                'keys' => [[
                    'details' => '',
                    'link' => 'https://provider.example/account',
                ]],
            ], 201),
        ]);

        $result = app(RakibSocialsApi::class)->buy(123, 1);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['ambiguous']);
        $this->assertSame('INCOMPLETE_DELIVERY', $result['code']);
    }

}
