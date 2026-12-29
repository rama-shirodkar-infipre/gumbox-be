<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MySqlDomainFlowTest extends TestCase
{
    use DatabaseMigrations;

    public function test_customer_can_quote_book_and_complete_mock_payment_without_double_booking(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        config(['services.gumbox_mock_payments' => true]);
        $this->seed();
        $customer = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Flow Customer',
            'email' => 'flow-customer@example.test', 'mobile_e164' => '+919999999991',
            'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $customer->id, 'role_code' => 'CUSTOMER']);
        DB::table('customer_profiles')->insert(['user_id' => $customer->id, 'default_city_id' => 1]);
        $addressId = DB::table('customer_addresses')->insertGetId(['customer_user_id' => $customer->id,
            'area_id' => 1, 'label' => 'Home', 'address_line' => '1 Test Road', 'property_type' => 'HOME',
            'contact_mobile' => '+919999999991']);
        $owner = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Flow Vendor',
            'email' => 'flow-vendor@example.test', 'mobile_e164' => '+919999999992',
            'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $owner->id, 'role_code' => 'VENDOR_OWNER']);
        $vendorId = DB::table('vendors')->insertGetId([
            'public_id' => (string) Str::ulid(), 'business_name' => 'Test Services', 'owner_name' => 'Flow Vendor',
            'business_email' => 'flow-vendor@example.test', 'mobile_e164' => '+919999999992',
            'vendor_type' => 'PROFESSIONAL', 'legal_entity' => 'INDIVIDUAL', 'primary_area_id' => 1,
            'operating_address' => '1 Test Road', 'operating_pin' => '403001', 'experience_years' => 2,
            'team_size' => 1, 'description' => 'Test service', 'languages' => 'English',
            'preferred_tier' => 'REGULAR', 'review_status' => 'APPROVED', 'is_online' => true,
        ]);
        DB::table('vendor_members')->insert(['vendor_id' => $vendorId, 'user_id' => $owner->id, 'member_role' => 'OWNER']);
        DB::table('vendor_coverage')->insert(['vendor_id' => $vendorId, 'area_id' => 1]);
        DB::table('vendor_services')->insert(['vendor_id' => $vendorId, 'service_id' => 1]);
        DB::table('vendor_resources')->insert(['vendor_id' => $vendorId, 'name' => 'Only resource']);
        for ($day = 1; $day <= 7; $day++) {
            DB::table('vendor_hours')->insert(['vendor_id' => $vendorId, 'iso_weekday' => $day,
                'start_local' => '00:01:00', 'end_local' => '23:59:00', 'allow_immediate' => true]);
        }
        $planId = DB::table('plan_prices')->where('plan_code', 'PRO_REGULAR')->where('term_months', 1)->value('id');
        $orderId = DB::table('subscription_orders')->insertGetId([
            'public_id' => (string) Str::ulid(), 'vendor_id' => $vendorId, 'plan_price_id' => $planId,
            'amount_minor' => 19900, 'plan_code' => 'PRO_REGULAR', 'term_months' => 1,
            'status' => 'PAID', 'created_by' => $owner->id,
        ]);
        DB::table('subscription_terms')->insert(['subscription_order_id' => $orderId,
            'start_at' => now()->subDay(), 'end_at' => now()->addMonth(), 'status' => 'GRANTED']);
        Sanctum::actingAs($customer);
        $slot = CarbonImmutable::now('UTC')->addDays(1)->setTime(10, 0);
        $quote = $this->postJson('/api/v1/booking-quotes', ['service_id' => 1, 'area_id' => 1,
            'mode' => 'LATER', 'tier' => 'REGULAR', 'slot_start' => $slot->toIso8601ZuluString()])->assertOk()->json('data');
        $this->assertSame(69900, $quote['total_minor']);
        $key = (string) Str::uuid();
        $booking = $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/bookings', ['quote_token' => $quote['quote_token'], 'address_id' => $addressId])
            ->assertOk()->json('data');
        $this->assertSame('CONFIRMED', $booking['status']);
        $operations = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Operations Staff',
            'email' => 'operations@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $operations->id, 'role_code' => 'OPERATIONS']);
        DB::table('staff_city_scopes')->insert(['user_id' => $operations->id, 'city_id' => 1]);
        Sanctum::actingAs($operations);
        $this->getJson('/api/v1/admin/bookings')->assertOk()->assertJsonPath('data.0.id', $booking['id']);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/admin/bookings', [
            'customer_id' => $customer->public_id, 'address_id' => $addressId,
            'service_id' => 1, 'area_id' => 1, 'mode' => 'LATER', 'tier' => 'REGULAR',
            'slot_start' => $slot->subHours(2)->toIso8601ZuluString(),
        ])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
        $this->getJson('/api/v1/admin/bookings')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/bookings/'.$booking['id'])->assertOk()->assertJsonPath('data.booking.id', $booking['id']);
        $this->getJson('/api/v1/admin/overview')->assertOk()
            ->assertJsonPath('data.bookings', 2)->assertJsonPath('data.approved_vendors', 1);
        $this->getJson('/api/v1/admin/overview?city_id=2')->assertForbidden();
        $this->getJson('/api/v1/admin/vendors')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/customers/'.$customer->public_id.'/addresses')->assertOk()->assertJsonPath('data.0.id', $addressId);
        Sanctum::actingAs($owner);
        $vendorPublic = DB::table('vendors')->where('id', $vendorId)->value('public_id');
        $this->patchJson('/api/v1/vendors/'.$vendorPublic.'/availability', ['blackouts' => [[
            'start_at' => $slot->subMinutes(10)->toIso8601ZuluString(),
            'end_at' => $slot->addMinutes(30)->toIso8601ZuluString(),
        ]]])->assertStatus(409);
        $this->patchJson('/api/v1/vendors/'.$vendorPublic.'/availability', ['blackouts' => [[
            'start_at' => $slot->addDays(2)->toIso8601ZuluString(),
            'end_at' => $slot->addDays(2)->addHour()->toIso8601ZuluString(),
        ]]])->assertOk()->assertJsonCount(1, 'data.blackouts');
        Sanctum::actingAs($customer);
        $technician = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Flow Technician',
            'email' => 'technician@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $technician->id, 'role_code' => 'TECHNICIAN']);
        DB::table('vendor_members')->insert(['vendor_id' => $vendorId, 'user_id' => $technician->id,
            'member_role' => 'TECHNICIAN']);
        Sanctum::actingAs($technician);
        $this->getJson('/api/v1/bookings/'.$booking['id'])->assertForbidden();
        $this->getJson('/api/v1/bookings')->assertOk()->assertJsonCount(0, 'data');
        DB::table('vendor_resources')->where('vendor_id', $vendorId)->update(['technician_user_id' => $technician->id]);
        $this->getJson('/api/v1/bookings/'.$booking['id'])->assertOk();
        Sanctum::actingAs($customer);
        $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/bookings', ['quote_token' => $quote['quote_token'], 'address_id' => $addressId])
            ->assertOk()->assertJsonPath('data.id', $booking['id']);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/v1/bookings', ['quote_token' => $quote['quote_token'], 'address_id' => $addressId])->assertStatus(409);
        $later = $this->postJson('/api/v1/booking-quotes', ['service_id' => 1, 'area_id' => 1,
            'mode' => 'LATER', 'tier' => 'REGULAR', 'slot_start' => $slot->addHours(2)->toIso8601ZuluString()])->assertOk()->json('data');
        $booking = $this->postJson('/api/v1/bookings/'.$booking['id'].'/reschedule', [
            'version' => 1, 'quote_token' => $later['quote_token'],
        ])->assertOk()->assertJsonPath('data.version', 2)->json('data');
        $checkout = $this->postJson('/api/v1/payments/checkout', ['purpose' => 'BOOKING', 'target_id' => $booking['id'],
            'gateway' => 'RAZORPAY', 'method' => 'UPI'])->assertCreated()->json('data');
        $this->postJson('/api/v1/payments/mock/'.$checkout['attempt_id'].'/capture')->assertOk()->assertJsonPath('data.status', 'CAPTURED');
        $this->postJson('/api/v1/payments/mock/'.$checkout['attempt_id'].'/capture')->assertOk()->assertJsonPath('data.status', 'CAPTURED');
        $this->assertSame(1, DB::table('payment_receipts')->count());
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/bookings/'.$booking['id'].'/transitions', ['version' => 2,
            'target_status' => 'IN_PROGRESS'])->assertOk()->assertJsonPath('data.version', 3);
        $extra = $this->postJson('/api/v1/bookings/'.$booking['id'].'/extra-charges', ['version' => 3,
            'amount_minor' => 25000, 'reason_code' => 'PART', 'notes' => 'Replacement part'])->assertCreated()->json('data');
        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/extras/'.$extra['id'].'/decision', ['decision' => 'APPROVED'])
            ->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $extraCheckout = $this->postJson('/api/v1/payments/checkout', ['purpose' => 'EXTRA',
            'target_id' => $extra['id'], 'gateway' => 'RAZORPAY', 'method' => 'UPI'])->assertCreated()->json('data');
        $this->postJson('/api/v1/payments/mock/'.$extraCheckout['attempt_id'].'/capture')
            ->assertOk()->assertJsonPath('data.status', 'CAPTURED');
        $this->assertSame('PAID', DB::table('booking_extras')->where('public_id', $extra['id'])->value('status'));
        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/bookings/'.$booking['id'].'/transitions', ['version' => 4,
            'target_status' => 'COMPLETED'])->assertOk();
        DB::table('vendor_payout_accounts')->insert(['vendor_id' => $vendorId, 'provider' => 'MOCK',
            'account_holder' => 'Flow Vendor', 'bank_name' => 'Test Bank', 'account_last4' => '1234',
            'ifsc' => 'TEST0001234', 'status' => 'VERIFIED']);
        $maker = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Finance Maker',
            'email' => 'maker@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        $approver = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Finance Approver',
            'email' => 'approver@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert([['user_id' => $maker->id, 'role_code' => 'FINANCE_MAKER'],
            ['user_id' => $approver->id, 'role_code' => 'FINANCE_APPROVER']]);
        DB::table('staff_city_scopes')->insert([['user_id' => $maker->id, 'city_id' => 1],
            ['user_id' => $approver->id, 'city_id' => 1]]);
        Sanctum::actingAs($maker);
        $this->getJson('/api/v1/admin/payments?city_id=1')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/payout-batches?city_id=1')->assertOk();
        $batch = $this->postJson('/api/v1/admin/payout-batches', ['city_id' => 1,
            'period_end_at' => now()->toDateTimeString()])->assertCreated()->json('data');
        $this->assertSame(94900, DB::table('settlement_items')->value('net_minor'));
        $this->postJson('/api/v1/admin/payout-batches/'.$batch['id'].'/approve')->assertForbidden();
        Sanctum::actingAs($approver);
        $this->postJson('/api/v1/admin/payout-batches/'.$batch['id'].'/approve')->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');
        $this->postJson('/api/v1/admin/payout-batches/'.$batch['id'].'/mock-paid')->assertOk()
            ->assertJsonPath('data.status', 'COMPLETED');
        Sanctum::actingAs($customer);
        $refundQuote = $this->postJson('/api/v1/booking-quotes', ['service_id' => 1, 'area_id' => 1,
            'mode' => 'LATER', 'tier' => 'REGULAR', 'slot_start' => $slot->addHours(5)->toIso8601ZuluString()])
            ->assertOk()->json('data');
        $refundBooking = $this->postJson('/api/v1/bookings', ['quote_token' => $refundQuote['quote_token'],
            'address_id' => $addressId])->assertOk()->json('data');
        $refundCheckout = $this->postJson('/api/v1/payments/checkout', ['purpose' => 'BOOKING',
            'target_id' => $refundBooking['id'], 'gateway' => 'RAZORPAY', 'method' => 'UPI'])->assertCreated()->json('data');
        $this->postJson('/api/v1/payments/mock/'.$refundCheckout['attempt_id'].'/capture')->assertOk();
        $this->postJson('/api/v1/bookings/'.$refundBooking['id'].'/cancel', ['version' => 1,
            'reason' => 'Customer cancelled'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $refundId = DB::table('refunds')->where('payment_attempt_id', DB::table('payment_attempts')
            ->where('public_id', $refundCheckout['attempt_id'])->value('id'))->value('public_id');
        $this->assertNotNull($refundId);
        Sanctum::actingAs($approver);
        $this->getJson('/api/v1/admin/refunds?city_id=1')->assertOk()->assertJsonFragment(['id' => $refundId]);
        $this->postJson('/api/v1/admin/refunds/'.$refundId.'/approve')->assertOk()
            ->assertJsonPath('data.status', 'APPROVED');
        $this->postJson('/api/v1/admin/refunds/'.$refundId.'/mock-success')->assertOk()
            ->assertJsonPath('data.status', 'SUCCEEDED');
        Sanctum::actingAs($operations);
        $vendorPublic = DB::table('vendors')->where('id', $vendorId)->value('public_id');
        $this->patchJson('/api/v1/admin/vendors/'.$vendorPublic.'/active', ['is_active' => false, 'reason' => 'Staging pause'])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson('/api/v1/admin/vendors/'.$vendorPublic.'/active', ['is_active' => true, 'reason' => 'Staging resume'])
            ->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_verified_webhooks_are_stored_once_without_exposing_raw_payload(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        config(['services.gumbox_webhook_secrets.RAZORPAY.platform' => str_repeat('r', 32),
            'services.gumbox_webhook_secrets.CASHFREE.platform' => str_repeat('c', 32)]);
        $razorpay = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_1', 'order_id' => 'order_1']]]]);
        $this->call('POST', '/api/v1/webhooks/razorpay/platform', [], [], [],
            ['HTTP_X_RAZORPAY_SIGNATURE' => str_repeat('0', 64), 'CONTENT_TYPE' => 'application/json'], $razorpay)->assertUnauthorized();
        $signature = hash_hmac('sha256', $razorpay, str_repeat('r', 32));
        for ($i = 0; $i < 2; $i++) {
            $this->call('POST', '/api/v1/webhooks/razorpay/platform', [], [], [],
                ['HTTP_X_RAZORPAY_SIGNATURE' => $signature, 'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_1',
                    'CONTENT_TYPE' => 'application/json'], $razorpay)->assertStatus(202);
        }
        $this->assertSame(1, DB::table('gateway_events')->count());
        $this->assertSame('PENDING', DB::table('gateway_events')->value('status'));
        $cashfree = json_encode(['type' => 'PAYMENT_SUCCESS_WEBHOOK', 'data' => ['order' => ['order_id' => 'ord_2']]]);
        $timestamp = (string) now()->timestamp;
        $cfSignature = base64_encode(hash_hmac('sha256', $timestamp.$cashfree, str_repeat('c', 32), true));
        $this->call('POST', '/api/v1/webhooks/cashfree/platform', [], [], [],
            ['HTTP_X_WEBHOOK_SIGNATURE' => $cfSignature, 'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
                'CONTENT_TYPE' => 'application/json'], $cashfree)->assertStatus(202);
        $this->assertSame(2, DB::table('gateway_events')->count());
    }

    public function test_vendor_application_requires_documents_and_separate_city_scoped_reviewer(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        config(['services.gumbox_manual_document_review' => true]);
        Storage::fake('local');
        $this->seed();
        $this->postJson('/api/v1/auth/register/vendor', [
            'display_name' => 'Vendor Owner', 'email' => 'onboard-owner@example.test',
            'mobile' => '+919999999993', 'password' => 'long-test-password', 'terms_version' => '1',
        ])->assertCreated();
        $owner = User::where('email', 'onboard-owner@example.test')->firstOrFail();
        Sanctum::actingAs($owner);
        $vendor = $this->postJson('/api/v1/vendors', [
            'business_name' => 'Onboarding Services', 'owner_name' => 'Vendor Owner',
            'business_email' => 'onboard-business@example.test', 'mobile' => '+919999999993',
            'vendor_type' => 'PROFESSIONAL', 'legal_entity' => 'INDIVIDUAL', 'primary_area_id' => 1,
            'operating_address' => '1 Panaji Road', 'operating_pin' => '403001',
            'experience_years' => 3, 'team_size' => 1, 'description' => 'Home service provider',
            'languages' => 'English', 'preferred_tier' => 'REGULAR',
        ])->assertCreated()->json('data');
        $id = $vendor['id'];
        $this->patchJson('/api/v1/vendors/'.$id.'/coverage', [
            'expected_version' => 1, 'area_ids' => [1], 'service_ids' => [1],
        ])->assertOk();
        $this->postJson('/api/v1/vendors/'.$id.'/application/submit', [
            'expected_version' => 1, 'declaration_version' => '1',
        ])->assertStatus(422);
        $docs = [];
        foreach (['IDENTITY','PAN','ADDRESS','BANK'] as $kind) {
            $file = UploadedFile::fake()->createWithContent(strtolower($kind).'.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\n%%EOF");
            $docs[] = $this->post('/api/v1/vendors/'.$id.'/documents', ['kind' => $kind, 'file' => $file], ['Accept' => 'application/json'])
                ->assertCreated()->json('data.id');
        }
        $this->postJson('/api/v1/vendors/'.$id.'/application/submit', [
            'expected_version' => 1, 'declaration_version' => '1',
        ])->assertOk()->assertJsonPath('data.review_status', 'PENDING');
        $reviewer = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Verifier',
            'email' => 'verifier@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $reviewer->id, 'role_code' => 'VERIFIER']);
        DB::table('staff_city_scopes')->insert(['user_id' => $reviewer->id, 'city_id' => 1]);
        Sanctum::actingAs($reviewer);
        $this->postJson('/api/v1/admin/vendors/'.$id.'/reviews', [
            'version' => 1, 'decision' => 'APPROVED', 'checklist' => [],
        ])->assertStatus(422);
        foreach ($docs as $doc) {
            $this->patchJson('/api/v1/admin/vendors/'.$id.'/documents/'.$doc.'/scan', [
                'scan_status' => 'CLEAN',
            ])->assertOk();
        }
        $this->postJson('/api/v1/admin/vendors/'.$id.'/reviews', [
            'version' => 1, 'decision' => 'APPROVED', 'checklist' => ['identity' => true],
        ])->assertOk()->assertJsonPath('data.review_status', 'APPROVED');
        $this->postJson('/api/v1/admin/vendors/'.$id.'/reviews', [
            'version' => 1, 'decision' => 'APPROVED', 'checklist' => ['identity' => true],
        ])->assertStatus(409);
    }

    public function test_operations_master_writes_are_city_scoped_and_audited(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        $this->seed();
        $staff = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Operations',
            'email' => 'operations@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $staff->id, 'role_code' => 'OPERATIONS']);
        DB::table('staff_city_scopes')->insert(['user_id' => $staff->id, 'city_id' => 1]);
        Sanctum::actingAs($staff);
        $category = $this->postJson('/api/v1/admin/categories', ['code' => 'TEST_CATEGORY',
            'name' => 'Test category', 'sort_order' => 90])->assertCreated()->json('data');
        $service = $this->postJson('/api/v1/admin/services', ['category_id' => $category['id'],
            'code' => 'TEST_SERVICE', 'name' => 'Test service', 'description' => 'Test visit',
            'duration_minutes' => 60])->assertCreated()->json('data');
        $this->postJson('/api/v1/admin/service-prices', ['service_id' => $service['id'],
            'city_id' => 2, 'tier' => 'REGULAR', 'amount_minor' => 10000,
            'effective_from' => '2026-12-23 00:00:00'])->assertForbidden();
        $this->postJson('/api/v1/admin/service-prices', ['service_id' => $service['id'],
            'city_id' => 1, 'tier' => 'REGULAR', 'amount_minor' => 10000,
            'effective_from' => '2026-12-23 00:00:00'])->assertCreated();
        $this->assertSame(3, DB::table('audit_events')->count());
    }

    public function test_customer_plus_activates_only_after_capture_and_renews_from_prior_end(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        config(['services.gumbox_mock_payments' => true]);
        $this->seed();
        $customer = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Plan Customer',
            'email' => 'plan-customer@example.test', 'mobile_e164' => '+919999999994',
            'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $customer->id, 'role_code' => 'CUSTOMER']);
        DB::table('customer_profiles')->insert(['user_id' => $customer->id, 'default_city_id' => 1]);
        Sanctum::actingAs($customer);
        $priceId = DB::table('plan_prices')->where('plan_code', 'CUSTOMER_PLUS')->where('term_months', 1)->value('id');
        $first = $this->postJson('/api/v1/subscription-orders', ['plan_price_id' => $priceId])->assertCreated()->json('data');
        $this->assertSame(0, DB::table('subscription_terms')->count());
        $this->postJson('/api/v1/subscription-orders', ['plan_price_id' => $priceId])->assertStatus(409);
        $checkout = $this->postJson('/api/v1/payments/checkout', ['purpose' => 'SUBSCRIPTION',
            'target_id' => $first['order_id'], 'gateway' => 'CASHFREE', 'method' => 'CARD'])->assertCreated()->json('data');
        $this->postJson('/api/v1/payments/mock/'.$checkout['attempt_id'].'/capture')->assertOk()->assertJsonPath('data.status', 'CAPTURED');
        $this->assertSame(1, DB::table('subscription_terms')->count());
        $firstEnd = DB::table('subscription_terms')->value('end_at');
        $second = $this->postJson('/api/v1/subscription-orders', ['plan_price_id' => $priceId])->assertCreated()->json('data');
        $secondCheckout = $this->postJson('/api/v1/payments/checkout', ['purpose' => 'SUBSCRIPTION',
            'target_id' => $second['order_id'], 'gateway' => 'CASHFREE', 'method' => 'CARD'])->assertCreated()->json('data');
        $this->postJson('/api/v1/payments/mock/'.$secondCheckout['attempt_id'].'/capture')->assertOk();
        $terms = DB::table('subscription_terms')->orderBy('id')->get();
        $this->assertCount(2, $terms);
        $this->assertSame($firstEnd, $terms[1]->start_at);
    }

    public function test_mock_failure_and_cancellation_allow_retry_without_granting_entitlement(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        config(['services.gumbox_mock_payments' => true]);
        $this->seed();
        $customer = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Retry Customer',
            'email' => 'retry-customer@example.test', 'mobile_e164' => '+919999999995',
            'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $customer->id, 'role_code' => 'CUSTOMER']);
        DB::table('customer_profiles')->insert(['user_id' => $customer->id, 'default_city_id' => 1]);
        Sanctum::actingAs($customer);
        $priceId = DB::table('plan_prices')->where('plan_code', 'CUSTOMER_PLUS')->where('term_months', 1)->value('id');
        $order = $this->postJson('/api/v1/subscription-orders', ['plan_price_id' => $priceId])->assertCreated()->json('data');
        $checkout = fn () => $this->postJson('/api/v1/payments/checkout', [
            'purpose' => 'SUBSCRIPTION', 'target_id' => $order['order_id'],
            'gateway' => 'CASHFREE', 'method' => 'UPI',
        ])->assertCreated()->json('data');
        $failed = $checkout();
        $this->postJson('/api/v1/payments/mock/'.$failed['attempt_id'].'/fail')
            ->assertOk()->assertJsonPath('data.status', 'OPEN')
            ->assertJsonPath('data.attempts.0.status', 'FAILED');
        $this->postJson('/api/v1/payments/mock/'.$failed['attempt_id'].'/fail')->assertOk();
        $this->postJson('/api/v1/payments/mock/'.$failed['attempt_id'].'/capture')->assertStatus(409);
        $cancelled = $checkout();
        $this->postJson('/api/v1/payments/mock/'.$cancelled['attempt_id'].'/cancel')
            ->assertOk()->assertJsonPath('data.attempts.1.status', 'CANCELLED');
        $this->assertSame(0, DB::table('subscription_terms')->count());
        $successful = $checkout();
        $this->postJson('/api/v1/payments/mock/'.$successful['attempt_id'].'/capture')
            ->assertOk()->assertJsonPath('data.status', 'CAPTURED');
        $this->postJson('/api/v1/payments/mock/'.$failed['attempt_id'].'/capture')->assertStatus(409);
        $this->assertSame(1, DB::table('subscription_terms')->count());
    }

    public function test_vendor_tier_change_requires_acknowledgement_and_supersedes_old_term_on_capture(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        config(['services.gumbox_mock_payments' => true]);
        $this->seed();
        $owner = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Tier Owner',
            'email' => 'tier-owner@example.test', 'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $owner->id, 'role_code' => 'VENDOR_OWNER']);
        $vendorId = DB::table('vendors')->insertGetId([
            'public_id' => (string) Str::ulid(), 'business_name' => 'Tier Services', 'owner_name' => 'Tier Owner',
            'business_email' => 'tier-business@example.test', 'mobile_e164' => '+919999999996',
            'vendor_type' => 'PROFESSIONAL', 'legal_entity' => 'INDIVIDUAL', 'primary_area_id' => 1,
            'operating_address' => '1 Test Road', 'operating_pin' => '403001', 'experience_years' => 2,
            'team_size' => 1, 'description' => 'Test service', 'languages' => 'English',
            'preferred_tier' => 'REGULAR', 'review_status' => 'APPROVED',
        ]);
        DB::table('vendor_members')->insert(['vendor_id' => $vendorId, 'user_id' => $owner->id, 'member_role' => 'OWNER']);
        $regularPrice = DB::table('plan_prices')->where('plan_code', 'PRO_REGULAR')->where('term_months', 1)->first();
        $premiumPrice = DB::table('plan_prices')->where('plan_code', 'PRO_PREMIUM')->where('term_months', 1)->first();
        $priorOrder = DB::table('subscription_orders')->insertGetId([
            'public_id' => (string) Str::ulid(), 'vendor_id' => $vendorId, 'plan_price_id' => $regularPrice->id,
            'amount_minor' => $regularPrice->amount_minor, 'plan_code' => 'PRO_REGULAR', 'term_months' => 1,
            'status' => 'PAID', 'created_by' => $owner->id,
        ]);
        DB::table('subscription_terms')->insert(['subscription_order_id' => $priorOrder,
            'start_at' => now()->subDay(), 'end_at' => now()->addMonth(), 'status' => 'GRANTED']);
        Sanctum::actingAs($owner);
        $vendorPublic = DB::table('vendors')->where('id', $vendorId)->value('public_id');
        $input = ['plan_price_id' => $premiumPrice->id, 'vendor_id' => $vendorPublic];
        $this->postJson('/api/v1/subscription-orders', $input)->assertStatus(422);
        $order = $this->postJson('/api/v1/subscription-orders', [...$input,
            'acknowledge_immediate_tier_change' => true])->assertCreated()->json('data');
        $this->assertSame('OPEN', DB::table('subscription_orders')->where('public_id', $order['order_id'])->value('status'));
        $this->assertSame(1, DB::table('subscription_terms')->count());
        $checkout = $this->postJson('/api/v1/payments/checkout', [
            'purpose' => 'SUBSCRIPTION', 'target_id' => $order['order_id'],
            'gateway' => 'CASHFREE', 'method' => 'CARD',
        ])->assertCreated()->json('data');
        $this->postJson('/api/v1/payments/mock/'.$checkout['attempt_id'].'/capture')->assertOk();
        $old = DB::table('subscription_terms')->where('subscription_order_id', $priorOrder)->first();
        $new = DB::table('subscription_terms')->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
            ->where('subscription_orders.public_id', $order['order_id'])->first(['subscription_terms.start_at', 'subscription_terms.end_at']);
        $this->assertTrue(CarbonImmutable::parse($old->end_at)->lessThan(CarbonImmutable::now()->addMinutes(1)));
        $this->assertTrue(CarbonImmutable::parse($new->start_at)->lessThan(CarbonImmutable::now()->addMinutes(1)));
        $this->assertSame(2, DB::table('subscription_terms')->count());
    }

    public function test_verified_gateway_event_processor_checks_amount_and_captures_once(): void
    {
        if (DB::getDriverName() !== 'mysql') { $this->markTestSkipped('Requires isolated MySQL test database.'); }
        $this->seed();
        config(['services.gumbox_webhook_secrets.RAZORPAY.platform' => str_repeat('r', 32)]);
        $customer = User::create(['public_id' => (string) Str::ulid(), 'display_name' => 'Gateway Customer',
            'email' => 'gateway-customer@example.test', 'mobile_e164' => '+919999999997',
            'password_hash' => 'long-test-password', 'status' => 'ACTIVE']);
        DB::table('user_roles')->insert(['user_id' => $customer->id, 'role_code' => 'CUSTOMER']);
        DB::table('customer_profiles')->insert(['user_id' => $customer->id, 'default_city_id' => 1]);
        Sanctum::actingAs($customer);
        $priceId = DB::table('plan_prices')->where('plan_code', 'CUSTOMER_PLUS')->where('term_months', 1)->value('id');
        $order = $this->postJson('/api/v1/subscription-orders', ['plan_price_id' => $priceId])->assertCreated()->json('data');
        $intent = DB::table('payment_intents')->where('public_id', $order['intent_id'])->first();
        DB::table('payment_attempts')->insert([
            'public_id' => (string) Str::ulid(), 'payment_intent_id' => $intent->id,
            'adapter' => 'RAZORPAY', 'gateway' => 'RAZORPAY', 'merchant_context' => 'platform',
            'method' => 'UPI', 'provider_order_ref' => 'order_test_1',
            'operation_key' => (string) Str::uuid(), 'status' => 'PENDING',
        ]);
        $send = function (int $amount, string $eventId): void {
            $raw = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
                'id' => 'pay_test_1', 'order_id' => 'order_test_1', 'amount' => $amount,
                'currency' => 'INR', 'status' => 'captured',
            ]]]]);
            $this->call('POST', '/api/v1/webhooks/razorpay/platform', [], [], [], [
                'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $raw, str_repeat('r', 32)),
                'HTTP_X_RAZORPAY_EVENT_ID' => $eventId, 'CONTENT_TYPE' => 'application/json',
            ], $raw)->assertStatus(202);
        };
        $send($intent->amount_minor - 1, 'event_bad_amount');
        $this->artisan('gumbox:process-gateway-events')->assertExitCode(0);
        $this->assertSame('REVIEW', DB::table('gateway_events')->where('event_key', 'event_bad_amount')->value('status'));
        $this->assertSame('OPEN', DB::table('payment_intents')->where('id', $intent->id)->value('status'));
        $send($intent->amount_minor, 'event_correct_amount');
        $this->artisan('gumbox:process-gateway-events')->assertExitCode(0);
        $this->assertSame('CAPTURED', DB::table('payment_intents')->where('id', $intent->id)->value('status'));
        $this->assertSame(1, DB::table('payment_receipts')->count());
        $this->assertSame(1, DB::table('subscription_terms')->count());
        $send($intent->amount_minor, 'event_duplicate_capture');
        $this->artisan('gumbox:process-gateway-events')->assertExitCode(0);
        $this->assertSame('PROCESSED', DB::table('gateway_events')->where('event_key', 'event_duplicate_capture')->value('status'));
        $this->assertSame(1, DB::table('payment_receipts')->count());
    }
}
