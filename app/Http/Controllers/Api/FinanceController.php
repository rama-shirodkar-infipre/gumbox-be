<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    private function role(Request $request, string $role): void
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->where('role_code', $role)->exists(), 403);
    }

    private function financeReader(Request $request): void
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['FINANCE_MAKER', 'FINANCE_APPROVER'])->exists(), 403);
    }

    private function city(Request $request, int $cityId): void
    {
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)
            ->where('city_id', $cityId)->exists(), 403);
    }

    private function intentCity(object $intent): ?int
    {
        if ($intent->booking_id) {
            return DB::table('bookings')->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
                ->where('bookings.id', $intent->booking_id)->value('service_areas.city_id');
        }
        if ($intent->extra_id) {
            return DB::table('booking_extras')->join('bookings', 'bookings.id', '=', 'booking_extras.booking_id')
                ->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
                ->where('booking_extras.id', $intent->extra_id)->value('service_areas.city_id');
        }
        return null;
    }

    public function payments(Request $request): JsonResponse
    {
        $this->financeReader($request);
        $data = $request->validate(['city_id' => ['required','integer', Rule::exists('cities', 'id')]]);
        $this->city($request, $data['city_id']);
        $rows = DB::table('payment_intents')
            ->leftJoin('bookings as booking_direct', 'booking_direct.id', '=', 'payment_intents.booking_id')
            ->leftJoin('service_areas as area_direct', 'area_direct.id', '=', 'booking_direct.area_id')
            ->leftJoin('booking_extras', 'booking_extras.id', '=', 'payment_intents.extra_id')
            ->leftJoin('bookings as booking_extra', 'booking_extra.id', '=', 'booking_extras.booking_id')
            ->leftJoin('service_areas as area_extra', 'area_extra.id', '=', 'booking_extra.area_id')
            ->leftJoin('subscription_orders', 'subscription_orders.id', '=', 'payment_intents.subscription_order_id')
            ->leftJoin('customer_profiles', 'customer_profiles.user_id', '=', 'subscription_orders.customer_user_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'subscription_orders.vendor_id')
            ->leftJoin('service_areas as area_vendor', 'area_vendor.id', '=', 'vendors.primary_area_id')
            ->where(function ($q) use ($data): void {
                $q->where('area_direct.city_id', $data['city_id'])
                    ->orWhere('area_extra.city_id', $data['city_id'])
                    ->orWhere('customer_profiles.default_city_id', $data['city_id'])
                    ->orWhere('area_vendor.city_id', $data['city_id']);
            })
            ->orderByDesc('payment_intents.id')->limit(100)
            ->select(['payment_intents.public_id as id', 'payment_intents.purpose',
                'payment_intents.amount_minor', 'payment_intents.payee_mode',
                'payment_intents.status', 'payment_intents.currency',
                DB::raw('COALESCE(booking_direct.booking_code, booking_extra.booking_code, subscription_orders.public_id) as reference')])
            ->selectSub(DB::table('payment_attempts')->select('public_id')
                ->whereColumn('payment_attempts.payment_intent_id', 'payment_intents.id')
                ->where('status', 'CAPTURED')->orderByDesc('id')->limit(1), 'attempt_id')->get();
        return response()->json(['data' => $rows]);
    }

    public function createRefund(Request $request): JsonResponse
    {
        $this->role($request, 'FINANCE_MAKER');
        $data = $request->validate([
            'attempt_id' => ['required','string','size:26'],
            'reason' => ['required','string','max:300'],
        ]);
        $refund = DB::transaction(function () use ($request, $data) {
            $attempt = DB::table('payment_attempts')->where('public_id', $data['attempt_id'])->lockForUpdate()->first();
            abort_unless($attempt && $attempt->status === 'CAPTURED', 409, 'Captured payment attempt required.');
            $intent = DB::table('payment_intents')->where('id', $attempt->payment_intent_id)->first();
            $cityId = $this->intentCity($intent);
            abort_unless($cityId, 422, 'Subscription refunds require separate entitlement review.');
            $this->city($request, $cityId);
            abort_if(DB::table('settlement_items')->where('booking_id', $intent->booking_id ?? DB::table('booking_extras')->where('id', $intent->extra_id)->value('booking_id'))->exists(), 409, 'Booking payout has been reserved.');
            abort_if(DB::table('refunds')->where('payment_attempt_id', $attempt->id)
                ->whereIn('status', ['REQUESTED','APPROVED','PENDING','SUCCEEDED','REVIEW'])->exists(), 409, 'Refund already exists.');
            $public = (string) Str::ulid();
            DB::table('refunds')->insert([
                'public_id' => $public, 'payment_attempt_id' => $attempt->id,
                'requested_by' => $request->user()->id, 'amount_minor' => $intent->amount_minor,
                'reason' => $data['reason'], 'operation_key' => (string) Str::uuid(), 'status' => 'REQUESTED',
            ]);
            return $public;
        });
        return response()->json(['data' => ['id' => $refund, 'status' => 'REQUESTED']], 201);
    }

    public function refunds(Request $request): JsonResponse
    {
        $this->financeReader($request);
        $data = $request->validate(['city_id' => ['required', 'integer', Rule::exists('cities', 'id')]]);
        $this->city($request, $data['city_id']);
        $rows = DB::table('refunds')
            ->join('payment_attempts', 'payment_attempts.id', '=', 'refunds.payment_attempt_id')
            ->join('payment_intents', 'payment_intents.id', '=', 'payment_attempts.payment_intent_id')
            ->leftJoin('booking_extras', 'booking_extras.id', '=', 'payment_intents.extra_id')
            ->join('bookings', function ($join): void {
                $join->on('bookings.id', '=', 'payment_intents.booking_id')
                    ->orOn('bookings.id', '=', 'booking_extras.booking_id');
            })
            ->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
            ->where('service_areas.city_id', $data['city_id'])
            ->orderByDesc('refunds.id')->limit(100)
            ->get(['refunds.public_id as id', 'payment_attempts.public_id as attempt_id',
                'bookings.booking_code', 'refunds.amount_minor', 'refunds.reason',
                'refunds.status', 'refunds.created_at']);
        return response()->json(['data' => $rows]);
    }

    public function approveRefund(Request $request, string $id): JsonResponse
    {
        $this->role($request, 'FINANCE_APPROVER');
        $refund = DB::transaction(function () use ($request, $id) {
            $r = DB::table('refunds')->where('public_id', $id)->lockForUpdate()->first();
            abort_unless($r, 404);
            abort_unless($r->status === 'REQUESTED' && $r->requested_by !== $request->user()->id, 409);
            $intent = DB::table('payment_intents')->join('payment_attempts', 'payment_attempts.payment_intent_id', '=', 'payment_intents.id')
                ->where('payment_attempts.id', $r->payment_attempt_id)->first('payment_intents.*');
            $cityId = $this->intentCity($intent);
            abort_unless($cityId, 422);
            $this->city($request, $cityId);
            abort_if(DB::table('settlement_items')->where('booking_id', $intent->booking_id ?? DB::table('booking_extras')->where('id', $intent->extra_id)->value('booking_id'))->exists(), 409);
            DB::table('refunds')->where('id', $r->id)->update(['status' => 'APPROVED', 'approved_by' => $request->user()->id]);
            return $r;
        });
        return response()->json(['data' => ['id' => $refund->public_id, 'status' => 'APPROVED']]);
    }

    public function mockRefundSuccess(Request $request, string $id): JsonResponse
    {
        abort_unless(config('services.gumbox_mock_payments'), 503);
        $this->role($request, 'FINANCE_APPROVER');
        $result = DB::transaction(function () use ($request, $id) {
            $r = DB::table('refunds')->where('public_id', $id)->lockForUpdate()->first();
            abort_unless($r && $r->status === 'APPROVED', 409);
            abort_unless($r->approved_by === $request->user()->id, 403);
            $attempt = DB::table('payment_attempts')->where('id', $r->payment_attempt_id)->first();
            $intent = DB::table('payment_intents')->where('id', $attempt->payment_intent_id)->lockForUpdate()->first();
            $this->city($request, $this->intentCity($intent));
            DB::table('refunds')->where('id', $r->id)->update(['status' => 'SUCCEEDED', 'provider_refund_ref' => 'MOCK-'.Str::ulid()]);
            DB::table('payment_intents')->where('id', $intent->id)->update(['status' => 'REFUNDED']);
            if ($intent->extra_id) { DB::table('booking_extras')->where('id', $intent->extra_id)->update(['status' => 'REFUNDED']); }
            return $r->public_id;
        });
        return response()->json(['data' => ['id' => $result, 'status' => 'SUCCEEDED']]);
    }

    public function batches(Request $request): JsonResponse
    {
        $this->financeReader($request);
        $data = $request->validate(['city_id' => ['required','integer', Rule::exists('cities', 'id')]]);
        $this->city($request, $data['city_id']);
        return response()->json(['data' => DB::table('settlement_batches')->where('city_id', $data['city_id'])
            ->orderByDesc('id')->limit(100)->get(['public_id as id','period_end_at','status','created_at'])]);
    }

    public function createBatch(Request $request): JsonResponse
    {
        $this->role($request, 'FINANCE_MAKER');
        $data = $request->validate(['city_id' => ['required','integer', Rule::exists('cities', 'id')],
            'period_end_at' => ['required','date','before_or_equal:now']]);
        $this->city($request, $data['city_id']);
        $batchPublic = DB::transaction(function () use ($request, $data) {
            $public = (string) Str::ulid();
            $batchId = DB::table('settlement_batches')->insertGetId([
                'public_id' => $public, 'city_id' => $data['city_id'],
                'period_end_at' => $data['period_end_at'], 'created_by' => $request->user()->id,
                'status' => 'DRAFT',
            ]);
            $candidates = DB::table('bookings')->join('service_areas', 'service_areas.id', '=', 'bookings.area_id')
                ->join('payment_intents', 'payment_intents.booking_id', '=', 'bookings.id')
                ->where('service_areas.city_id', $data['city_id'])->where('bookings.status', 'COMPLETED')
                ->where('bookings.collection_mode', 'PLATFORM')->where('payment_intents.status', 'CAPTURED')
                ->where('bookings.completed_at', '<=', $data['period_end_at'])
                ->orderBy('bookings.id')->limit(100)->pluck('bookings.id');
            foreach ($candidates as $bookingId) {
                $booking = DB::table('bookings')->where('id', $bookingId)->lockForUpdate()->first();
                if (DB::table('settlement_items')->where('booking_id', $bookingId)->exists()) { continue; }
                if (DB::table('refunds')->join('payment_attempts', 'payment_attempts.id', '=', 'refunds.payment_attempt_id')
                    ->join('payment_intents', 'payment_intents.id', '=', 'payment_attempts.payment_intent_id')
                    ->where('payment_intents.booking_id', $bookingId)->whereNotIn('refunds.status', ['FAILED'])->exists()) { continue; }
                if (DB::table('refunds')->join('payment_attempts', 'payment_attempts.id', '=', 'refunds.payment_attempt_id')
                    ->join('payment_intents', 'payment_intents.id', '=', 'payment_attempts.payment_intent_id')
                    ->join('booking_extras', 'booking_extras.id', '=', 'payment_intents.extra_id')
                    ->where('booking_extras.booking_id', $bookingId)->whereNotIn('refunds.status', ['FAILED'])->exists()) { continue; }
                $account = DB::table('vendor_payout_accounts')->where('vendor_id', $booking->vendor_id)
                    ->where('status', 'VERIFIED')->orderByDesc('id')->first();
                if (!$account) { continue; }
                $pendingExtra = DB::table('booking_extras')->where('booking_id', $bookingId)
                    ->whereIn('status', ['PENDING','APPROVED'])->exists();
                if ($pendingExtra) { continue; }
                $extraGross = DB::table('booking_extras')->where('booking_id', $bookingId)->where('status', 'PAID')->sum('amount_minor');
                $gross = $booking->quote_minor + $extraGross;
                $commission = intdiv($gross * $booking->commission_bps + 5000, 10000);
                $net = $gross - $commission;
                if ($net <= 0) { continue; }
                DB::table('settlement_items')->insert([
                    'batch_id' => $batchId, 'booking_id' => $bookingId, 'vendor_id' => $booking->vendor_id,
                    'payout_account_id' => $account->id, 'gross_minor' => $gross,
                    'commission_minor' => $commission, 'net_minor' => $net,
                    'status' => 'RESERVED', 'operation_key' => (string) Str::uuid(),
                ]);
            }
            return $public;
        }, 3);
        return response()->json(['data' => ['id' => $batchPublic, 'status' => 'DRAFT']], 201);
    }

    public function approveBatch(Request $request, string $id): JsonResponse
    {
        $this->role($request, 'FINANCE_APPROVER');
        $batch = DB::transaction(function () use ($request, $id) {
            $b = DB::table('settlement_batches')->where('public_id', $id)->lockForUpdate()->first();
            abort_unless($b, 404);
            $this->city($request, $b->city_id);
            abort_unless($b->status === 'DRAFT' && $b->created_by !== $request->user()->id, 409);
            abort_unless(DB::table('settlement_items')->where('batch_id', $b->id)->exists(), 409, 'Batch has no eligible items.');
            DB::table('settlement_batches')->where('id', $b->id)->update(['status' => 'APPROVED', 'approved_by' => $request->user()->id]);
            return $b;
        });
        return response()->json(['data' => ['id' => $batch->public_id, 'status' => 'APPROVED']]);
    }

    public function mockBatchPaid(Request $request, string $id): JsonResponse
    {
        abort_unless(config('services.gumbox_mock_payments'), 503);
        $this->role($request, 'FINANCE_APPROVER');
        $batch = DB::transaction(function () use ($request, $id) {
            $b = DB::table('settlement_batches')->where('public_id', $id)->lockForUpdate()->first();
            abort_unless($b && $b->status === 'APPROVED' && $b->approved_by === $request->user()->id, 409);
            $this->city($request, $b->city_id);
            foreach (DB::table('settlement_items')->where('batch_id', $b->id)->where('status', 'RESERVED')->get() as $item) {
                DB::table('settlement_items')->where('id', $item->id)->update(['status' => 'PAID', 'transfer_ref' => 'MOCK-'.Str::ulid()]);
            }
            DB::table('settlement_batches')->where('id', $b->id)->update(['status' => 'COMPLETED']);
            return $b;
        });
        return response()->json(['data' => ['id' => $batch->public_id, 'status' => 'COMPLETED']]);
    }
}
