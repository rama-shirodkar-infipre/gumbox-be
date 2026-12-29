<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, string $role, ?int $city): User
    {
        $user = User::create(['public_id' => (string) Str::ulid(), 'display_name' => $email, 'email' => $email, 'password_hash' => 'valid password 123', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_code' => $role]);
        if ($city !== null) { DB::table('staff_city_scopes')->insert(['user_id' => $user->id, 'city_id' => $city]); }
        return $user;
    }

    public function test_admin_login_rejects_customer_without_issuing_a_token(): void
    {
        $this->seed();
        $this->user('customer@example.com', 'CUSTOMER', null);
        $this->postJson('/api/v1/auth/admin/login', ['email' => 'customer@example.com', 'password' => 'valid password 123', 'device_name' => 'admin-web'])->assertUnauthorized();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/login', ['email' => 'customer@example.com', 'password' => 'valid password 123', 'device_name' => 'admin-web'])->assertUnauthorized();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_direct_admin_login_allows_configured_local_origin(): void
    {
        $this->seed();
        $this->user('ops@example.com', 'OPERATIONS', 1);
        $this->withHeaders(['Origin' => 'http://localhost'])->postJson('/api/v1/login', ['email' => 'ops@example.com', 'password' => 'valid password 123', 'device_name' => 'admin-web'])
            ->assertOk()->assertHeader('Access-Control-Allow-Origin', 'http://localhost')->assertJsonPath('data.roles.0', 'OPERATIONS');
    }

    public function test_staging_staff_command_creates_the_chosen_city_scope(): void
    {
        $this->seed();
        $this->app['env'] = 'local';
        $this->artisan('gumbox:staging-staff')
            ->expectsQuestion('Staff display name', 'Test Staff')
            ->expectsQuestion('Staff email', 'staff@example.com')
            ->expectsQuestion('Password (12–128 characters)', 'valid password 123')
            ->expectsQuestion('Staff role', 'SUPER_ADMIN')
            ->expectsQuestion('City ID', '1')
            ->assertSuccessful();
        $id = DB::table('users')->where('email', 'staff@example.com')->value('id');
        $this->assertNotNull($id);
        $this->assertDatabaseHas('user_roles', ['user_id' => $id, 'role_code' => 'SUPER_ADMIN']);
        $this->assertDatabaseHas('staff_city_scopes', ['user_id' => $id, 'city_id' => 1]);
    }

    public function test_staff_login_and_customer_list_respect_city_scope_and_role(): void
    {
        $this->seed();
        $staff = $this->user('ops@example.com', 'OPERATIONS', 1);
        foreach ([1, 2] as $city) {
            $user = $this->user('customer'.$city.'@example.com', 'CUSTOMER', null);
            DB::table('customer_profiles')->insert(['user_id' => $user->id, 'default_city_id' => $city]);
        }
        $token = $this->postJson('/api/v1/auth/admin/login', ['email' => 'ops@example.com', 'password' => 'valid password 123', 'device_name' => 'admin-web'])->assertOk()->json('data.token');
        $this->withToken($token)->getJson('/api/v1/admin/customers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.display_name', 'customer1@example.com')->assertJsonMissingPath('data.0.cursor_id');
        $this->withToken($token)->getJson('/api/v1/admin/customers?city_id=2')->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($token)->getJson('/api/v1/admin/catalog')->assertOk()->assertJsonCount(3, 'data.areas');
        DB::table('user_roles')->where('user_id', $staff->id)->delete();
        $this->withToken($token)->getJson('/api/v1/admin/customers')->assertForbidden();
    }

    public function test_admin_portal_read_contracts_respect_roles_and_city_scopes(): void
    {
        $this->seed();
        $super = $this->user('super@example.com', 'SUPER_ADMIN', 1);
        $maker = $this->user('maker@example.com', 'FINANCE_MAKER', 1);
        $approver = $this->user('approver@example.com', 'FINANCE_APPROVER', 1);

        $this->actingAs($super)->getJson('/api/v1/admin/staff')->assertOk()
            ->assertJsonFragment(['email' => 'maker@example.com'])
            ->assertJsonMissing(['email' => 'customer@example.com']);
        $this->actingAs($maker)->getJson('/api/v1/admin/staff')->assertForbidden();
        if (!Schema::hasTable('plan_prices')) { return; }
        $this->actingAs($super);
        $this->getJson('/api/v1/admin/plan-prices')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/v1/admin/payment-policies')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/v1/admin/rate-requests')->assertOk()->assertJsonStructure(['data']);
        $this->getJson('/api/v1/admin/subscriptions')->assertOk()->assertJsonStructure(['data']);

        $this->actingAs($maker)->getJson('/api/v1/admin/payments?city_id=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/refunds?city_id=1')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/payout-batches?city_id=2')->assertForbidden();
        $this->getJson('/api/v1/admin/staff')->assertForbidden();

        $this->actingAs($approver)->getJson('/api/v1/admin/refunds?city_id=1')->assertOk();
        $this->getJson('/api/v1/admin/payout-batches?city_id=1')->assertOk();
        $this->getJson('/api/v1/admin/payment-policies')->assertOk();
    }
}
