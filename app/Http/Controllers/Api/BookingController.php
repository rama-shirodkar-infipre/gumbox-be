<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BookingController extends Controller
{
    private function customer(Request $request): void
    {
        abort_unless(DB::table('customer_profiles')->where('user_id', $request->user()->id)->exists(), 403);
    }

    private function option(int $serviceId, int $areaId, string $tier, string $mode, CarbonImmutable $slot, ?int $ignoreBookingId = null): ?array
    {
        $service = DB::table('services')->join('categories', 'categories.id', '=', 'services.category_id')
            ->where('services.id', $serviceId)->where('services.is_active', true)->where('categories.is_active', true)
            ->first(['services.id','services.name','services.duration_minutes','services.buffer_minutes','services.allow_immediate']);
        $area = DB::table('service_areas')->join('cities', 'cities.id', '=', 'service_areas.city_id')
            ->where('service_areas.id', $areaId)->where('service_areas.is_active', true)->where('cities.is_active', true)
            ->first(['service_areas.id','service_areas.city_id','cities.time_zone']);
        if (!$service || !$area || ($mode === 'NOW' && !$service->allow_immediate)) { return null; }
        $price = DB::table('service_prices')->where('service_id', $serviceId)->where('city_id', $area->city_id)
            ->where('tier', $tier)->where('effective_from', '<=', now())->orderByDesc('effective_from')->first();
        $policy = DB::table('payment_policies')->where('city_id', $area->city_id)->where('effective_from', '<=', now())
            ->orderByDesc('effective_from')->first();
        if (!$price || !$policy) { return null; }
        $end = $slot->addMinutes($service->duration_minutes + $service->buffer_minutes);
        $local = $slot->setTimezone($area->time_zone);
        if ($slot->addMinutes($service->duration_minutes)->setTimezone($area->time_zone)->toDateString() !== $local->toDateString()) { return null; }
        $weekday = $local->dayOfWeekIso;
        $time = $local->format('H:i:s');
        $localEnd = $slot->addMinutes($service->duration_minutes)->setTimezone($area->time_zone)->format('H:i:s');
        $candidates = DB::table('vendors')->join('vendor_coverage', 'vendor_coverage.vendor_id', '=', 'vendors.id')
            ->join('vendor_services', 'vendor_services.vendor_id', '=', 'vendors.id')
            ->join('vendor_hours', 'vendor_hours.vendor_id', '=', 'vendors.id')
            ->join('vendor_resources', 'vendor_resources.vendor_id', '=', 'vendors.id')
            ->where('vendor_coverage.area_id', $areaId)->where('vendor_services.service_id', $serviceId)
            ->where('vendor_services.is_active', true)->where('vendor_resources.is_active', true)
            ->where('vendors.review_status', 'APPROVED')->where('vendors.is_active', true)->where('vendors.is_online', true)
            ->where('vendor_hours.iso_weekday', $weekday)->where('vendor_hours.start_local', '<=', $time)
            ->where('vendor_hours.end_local', '>=', $localEnd);
        if ($mode === 'NOW') { $candidates->where('vendor_hours.allow_immediate', true); }
        foreach ($candidates->orderBy('vendors.id')->orderBy('vendor_resources.id')->limit(100)
            ->get(['vendors.id as vendor_id','vendors.public_id as vendor_public_id','vendors.business_name', 'vendor_resources.id as resource_id']) as $v) {
            $activePlan = DB::table('subscription_terms')->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
                ->where('subscription_orders.vendor_id', $v->vendor_id)->where('subscription_terms.status', 'GRANTED')
                ->where('subscription_terms.start_at', '<=', $slot)->where('subscription_terms.end_at', '>', $slot)
                ->where('subscription_orders.plan_code', 'like', '%'.($tier === 'PREMIUM' ? 'PREMIUM' : 'REGULAR'))->exists();
            if (!$activePlan) { continue; }
            if (DB::table('vendor_blackouts')->where('vendor_id', $v->vendor_id)
                ->where(function ($q) use ($v) { $q->whereNull('resource_id')->orWhere('resource_id', $v->resource_id); })
                ->where('start_at', '<', $end)->where('end_at', '>', $slot)->exists()) { continue; }
            if (DB::table('bookings')->where('resource_id', $v->resource_id)
                ->whereIn('status', ['CONFIRMED','EN_ROUTE','IN_PROGRESS'])
                ->when($ignoreBookingId, fn ($q) => $q->where('id', '<>', $ignoreBookingId))
                ->where('scheduled_start_at', '<', $end)->where('occupied_until', '>', $slot)->exists()) { continue; }
            return [
                'service' => $service, 'area' => $area, 'price' => $price, 'policy' => $policy,
                'vendor' => $v, 'slot' => $slot, 'end' => $end,
            ];
        }
        return null;
    }

    private function vendorRatingStats(int $vendorId): array
    {
        $agg = DB::table('booking_ratings')
            ->join('bookings', 'bookings.id', '=', 'booking_ratings.booking_id')
            ->where('bookings.vendor_id', $vendorId)
            ->selectRaw('COUNT(*) as cnt, AVG(booking_ratings.score) as avg_score')
            ->first();
        $cnt = (int) ($agg->cnt ?? 0);
        return [
            'avg_rating' => $cnt > 0 ? round((float) $agg->avg_score, 1) : null,
            'review_count' => $cnt,
        ];
    }

    public function availability(Request $request): JsonResponse
    {
        $this->customer($request);
        $data = $request->validate([
            'service_id' => ['required','integer'], 'area_id' => ['required','integer'],
            'mode' => ['required', Rule::in(['NOW','LATER'])], 'tier' => ['required', Rule::in(['REGULAR','PREMIUM'])],
            'slot_start' => ['required_if:mode,LATER','nullable','date'],
        ]);
        $slots = $this->findSlots($data);
        return response()->json(['data' => array_map(function ($o) {
            $stats = $this->vendorRatingStats((int) $o['vendor']->vendor_id);
            return [
                'slot_start' => $o['slot']->toIso8601ZuluString(),
                'vendor_id' => $o['vendor']->vendor_public_id,
                'vendor_name' => $o['vendor']->business_name,
                'vendor_avg_rating' => $stats['avg_rating'],
                'vendor_review_count' => $stats['review_count'],
                'amount_minor' => $o['price']->amount_minor,
            ];
        }, $slots)]);
    }

    private function findSlots(array $data): array
    {
        $now = CarbonImmutable::now('UTC');
        if ($data['mode'] === 'LATER') {
            $slot = CarbonImmutable::parse($data['slot_start'])->setTimezone('UTC');
            abort_unless($slot->greaterThan($now->addMinutes(15)) && $slot->lessThanOrEqualTo($now->addDays(30)), 422, 'Slot must be 15 minutes to 30 days ahead.');
            $o = $this->option($data['service_id'], $data['area_id'], $data['tier'], 'LATER', $slot);
            return $o ? [$o] : [];
        }
        $start = $now->addMinutes(15)->startOfMinute();
        $start = $start->addMinutes((15 - $start->minute % 15) % 15);
        $options = [];
        for ($i = 0; $i < 8; $i++) {
            $candidate = $start->addMinutes($i * 15);
            if ($candidate->greaterThan($now->addHours(2))) { break; }
            $o = $this->option($data['service_id'], $data['area_id'], $data['tier'], 'NOW', $candidate);
            if ($o) { $options[] = $o; }
            if (count($options) >= 3) { break; }
        }
        return $options;
    }

    public function quote(Request $request): JsonResponse
    {
        $this->customer($request);
        $data = $request->validate([
            'service_id' => ['required','integer'], 'area_id' => ['required','integer'],
            'mode' => ['required', Rule::in(['NOW','LATER'])], 'tier' => ['required', Rule::in(['REGULAR','PREMIUM'])],
            'slot_start' => ['required_if:mode,LATER','nullable','date'],
        ]);
        $option = $this->findSlots($data)[0] ?? null;
        abort_unless($option, 409, 'No eligible vendor or slot is available.');
        $discount = $this->discountForCustomer($request->user()->id, $data['tier'], $option['price']->amount_minor);
        $expires = CarbonImmutable::now('UTC')->addMinutes(2);
        $token = Crypt::encryptString(json_encode([
            'user_id' => $request->user()->id, 'service_id' => $data['service_id'], 'area_id' => $data['area_id'],
            'mode' => $data['mode'], 'tier' => $data['tier'], 'slot_start' => $option['slot']->toIso8601ZuluString(),
            'vendor_id' => $option['vendor']->vendor_id, 'resource_id' => $option['vendor']->resource_id,
            'price_id' => $option['price']->id, 'policy_id' => $option['policy']->id,
            'base_minor' => $option['price']->amount_minor, 'discount_minor' => $discount,
            'expires_at' => $expires->timestamp,
        ]));
        $stats = $this->vendorRatingStats((int) $option['vendor']->vendor_id);
        return response()->json(['data' => [
            'quote_token' => $token, 'expires_at' => $expires->toIso8601ZuluString(),
            'vendor_id' => $option['vendor']->vendor_public_id, 'vendor_name' => $option['vendor']->business_name,
            'vendor_avg_rating' => $stats['avg_rating'], 'vendor_review_count' => $stats['review_count'],
            'slot_start' => $option['slot']->toIso8601ZuluString(), 'currency' => 'INR',
            'base_minor' => $option['price']->amount_minor, 'discount_minor' => $discount,
            'total_minor' => $option['price']->amount_minor - $discount,
            'payee_mode' => $option['policy']->collection_mode,
        ]]);
    }

    private function discountForCustomer(int $customerId, string $tier, int $amount): int
    {
        if ($tier === 'PREMIUM' && DB::table('subscription_terms')
            ->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
            ->where('subscription_orders.customer_user_id', $customerId)->where('subscription_orders.plan_code', 'CUSTOMER_PLUS')
            ->where('subscription_terms.status', 'GRANTED')->where('subscription_terms.start_at', '<=', now())->where('subscription_terms.end_at', '>', now())->exists()) {
            return min(5000, $amount);
        }
        return 0;
    }

    public function adminStore(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless(DB::table('user_roles')->where('user_id', $actor->id)
            ->whereIn('role_code', ['OPERATIONS', 'SUPER_ADMIN'])->exists(), 403);
        $data = $request->validate([
            'customer_id' => ['required', 'string', 'size:26'], 'address_id' => ['required', 'integer'],
            'service_id' => ['required', 'integer'], 'area_id' => ['required', 'integer'],
            'mode' => ['required', Rule::in(['NOW', 'LATER'])],
            'tier' => ['required', Rule::in(['REGULAR', 'PREMIUM'])],
            'slot_start' => ['required_if:mode,LATER', 'nullable', 'date'],
            'service_instructions' => ['nullable', 'string', 'max:500'],
        ]);
        $customer = DB::table('users')->join('customer_profiles', 'customer_profiles.user_id', '=', 'users.id')
            ->where('users.public_id', $data['customer_id'])->where('users.status', 'ACTIVE')
            ->first(['users.id', 'customer_profiles.default_city_id']);
        abort_unless($customer, 404);
        $city = DB::table('service_areas')->where('id', $data['area_id'])->where('is_active', true)->value('city_id');
        abort_unless($city && $customer->default_city_id === $city, 422, 'Customer and area must be in the same city.');
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $actor->id)->where('city_id', $city)->exists(), 403);
        $option = $this->findSlots($data)[0] ?? null;
        abort_unless($option, 409, 'No eligible vendor or slot is available.');
        $discount = $this->discountForCustomer($customer->id, $data['tier'], $option['price']->amount_minor);
        $request->merge(['quote_token' => Crypt::encryptString(json_encode([
            'user_id' => $customer->id, 'service_id' => $data['service_id'], 'area_id' => $data['area_id'],
            'mode' => $data['mode'], 'tier' => $data['tier'], 'slot_start' => $option['slot']->toIso8601ZuluString(),
            'vendor_id' => $option['vendor']->vendor_id, 'resource_id' => $option['vendor']->resource_id,
            'price_id' => $option['price']->id, 'policy_id' => $option['policy']->id,
            'base_minor' => $option['price']->amount_minor, 'discount_minor' => $discount,
            'expires_at' => now()->addMinutes(2)->timestamp,
        ]))]);
        $request->attributes->set('booking_customer_id', $customer->id);
        return $this->store($request);
    }

    public function store(Request $request): JsonResponse
    {
        $customerId = $request->attributes->get('booking_customer_id');
        if (!$customerId) { $this->customer($request); $customerId = $request->user()->id; }
        $data = $request->validate([
            'quote_token' => ['required','string'], 'address_id' => ['required','integer'],
            'service_instructions' => ['nullable','string','max:500'],
        ]);
        $clientKey = $request->header('Idempotency-Key');
        abort_unless($clientKey === null || Str::isUuid($clientKey), 422, 'Idempotency-Key must be a UUID.');
        $digest = hash('sha256', json_encode($data));
        if ($clientKey) {
            $saved = DB::table('idempotency_keys')->where('user_id', $customerId)
                ->where('operation', 'bookings.create')->where('client_key', $clientKey)->first();
            if ($saved) {
                abort_unless(hash_equals($saved->request_digest, $digest), 409, 'Idempotency key was used for different input.');
                if ($saved->status_code === 200 && $saved->response_json) {
                    return $this->show($request, json_decode($saved->response_json, true)['booking_id']);
                }
            }
        }
        try { $q = json_decode(Crypt::decryptString($data['quote_token']), true, 512, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { abort(422, 'Invalid quote token.'); }
        abort_unless(($q['user_id'] ?? null) === $customerId && ($q['expires_at'] ?? 0) > now()->timestamp, 409, 'Quote expired or belongs to another user.');
        $address = DB::table('customer_addresses')->where('id', $data['address_id'])->where('customer_user_id', $customerId)->where('is_active', true)->first();
        abort_unless($address && $address->area_id === $q['area_id'], 422, 'Address must be in the quoted area.');
        $booking = DB::transaction(function () use ($q, $request, $address, $data, $clientKey, $digest, $customerId) {
            if ($clientKey) {
                DB::table('idempotency_keys')->insertOrIgnore([
                    'user_id' => $customerId, 'operation' => 'bookings.create',
                    'client_key' => $clientKey, 'request_digest' => $digest,
                    'expires_at' => now()->addDay(),
                ]);
                $key = DB::table('idempotency_keys')->where('user_id', $customerId)
                    ->where('operation', 'bookings.create')->where('client_key', $clientKey)->lockForUpdate()->first();
                abort_unless(hash_equals($key->request_digest, $digest), 409, 'Idempotency key was used for different input.');
                if ($key->status_code === 200 && $key->response_json) {
                    return json_decode($key->response_json, true)['booking_id'];
                }
            }
            $resource = DB::table('vendor_resources')->where('id', $q['resource_id'])->where('vendor_id', $q['vendor_id'])->lockForUpdate()->first();
            abort_unless($resource && $resource->is_active, 409, 'Resource is unavailable.');
            $slot = CarbonImmutable::parse($q['slot_start'])->setTimezone('UTC');
            $o = $this->option($q['service_id'], $q['area_id'], $q['tier'], $q['mode'], $slot);
            abort_unless($o && $o['vendor']->vendor_id === $q['vendor_id'] && $o['vendor']->resource_id === $q['resource_id'], 409, 'Slot is no longer available.');
            abort_unless($o['price']->id === $q['price_id'] && $o['policy']->id === $q['policy_id'] && $o['price']->amount_minor === $q['base_minor'], 409, 'Price or policy changed.');
            $public = (string) Str::ulid();
            $code = 'GBX-'.substr($public, -10);
            $id = DB::table('bookings')->insertGetId([
                'public_id' => $public, 'booking_code' => $code, 'customer_user_id' => $customerId,
                'service_id' => $q['service_id'], 'area_id' => $q['area_id'], 'vendor_id' => $q['vendor_id'],
                'resource_id' => $q['resource_id'], 'created_by' => $request->user()->id, 'status' => 'CONFIRMED',
                'mode' => $q['mode'], 'tier' => $q['tier'], 'scheduled_start_at' => $slot,
                'occupied_until' => $o['end'], 'duration_minutes' => $o['service']->duration_minutes,
                'buffer_minutes' => $o['service']->buffer_minutes,
                'address_snapshot' => json_encode(['label' => $address->label, 'address_line' => $address->address_line, 'contact_name' => $address->contact_name, 'contact_mobile' => $address->contact_mobile, 'access_notes' => $address->access_notes]),
                'service_snapshot' => json_encode(['name' => $o['service']->name, 'instructions' => $data['service_instructions'] ?? null]),
                'policy_id' => $q['policy_id'], 'collection_mode' => $o['policy']->collection_mode,
                'commission_bps' => $o['policy']->commission_bps, 'base_minor' => $q['base_minor'],
                'discount_minor' => $q['discount_minor'], 'quote_minor' => $q['base_minor'] - $q['discount_minor'],
            ]);
            DB::table('booking_events')->insert(['booking_id' => $id, 'actor_user_id' => $request->user()->id,
                'event_type' => 'BOOKING_CONFIRMED', 'to_status' => 'CONFIRMED']);
            $recipients = DB::table('vendor_members')->where('vendor_id', $q['vendor_id'])->where('is_active', true)->pluck('user_id')->push($customerId)->unique();
            foreach ($recipients as $recipient) {
                DB::table('notifications')->insert([
                    'user_id' => $recipient, 'event_key' => 'booking:'.$public.':confirmed',
                    'title' => 'Booking confirmed', 'message' => 'Booking '.$code.' is confirmed.',
                    'target_type' => 'BOOKING', 'target_public_id' => $public,
                ]);
            }
            if ($clientKey) {
                DB::table('idempotency_keys')->where('user_id', $customerId)
                    ->where('operation', 'bookings.create')->where('client_key', $clientKey)
                    ->update(['status_code' => 200, 'response_json' => json_encode(['booking_id' => $public])]);
            }
            return $public;
        }, 3);
        return $this->show($request, $booking);
    }

    private function owned(Request $request, string $id): object
    {
        $booking = DB::table('bookings')->where('public_id', $id)->first();
        abort_unless($booking, 404);
        $userId = $request->user()->id;
        $vendorMember = DB::table('vendor_members')->where('vendor_id', $booking->vendor_id)->where('user_id', $userId)
            ->where('is_active', true)->whereIn('member_role', ['OWNER','MANAGER'])->exists()
            || (DB::table('vendor_resources')->where('id', $booking->resource_id)->where('technician_user_id', $userId)->exists()
                && DB::table('vendor_members')->where('vendor_id', $booking->vendor_id)->where('user_id', $userId)
                    ->where('member_role', 'TECHNICIAN')->where('is_active', true)->exists());
        $staff = DB::table('user_roles')->where('user_id', $userId)->whereIn('role_code', ['OPERATIONS','SUPPORT','SUPER_ADMIN'])->exists()
            && DB::table('staff_city_scopes')->where('user_id', $userId)->where('city_id', DB::table('service_areas')->where('id', $booking->area_id)->value('city_id'))->exists();
        abort_unless($booking->customer_user_id === $userId || $vendorMember || $staff, 403);
        return $booking;
    }

    private function serializeBooking(object $b, bool $includeEvents = false): array
    {
        $serviceSnapshot = json_decode($b->service_snapshot ?? '{}', true) ?: [];
        $addressSnapshot = json_decode($b->address_snapshot ?? '{}', true) ?: [];
        $service = DB::table('services')->where('id', $b->service_id)->first(['code', 'name', 'duration_minutes']);
        $area = DB::table('service_areas')->where('id', $b->area_id)->first(['city_id', 'name', 'pin']);
        $cityName = $area ? DB::table('cities')->where('id', $area->city_id)->value('name') : null;
        $vendorRow = $b->vendor_id
            ? DB::table('vendors')->where('id', $b->vendor_id)->first(['public_id', 'business_name'])
            : null;
        $vendorStats = $b->vendor_id ? $this->vendorRatingStats((int) $b->vendor_id) : ['avg_rating' => null, 'review_count' => 0];
        $vendorName = $vendorRow?->business_name;
        $vendorPublicId = $vendorRow?->public_id;
        $customerName = DB::table('users')->where('id', $b->customer_user_id)->value('display_name');
        $paymentStatus = DB::table('payment_intents')
            ->where('booking_id', $b->id)
            ->orderByDesc('id')
            ->value('status') ?? 'DUE';
        $rating = DB::table('booking_ratings')->where('booking_id', $b->id)->value('score');
        $extraRow = DB::table('booking_extras')->where('booking_id', $b->id)->orderByDesc('id')->first();
        $extra = null;
        if ($extraRow) {
            $extraPayStatus = DB::table('payment_intents')
                ->where('extra_id', $extraRow->id)
                ->orderByDesc('id')
                ->value('status') ?? 'DUE';
            $extra = [
                'id' => $extraRow->public_id,
                'amount_minor' => (int) $extraRow->amount_minor,
                'reason_code' => $extraRow->reason_code,
                'notes' => $extraRow->notes ?? '',
                'status' => $extraPayStatus === 'CAPTURED' ? 'PAID' : $extraRow->status,
                'payment_status' => $extraPayStatus,
            ];
        }

        $payload = [
            'id' => $b->public_id,
            'booking_code' => $b->booking_code,
            'status' => $b->status,
            'mode' => $b->mode,
            'tier' => $b->tier,
            'slot_start' => CarbonImmutable::parse($b->scheduled_start_at, 'UTC')->toIso8601ZuluString(),
            'currency' => $b->currency,
            'total_minor' => (int) $b->quote_minor,
            'payee_mode' => $b->collection_mode,
            'version' => (int) $b->version,
            'payment_status' => $paymentStatus,
            'service_id' => (int) $b->service_id,
            'service_code' => $service->code ?? 'grid',
            'service_name' => $serviceSnapshot['name'] ?? ($service->name ?? 'Home service'),
            'service_instructions' => $serviceSnapshot['instructions'] ?? '',
            'duration_minutes' => (int) ($b->duration_minutes ?? ($service->duration_minutes ?? 60)),
            'area_id' => (int) $b->area_id,
            'area_label' => $area ? "{$area->name} · {$area->pin}" : '',
            'city_name' => $cityName ?? '',
            'vendor_id' => $vendorPublicId,
            'vendor_name' => $vendorName,
            'vendor_avg_rating' => $vendorStats['avg_rating'],
            'vendor_review_count' => $vendorStats['review_count'],
            'customer_name' => $customerName ?? 'Customer',
            'address_line' => $addressSnapshot['address_line'] ?? '',
            'landmark' => $addressSnapshot['landmark'] ?? '',
            'access_notes' => $addressSnapshot['access_notes'] ?? '',
            'contact_mobile' => $addressSnapshot['contact_mobile'] ?? '',
            'rating' => $rating !== null ? (int) $rating : null,
            'extra' => $extra,
        ];

        if ($includeEvents) {
            $payload['events'] = DB::table('booking_events')
                ->where('booking_id', $b->id)
                ->orderBy('id')
                ->get(['event_type', 'from_status', 'to_status', 'note', 'created_at']);
        }

        return $payload;
    }

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $rows = DB::table('bookings')->where(function ($query) use ($userId) {
            $query->where('customer_user_id', $userId)
                ->orWhereIn('vendor_id', DB::table('vendor_members')->where('user_id', $userId)
                    ->where('is_active', true)->whereIn('member_role', ['OWNER','MANAGER'])->select('vendor_id'))
                ->orWhereIn('resource_id', DB::table('vendor_resources')->join('vendor_members', 'vendor_members.vendor_id', '=', 'vendor_resources.vendor_id')
                    ->where('vendor_resources.technician_user_id', $userId)->where('vendor_members.user_id', $userId)
                    ->where('vendor_members.member_role', 'TECHNICIAN')->where('vendor_members.is_active', true)
                    ->select('vendor_resources.id'));
        })->orderByDesc('id')->limit(100)->get();
        return response()->json(['data' => $rows->map(fn ($b) => $this->serializeBooking($b))->values()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $b = $this->owned($request, $id);
        return response()->json(['data' => $this->serializeBooking($b, true)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['version' => ['required','integer','min:1'], 'reason' => ['required','string','max:300']]);
        $b = $this->owned($request, $id);
        abort_unless($b->customer_user_id === $request->user()->id, 403);
        abort_unless($b->version === $data['version'] && $b->status === 'CONFIRMED', 409);
        DB::transaction(function () use ($b, $request, $data) {
            DB::table('bookings')->where('id', $b->id)->lockForUpdate()->first();
            $intent = DB::table('payment_intents')->where('booking_id', $b->id)->lockForUpdate()->first();
            abort_unless(!$intent || in_array($intent->status, ['OPEN','CAPTURED'], true), 409, 'Payment is under review.');
            if ($intent && $intent->status === 'OPEN') {
                abort_if(DB::table('payment_attempts')->where('payment_intent_id', $intent->id)
                    ->whereIn('status', ['CREATED','PENDING','REVIEW'])->exists(), 409, 'Active payment must be resolved before cancellation.');
                DB::table('payment_intents')->where('id', $intent->id)->update(['status' => 'VOID']);
            }
            if ($intent && $intent->status === 'CAPTURED') {
                abort_if(DB::table('settlement_items')->where('booking_id', $b->id)->exists(), 409, 'Payout has been reserved; finance review is required.');
                $attempt = DB::table('payment_attempts')->where('payment_intent_id', $intent->id)
                    ->where('status', 'CAPTURED')->lockForUpdate()->first();
                abort_unless($attempt, 409, 'Captured attempt is missing.');
                DB::table('refunds')->insert([
                    'public_id' => (string) Str::ulid(), 'payment_attempt_id' => $attempt->id,
                    'requested_by' => $request->user()->id, 'amount_minor' => $intent->amount_minor,
                    'reason' => $data['reason'], 'operation_key' => (string) Str::uuid(), 'status' => 'REQUESTED',
                ]);
            }
            $extraIntents = DB::table('payment_intents')->join('booking_extras', 'booking_extras.id', '=', 'payment_intents.extra_id')
                ->where('booking_extras.booking_id', $b->id)->where('payment_intents.status', 'CAPTURED')
                ->get(['payment_intents.id','payment_intents.amount_minor']);
            foreach ($extraIntents as $extraIntent) {
                $attempt = DB::table('payment_attempts')->where('payment_intent_id', $extraIntent->id)
                    ->where('status', 'CAPTURED')->lockForUpdate()->first();
                abort_unless($attempt, 409, 'Captured extra attempt is missing.');
                if (!DB::table('refunds')->where('payment_attempt_id', $attempt->id)->exists()) {
                    DB::table('refunds')->insert(['public_id' => (string) Str::ulid(),
                        'payment_attempt_id' => $attempt->id, 'requested_by' => $request->user()->id,
                        'amount_minor' => $extraIntent->amount_minor, 'reason' => $data['reason'],
                        'operation_key' => (string) Str::uuid(), 'status' => 'REQUESTED']);
                }
            }
            abort_unless(DB::table('bookings')->where('id', $b->id)->where('version', $b->version)->where('status', 'CONFIRMED')
                ->update(['status' => 'CANCELLED', 'version' => $b->version + 1]) === 1, 409);
            DB::table('booking_events')->insert(['booking_id' => $b->id, 'actor_user_id' => $request->user()->id,
                'event_type' => 'BOOKING_CANCELLED', 'from_status' => 'CONFIRMED', 'to_status' => 'CANCELLED', 'note' => $data['reason']]);
            foreach (DB::table('vendor_members')->where('vendor_id', $b->vendor_id)->where('is_active', true)->pluck('user_id') as $recipient) {
                DB::table('notifications')->insertOrIgnore(['user_id' => $recipient, 'event_key' => 'booking:'.$b->public_id.':cancelled',
                    'title' => 'Booking cancelled', 'message' => 'Booking '.$b->booking_code.' was cancelled.',
                    'target_type' => 'BOOKING', 'target_public_id' => $b->public_id]);
            }
        });
        return $this->show($request, $id);
    }

    public function reschedule(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['version' => ['required','integer','min:1'], 'quote_token' => ['required','string']]);
        $booking = $this->owned($request, $id);
        abort_unless($booking->customer_user_id === $request->user()->id, 403);
        try { $q = json_decode(Crypt::decryptString($data['quote_token']), true, 512, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { abort(422, 'Invalid quote token.'); }
        abort_unless(($q['user_id'] ?? null) === $request->user()->id && ($q['expires_at'] ?? 0) > now()->timestamp, 409, 'Quote expired.');
        abort_unless($q['service_id'] === $booking->service_id && $q['area_id'] === $booking->area_id && $q['tier'] === $booking->tier, 422, 'Quote must match the booking.');
        abort_unless($booking->status === 'CONFIRMED' && $booking->version === $data['version'], 409);
        abort_if(DB::table('payment_intents')->where('booking_id', $booking->id)->exists(), 409, 'Payment checkout must be resolved before rescheduling.');
        DB::transaction(function () use ($booking, $request, $q) {
            $current = DB::table('bookings')->where('id', $booking->id)->lockForUpdate()->first();
            abort_unless($current->status === 'CONFIRMED' && $current->version === $booking->version, 409);
            $resourceIds = array_unique([$current->resource_id, $q['resource_id']]);
            sort($resourceIds);
            foreach ($resourceIds as $resourceId) {
                abort_unless(DB::table('vendor_resources')->where('id', $resourceId)->lockForUpdate()->first(), 409);
            }
            $slot = CarbonImmutable::parse($q['slot_start'])->setTimezone('UTC');
            $option = $this->option($q['service_id'], $q['area_id'], $q['tier'], $q['mode'], $slot, $booking->id);
            abort_unless($option && $option['vendor']->vendor_id === $q['vendor_id'] && $option['vendor']->resource_id === $q['resource_id'], 409, 'Slot is no longer available.');
            abort_unless($option['price']->id === $q['price_id'] && $option['policy']->id === $q['policy_id'], 409, 'Price or policy changed.');
            DB::table('bookings')->where('id', $booking->id)->update([
                'vendor_id' => $q['vendor_id'], 'resource_id' => $q['resource_id'],
                'mode' => $q['mode'], 'scheduled_start_at' => $slot, 'occupied_until' => $option['end'],
                'policy_id' => $q['policy_id'], 'collection_mode' => $option['policy']->collection_mode,
                'commission_bps' => $option['policy']->commission_bps, 'base_minor' => $q['base_minor'],
                'discount_minor' => $q['discount_minor'], 'quote_minor' => $q['base_minor'] - $q['discount_minor'],
                'version' => $booking->version + 1,
            ]);
            DB::table('booking_events')->insert(['booking_id' => $booking->id, 'actor_user_id' => $request->user()->id,
                'event_type' => 'BOOKING_RESCHEDULED', 'from_status' => 'CONFIRMED', 'to_status' => 'CONFIRMED',
                'details_json' => json_encode(['old_slot' => $current->scheduled_start_at, 'new_slot' => $slot->toIso8601ZuluString()])]);
        }, 3);
        return $this->show($request, $id);
    }

    public function extra(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required','integer','min:1'], 'amount_minor' => ['required','integer','between:100,10000000'],
            'reason_code' => ['required', Rule::in(['PART','LABOUR','ADDITIONAL_SCOPE'])],
            'notes' => ['nullable','string','max:220'],
        ]);
        $booking = $this->owned($request, $id);
        abort_unless(DB::table('vendor_members')->where('vendor_id', $booking->vendor_id)->where('user_id', $request->user()->id)->where('is_active', true)->exists(), 403);
        abort_unless($booking->status === 'IN_PROGRESS' && $booking->version === $data['version'], 409);
        abort_if(DB::table('booking_extras')->where('booking_id', $booking->id)->exists(), 409, 'Booking already has an extra charge.');
        $public = (string) Str::ulid();
        DB::transaction(function () use ($booking, $request, $data, $public) {
            abort_unless(DB::table('bookings')->where('id', $booking->id)->where('version', $booking->version)->where('status', 'IN_PROGRESS')
                ->update(['version' => $booking->version + 1]) === 1, 409);
            DB::table('booking_extras')->insert(['booking_id' => $booking->id, 'public_id' => $public,
                'requested_by' => $request->user()->id, 'reason_code' => $data['reason_code'],
                'notes' => $data['notes'] ?? null, 'amount_minor' => $data['amount_minor'], 'status' => 'PENDING']);
            DB::table('notifications')->insertOrIgnore(['user_id' => $booking->customer_user_id,
                'event_key' => 'extra:'.$public.':requested', 'title' => 'Extra charge requested',
                'message' => 'Review an extra charge for booking '.$booking->booking_code.'.',
                'target_type' => 'BOOKING', 'target_public_id' => $booking->public_id]);
        });
        return response()->json(['data' => ['id' => $public, 'booking_id' => $id, 'status' => 'PENDING', 'amount_minor' => $data['amount_minor']]], 201);
    }

    public function decideExtra(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['APPROVED','DECLINED'])]]);
        $extra = DB::table('booking_extras')->where('public_id', $id)->first();
        abort_unless($extra, 404);
        $booking = DB::table('bookings')->where('id', $extra->booking_id)->first();
        abort_unless($booking && $booking->customer_user_id === $request->user()->id, 403);
        abort_unless($booking->status === 'IN_PROGRESS' && $extra->status === 'PENDING', 409);
        DB::transaction(function () use ($extra, $booking, $request, $data) {
            abort_unless(DB::table('booking_extras')->where('id', $extra->id)->where('status', 'PENDING')
                ->update(['status' => $data['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now()]) === 1, 409);
            foreach (DB::table('vendor_members')->where('vendor_id', $booking->vendor_id)->where('is_active', true)->pluck('user_id') as $recipient) {
                DB::table('notifications')->insertOrIgnore(['user_id' => $recipient,
                    'event_key' => 'extra:'.$extra->public_id.':'.$data['decision'],
                    'title' => 'Extra charge decision', 'message' => 'Extra charge was '.strtolower($data['decision']).'.',
                    'target_type' => 'BOOKING', 'target_public_id' => $booking->public_id]);
            }
        });
        return response()->json(['data' => ['id' => $id, 'status' => $data['decision']]]);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['version' => ['required','integer','min:1'], 'target_status' => ['required', Rule::in(['EN_ROUTE','IN_PROGRESS','COMPLETED','NO_SHOW'])], 'note' => ['nullable','string','max:500']]);
        $b = $this->owned($request, $id);
        $member = DB::table('vendor_members')->where('vendor_id', $b->vendor_id)->where('user_id', $request->user()->id)
            ->where('is_active', true)->whereIn('member_role', ['OWNER','MANAGER'])->exists()
            || (DB::table('vendor_resources')->where('id', $b->resource_id)->where('technician_user_id', $request->user()->id)->exists()
                && DB::table('vendor_members')->where('vendor_id', $b->vendor_id)->where('user_id', $request->user()->id)
                    ->where('member_role', 'TECHNICIAN')->where('is_active', true)->exists());
        abort_unless($member, 403);
        $allowed = ['CONFIRMED' => ['EN_ROUTE','IN_PROGRESS','NO_SHOW'], 'EN_ROUTE' => ['IN_PROGRESS','NO_SHOW'], 'IN_PROGRESS' => ['COMPLETED']];
        abort_unless($b->version === $data['version'] && in_array($data['target_status'], $allowed[$b->status] ?? [], true), 409);
        DB::transaction(function () use ($b, $request, $data) {
            $changes = ['status' => $data['target_status'], 'version' => $b->version + 1];
            if ($data['target_status'] === 'COMPLETED') { $changes['completed_at'] = now(); }
            abort_unless(DB::table('bookings')->where('id', $b->id)->where('version', $b->version)->where('status', $b->status)->update($changes) === 1, 409);
            DB::table('booking_events')->insert(['booking_id' => $b->id, 'actor_user_id' => $request->user()->id,
                'event_type' => 'STATUS_CHANGED', 'from_status' => $b->status, 'to_status' => $data['target_status'], 'note' => $data['note'] ?? null]);
            DB::table('notifications')->insertOrIgnore(['user_id' => $b->customer_user_id,
                'event_key' => 'booking:'.$b->public_id.':'.$data['target_status'],
                'title' => 'Booking update', 'message' => 'Booking '.$b->booking_code.' is now '.str_replace('_', ' ', strtolower($data['target_status'])).'.',
                'target_type' => 'BOOKING', 'target_public_id' => $b->public_id]);
        });
        return $this->show($request, $id);
    }

    public function rate(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['score' => ['required','integer','between:1,5'], 'comment' => ['nullable','string','max:500']]);
        $b = $this->owned($request, $id);
        abort_unless($b->customer_user_id === $request->user()->id && $b->status === 'COMPLETED', 403);
        abort_if(DB::table('booking_ratings')->where('booking_id', $b->id)->exists(), 409, 'Already rated.');
        DB::table('booking_ratings')->insert(['booking_id' => $b->id, 'score' => $data['score'], 'comment' => $data['comment'] ?? null]);
        return response()->json(['data' => ['booking_id' => $id, 'score' => $data['score']]], 201);
    }
}
