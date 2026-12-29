<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AccountSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    private const STAFF_ROLES = ['SUPPORT', 'VERIFIER', 'OPERATIONS', 'FINANCE_MAKER', 'FINANCE_APPROVER', 'SUPER_ADMIN'];

    private function requireRole(Request $request, array $allowed): void
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)->whereIn('role_code', $allowed)->exists(), 403);
    }

    private function scopedCities(Request $request)
    {
        return DB::table('staff_city_scopes')->where('user_id', $request->user()->id)->select('city_id');
    }

    public function overview(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'VERIFIER', 'OPERATIONS', 'FINANCE_MAKER', 'FINANCE_APPROVER', 'SUPER_ADMIN']);
        $data = $request->validate(['city_id' => ['nullable', 'integer', 'min:1']]);
        $cityIds = $this->scopedCities($request)->pluck('city_id')->all();
        if (isset($data['city_id'])) {
            abort_unless(in_array($data['city_id'], $cityIds, true), 403);
            $cityIds = [$data['city_id']];
        }
        $bookings = DB::table('bookings')->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
            ->whereIn('service_areas.city_id', $cityIds);
        $vendors = DB::table('vendors')->join('service_areas', 'service_areas.id', '=', 'vendors.primary_area_id')
            ->whereIn('service_areas.city_id', $cityIds);
        $collections = DB::table('payment_receipts')
            ->join('payment_intents', 'payment_intents.id', '=', 'payment_receipts.payment_intent_id')
            ->join('bookings', function ($join): void {
                $join->on('bookings.id', '=', 'payment_intents.booking_id');
            })
            ->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
            ->whereIn('service_areas.city_id', $cityIds)->where('payment_intents.payee_mode', 'PLATFORM')
            ->sum('payment_receipts.captured_minor');
        $recent = (clone $bookings)->join('services', 'services.id', '=', 'bookings.service_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'bookings.vendor_id')
            ->orderByDesc('bookings.id')->limit(10)->get([
                'bookings.public_id as id', 'bookings.booking_code', 'bookings.status',
                'bookings.scheduled_start_at', 'bookings.quote_minor',
                'services.name as service', 'vendors.business_name as vendor',
            ]);
        return response()->json(['data' => [
            'bookings' => (clone $bookings)->count(),
            'visits_to_schedule' => (clone $bookings)->where('bookings.status', 'UNMATCHED')->count(),
            'approved_vendors' => (clone $vendors)->where('vendors.review_status', 'APPROVED')->where('vendors.is_active', true)->count(),
            'platform_booking_collections_minor' => (int) $collections,
            'currency' => 'INR', 'recent_bookings' => $recent,
        ]]);
    }

    public function vendors(Request $request): JsonResponse
    {
        $this->requireRole($request, ['VERIFIER', 'OPERATIONS', 'SUPER_ADMIN']);
        $data = $request->validate([
            'city_id' => ['nullable', 'integer', 'min:1'],
            'review_status' => ['nullable', Rule::in(['DRAFT', 'PENDING', 'CHANGES_REQUESTED', 'APPROVED', 'SUSPENDED'])],
            'cursor' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('vendors')->join('service_areas', 'service_areas.id', '=', 'vendors.primary_area_id')
            ->join('cities', 'cities.id', '=', 'service_areas.city_id')
            ->whereIn('service_areas.city_id', $this->scopedCities($request));
        if (isset($data['city_id'])) { $query->where('service_areas.city_id', $data['city_id']); }
        if (isset($data['review_status'])) { $query->where('vendors.review_status', $data['review_status']); }
        $rows = $query->orderBy('vendors.id')->cursorPaginate($data['limit'] ?? 25, [
            'vendors.id as cursor_id', 'vendors.public_id as id', 'vendors.business_name',
            'vendors.vendor_type', 'vendors.review_status', 'vendors.is_active',
            'vendors.is_online', 'vendors.application_version', 'vendors.created_at',
            'service_areas.name as primary_area', 'cities.name as city',
        ], 'cursor', $data['cursor'] ?? null);
        $items = collect($rows->items())->map(function ($row) { unset($row->cursor_id); return $row; })->all();
        return response()->json(['data' => $items, 'meta' => ['next_cursor' => $rows->nextCursor()?->encode()]]);
    }

    public function staff(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPER_ADMIN']);
        $ids = DB::table('staff_city_scopes')->whereIn('city_id', $this->scopedCities($request))
            ->distinct()->orderBy('user_id')->limit(100)->pluck('user_id');
        $rows = DB::table('users')->whereIn('id', $ids)->orderBy('id')
            ->get(['id', 'public_id', 'display_name', 'email', 'status']);
        $data = $rows->map(function ($row) use ($request) {
            $roles = DB::table('user_roles')->where('user_id', $row->id)->whereIn('role_code', self::STAFF_ROLES)->pluck('role_code');
            $cities = DB::table('staff_city_scopes')->where('user_id', $row->id)
                ->whereIn('city_id', $this->scopedCities($request))->pluck('city_id');
            $id = $row->public_id;
            unset($row->id, $row->public_id);
            return ['id' => $id, ...(array) $row, 'roles' => $roles, 'city_ids' => $cities];
        })->filter(fn ($row) => count($row['roles']) > 0)->values();
        return response()->json(['data' => $data]);
    }

    public function customers(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $input = $request->validate(['city_id' => ['nullable', 'integer', 'min:1'], 'cursor' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $query = DB::table('customer_profiles')->join('users', 'users.id', '=', 'customer_profiles.user_id')->join('cities', 'cities.id', '=', 'customer_profiles.default_city_id')
            ->whereIn('customer_profiles.default_city_id', $this->scopedCities($request));
        if (isset($input['city_id'])) {
            $query->where('customer_profiles.default_city_id', $input['city_id']);
        }
        $rows = $query->orderBy('users.id')->cursorPaginate($input['limit'] ?? 25, ['users.id as cursor_id', 'users.public_id', 'users.display_name', 'users.status', 'cities.name as city'], 'cursor', $input['cursor'] ?? null);
        $items = collect($rows->items())->map(function ($row) {
            unset($row->cursor_id);
            return $row;
        })->all();
        return response()->json(['data' => $items, 'meta' => ['next_cursor' => $rows->nextCursor()?->encode()]]);
    }

    public function customerAddresses(Request $request, string $id): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $customer = DB::table('customer_profiles')->join('users', 'users.id', '=', 'customer_profiles.user_id')
            ->where('users.public_id', $id)->first(['users.id', 'customer_profiles.default_city_id']);
        abort_unless($customer, 404);
        abort_unless($this->scopedCities($request)->where('city_id', $customer->default_city_id)->exists(), 403);
        $rows = DB::table('customer_addresses')->join('service_areas', 'service_areas.id', '=', 'customer_addresses.area_id')
            ->where('customer_addresses.customer_user_id', $customer->id)
            ->where('service_areas.city_id', $customer->default_city_id)
            ->orderBy('customer_addresses.id')
            ->get(['customer_addresses.id', 'customer_addresses.label', 'customer_addresses.address_line',
                'customer_addresses.area_id', 'service_areas.name as area', 'customer_addresses.is_active']);
        return response()->json(['data' => $rows]);
    }

    public function catalog(Request $request): JsonResponse
    {
        $this->requireRole($request, ['OPERATIONS', 'SUPER_ADMIN']);
        $services = DB::table('services')->join('categories', 'categories.id', '=', 'services.category_id')->orderBy('categories.sort_order')->orderBy('services.id')
            ->get(['services.id', 'services.name', 'categories.name as category', 'services.duration_minutes', 'services.is_active']);
        $areas = DB::table('service_areas')->join('cities', 'cities.id', '=', 'service_areas.city_id')->whereIn('service_areas.city_id', $this->scopedCities($request))
            ->orderBy('cities.name')->orderBy('service_areas.name')->get(['service_areas.id', 'service_areas.name', 'service_areas.pin', 'service_areas.is_active', 'cities.name as city']);
        return response()->json(['data' => ['services' => $services, 'areas' => $areas]]);
    }

    public function createCustomer(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'display_name' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['required', 'email', 'max:254', Rule::unique('users', 'email')],
            'mobile' => ['nullable', 'regex:/^\+91[0-9]{10}$/'],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
        ]);
        abort_unless($this->scopedCities($request)->where('city_id', $data['city_id'])->exists(), 403);
        $user = DB::transaction(function () use ($request, $data) {
            $user = User::create([
                'public_id' => (string) Str::ulid(), 'display_name' => trim($data['display_name']),
                'email' => $data['email'], 'mobile_e164' => $data['mobile'] ?? null,
                'password_hash' => Str::random(64), 'status' => 'INACTIVE', 'password_setup_pending' => true,
            ]);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_code' => 'CUSTOMER']);
            DB::table('customer_profiles')->insert(['user_id' => $user->id, 'default_city_id' => $data['city_id']]);
            $this->audit($request, 'user', $user->public_id, 'CUSTOMER_INVITED', $data['city_id']);
            return $user;
        });
        AccountSetup::send($user, 'invitation');
        return response()->json(['data' => ['id' => $user->public_id, 'status' => 'INACTIVE', 'invite_sent' => true]], 201);
    }

    public function updateCustomer(Request $request, string $id): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $data = $request->validate([
            'display_name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'mobile' => ['sometimes', 'nullable', 'regex:/^\+91[0-9]{10}$/'],
            'city_id' => ['sometimes', 'integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'status' => ['sometimes', Rule::in(['ACTIVE', 'INACTIVE', 'LOCKED'])],
            'reason' => ['required_with:status', 'string', 'min:3', 'max:300'],
        ]);
        abort_if(!array_intersect(array_keys($data), ['display_name', 'mobile', 'city_id', 'status']), 422, 'No changes supplied.');
        $customer = DB::table('customer_profiles')->join('users', 'users.id', '=', 'customer_profiles.user_id')
            ->where('users.public_id', $id)->first(['users.id', 'users.public_id', 'users.status', 'customer_profiles.default_city_id']);
        abort_unless($customer, 404);
        abort_unless($this->scopedCities($request)->where('city_id', $customer->default_city_id)->exists(), 403);
        if (isset($data['city_id'])) {
            abort_unless($this->scopedCities($request)->where('city_id', $data['city_id'])->exists(), 403);
        }
        DB::transaction(function () use ($request, $customer, $data): void {
            $changes = [];
            if (isset($data['display_name'])) { $changes['display_name'] = trim($data['display_name']); }
            if (array_key_exists('mobile', $data)) { $changes['mobile_e164'] = $data['mobile']; }
            if (isset($data['status'])) { $changes['status'] = $data['status']; }
            if ($changes) { DB::table('users')->where('id', $customer->id)->update($changes); }
            if (isset($data['city_id'])) {
                DB::table('customer_profiles')->where('user_id', $customer->id)->update(['default_city_id' => $data['city_id']]);
            }
            if (isset($data['status']) && $data['status'] !== $customer->status) {
                User::findOrFail($customer->id)->tokens()->delete();
            }
            $this->audit($request, 'user', $customer->public_id, 'CUSTOMER_UPDATED', $data['city_id'] ?? $customer->default_city_id,
                ['fields' => array_values(array_intersect(array_keys($data), ['display_name', 'mobile', 'city_id', 'status'])), 'reason' => $data['reason'] ?? null]);
        });
        return response()->json(['data' => ['id' => $id, 'updated' => true]]);
    }

    public function auditEvents(Request $request): JsonResponse
    {
        $this->requireRole($request, self::STAFF_ROLES);
        $data = $request->validate([
            'city_id' => ['nullable', 'integer', 'min:1'], 'actor_id' => ['nullable', 'string', 'max:26'],
            'entity_type' => ['nullable', 'string', 'max:40'], 'record_id' => ['nullable', 'string', 'max:48'],
            'action_code' => ['nullable', 'string', 'max:48'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'cursor' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $query = DB::table('audit_events')->leftJoin('users as actors', 'actors.id', '=', 'audit_events.actor_user_id')
            ->whereIn('audit_events.city_id', $this->scopedCities($request));
        foreach (['city_id', 'entity_type', 'action_code'] as $field) {
            if (isset($data[$field])) { $query->where('audit_events.'.$field, $data[$field]); }
        }
        if (isset($data['actor_id'])) { $query->where('actors.public_id', $data['actor_id']); }
        if (isset($data['record_id'])) { $query->where('audit_events.entity_id', $data['record_id']); }
        if (isset($data['from'])) { $query->whereDate('audit_events.created_at', '>=', $data['from']); }
        if (isset($data['to'])) { $query->whereDate('audit_events.created_at', '<=', $data['to']); }
        $rows = $query->orderByDesc('audit_events.id')->cursorPaginate($data['limit'] ?? 25,
            ['audit_events.id', 'actors.public_id as actor_id', 'audit_events.city_id', 'audit_events.entity_type',
                'audit_events.entity_id', 'audit_events.action_code', 'audit_events.request_id',
                'audit_events.redacted_change_json', 'audit_events.created_at'], 'cursor', $data['cursor'] ?? null);
        return response()->json(['data' => $rows->items(), 'meta' => ['next_cursor' => $rows->nextCursor()?->encode()]]);
    }

    public function inviteStaff(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPER_ADMIN']);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'display_name' => ['required', 'string', 'min:2', 'max:80'],
            'email' => ['required', 'email', 'max:254', Rule::unique('users', 'email')],
            'role_codes' => ['required', 'array', 'min:1'],
            'role_codes.*' => ['required', 'string', 'distinct', Rule::in(self::STAFF_ROLES)],
            'city_ids' => ['required', 'array', 'min:1'],
            'city_ids.*' => ['required', 'integer', 'distinct', Rule::exists('cities', 'id')->where('is_active', true)],
        ]);
        $allowed = $this->scopedCities($request)->pluck('city_id')->all();
        abort_unless(!array_diff($data['city_ids'], $allowed), 403);
        $user = DB::transaction(function () use ($request, $data) {
            $user = User::create([
                'public_id' => (string) Str::ulid(), 'display_name' => trim($data['display_name']),
                'email' => $data['email'], 'password_hash' => Str::random(64), 'status' => 'INACTIVE', 'password_setup_pending' => true,
            ]);
            DB::table('user_roles')->insert(array_map(fn ($role) => ['user_id' => $user->id, 'role_code' => $role], $data['role_codes']));
            DB::table('staff_city_scopes')->insert(array_map(fn ($city) => ['user_id' => $user->id, 'city_id' => $city], $data['city_ids']));
            foreach ($data['city_ids'] as $city) {
                $this->audit($request, 'user', $user->public_id, 'STAFF_INVITED', $city, ['roles' => $data['role_codes']]);
            }
            return $user;
        });
        AccountSetup::send($user, 'staff invitation');
        return response()->json(['data' => ['id' => $user->public_id, 'status' => 'INACTIVE', 'invite_sent' => true]], 201);
    }

    public function updateStaffScopes(Request $request, string $id): JsonResponse
    {
        $this->requireRole($request, ['SUPER_ADMIN']);
        $data = $request->validate([
            'role_codes' => ['required', 'array', 'min:1'],
            'role_codes.*' => ['required', 'string', 'distinct', Rule::in(self::STAFF_ROLES)],
            'city_ids' => ['required', 'array', 'min:1'],
            'city_ids.*' => ['required', 'integer', 'distinct', Rule::exists('cities', 'id')->where('is_active', true)],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ]);
        $user = User::where('public_id', $id)->firstOrFail();
        abort_unless($user->id !== $request->user()->id, 403, 'You cannot change your own access.');
        abort_unless(DB::table('user_roles')->where('user_id', $user->id)->whereIn('role_code', self::STAFF_ROLES)->exists(), 404);
        $allowed = $this->scopedCities($request)->pluck('city_id')->all();
        $current = DB::table('staff_city_scopes')->where('user_id', $user->id)->pluck('city_id')->all();
        abort_unless(!array_diff(array_unique([...$data['city_ids'], ...$current]), $allowed), 403);
        DB::transaction(function () use ($request, $user, $data, $current): void {
            DB::table('user_roles')->where('user_id', $user->id)->delete();
            DB::table('user_roles')->insert(array_map(fn ($role) => ['user_id' => $user->id, 'role_code' => $role], $data['role_codes']));
            DB::table('staff_city_scopes')->where('user_id', $user->id)->delete();
            DB::table('staff_city_scopes')->insert(array_map(fn ($city) => ['user_id' => $user->id, 'city_id' => $city], $data['city_ids']));
            $user->tokens()->delete();
            foreach (array_unique([...$current, ...$data['city_ids']]) as $city) {
                $this->audit($request, 'user', $user->public_id, 'STAFF_SCOPES_CHANGED', $city,
                    ['roles' => $data['role_codes'], 'city_ids' => $data['city_ids'], 'reason' => $data['reason']]);
            }
        });
        return response()->json(['data' => ['id' => $id, 'roles' => $data['role_codes'], 'city_ids' => $data['city_ids']]]);
    }

    public function bookings(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $data = $request->validate([
            'city_id' => ['nullable', 'integer', 'min:1'], 'status' => ['nullable', 'string', 'max:24'],
            'query' => ['nullable', 'string', 'max:100'], 'customer_id' => ['nullable', 'string', 'max:26'],
            'vendor_id' => ['nullable', 'string', 'max:26'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'cursor' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $query = DB::table('bookings')->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
            ->join('users as customers', 'customers.id', '=', 'bookings.customer_user_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'bookings.vendor_id')
            ->whereIn('service_areas.city_id', $this->scopedCities($request));
        if (isset($data['city_id'])) { $query->where('service_areas.city_id', $data['city_id']); }
        if (isset($data['status'])) { $query->where('bookings.status', $data['status']); }
        if (isset($data['customer_id'])) { $query->where('customers.public_id', $data['customer_id']); }
        if (isset($data['vendor_id'])) { $query->where('vendors.public_id', $data['vendor_id']); }
        if (isset($data['query'])) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $data['query']).'%';
            $query->where(fn ($q) => $q->where('bookings.booking_code', 'like', $term)
                ->orWhere('customers.display_name', 'like', $term)->orWhere('vendors.business_name', 'like', $term));
        }
        if (isset($data['from'])) { $query->whereDate('bookings.scheduled_start_at', '>=', $data['from']); }
        if (isset($data['to'])) { $query->whereDate('bookings.scheduled_start_at', '<=', $data['to']); }
        $rows = $query->orderByDesc('bookings.id')->cursorPaginate($data['limit'] ?? 25,
            ['bookings.id as cursor_id', 'bookings.public_id as id', 'bookings.booking_code', 'bookings.status',
                'bookings.scheduled_start_at as slot_start', 'bookings.quote_minor as total_minor',
                'customers.public_id as customer_id', 'customers.display_name as customer_name',
                'vendors.public_id as vendor_id', 'vendors.business_name as vendor_name', 'service_areas.city_id'],
            'cursor', $data['cursor'] ?? null);
        $items = collect($rows->items())->map(function ($row) { unset($row->cursor_id); return $row; })->all();
        return response()->json(['data' => $items, 'meta' => ['next_cursor' => $rows->nextCursor()?->encode()]]);
    }

    public function bookingDetail(Request $request, string $id): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $booking = DB::table('bookings')->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
            ->join('services', 'services.id', '=', 'bookings.service_id')
            ->join('users as customers', 'customers.id', '=', 'bookings.customer_user_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'bookings.vendor_id')
            ->where('bookings.public_id', $id)
            ->whereIn('service_areas.city_id', $this->scopedCities($request))
            ->first(['bookings.id as internal_id', 'bookings.public_id as id', 'bookings.booking_code',
                'bookings.status', 'bookings.version', 'bookings.mode', 'bookings.tier',
                'bookings.scheduled_start_at', 'bookings.quote_minor', 'bookings.collection_mode',
                'bookings.address_snapshot', 'bookings.created_at', 'services.name as service',
                'service_areas.name as area', 'service_areas.city_id',
                'customers.display_name as customer', 'vendors.business_name as vendor']);
        abort_unless($booking, 404);
        $events = DB::table('booking_events')->where('booking_id', $booking->internal_id)
            ->orderBy('id')->get(['event_type', 'from_status', 'to_status', 'note', 'created_at']);
        $payments = DB::table('payment_intents')->where('booking_id', $booking->internal_id)
            ->get(['public_id as id', 'amount_minor', 'payee_mode', 'status']);
        unset($booking->internal_id);
        return response()->json(['data' => ['booking' => $booking, 'events' => $events, 'payments' => $payments]]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $this->requireRole($request, ['OPERATIONS', 'SUPER_ADMIN', 'FINANCE_MAKER', 'FINANCE_APPROVER']);
        $data = $request->validate(['city_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(['OPEN', 'PAID', 'VOID', 'REFUND_REVIEW', 'REFUNDED'])]]);
        $rows = DB::table('subscription_orders')
            ->leftJoin('customer_profiles', 'customer_profiles.user_id', '=', 'subscription_orders.customer_user_id')
            ->leftJoin('users as customers', 'customers.id', '=', 'subscription_orders.customer_user_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'subscription_orders.vendor_id')
            ->leftJoin('service_areas', 'service_areas.id', '=', 'vendors.primary_area_id')
            ->leftJoin('subscription_terms', 'subscription_terms.subscription_order_id', '=', 'subscription_orders.id')
            ->where(function ($q) use ($request): void {
                $q->whereIn('customer_profiles.default_city_id', $this->scopedCities($request))
                    ->orWhereIn('service_areas.city_id', $this->scopedCities($request));
            });
        if (isset($data['city_id'])) {
            $rows->where(function ($q) use ($data): void {
                $q->where('customer_profiles.default_city_id', $data['city_id'])
                    ->orWhere('service_areas.city_id', $data['city_id']);
            });
        }
        if (isset($data['status'])) { $rows->where('subscription_orders.status', $data['status']); }
        return response()->json(['data' => $rows->orderByDesc('subscription_orders.id')->limit(100)
            ->get(['subscription_orders.public_id as id', 'subscription_orders.plan_code',
                'subscription_orders.term_months', 'subscription_orders.amount_minor',
                'subscription_orders.status', 'subscription_orders.created_at',
                'customers.display_name as customer', 'vendors.business_name as vendor',
                'subscription_terms.start_at', 'subscription_terms.end_at',
                'subscription_terms.status as term_status'])]);
    }

    private function audit(Request $request, string $type, string $id, string $action, ?int $city, array $changes = []): void
    {
        DB::table('audit_events')->insert([
            'actor_user_id' => $request->user()->id, 'city_id' => $city, 'entity_type' => $type,
            'entity_id' => $id, 'action_code' => $action,
            'request_id' => $request->attributes->get('request_id') ?: (string) Str::uuid(),
            'redacted_change_json' => json_encode($changes),
        ]);
    }
}
