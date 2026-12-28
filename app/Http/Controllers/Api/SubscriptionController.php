<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionController extends Controller
{
    public function plans(Request $request): JsonResponse
    {
        $input = $request->validate(['vendor_id' => ['nullable','string','size:26']]);
        $vendor = null;
        if (isset($input['vendor_id'])) {
            $vendor = DB::table('vendors')->where('public_id', $input['vendor_id'])->first();
            abort_unless($vendor, 404);
        }
        $prefix = $vendor ? ($vendor->vendor_type === 'AGENCY' ? 'AGENCY_' : 'PRO_') : 'CUSTOMER_';
        $rows = DB::table('plan_prices')->where('plan_code', 'like', $prefix.'%')
            ->where('is_enabled', true)->where('effective_from', '<=', now())
            ->orderBy('plan_code')->orderBy('term_months')->orderByDesc('effective_from')
            ->get(['id','plan_code','term_months','amount_minor','discount_minor','effective_from'])
            ->unique(fn ($p) => $p->plan_code.'-'.$p->term_months)->values();
        return response()->json(['data' => $rows]);
    }

    public function mine(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $orders = DB::table('subscription_orders')->where(function ($q) use ($userId) {
            $q->where('customer_user_id', $userId)->orWhereIn('vendor_id', DB::table('vendor_members')->where('user_id', $userId)->where('member_role', 'OWNER')->where('is_active', true)->select('vendor_id'));
        })->orderByDesc('id')->limit(100)->get(['id','public_id as order_id','plan_code','term_months','amount_minor','status','created_at']);
        $data = $orders->map(function ($order) {
            $term = DB::table('subscription_terms')->where('subscription_order_id', $order->id)->first(['start_at','end_at','status']);
            unset($order->id);
            $order->term = $term;
            return $order;
        });
        return response()->json(['data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_price_id' => ['required','integer','min:1'],
            'vendor_id' => ['nullable','string','size:26'],
            'acknowledge_immediate_tier_change' => ['sometimes','boolean'],
        ]);
        $price = DB::table('plan_prices')->where('id', $data['plan_price_id'])->where('is_enabled', true)
            ->where('effective_from', '<=', now())->first();
        abort_unless($price && $price->amount_minor > 0, 422, 'Plan is unavailable.');
        $latest = DB::table('plan_prices')->where('plan_code', $price->plan_code)->where('term_months', $price->term_months)
            ->where('is_enabled', true)->where('effective_from', '<=', now())->orderByDesc('effective_from')->value('id');
        abort_unless($latest === $price->id, 409, 'Plan price changed.');
        $vendor = null;
        if (isset($data['vendor_id'])) {
            $vendor = DB::table('vendors')->where('public_id', $data['vendor_id'])->first();
            abort_unless($vendor && $vendor->review_status === 'APPROVED' && $vendor->is_active, 403);
            abort_unless(DB::table('vendor_members')->where('vendor_id', $vendor->id)->where('user_id', $request->user()->id)->where('member_role', 'OWNER')->where('is_active', true)->exists(), 403);
            $prefix = $vendor->vendor_type === 'AGENCY' ? 'AGENCY_' : 'PRO_';
            abort_unless(str_starts_with($price->plan_code, $prefix), 422);
        } else {
            abort_unless($price->plan_code === 'CUSTOMER_PLUS' && DB::table('customer_profiles')->where('user_id', $request->user()->id)->exists(), 403);
        }
        $created = DB::transaction(function () use ($request, $price, $vendor, $data) {
            // Serialize purchases for this subject before checking existing open orders.
            if ($vendor) { DB::table('vendors')->where('id', $vendor->id)->lockForUpdate()->first(); }
            else { DB::table('customer_profiles')->where('user_id', $request->user()->id)->lockForUpdate()->first(); }
            $query = DB::table('subscription_orders')->where('status', 'OPEN');
            $vendor ? $query->where('vendor_id', $vendor->id) : $query->where('customer_user_id', $request->user()->id);
            abort_unless(!$query->exists(), 409, 'An open subscription order already exists.');
            $active = DB::table('subscription_terms')
                ->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
                ->where('subscription_terms.status', 'GRANTED')
                ->where('subscription_terms.start_at', '<=', now())->where('subscription_terms.end_at', '>', now());
            $vendor ? $active->where('subscription_orders.vendor_id', $vendor->id)
                : $active->where('subscription_orders.customer_user_id', $request->user()->id);
            $currentPlan = $active->orderByDesc('subscription_terms.start_at')->value('subscription_orders.plan_code');
            $tierChange = $currentPlan !== null && $currentPlan !== $price->plan_code;
            abort_unless(!$tierChange || !empty($data['acknowledge_immediate_tier_change']), 422,
                'Changing the current tier requires acknowledge_immediate_tier_change=true.');
            $public = (string) Str::ulid();
            $orderId = DB::table('subscription_orders')->insertGetId([
                'public_id' => $public, 'customer_user_id' => $vendor ? null : $request->user()->id,
                'vendor_id' => $vendor?->id, 'plan_price_id' => $price->id,
                'amount_minor' => $price->amount_minor - $price->discount_minor,
                'plan_code' => $price->plan_code, 'term_months' => $price->term_months,
                'discount_minor' => $price->discount_minor, 'created_by' => $request->user()->id,
                'immediate_tier_change' => $tierChange,
            ]);
            $intent = (string) Str::ulid();
            DB::table('payment_intents')->insert([
                'public_id' => $intent, 'subscription_order_id' => $orderId, 'purpose' => 'SUBSCRIPTION',
                'payee_mode' => 'PLATFORM', 'amount_minor' => $price->amount_minor - $price->discount_minor,
            ]);
            return [$public, $intent];
        });
        return response()->json(['data' => ['order_id' => $created[0], 'intent_id' => $created[1], 'plan_code' => $price->plan_code, 'amount_minor' => $price->amount_minor - $price->discount_minor, 'currency' => 'INR', 'status' => 'OPEN']], 201);
    }
}
