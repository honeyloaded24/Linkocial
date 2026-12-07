<?php

namespace Tests\\Feature;

use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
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
        $user = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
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
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => null]);
        $user->api_key = 'unverified-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer unverified-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'EMAIL_NOT_VERIFIED');
    }

    public function test_v2_rejects_inactive_accounts(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
            'email_verified_at' => now(),
        ]);
        $user->api_key = 'inactive-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer inactive-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');
    }
}
