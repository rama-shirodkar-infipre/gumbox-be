<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentCapture
{
    /** Call inside a transaction after locking the payment intent. */
    public function capture(object $intent, object $attempt, string $providerPaymentRef): void
    {
        abort_unless($intent->status === 'OPEN' && $attempt->status === 'PENDING', 409, 'Payment is not open.');
        abort_unless($attempt->payment_intent_id === $intent->id, 409);
        if ($intent->purpose === 'SUBSCRIPTION') {
            $order = DB::table('subscription_orders')->where('id', $intent->subscription_order_id)->lockForUpdate()->first();
            abort_unless($order && $order->status === 'OPEN', 409);
            if ($order->vendor_id) {
                $vendor = DB::table('vendors')->where('id', $order->vendor_id)->first();
                abort_unless($vendor && $vendor->review_status === 'APPROVED' && $vendor->is_active, 409,
                    'Vendor is no longer eligible.');
            }
        } elseif ($intent->purpose === 'BOOKING') {
            abort_unless(DB::table('bookings')->where('id', $intent->booking_id)
                ->whereIn('status', ['CONFIRMED','EN_ROUTE','IN_PROGRESS','COMPLETED'])->exists(), 409,
                'Booking cannot be paid.');
        } elseif ($intent->purpose === 'EXTRA') {
            abort_unless(DB::table('booking_extras')->where('id', $intent->extra_id)->where('status', 'APPROVED')->exists(),
                409, 'Extra charge cannot be paid.');
        } else { abort(409); }

        DB::table('payment_attempts')->where('id', $attempt->id)->update([
            'status' => 'CAPTURED', 'provider_payment_ref' => $providerPaymentRef, 'updated_at' => now(),
        ]);
        DB::table('payment_intents')->where('id', $intent->id)->update(['status' => 'CAPTURED']);
        DB::table('payment_receipts')->insert([
            'payment_intent_id' => $intent->id, 'payment_attempt_id' => $attempt->id,
            'public_reference' => 'RCPT-'.Str::ulid(), 'captured_minor' => $intent->amount_minor,
            'captured_at' => now(),
        ]);
        if ($intent->purpose === 'SUBSCRIPTION') {
            $this->grantSubscription($order);
        } elseif ($intent->purpose === 'EXTRA') {
            DB::table('booking_extras')->where('id', $intent->extra_id)->update(['status' => 'PAID']);
        }
    }

    private function grantSubscription(object $order): void
    {
        DB::table('subscription_orders')->where('id', $order->id)->update(['status' => 'PAID']);
        $start = CarbonImmutable::now('UTC');
        if ($order->immediate_tier_change) {
            $otherTerms = DB::table('subscription_terms')
                ->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
                ->where('subscription_terms.status', 'GRANTED')
                ->where('subscription_orders.plan_code', '<>', $order->plan_code)
                ->where('subscription_terms.end_at', '>', $start);
            $order->vendor_id ? $otherTerms->where('subscription_orders.vendor_id', $order->vendor_id)
                : $otherTerms->where('subscription_orders.customer_user_id', $order->customer_user_id);
            foreach ($otherTerms->get(['subscription_terms.id', 'subscription_terms.start_at']) as $term) {
                DB::table('subscription_terms')->where('id', $term->id)->update(
                    CarbonImmutable::parse($term->start_at, 'UTC')->lessThan($start)
                        ? ['end_at' => $start] : ['status' => 'SUPERSEDED']
                );
            }
        }
        $prior = DB::table('subscription_terms')
            ->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
            ->where('subscription_orders.plan_code', $order->plan_code)->where('subscription_terms.status', 'GRANTED');
        $order->vendor_id ? $prior->where('subscription_orders.vendor_id', $order->vendor_id)
            : $prior->where('subscription_orders.customer_user_id', $order->customer_user_id);
        $latestEnd = $prior->max('subscription_terms.end_at');
        if (!$order->immediate_tier_change && $latestEnd && CarbonImmutable::parse($latestEnd, 'UTC')->greaterThan($start)) {
            $start = CarbonImmutable::parse($latestEnd, 'UTC');
        }
        DB::table('subscription_terms')->insert([
            'subscription_order_id' => $order->id, 'start_at' => $start,
            'end_at' => $start->addMonthsNoOverflow($order->term_months), 'status' => 'GRANTED',
        ]);
    }
}
