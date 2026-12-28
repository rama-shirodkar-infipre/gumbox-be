<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PendingApiTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $role, array $cities, string $email): User
    {
        $user = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Test Staff',
            'email' => $email, 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_code' => $role]);
        foreach ($cities as $city) {
            DB::table('staff_city_scopes')->insert(['user_id' => $user->id, 'city_id' => $city]);
        }
        return $user;
    }

    public function test_reset_token_changes_password_and_revokes_sessions(): void
    {
        $this->seed();
        Mail::fake();
        $this->postJson('/api/v1/auth/register/customer', ['display_name' => 'A Customer',
            'email' => 'customer@example.test', 'mobile' => '+919999999991',
            'password' => 'original-password', 'city_id' => 1, 'terms_version' => 'v1'])->assertCreated();
        $user = User::where('email', 'customer@example.test')->firstOrFail();
        $user->createToken('old-session');
        $this->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])->assertOk();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'absent@example.test'])->assertOk();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        $token = Password::broker()->createToken($user);
        $this->postJson('/api/v1/auth/password/reset', ['email' => $user->email,
            'reset_token' => 'bad-token', 'new_password' => 'replacement-password'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/password/reset', ['email' => $user->email,
            'reset_token' => $token, 'new_password' => 'replacement-password'])->assertOk();
        $this->assertTrue(Hash::check('replacement-password', $user->fresh()->password_hash));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $user->refresh()->update(['status' => 'INACTIVE']);
        $blockedToken = Password::broker()->createToken($user);
        $this->postJson('/api/v1/auth/password/reset', ['email' => $user->email,
            'reset_token' => $blockedToken, 'new_password' => 'another-password'])->assertUnprocessable();
        $this->assertSame('INACTIVE', $user->fresh()->status);
    }

    public function test_admin_can_invite_and_update_only_scoped_accounts(): void
    {
        $this->seed();
        Mail::fake();
        $admin = $this->staff('SUPER_ADMIN', [1, 2], 'admin@example.test');
        Sanctum::actingAs($admin);
        $customerId = $this->postJson('/api/v1/admin/customers', [
            'display_name' => 'Invited Customer', 'email' => 'invite@example.test', 'city_id' => 1,
        ])->assertCreated()->json('data.id');
        $this->assertDatabaseHas('users', ['public_id' => $customerId, 'status' => 'INACTIVE']);
        $this->patchJson('/api/v1/admin/customers/'.$customerId, [
            'display_name' => 'Updated Customer', 'status' => 'ACTIVE', 'reason' => 'Account approved',
        ])->assertOk();
        $staffId = $this->postJson('/api/v1/admin/staff/invitations', [
            'display_name' => 'Finance Staff', 'email' => 'finance@example.test',
            'role_codes' => ['FINANCE_MAKER'], 'city_ids' => [1],
        ])->assertCreated()->json('data.id');
        $staff = User::where('public_id', $staffId)->firstOrFail();
        $inviteToken = Password::broker()->createToken($staff);
        $this->postJson('/api/v1/auth/password/reset', ['email' => $staff->email,
            'reset_token' => $inviteToken, 'new_password' => 'invited-password'])->assertOk();
        $this->assertSame('ACTIVE', $staff->fresh()->status);
        $this->assertFalse($staff->fresh()->password_setup_pending);
        $staff->createToken('revoked-on-scope-change');
        $this->patchJson('/api/v1/admin/staff/'.$staffId.'/scopes', [
            'role_codes' => ['FINANCE_APPROVER'], 'city_ids' => [2], 'reason' => 'Role rotation',
        ])->assertOk()->assertJsonPath('data.city_ids.0', 2);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $staff->id, 'role_code' => 'FINANCE_MAKER']);
        $this->assertDatabaseHas('user_roles', ['user_id' => $staff->id, 'role_code' => 'FINANCE_APPROVER']);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $staff->id]);
        $this->getJson('/api/v1/admin/audit-events?city_id=1')->assertOk()
            ->assertJsonPath('data.0.action_code', 'STAFF_SCOPES_CHANGED');
        $this->patchJson('/api/v1/admin/staff/'.$admin->public_id.'/scopes', [
            'role_codes' => ['SUPPORT'], 'city_ids' => [1], 'reason' => 'Self change',
        ])->assertForbidden();
        $limited = $this->staff('SUPPORT', [2], 'support@example.test');
        Sanctum::actingAs($limited);
        $this->patchJson('/api/v1/admin/customers/'.$customerId, ['display_name' => 'Wrong City'])->assertForbidden();
        $this->postJson('/api/v1/admin/staff/invitations', [
            'display_name' => 'Other Staff', 'email' => 'other@example.test',
            'role_codes' => ['SUPPORT'], 'city_ids' => [2],
        ])->assertForbidden();
    }

    public function test_service_detail_and_notification_patch_contract(): void
    {
        $this->seed();
        $this->getJson('/api/v1/services/1?city_id=1')->assertOk()
            ->assertJsonPath('data.id', 1)->assertJsonPath('data.category_id', 1);
        $this->getJson('/api/v1/services/999')->assertNotFound();
        Schema::create('notifications', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->timestamp('read_at')->nullable();
        });
        $customer = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Customer',
            'email' => 'notify@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        $other = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Other',
            'email' => 'other@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        $id = DB::table('notifications')->insertGetId(['user_id' => $customer->id]);
        Sanctum::actingAs($other);
        $this->patchJson('/api/v1/me/notifications/'.$id)->assertNotFound();
        Sanctum::actingAs($customer);
        $this->patchJson('/api/v1/me/notifications/'.$id)->assertOk()->assertJsonPath('data.read', true);
    }
}
