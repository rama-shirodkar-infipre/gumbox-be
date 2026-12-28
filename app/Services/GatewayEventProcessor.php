<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class GatewayEventProcessor
{
    public function processDue(int $limit = 50): array
    {
        $ids = DB::table('gateway_events')->whereIn('status', ['PENDING', 'RETRY'])
            ->where('next_run_at', '<=', now())->orderBy('id')->limit($limit)->pluck('id');
        $counts = ['processed' => 0, 'retry' => 0, 'review' => 0];
        foreach ($ids as $id) {
            try {
                $status = DB::transaction(fn () => $this->processOne((int) $id), 3);
            } catch (Throwable $error) {
                $status = $error instanceof HttpExceptionInterface && $error->getStatusCode() === 409 ? 'REVIEW' : 'RETRY';
                DB::transaction(function () use ($id, $status): void {
                    $event = DB::table('gateway_events')->where('id', $id)->lockForUpdate()->first();
                    if ($event && in_array($event->status, ['PENDING', 'RETRY'], true)) {
                        $this->mark($event, $status);
                    }
                });
            }
            if (isset($counts[strtolower($status)])) { $counts[strtolower($status)]++; }
        }
        return $counts;
    }

    private function processOne(int $id): string
    {
        $event = DB::table('gateway_events')->where('id', $id)->lockForUpdate()->first();
        if (!$event || !in_array($event->status, ['PENDING', 'RETRY'], true)) { return 'SKIPPED'; }
        $body = json_decode(Crypt::decryptString($event->payload_ciphertext), true);
        if (!is_array($body)) { return $this->mark($event, 'REVIEW'); }
        $outcome = $this->outcome($event->adapter, $event->event_type);
        if ($outcome === null) { return $this->mark($event, 'PROCESSED'); }
        if (!$event->provider_order_ref || !$event->provider_payment_ref) { return $this->mark($event, 'REVIEW'); }
        $attempt = DB::table('payment_attempts')->where('adapter', $event->adapter)
            ->where('merchant_context', $event->merchant_context)
            ->where('provider_order_ref', $event->provider_order_ref)->lockForUpdate()->first();
        if (!$attempt) { return $this->mark($event, 'RETRY'); }
        $intent = DB::table('payment_intents')->where('id', $attempt->payment_intent_id)->lockForUpdate()->first();
        if (!$intent || $attempt->gateway !== $event->adapter) { return $this->mark($event, 'REVIEW'); }
        if ($outcome === 'FAILED') {
            if ($intent->status !== 'OPEN' || $attempt->status !== 'PENDING') {
                return $this->mark($event, 'REVIEW');
            }
            DB::table('payment_attempts')->where('id', $attempt->id)->update([
                'status' => 'FAILED', 'failure_code' => 'PROVIDER_DECLINED', 'updated_at' => now(),
            ]);
            return $this->mark($event, 'PROCESSED');
        }
        if ($intent->status === 'CAPTURED' && $attempt->status === 'CAPTURED'
            && $attempt->provider_payment_ref === $event->provider_payment_ref) {
            return $this->mark($event, 'PROCESSED');
        }
        if ($intent->status !== 'OPEN' || $attempt->status !== 'PENDING') { return $this->mark($event, 'REVIEW'); }
        $details = $this->capturedDetails($event->adapter, $body);
        if (!$details || $details['payment_ref'] !== $event->provider_payment_ref
            || $details['order_ref'] !== $event->provider_order_ref
            || $details['currency'] !== $intent->currency
            || $details['amount_minor'] !== (int) $intent->amount_minor) {
            return $this->mark($event, 'REVIEW');
        }
        app(PaymentCapture::class)->capture($intent, $attempt, $event->provider_payment_ref);
        return $this->mark($event, 'PROCESSED');
    }

    private function outcome(string $adapter, string $type): ?string
    {
        if ($adapter === 'RAZORPAY') {
            return match ($type) {
                'payment.captured', 'order.paid' => 'CAPTURED',
                'payment.failed' => 'FAILED',
                default => null,
            };
        }
        if ($adapter === 'CASHFREE') {
            return match ($type) {
                'PAYMENT_SUCCESS_WEBHOOK' => 'CAPTURED',
                'PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK' => 'FAILED',
                default => null,
            };
        }
        return null;
    }

    private function capturedDetails(string $adapter, array $body): ?array
    {
        if ($adapter === 'RAZORPAY') {
            $payment = data_get($body, 'payload.payment.entity');
            if (!is_array($payment) || ($payment['status'] ?? null) !== 'captured'
                || !is_int($payment['amount'] ?? null)) { return null; }
            return ['order_ref' => $payment['order_id'] ?? null, 'payment_ref' => $payment['id'] ?? null,
                'amount_minor' => $payment['amount'], 'currency' => $payment['currency'] ?? null];
        }
        if ($adapter === 'CASHFREE') {
            $payment = data_get($body, 'data.payment');
            $order = data_get($body, 'data.order');
            if (!is_array($payment) || !is_array($order) || ($payment['payment_status'] ?? null) !== 'SUCCESS') {
                return null;
            }
            $amount = $payment['payment_amount'] ?? null;
            if (!is_string($amount) && !is_int($amount) && !is_float($amount)) { return null; }
            $amountText = (string) $amount;
            if (!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,2})?$/D', $amountText)) { return null; }
            [$rupees, $paise] = array_pad(explode('.', $amountText, 2), 2, '');
            return ['order_ref' => $order['order_id'] ?? null, 'payment_ref' => (string) ($payment['cf_payment_id'] ?? ''),
                'amount_minor' => ((int) $rupees * 100) + (int) str_pad($paise, 2, '0'),
                'currency' => $order['order_currency'] ?? $payment['order_currency'] ?? null];
        }
        return null;
    }

    private function mark(object $event, string $status): string
    {
        $attempts = $event->attempt_count + 1;
        if ($status === 'RETRY' && $attempts >= 8) { $status = 'REVIEW'; }
        DB::table('gateway_events')->where('id', $event->id)->update([
            'status' => $status, 'attempt_count' => $attempts,
            'next_run_at' => now()->addSeconds(min(3600, 30 * (2 ** min(7, $attempts)))),
            'processed_at' => $status === 'PROCESSED' ? now() : null,
        ]);
        return $status;
    }
}
