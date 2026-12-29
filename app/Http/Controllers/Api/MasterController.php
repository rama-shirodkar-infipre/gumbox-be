<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MasterController extends Controller
{
    private function operations(Request $request): void
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['OPERATIONS','SUPER_ADMIN'])->exists(), 403);
    }

    private function city(Request $request, int $cityId): void
    {
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)
            ->where('city_id', $cityId)->exists(), 403);
    }

    private function audit(Request $request, ?int $cityId, string $entity, int $id, string $action, array $change): void
    {
        DB::table('audit_events')->insert([
            'actor_user_id' => $request->user()->id, 'city_id' => $cityId,
            'entity_type' => $entity, 'entity_id' => (string) $id, 'action_code' => $action,
            'request_id' => (string) Str::uuid(), 'redacted_change_json' => json_encode($change),
        ]);
    }

    public function categories(Request $request): JsonResponse
    {
        $this->operations($request);
        return response()->json(['data' => DB::table('categories')->orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function createCategory(Request $request): JsonResponse
    {
        $this->operations($request);
        $data = $request->validate([
            'code' => ['required','string','max:40','regex:/^[A-Z0-9_]+$/', Rule::unique('categories', 'code')],
            'name' => ['required','string','min:2','max:80'],
            'sort_order' => ['required','integer','between:0,65535'],
            'is_active' => ['sometimes','boolean'],
        ]);
        $id = DB::transaction(function () use ($request, $data) {
            $id = DB::table('categories')->insertGetId($data);
            $this->audit($request, null, 'category', $id, 'CREATED', $data);
            return $id;
        });
        return response()->json(['data' => DB::table('categories')->where('id', $id)->first()], 201);
    }

    public function updateCategory(Request $request, int $id): JsonResponse
    {
        $this->operations($request);
        abort_unless(DB::table('categories')->where('id', $id)->exists(), 404);
        $data = $request->validate(['name' => ['sometimes','string','min:2','max:80'],
            'sort_order' => ['sometimes','integer','between:0,65535'], 'is_active' => ['sometimes','boolean'],
            'reason' => ['required','string','max:300']]);
        $reason = $data['reason']; unset($data['reason']);
        DB::transaction(function () use ($request, $id, $data, $reason) {
            if ($data) { DB::table('categories')->where('id', $id)->update($data); }
            $this->audit($request, null, 'category', $id, 'UPDATED', ['reason' => $reason] + $data);
        });
        return response()->json(['data' => DB::table('categories')->where('id', $id)->first()]);
    }

    public function services(Request $request): JsonResponse
    {
        $this->operations($request);
        return response()->json(['data' => DB::table('services')->orderBy('id')->get()]);
    }

    public function createService(Request $request): JsonResponse
    {
        $this->operations($request);
        $data = $request->validate([
            'category_id' => ['required','integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'code' => ['required','string','max:40','regex:/^[A-Z0-9_]+$/', Rule::unique('services', 'code')],
            'name' => ['required','string','min:2','max:100'], 'description' => ['required','string','max:500'],
            'duration_minutes' => ['required','integer','between:15,480'],
            'buffer_minutes' => ['sometimes','integer','between:0,180'],
            'allow_immediate' => ['sometimes','boolean'], 'is_active' => ['sometimes','boolean'],
        ]);
        $id = DB::transaction(function () use ($request, $data) {
            $id = DB::table('services')->insertGetId($data);
            $this->audit($request, null, 'service', $id, 'CREATED', $data);
            return $id;
        });
        return response()->json(['data' => DB::table('services')->where('id', $id)->first()], 201);
    }

    public function updateService(Request $request, int $id): JsonResponse
    {
        $this->operations($request);
        abort_unless(DB::table('services')->where('id', $id)->exists(), 404);
        $data = $request->validate([
            'category_id' => ['sometimes','integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'name' => ['sometimes','string','min:2','max:100'], 'description' => ['sometimes','string','max:500'],
            'duration_minutes' => ['sometimes','integer','between:15,480'],
            'buffer_minutes' => ['sometimes','integer','between:0,180'],
            'allow_immediate' => ['sometimes','boolean'], 'is_active' => ['sometimes','boolean'],
            'reason' => ['required','string','max:300'],
        ]);
        $reason = $data['reason']; unset($data['reason']);
        DB::transaction(function () use ($request, $id, $data, $reason) {
            if ($data) { DB::table('services')->where('id', $id)->update($data); }
            $this->audit($request, null, 'service', $id, 'UPDATED', ['reason' => $reason] + $data);
        });
        return response()->json(['data' => DB::table('services')->where('id', $id)->first()]);
    }

    public function areas(Request $request): JsonResponse
    {
        $this->operations($request);
        return response()->json(['data' => DB::table('service_areas')->whereIn('city_id', DB::table('staff_city_scopes')
            ->where('user_id', $request->user()->id)->select('city_id'))->orderBy('id')->get()]);
    }

    public function createArea(Request $request): JsonResponse
    {
        $this->operations($request);
        $data = $request->validate(['city_id' => ['required','integer', Rule::exists('cities', 'id')->where('is_active', true)],
            'name' => ['required','string','min:2','max:80'], 'pin' => ['required','digits:6'], 'is_active' => ['sometimes','boolean']]);
        $this->city($request, $data['city_id']);
        abort_if(DB::table('service_areas')->where('city_id', $data['city_id'])->where('pin', $data['pin'])->exists(), 409, 'PIN already exists in city.');
        $id = DB::transaction(function () use ($request, $data) {
            $id = DB::table('service_areas')->insertGetId($data);
            $this->audit($request, $data['city_id'], 'area', $id, 'CREATED', $data);
            return $id;
        });
        return response()->json(['data' => DB::table('service_areas')->where('id', $id)->first()], 201);
    }

    public function updateArea(Request $request, int $id): JsonResponse
    {
        $this->operations($request);
        $area = DB::table('service_areas')->where('id', $id)->first();
        abort_unless($area, 404);
        $this->city($request, $area->city_id);
        $data = $request->validate(['name' => ['sometimes','string','min:2','max:80'],
            'is_active' => ['sometimes','boolean'], 'reason' => ['required','string','max:300']]);
        $reason = $data['reason']; unset($data['reason']);
        DB::transaction(function () use ($request, $area, $data, $reason) {
            if ($data) { DB::table('service_areas')->where('id', $area->id)->update($data); }
            $this->audit($request, $area->city_id, 'area', $area->id, 'UPDATED', ['reason' => $reason] + $data);
        });
        return response()->json(['data' => DB::table('service_areas')->where('id', $id)->first()]);
    }

    public function servicePrices(Request $request): JsonResponse
    {
        $this->operations($request);
        return response()->json(['data' => DB::table('service_prices')->whereIn('city_id', DB::table('staff_city_scopes')
            ->where('user_id', $request->user()->id)->select('city_id'))->orderByDesc('effective_from')->limit(100)->get()]);
    }

    public function createServicePrice(Request $request): JsonResponse
    {
        $this->operations($request);
        $data = $request->validate([
            'service_id' => ['required','integer', Rule::exists('services', 'id')],
            'city_id' => ['required','integer', Rule::exists('cities', 'id')],
            'tier' => ['required', Rule::in(['REGULAR','PREMIUM'])],
            'amount_minor' => ['required','integer','between:100,10000000'],
            'effective_from' => ['required','date'],
        ]);
        $this->city($request, $data['city_id']);
        $data['created_by'] = $request->user()->id;
        $id = DB::transaction(function () use ($request, $data) {
            $id = DB::table('service_prices')->insertGetId($data);
            $this->audit($request, $data['city_id'], 'service_price', $id, 'CREATED', ['service_id' => $data['service_id'], 'amount_minor' => $data['amount_minor']]);
            return $id;
        });
        return response()->json(['data' => DB::table('service_prices')->where('id', $id)->first()], 201);
    }

    public function createPlanPrice(Request $request): JsonResponse
    {
        $this->operations($request);
        $data = $request->validate([
            'plan_code' => ['required', Rule::in(['CUSTOMER_PLUS','PRO_REGULAR','PRO_PREMIUM','AGENCY_REGULAR','AGENCY_PREMIUM'])],
            'term_months' => ['required','integer', Rule::in([1,3,12])],
            'amount_minor' => ['required','integer','between:100,10000000'],
            'discount_minor' => ['sometimes','integer','min:0'],
            'effective_from' => ['required','date'], 'is_enabled' => ['sometimes','boolean'],
        ]);
        abort_unless($data['plan_code'] !== 'CUSTOMER_PLUS' || in_array($data['term_months'], [1,12], true), 422);
        abort_unless(($data['discount_minor'] ?? 0) < $data['amount_minor'], 422);
        abort_unless(str_starts_with($data['plan_code'], 'CUSTOMER_') || ($data['discount_minor'] ?? 0) === 0, 422);
        $data['created_by'] = $request->user()->id;
        $id = DB::transaction(function () use ($request, $data) {
            $id = DB::table('plan_prices')->insertGetId($data);
            $this->audit($request, null, 'plan_price', $id, 'CREATED', ['plan_code' => $data['plan_code'], 'amount_minor' => $data['amount_minor']]);
            return $id;
        });
        return response()->json(['data' => DB::table('plan_prices')->where('id', $id)->first()], 201);
    }

    public function planPrices(Request $request): JsonResponse
    {
        $this->operations($request);
        return response()->json(['data' => DB::table('plan_prices')->orderByDesc('effective_from')->limit(100)
            ->get(['id', 'plan_code', 'term_months', 'amount_minor', 'discount_minor', 'effective_from', 'is_enabled'])]);
    }

    public function paymentPolicies(Request $request): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['FINANCE_APPROVER', 'SUPER_ADMIN'])->exists(), 403);
        return response()->json(['data' => DB::table('payment_policies')
            ->whereIn('city_id', DB::table('staff_city_scopes')->where('user_id', $request->user()->id)->select('city_id'))
            ->orderByDesc('effective_from')->limit(100)
            ->get(['id', 'city_id', 'collection_mode', 'commission_bps', 'effective_from'])]);
    }

    public function createPaymentPolicy(Request $request): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['FINANCE_APPROVER','SUPER_ADMIN'])->exists(), 403);
        $data = $request->validate([
            'city_id' => ['required','integer', Rule::exists('cities', 'id')],
            'collection_mode' => ['required', Rule::in(['PLATFORM','DIRECT'])],
            'commission_bps' => ['required','integer','between:0,10000'],
            'effective_from' => ['required','date'],
        ]);
        $this->city($request, $data['city_id']);
        abort_unless($data['collection_mode'] !== 'DIRECT' || $data['commission_bps'] === 0, 422);
        $data['updated_by'] = $request->user()->id;
        $id = DB::transaction(function () use ($request, $data) {
            $id = DB::table('payment_policies')->insertGetId($data);
            $this->audit($request, $data['city_id'], 'payment_policy', $id, 'CREATED', ['collection_mode' => $data['collection_mode'], 'commission_bps' => $data['commission_bps']]);
            return $id;
        });
        return response()->json(['data' => DB::table('payment_policies')->where('id', $id)->first()], 201);
    }
}
