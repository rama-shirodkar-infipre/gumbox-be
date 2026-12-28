<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_register_login_and_revoke_token(): void
    {
        $this->seed();
        $details = ['display_name' => 'Example Customer', 'email' => 'Customer@Example.com', 'mobile' => '+919876543210', 'password' => 'a secure password', 'city_id' => 1, 'terms_version' => 'v1'];
        $this->postJson('/api/v1/auth/register/customer', $details)->assertCreated();
        $this->assertDatabaseHas('customer_profiles', ['default_city_id' => 1]);
        $this->assertDatabaseHas('audit_events', ['action_code' => 'CUSTOMER_REGISTERED']);
        $this->postJson('/api/v1/auth/register/customer', $details)->assertUnprocessable();
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'customer@example.com', 'password' => 'a secure password', 'device_name' => 'test'])->assertOk();
        $token = $response->json('data.token');
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.roles.0', 'CUSTOMER');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_inactive_accounts_cannot_use_existing_tokens(): void
    {
        $this->seed();
        $this->postJson('/api/v1/auth/register/customer', ['display_name' => 'Test Customer', 'email' => 'person@example.com', 'mobile' => '+919876543210', 'password' => 'a secure password', 'city_id' => 1, 'terms_version' => 'v1'])->assertCreated();
        $token = $this->postJson('/api/v1/auth/login', ['email' => 'person@example.com', 'password' => 'a secure password', 'device_name' => 'test'])->json('data.token');
        DB::table('users')->where('email', 'person@example.com')->update(['status' => 'INACTIVE']);
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_address_is_scoped_to_its_customer(): void
    {
        $this->seed();
        foreach (['one@example.com', 'two@example.com'] as $email) {
            $this->postJson('/api/v1/auth/register/customer', ['display_name' => 'Test Customer', 'email' => $email, 'mobile' => '+919876543210', 'password' => 'a secure password', 'city_id' => 1, 'terms_version' => 'v1'])->assertCreated();
        }
        $first = $this->postJson('/api/v1/auth/login', ['email' => 'one@example.com', 'password' => 'a secure password', 'device_name' => 'test'])->json('data.token');
        $second = $this->postJson('/api/v1/auth/login', ['email' => 'two@example.com', 'password' => 'a secure password', 'device_name' => 'test'])->json('data.token');
        $address = $this->withToken($first)->postJson('/api/v1/me/addresses', ['label' => 'Home', 'area_id' => 1, 'address_line' => '123 Main Road', 'property_type' => 'HOME', 'contact_mobile' => '+919876543210'])->assertCreated()->json('data.id');
        app('auth')->forgetGuards();
        $this->withToken($second)->getJson('/api/v1/me/addresses')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($second)->patchJson('/api/v1/me/addresses/'.$address, ['label' => 'Other'])->assertNotFound();
    }
}
