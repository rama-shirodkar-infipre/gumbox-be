<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    private function owned(Request $request, object $intent): void
    {
        $userId = $request->user()->id;
        if ($intent->purpose === 'BOOKING') {
            abort_unless(DB::table('bookings')->where('id', $intent->booking_id)->where('customer_user_id', $userId)->exists(), 403);
        } elseif ($intent->purpose === 'SUBSCRIPTION') {
            $order = DB::table('subscription_orders')->where('id', $intent->subscription_order_id)->first();
            abort_unless($order && ($order->customer_user_id === $userId || DB::table('vendor_members')
                ->where('vendor_id', $order->vendor_id)->where('user_id', $userId)
                ->where('member_role', 'OWNER')->where('is_active', true)->exists()), 403);
        } elseif ($intent->purpose === 'EXTRA') {
            abort_unless(DB::table('booking_extras')->join('bookings', 'bookings.id', '=', 'booking_extras.booking_id')
                ->where('booking_extras.id', $intent->extra_id)->where('bookings.customer_user_id', $userId)->exists(), 403);
        } else { abort(403); }
    }

    public function checkout(Request $request): JsonResponse
    {
        abort_unless(config('services.gumbox_mock_payments'), 503, 'Mock checkout is disabled.');
        $data = $request->validate([
            'purpose' => ['required', Rule::in(['BOOKING','EXTRA','SUBSCRIPTION'])],
            'target_id' => ['required','string','size:26'],
            'gateway' => ['required', Rule::in(['CASHFREE','RAZORPAY'])],
            'method' => ['required', Rule::in(['UPI','CARD','NET_BANKING'])],
        ]);
        $result = DB::transaction(function () use ($request, $data) {
            if ($data['purpose'] === 'BOOKING') {
                $b = DB::table('bookings')->where('public_id', $data['target_id'])->lockForUpdate()->first();
                abort_unless($b && $b->customer_user_id === $request->user()->id && $b->status === 'CONFIRMED', 403);
                $target = ['booking_id' => $b->id];
                $amount = $b->quote_minor;
                $mode = $b->collection_mode;
                $vendorId = $mode === 'DIRECT' ? $b->vendor_id : null;
                if ($mode === 'DIRECT') {
                    abort_unless(DB::table('vendor_payout_accounts')->where('vendor_id', $vendorId)->where('status', 'VERIFIED')->exists(), 409, 'Verified vendor payment account required.');
                }
            } elseif ($data['purpose'] === 'EXTRA') {
                $extra = DB::table('booking_extras')->where('public_id', $data['target_id'])->lockForUpdate()->first();
                $b = $extra ? DB::table('bookings')->where('id', $extra->booking_id)->first() : null;
                abort_unless($extra && $b && $b->customer_user_id === $request->user()->id && $extra->status === 'APPROVED', 403);
                $target = ['extra_id' => $extra->id];
                $amount = $extra->amount_minor;
                $mode = $b->collection_mode;
                $vendorId = $mode === 'DIRECT' ? $b->vendor_id : null;
                if ($mode === 'DIRECT') {
                    abort_unless(DB::table('vendor_payout_accounts')->where('vendor_id', $vendorId)->where('status', 'VERIFIED')->exists(), 409);
                }
            } else {
                $o = DB::table('subscription_orders')->where('public_id', $data['target_id'])->lockForUpdate()->first();
                abort_unless($o && $o->status === 'OPEN', 409, 'Order is unavailable.');
                abort_unless($o->customer_user_id === $request->user()->id || DB::table('vendor_members')->where('vendor_id', $o->vendor_id)
                    ->where('user_id', $request->user()->id)->where('member_role', 'OWNER')->where('is_active', true)->exists(), 403);
                $target = ['subscription_order_id' => $o->id];
                $amount = $o->amount_minor;
                $mode = 'PLATFORM';
                $vendorId = null;
            }
            $query = DB::table('payment_intents')->where($target);
            $intent = $query->first();
            if (!$intent) {
                $public = (string) Str::ulid();
                $id = DB::table('payment_intents')->insertGetId(array_merge($target, [
                    'public_id' => $public, 'purpose' => $data['purpose'], 'payee_mode' => $mode,
                    'payee_vendor_id' => $vendorId, 'amount_minor' => $amount,
                ]));
                $intent = DB::table('payment_intents')->where('id', $id)->first();
            }
            abort_unless($intent->status === 'OPEN' && $intent->amount_minor === $amount, 409, 'Payment is not open.');
            abort_if(DB::table('payment_attempts')->where('payment_intent_id', $intent->id)->whereIn('status', ['CREATED','PENDING','REVIEW'])->exists(), 409, 'A payment attempt is already active.');
            $attemptPublic = (string) Str::ulid();
            DB::table('payment_attempts')->insert([
                'public_id' => $attemptPublic, 'payment_intent_id' => $intent->id,
                'adapter' => 'MOCK', 'gateway' => $data['gateway'],
                'merchant_context' => $mode === 'DIRECT' ? 'vendor:'.$vendorId : 'platform',
                'method' => $data['method'], 'operation_key' => (string) Str::uuid(),
                'status' => 'PENDING',
            ]);
            return [$intent->public_id, $attemptPublic, $intent->amount_minor, $mode];
        });
        return response()->json(['data' => ['intent_id' => $result[0], 'attempt_id' => $result[1],
            'amount_minor' => $result[2], 'payee_mode' => $result[3], 'currency' => 'INR',
            'status' => 'PENDING', 'mock_capture_path' => '/api/v1/payments/mock/'.$result[1].'/capture']], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $intent = DB::table('payment_intents')->where('public_id', $id)->first();
        abort_unless($intent, 404);
        $this->owned($request, $intent);
        return response()->json(['data' => [
            'id' => $intent->public_id, 'purpose' => $intent->purpose, 'status' => $intent->status,
            'amount_minor' => $intent->amount_minor, 'currency' => $intent->currency,
            'payee_mode' => $intent->payee_mode,
            'attempts' => DB::table('payment_attempts')->where('payment_intent_id', $intent->id)->orderBy('id')
                ->get(['public_id as id','gateway','method','status','failure_code','created_at']),
            'receipt' => DB::table('payment_receipts')->where('payment_intent_id', $intent->id)
                ->first(['public_reference','captured_minor','captured_at']),
        ]]);
    }

    public function mockCapture(Request $request, string $id): JsonResponse
    {
        abort_unless(config('services.gumbox_mock_payments'), 503, 'Mock capture is disabled.');
        $intentPublic = DB::transaction(function () use ($request, $id) {
            $attempt = DB::table('payment_attempts')->where('public_id', $id)->first();
            abort_unless($attempt && $attempt->adapter === 'MOCK', 404);
            $intent = DB::table('payment_intents')->where('id', $attempt->payment_intent_id)->lockForUpdate()->first();
            $this->owned($request, $intent);
            if ($intent->status === 'CAPTURED') { return $intent->public_id; }
            abort_unless($intent->status === 'OPEN' && $attempt->status === 'PENDING', 409);
            if ($intent->purpose === 'SUBSCRIPTION') {
                $order = DB::table('subscription_orders')->where('id', $intent->subscription_order_id)->lockForUpdate()->first();
                abort_unless($order && $order->status === 'OPEN', 409);
                if ($order->vendor_id) {
                    $vendor = DB::table('vendors')->where('id', $order->vendor_id)->first();
                    abort_unless($vendor && $vendor->review_status === 'APPROVED' && $vendor->is_active, 409, 'Vendor is no longer eligible.');
                }
            } elseif ($intent->purpose === 'BOOKING') {
                abort_unless(DB::table('bookings')->where('id', $intent->booking_id)
                    ->whereIn('status', ['CONFIRMED','EN_ROUTE','IN_PROGRESS','COMPLETED'])->exists(), 409, 'Booking cannot be paid.');
            } elseif ($intent->purpose === 'EXTRA') {
                abort_unless(DB::table('booking_extras')->where('id', $intent->extra_id)->where('status', 'APPROVED')->exists(), 409, 'Extra charge cannot be paid.');
            }
            DB::table('payment_attempts')->where('id', $attempt->id)->update([
                'status' => 'CAPTURED', 'provider_payment_ref' => 'MOCK-'.Str::ulid(), 'updated_at' => now(),
            ]);
            DB::table('payment_intents')->where('id', $intent->id)->update(['status' => 'CAPTURED']);
            DB::table('payment_receipts')->insert([
                'payment_intent_id' => $intent->id, 'payment_attempt_id' => $attempt->id,
                'public_reference' => 'RCPT-'.Str::ulid(), 'captured_minor' => $intent->amount_minor,
                'captured_at' => now(),
            ]);
            if ($intent->purpose === 'SUBSCRIPTION') {
                $order = DB::table('subscription_orders')->where('id', $intent->subscription_order_id)->first();
                DB::table('subscription_orders')->where('id', $order->id)->update(['status' => 'PAID']);
                $prior = DB::table('subscription_terms')->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
                    ->where('subscription_orders.plan_code', $order->plan_code)->where('subscription_terms.status', 'GRANTED');
                $order->vendor_id ? $prior->where('subscription_orders.vendor_id', $order->vendor_id) : $prior->where('subscription_orders.customer_user_id', $order->customer_user_id);
                $latestEnd = $prior->max('subscription_terms.end_at');
                $start = CarbonImmutable::now('UTC');
                if ($latestEnd && CarbonImmutable::parse($latestEnd, 'UTC')->greaterThan($start)) { $start = CarbonImmutable::parse($latestEnd, 'UTC'); }
                DB::table('subscription_terms')->insert([
                    'subscription_order_id' => $order->id, 'start_at' => $start,
                    'end_at' => $start->addMonthsNoOverflow($order->term_months), 'status' => 'GRANTED',
                ]);
            } elseif ($intent->purpose === 'EXTRA') {
                DB::table('booking_extras')->where('id', $intent->extra_id)->update(['status' => 'PAID']);
            }
            return $intent->public_id;
        }, 3);
        return $this->show($request, $intentPublic);
    }
}
