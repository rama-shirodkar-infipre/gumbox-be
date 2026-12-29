<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\VendorController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\MasterController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Middleware\EnsureUserActive;

Route::prefix('v1')->group(function () {
    Route::post('/login', [AuthController::class, 'adminLogin'])->middleware('throttle:6,1');
    Route::post('/auth/register/customer', [AuthController::class, 'registerCustomer'])->middleware('throttle:6,1');
    Route::post('/auth/register/vendor', [AuthController::class, 'registerVendor'])->middleware('throttle:6,1');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
    Route::post('/auth/admin/login', [AuthController::class, 'adminLogin'])->middleware('throttle:6,1');
    Route::post('/auth/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,1');
    Route::post('/auth/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:6,1');
    Route::post('/webhooks/{gateway}/{context}', [WebhookController::class, 'receive'])->middleware('throttle:120,1');
    Route::middleware(['auth:sanctum', EnsureUserActive::class])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::patch('/me', [AuthController::class, 'updateMe']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me/addresses', [AddressController::class, 'index']);
        Route::post('/me/addresses', [AddressController::class, 'store']);
        Route::patch('/me/addresses/{id}', [AddressController::class, 'update'])->whereNumber('id');
        Route::get('/admin/customers', [AdminController::class, 'customers']);
        Route::get('/admin/customers/{id}/addresses', [AdminController::class, 'customerAddresses']);
        Route::get('/admin/overview', [AdminController::class, 'overview']);
        Route::get('/admin/vendors', [AdminController::class, 'vendors']);
        Route::patch('/admin/vendors/{id}/active', [VendorController::class, 'adminActive']);
        Route::get('/admin/staff', [AdminController::class, 'staff']);
        Route::get('/admin/vendors/{id}/documents', [VendorController::class, 'adminDocuments']);
        Route::get('/admin/vendors/{id}/documents/{documentId}/download', [VendorController::class, 'adminDownloadDocument'])->whereNumber('documentId');
        Route::get('/admin/rate-requests', [VendorController::class, 'adminRateRequests']);
        Route::get('/admin/plan-prices', [MasterController::class, 'planPrices']);
        Route::get('/admin/payment-policies', [MasterController::class, 'paymentPolicies']);
        Route::get('/admin/refunds', [FinanceController::class, 'refunds']);
        Route::post('/admin/customers', [AdminController::class, 'createCustomer']);
        Route::patch('/admin/customers/{id}', [AdminController::class, 'updateCustomer']);
        Route::get('/admin/audit-events', [AdminController::class, 'auditEvents']);
        Route::post('/admin/staff/invitations', [AdminController::class, 'inviteStaff']);
        Route::patch('/admin/staff/{id}/scopes', [AdminController::class, 'updateStaffScopes']);
        Route::get('/admin/bookings', [AdminController::class, 'bookings']);
        Route::get('/admin/bookings/{id}', [AdminController::class, 'bookingDetail']);
        Route::post('/admin/bookings', [BookingController::class, 'adminStore']);
        Route::get('/admin/catalog', [AdminController::class, 'catalog']);
        Route::get('/admin/subscriptions', [AdminController::class, 'subscriptions']);
        Route::get('/vendors', [VendorController::class, 'index']);
        Route::post('/vendors', [VendorController::class, 'store']);
        Route::get('/vendors/{id}', [VendorController::class, 'show']);
        Route::get('/vendors/{id}/public-profile', [VendorController::class, 'publicProfile']);
        Route::patch('/vendors/{id}/application', [VendorController::class, 'updateApplication']);
        Route::get('/vendors/{id}/coverage', [VendorController::class, 'coverage']);
        Route::patch('/vendors/{id}/coverage', [VendorController::class, 'updateCoverage']);
        Route::get('/vendors/{id}/documents', [VendorController::class, 'documents']);
        Route::post('/vendors/{id}/documents', [VendorController::class, 'uploadDocument'])->middleware('throttle:10,1');
        Route::get('/vendors/{id}/documents/{documentId}', [VendorController::class, 'downloadDocument'])->whereNumber('documentId');
        Route::post('/vendors/{id}/application/submit', [VendorController::class, 'submit']);
        Route::get('/vendors/{id}/availability', [VendorController::class, 'availability']);
        Route::patch('/vendors/{id}/availability', [VendorController::class, 'updateAvailability']);
        Route::get('/vendors/{id}/jobs', [VendorController::class, 'jobs']);
        Route::get('/vendors/{id}/earnings', [VendorController::class, 'earnings']);
        Route::get('/vendors/{id}/rate-requests', [VendorController::class, 'rateRequests']);
        Route::post('/vendors/{id}/rate-requests', [VendorController::class, 'createRateRequest']);
        Route::post('/admin/rate-requests/{id}/decision', [VendorController::class, 'decideRateRequest'])->whereNumber('id');
        Route::post('/admin/vendors/{id}/reviews', [VendorController::class, 'review']);
        Route::patch('/admin/vendors/{id}/documents/{documentId}/scan', [VendorController::class, 'markDocumentScan'])->whereNumber('documentId');
        Route::get('/availability', [BookingController::class, 'availability'])->middleware('throttle:30,1');
        Route::post('/booking-quotes', [BookingController::class, 'quote'])->middleware('throttle:20,1');
        Route::get('/bookings', [BookingController::class, 'index']);
        Route::post('/bookings', [BookingController::class, 'store']);
        Route::get('/bookings/{id}', [BookingController::class, 'show']);
        Route::post('/bookings/{id}/cancel', [BookingController::class, 'cancel']);
        Route::post('/bookings/{id}/reschedule', [BookingController::class, 'reschedule']);
        Route::post('/bookings/{id}/transitions', [BookingController::class, 'transition']);
        Route::post('/bookings/{id}/extra-charges', [BookingController::class, 'extra']);
        Route::post('/extras/{id}/decision', [BookingController::class, 'decideExtra']);
        Route::post('/bookings/{id}/rating', [BookingController::class, 'rate']);
        Route::get('/plans', [SubscriptionController::class, 'plans']);
        Route::get('/me/subscriptions', [SubscriptionController::class, 'mine']);
        Route::post('/subscription-orders', [SubscriptionController::class, 'store']);
        Route::post('/payments/checkout', [PaymentController::class, 'checkout'])->middleware('throttle:10,1');
        Route::get('/payments/{id}', [PaymentController::class, 'show']);
        Route::post('/payments/mock/{id}/capture', [PaymentController::class, 'mockCapture'])->middleware('throttle:10,1');
        Route::post('/payments/mock/{id}/fail', [PaymentController::class, 'mockFail'])->middleware('throttle:10,1');
        Route::post('/payments/mock/{id}/cancel', [PaymentController::class, 'mockCancel'])->middleware('throttle:10,1');
        Route::get('/me/notifications', [NotificationController::class, 'index']);
        Route::post('/me/notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
        Route::patch('/me/notifications/{id}', [NotificationController::class, 'read'])->whereNumber('id');
        Route::get('/admin/categories', [MasterController::class, 'categories']);
        Route::post('/admin/categories', [MasterController::class, 'createCategory']);
        Route::patch('/admin/categories/{id}', [MasterController::class, 'updateCategory'])->whereNumber('id');
        Route::get('/admin/services', [MasterController::class, 'services']);
        Route::post('/admin/services', [MasterController::class, 'createService']);
        Route::patch('/admin/services/{id}', [MasterController::class, 'updateService'])->whereNumber('id');
        Route::get('/admin/areas', [MasterController::class, 'areas']);
        Route::post('/admin/areas', [MasterController::class, 'createArea']);
        Route::patch('/admin/areas/{id}', [MasterController::class, 'updateArea'])->whereNumber('id');
        Route::get('/admin/service-prices', [MasterController::class, 'servicePrices']);
        Route::post('/admin/service-prices', [MasterController::class, 'createServicePrice']);
        Route::post('/admin/plan-prices', [MasterController::class, 'createPlanPrice']);
        Route::post('/admin/payment-policies', [MasterController::class, 'createPaymentPolicy']);
        Route::get('/admin/payments', [FinanceController::class, 'payments']);
        Route::post('/admin/refunds', [FinanceController::class, 'createRefund']);
        Route::post('/admin/refunds/{id}/approve', [FinanceController::class, 'approveRefund']);
        Route::post('/admin/refunds/{id}/mock-success', [FinanceController::class, 'mockRefundSuccess']);
        Route::get('/admin/payout-batches', [FinanceController::class, 'batches']);
        Route::post('/admin/payout-batches', [FinanceController::class, 'createBatch']);
        Route::post('/admin/payout-batches/{id}/approve', [FinanceController::class, 'approveBatch']);
        Route::post('/admin/payout-batches/{id}/mock-paid', [FinanceController::class, 'mockBatchPaid']);
    });
    Route::get('/health', fn () => response()->json(['data' => ['status' => 'ok']]));
    Route::get('/cities', fn () => response()->json(['data' => DB::table('cities')->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'time_zone'])]));
    Route::get('/service-areas', function (Request $request) {
        $validated = $request->validate(['city_id' => ['required', 'integer', 'min:1'], 'pin' => ['nullable', 'digits:6']]);
        $query = DB::table('service_areas')->join('cities', 'cities.id', '=', 'service_areas.city_id')
            ->where('cities.is_active', true)->where('service_areas.is_active', true)->where('service_areas.city_id', $validated['city_id']);
        if (!empty($validated['pin'])) { $query->where('service_areas.pin', $validated['pin']); }
        return response()->json(['data' => $query->orderBy('service_areas.name')->get(['service_areas.id', 'service_areas.city_id', 'service_areas.name', 'service_areas.pin'])]);
    });
    Route::get('/categories', fn () => response()->json(['data' => DB::table('categories')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'code', 'name'])]));
    Route::get('/services', function (Request $request) {
        $validated = $request->validate(['category_id' => ['nullable', 'integer', 'min:1'], 'query' => ['nullable', 'string', 'max:100']]);
        $query = DB::table('services')->join('categories', 'categories.id', '=', 'services.category_id')
            ->where('services.is_active', true)->where('categories.is_active', true);
        if (!empty($validated['category_id'])) { $query->where('services.category_id', $validated['category_id']); }
        if (!empty($validated['query'])) { $query->where('services.name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $validated['query']).'%'); }
        return response()->json(['data' => $query->orderBy('services.id')->limit(100)->get(['services.id', 'services.category_id', 'services.code', 'services.name', 'services.description', 'services.duration_minutes', 'services.allow_immediate'])]);
    });
    Route::get('/services/{id}', function (Request $request, int $id) {
        $input = $request->validate(['city_id' => ['nullable', 'integer', 'exists:cities,id']]);
        $service = DB::table('services')->join('categories', 'categories.id', '=', 'services.category_id')
            ->where('services.id', $id)->where('services.is_active', true)->where('categories.is_active', true)
            ->first(['services.id', 'services.code', 'services.name', 'services.description', 'services.duration_minutes',
                'services.buffer_minutes', 'services.allow_immediate', 'categories.id as category_id', 'categories.name as category']);
        abort_unless($service, 404);
        $cities = DB::table('cities')->where('is_active', true)
            ->when(isset($input['city_id']), fn ($q) => $q->where('id', $input['city_id']))->get(['id', 'name']);
        $prices = [];
        foreach ($cities as $city) {
            foreach (['REGULAR', 'PREMIUM'] as $tier) {
                $price = DB::table('service_prices')->where('service_id', $id)->where('city_id', $city->id)
                    ->where('tier', $tier)->where('effective_from', '<=', now())->orderByDesc('effective_from')->first();
                if ($price) { $prices[] = ['city_id' => $city->id, 'city' => $city->name, 'tier' => $tier, 'amount_minor' => $price->amount_minor]; }
            }
        }
        return response()->json(['data' => [...(array) $service, 'prices' => $prices]]);
    })->whereNumber('id');
});
