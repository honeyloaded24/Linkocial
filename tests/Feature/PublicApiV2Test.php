<?php

namespace Tests\\Feature;

use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Route;
use Tests\\TestCase;

class PublicApiV2Test extends TestCase
{
    use RefreshDatabase;

    public function test_v2_requires_a_bearer_api_key(): void
    {
        $this->getJson('/api/v2/account')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'API_KEY_REQUIRED');
    }

    public function test_v2_rejects_an_invalid_api_key(): void
    {
        $this->withHeader('Authorization', 'Bearer invalid-key')
            ->getJson('/api/v2/account')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INVALID_API_KEY');
    }

    public function test_v2_returns_the_authenticated_account_without_exposing_the_api_key(): void
    {
        $user = User::factory()->create();
        $user->is_active = true;
        $user->email_verified_at = now();
        $user->api_key = 'test-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer test-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonMissingPath('data.api_key');
    }

    public function test_v2_rejects_unverified_accounts(): void
    {
        $user = User::factory()->create();
        $user->is_active = true;
        $user->email_verified_at = null;
        $user->api_key = 'unverified-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer unverified-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'EMAIL_NOT_VERIFIED');
    }

    public function test_v2_rejects_inactive_accounts(): void
    {
        $user = User::factory()->create();
        $user->is_active = false;
        $user->email_verified_at = now();
        $user->api_key = 'inactive-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer inactive-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');
    }

    public function test_legacy_reseller_routes_are_retired_but_public_stats_remains(): void
    {
        $this->postJson('/api/v1', ['action' => 'services'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'API_VERSION_RETIRED');

        $this->postJson('/api', ['action' => 'services'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'API_VERSION_RETIRED');

        $this->postJson('/v1', ['action' => 'services'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'API_VERSION_RETIRED');

        $this->assertTrue(Route::has('api.public-stats'));
        $this->assertFalse(Route::has('api.v1'));
        $this->assertFalse(Route::has('api.root'));
    }
}
