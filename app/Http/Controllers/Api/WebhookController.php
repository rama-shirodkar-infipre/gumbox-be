<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class WebhookController extends Controller
{
    public function receive(Request $request, string $gateway, string $context): JsonResponse
    {
        $adapter = strtoupper($gateway);
        abort_unless(in_array($adapter, ['RAZORPAY', 'CASHFREE'], true), 404);
        $secret = config("services.gumbox_webhook_secrets.{$adapter}.{$context}");
        abort_unless(is_string($secret) && strlen($secret) >= 24, 503, 'Webhook context is not configured.');
        $raw = $request->getContent();
        abort_unless(strlen($raw) > 0 && strlen($raw) <= 1048576, 413, 'Webhook body is empty or too large.');
        if ($adapter === 'RAZORPAY') {
            $given = $request->header('X-Razorpay-Signature', '');
            $valid = is_string($given) && preg_match('/^[a-f0-9]{64}$/iD', $given)
                && hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($given));
        } else {
            $given = $request->header('x-webhook-signature', '');
            $timestamp = $request->header('x-webhook-timestamp', '');
            $valid = is_string($given) && is_string($timestamp) && preg_match('/^[0-9]{10,13}$/D', $timestamp)
                && hash_equals(base64_encode(hash_hmac('sha256', $timestamp.$raw, $secret, true)), $given);
        }
        abort_unless($valid, 401, 'Invalid webhook signature.');
        $body = json_decode($raw, true);
        abort_unless(is_array($body), 422, 'Invalid webhook JSON.');
        $eventType = (string) ($body['event'] ?? $body['type'] ?? 'UNKNOWN');
        abort_unless(strlen($eventType) > 0 && strlen($eventType) <= 100, 422, 'Invalid webhook event type.');
        $headerId = $adapter === 'RAZORPAY' ? $request->header('x-razorpay-event-id') : null;
        $eventKey = is_string($headerId) && $headerId !== '' ? $headerId : hash('sha256', $raw);
        abort_unless(strlen($eventKey) <= 160, 422, 'Invalid webhook event ID.');
        $providerOrder = data_get($body, 'payload.payment.entity.order_id')
            ?? data_get($body, 'data.order.order_id') ?? data_get($body, 'data.order_id');
        $providerPayment = data_get($body, 'payload.payment.entity.id')
            ?? data_get($body, 'data.payment.cf_payment_id') ?? data_get($body, 'data.cf_payment_id');
        DB::table('gateway_events')->insertOrIgnore([
            'adapter' => $adapter, 'merchant_context' => $context, 'event_key' => $eventKey,
            'event_type' => $eventType,
            'provider_order_ref' => is_scalar($providerOrder) ? substr((string) $providerOrder, 0, 128) : null,
            'provider_payment_ref' => is_scalar($providerPayment) ? substr((string) $providerPayment, 0, 128) : null,
            'payload_ciphertext' => Crypt::encryptString($raw), 'status' => 'PENDING', 'next_run_at' => now(),
        ]);
        return response()->json(['data' => ['accepted' => true]], 202);
    }
}
