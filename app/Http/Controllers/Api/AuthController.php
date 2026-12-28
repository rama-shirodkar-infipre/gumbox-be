<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AccountSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function registerCustomer(Request $request): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email'))), 'display_name' => trim((string) $request->input('display_name'))]);
        $data = $request->validate([
            'display_name' => ['required','string','min:2','max:80'],
            'email' => ['required','email','max:254', Rule::unique('users', 'email')],
            'mobile' => ['required','regex:/^\+91[0-9]{10}$/'],
            'password' => ['required','string','min:12','max:128'],
            'city_id' => ['required','integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'terms_version' => ['required','string','max:40'],
        ]);
        $user = DB::transaction(function () use ($data) {
            $user = User::create(['public_id' => (string) Str::ulid(), 'display_name' => $data['display_name'], 'email' => $data['email'], 'mobile_e164' => $data['mobile'], 'password_hash' => $data['password'], 'status' => 'ACTIVE']);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_code' => 'CUSTOMER']);
            DB::table('customer_profiles')->insert(['user_id' => $user->id, 'default_city_id' => $data['city_id']]);
            DB::table('audit_events')->insert(['actor_user_id' => $user->id, 'city_id' => $data['city_id'], 'entity_type' => 'user', 'entity_id' => $user->public_id, 'action_code' => 'CUSTOMER_REGISTERED', 'request_id' => (string) Str::uuid(), 'redacted_change_json' => json_encode(['terms_version' => $data['terms_version']])]);
            return $user;
        });
        return response()->json(['data' => ['id' => $user->public_id, 'display_name' => $user->display_name]], 201);
    }

    public function registerVendor(Request $request): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email'))), 'display_name' => trim((string) $request->input('display_name'))]);
        $data = $request->validate([
            'display_name' => ['required','string','min:2','max:80'],
            'email' => ['required','email','max:254', Rule::unique('users', 'email')],
            'mobile' => ['required','regex:/^\+91[0-9]{10}$/'],
            'password' => ['required','string','min:12','max:128'],
            'terms_version' => ['required','string','max:40'],
        ]);
        $user = DB::transaction(function () use ($data) {
            $user = User::create(['public_id' => (string) Str::ulid(), 'display_name' => $data['display_name'], 'email' => $data['email'], 'mobile_e164' => $data['mobile'], 'password_hash' => $data['password'], 'status' => 'ACTIVE']);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_code' => 'VENDOR_OWNER']);
            DB::table('audit_events')->insert(['actor_user_id' => $user->id, 'entity_type' => 'user', 'entity_id' => $user->public_id, 'action_code' => 'VENDOR_REGISTERED', 'request_id' => (string) Str::uuid(), 'redacted_change_json' => json_encode(['terms_version' => $data['terms_version']])]);
            return $user;
        });
        return response()->json(['data' => ['id' => $user->public_id, 'display_name' => $user->display_name]], 201);
    }

    public function login(Request $request): JsonResponse
    {
        return $this->authenticate($request, false);
    }

    public function adminLogin(Request $request): JsonResponse
    {
        return $this->authenticate($request, true);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $user = User::where('email', $data['email'])->first();
        if ($user && ($user->status === 'ACTIVE' || ($user->status === 'INACTIVE' && $user->password_setup_pending))) {
            AccountSetup::send($user);
        }
        return response()->json(['data' => ['message' => 'If an eligible account exists, reset instructions have been sent.']]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'reset_token' => ['required', 'string', 'max:255'],
            'new_password' => ['required', 'string', 'min:12', 'max:128'],
        ]);
        $user = User::where('email', $data['email'])->first();
        if (!$user || ($user->status !== 'ACTIVE' && !($user->status === 'INACTIVE' && $user->password_setup_pending))
            || !Password::broker()->tokenExists($user, $data['reset_token'])) {
            return response()->json(['error' => ['code' => 'INVALID_RESET_TOKEN', 'message' => 'Invalid or expired reset token.']], 422);
        }
        DB::transaction(function () use ($user, $data): void {
            $user->update(['password_hash' => $data['new_password'], 'status' => 'ACTIVE', 'password_setup_pending' => false]);
            $user->tokens()->delete();
            Password::broker()->deleteToken($user);
            DB::table('audit_events')->insert([
                'actor_user_id' => $user->id, 'entity_type' => 'user', 'entity_id' => $user->public_id,
                'action_code' => 'PASSWORD_RESET', 'request_id' => (string) Str::uuid(),
            ]);
        });
        return response()->json(['data' => ['password_changed' => true]]);
    }

    private function authenticate(Request $request, bool $admin): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => ['required','email','max:254'], 'password' => ['required','string','max:128'], 'device_name' => ['required','string','max:100']]);
        $user = User::where('email', $data['email'])->first();
        if (!$user || $user->status !== 'ACTIVE' || !Hash::check($data['password'], $user->password_hash)) {
            return response()->json(['error' => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Invalid credentials.']], 401);
        }
        $roles = DB::table('user_roles')->where('user_id', $user->id)->pluck('role_code');
        if ($admin && $roles->intersect(['SUPPORT', 'VERIFIER', 'OPERATIONS', 'FINANCE_MAKER', 'FINANCE_APPROVER', 'SUPER_ADMIN'])->isEmpty()) {
            return response()->json(['error' => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Invalid credentials.']], 401);
        }
        return response()->json(['data' => ['token' => $user->createToken($data['device_name'])->plainTextToken, 'user' => ['id' => $user->public_id, 'display_name' => $user->display_name], 'roles' => $roles]]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json(['data' => ['id' => $user->public_id, 'display_name' => $user->display_name, 'email' => $user->email, 'mobile' => $user->mobile_e164, 'roles' => DB::table('user_roles')->where('user_id', $user->id)->pluck('role_code')]]);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['sometimes','string','min:2','max:80'],
            'notification_opt_in' => ['sometimes','boolean'],
        ]);
        if (isset($data['display_name'])) {
            $request->user()->update(['display_name' => trim($data['display_name'])]);
        }
        if (array_key_exists('notification_opt_in', $data)) {
            abort_unless(DB::table('customer_profiles')->where('user_id', $request->user()->id)->exists(), 403);
            DB::table('customer_profiles')->where('user_id', $request->user()->id)
                ->update(['notification_opt_in' => $data['notification_opt_in']]);
        }
        return $this->me($request);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required','string'],
            'new_password' => ['required','string','min:12','max:128','different:current_password'],
        ]);
        abort_unless(Hash::check($data['current_password'], $request->user()->password_hash), 422, 'Current password is incorrect.');
        DB::transaction(function () use ($request, $data) {
            $request->user()->update(['password_hash' => $data['new_password']]);
            $tokenId = $request->user()->currentAccessToken()?->id;
            if ($tokenId) { $request->user()->tokens()->where('id', '<>', $tokenId)->delete(); }
        });
        return response()->json(['data' => ['password_changed' => true]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        return response()->json([], 204);
    }
}
