<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class VendorController extends Controller
{
    private function adminVendor(Request $request, string $id): object
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->where('role_code', 'VERIFIER')->exists(), 403);
        $vendor = DB::table('vendors')->where('public_id', $id)->first();
        abort_unless($vendor, 404);
        $cityId = DB::table('service_areas')->where('id', $vendor->primary_area_id)->value('city_id');
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)
            ->where('city_id', $cityId)->exists(), 403);
        return $vendor;
    }

    public function adminDocuments(Request $request, string $id): JsonResponse
    {
        $vendor = $this->adminVendor($request, $id);
        return response()->json(['data' => [
            'vendor_id' => $id, 'business_name' => $vendor->business_name,
            'review_status' => $vendor->review_status, 'application_version' => $vendor->application_version,
            'documents' => DB::table('vendor_documents')->where('vendor_id', $vendor->id)
                ->where('application_version', $vendor->application_version)->orderBy('id')
                ->get(['id', 'kind', 'original_name', 'mime_type', 'byte_size', 'scan_status', 'created_at']),
        ]]);
    }

    public function adminActive(Request $request, string $id): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['OPERATIONS', 'SUPER_ADMIN'])->exists(), 403);
        $data = $request->validate(['is_active' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:300']]);
        $vendor = DB::table('vendors')->where('public_id', $id)->first();
        abort_unless($vendor, 404);
        $cityId = DB::table('service_areas')->where('id', $vendor->primary_area_id)->value('city_id');
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)
            ->where('city_id', $cityId)->exists(), 403);
        abort_unless(!$data['is_active'] || $vendor->review_status === 'APPROVED', 409,
            'Only an approved vendor can be activated.');
        DB::transaction(function () use ($request, $vendor, $cityId, $data): void {
            $changes = ['is_active' => $data['is_active']];
            if (!$data['is_active']) { $changes['is_online'] = false; }
            DB::table('vendors')->where('id', $vendor->id)->update($changes);
            DB::table('audit_events')->insert([
                'actor_user_id' => $request->user()->id, 'city_id' => $cityId,
                'entity_type' => 'vendor', 'entity_id' => $vendor->public_id,
                'action_code' => $data['is_active'] ? 'ACTIVATED' : 'DEACTIVATED',
                'request_id' => $request->attributes->get('request_id') ?: (string) Str::uuid(),
                'redacted_change_json' => json_encode(['reason' => $data['reason']]),
            ]);
        });
        return response()->json(['data' => ['id' => $id, 'is_active' => (bool) $data['is_active']]]);
    }

    public function adminDownloadDocument(Request $request, string $id, int $documentId)
    {
        $vendor = $this->adminVendor($request, $id);
        $document = DB::table('vendor_documents')->where('id', $documentId)->where('vendor_id', $vendor->id)
            ->where('application_version', $vendor->application_version)->first();
        abort_unless($document, 404);
        return Storage::disk('local')->download($document->object_key, $document->original_name);
    }

    public function adminRateRequests(Request $request): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['OPERATIONS', 'SUPER_ADMIN'])->exists(), 403);
        $rows = DB::table('vendor_rate_requests')->join('vendors', 'vendors.id', '=', 'vendor_rate_requests.vendor_id')
            ->join('services', 'services.id', '=', 'vendor_rate_requests.service_id')
            ->whereIn('vendor_rate_requests.city_id', DB::table('staff_city_scopes')
                ->where('user_id', $request->user()->id)->select('city_id'))
            ->orderByDesc('vendor_rate_requests.id')->limit(100)
            ->get(['vendor_rate_requests.id', 'vendors.business_name as vendor', 'services.name as service',
                'vendor_rate_requests.city_id', 'vendor_rate_requests.regular_minor',
                'vendor_rate_requests.premium_minor', 'vendor_rate_requests.status',
                'vendor_rate_requests.reason', 'vendor_rate_requests.created_at']);
        return response()->json(['data' => $rows]);
    }

    private function vendor(Request $request, string $id, bool $owner = false): object
    {
        $vendor = DB::table('vendors')->where('public_id', $id)->first();
        abort_unless($vendor, 404);
        $membership = DB::table('vendor_members')->where('vendor_id', $vendor->id)
            ->where('user_id', $request->user()->id)->where('is_active', true);
        if ($owner) { $membership->where('member_role', 'OWNER'); }
        abort_unless($membership->exists(), 403);
        return $vendor;
    }

    private function editable(object $vendor): void
    {
        abort_unless(in_array($vendor->review_status, ['DRAFT', 'CHANGES_REQUESTED'], true), 409, 'Application is under review.');
    }

    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('vendors')->join('vendor_members', 'vendors.id', '=', 'vendor_members.vendor_id')
            ->where('vendor_members.user_id', $request->user()->id)->where('vendor_members.is_active', true)
            ->get(['vendors.public_id as id', 'vendors.business_name', 'vendors.vendor_type', 'vendors.review_status', 'vendors.application_version', 'vendors.is_online']);
        return response()->json(['data' => $rows]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id);
        return response()->json(['data' => [
            'id' => $v->public_id, 'business_name' => $v->business_name, 'owner_name' => $v->owner_name,
            'vendor_type' => $v->vendor_type, 'legal_entity' => $v->legal_entity,
            'primary_area_id' => $v->primary_area_id, 'operating_address' => $v->operating_address,
            'operating_pin' => $v->operating_pin, 'experience_years' => $v->experience_years,
            'team_size' => $v->team_size, 'description' => $v->description,
            'languages' => $v->languages, 'preferred_tier' => $v->preferred_tier,
            'review_status' => $v->review_status, 'application_version' => $v->application_version,
            'is_online' => (bool) $v->is_online,
            'coverage_area_ids' => DB::table('vendor_coverage')->where('vendor_id', $v->id)->pluck('area_id'),
            'service_ids' => DB::table('vendor_services')->where('vendor_id', $v->id)->where('is_active', true)->pluck('service_id'),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)->where('role_code', 'VENDOR_OWNER')->exists(), 403);
        $data = $request->validate([
            'business_name' => ['required','string','min:2','max:90'],
            'owner_name' => ['required','string','min:2','max:80'],
            'business_email' => ['required','email','max:254', Rule::unique('vendors', 'business_email')],
            'mobile' => ['required','regex:/^\+91[0-9]{10}$/'],
            'vendor_type' => ['required', Rule::in(['PROFESSIONAL','AGENCY'])],
            'legal_entity' => ['required', Rule::in(['INDIVIDUAL','PROPRIETORSHIP','PARTNERSHIP','COMPANY'])],
            'primary_area_id' => ['required','integer', Rule::exists('service_areas', 'id')->where('is_active', true)],
            'operating_address' => ['required','string','max:140'],
            'operating_pin' => ['required','digits:6'],
            'experience_years' => ['required','integer','between:0,70'],
            'team_size' => ['required','integer','between:1,500'],
            'description' => ['required','string','max:220'],
            'languages' => ['required','string','max:80'],
            'preferred_tier' => ['required', Rule::in(['REGULAR','PREMIUM'])],
        ]);
        $area = DB::table('service_areas')->where('id', $data['primary_area_id'])->first();
        abort_unless($area->pin === $data['operating_pin'], 422, 'Operating PIN must match the primary area.');
        $id = DB::transaction(function () use ($request, $data) {
            $publicId = (string) Str::ulid();
            $id = DB::table('vendors')->insertGetId([
                'public_id' => $publicId, 'business_name' => $data['business_name'],
                'owner_name' => $data['owner_name'], 'business_email' => mb_strtolower($data['business_email']),
                'mobile_e164' => $data['mobile'], 'vendor_type' => $data['vendor_type'],
                'legal_entity' => $data['legal_entity'], 'primary_area_id' => $data['primary_area_id'],
                'operating_address' => $data['operating_address'], 'operating_pin' => $data['operating_pin'],
                'experience_years' => $data['experience_years'], 'team_size' => $data['team_size'],
                'description' => $data['description'], 'languages' => $data['languages'],
                'preferred_tier' => $data['preferred_tier'],
            ]);
            DB::table('vendor_members')->insert(['vendor_id' => $id, 'user_id' => $request->user()->id, 'member_role' => 'OWNER']);
            DB::table('vendor_coverage')->insert(['vendor_id' => $id, 'area_id' => $data['primary_area_id']]);
            DB::table('vendor_resources')->insert(['vendor_id' => $id, 'name' => 'Primary resource']);
            return $publicId;
        });
        return response()->json(['data' => ['id' => $id, 'review_status' => 'DRAFT', 'application_version' => 1]], 201);
    }

    public function updateApplication(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        $this->editable($v);
        $data = $request->validate([
            'expected_version' => ['required','integer','min:1'],
            'business_name' => ['sometimes','string','min:2','max:90'],
            'owner_name' => ['sometimes','string','min:2','max:80'],
            'operating_address' => ['sometimes','string','max:140'],
            'experience_years' => ['sometimes','integer','between:0,70'],
            'team_size' => ['sometimes','integer','between:1,500'],
            'description' => ['sometimes','string','max:220'],
            'languages' => ['sometimes','string','max:80'],
            'preferred_tier' => ['sometimes', Rule::in(['REGULAR','PREMIUM'])],
        ]);
        abort_unless($v->application_version === $data['expected_version'], 409, 'Stale application version.');
        unset($data['expected_version']);
        if ($data) { DB::table('vendors')->where('id', $v->id)->update($data); }
        return response()->json(['data' => ['id' => $id, 'application_version' => $v->application_version]]);
    }

    public function coverage(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id);
        return response()->json(['data' => [
            'area_ids' => DB::table('vendor_coverage')->where('vendor_id', $v->id)->pluck('area_id'),
            'service_ids' => DB::table('vendor_services')->where('vendor_id', $v->id)->where('is_active', true)->pluck('service_id'),
        ]]);
    }

    public function updateCoverage(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        $this->editable($v);
        $data = $request->validate([
            'expected_version' => ['required','integer','min:1'],
            'area_ids' => ['required','array','min:1'], 'area_ids.*' => ['integer','distinct', Rule::exists('service_areas', 'id')->where('is_active', true)],
            'service_ids' => ['required','array','min:1'], 'service_ids.*' => ['integer','distinct', Rule::exists('services', 'id')->where('is_active', true)],
        ]);
        abort_unless($v->application_version === $data['expected_version'], 409);
        $city = DB::table('service_areas')->where('id', $v->primary_area_id)->value('city_id');
        abort_unless(in_array($v->primary_area_id, $data['area_ids'], true), 422, 'Primary area is required.');
        abort_unless(DB::table('service_areas')->whereIn('id', $data['area_ids'])->where('city_id', $city)->count() === count($data['area_ids']), 422, 'Coverage must stay in one city.');
        DB::transaction(function () use ($v, $data) {
            DB::table('vendor_coverage')->where('vendor_id', $v->id)->delete();
            DB::table('vendor_coverage')->insert(array_map(fn ($area) => ['vendor_id' => $v->id, 'area_id' => $area], $data['area_ids']));
            DB::table('vendor_services')->where('vendor_id', $v->id)->delete();
            DB::table('vendor_services')->insert(array_map(fn ($service) => ['vendor_id' => $v->id, 'service_id' => $service], $data['service_ids']));
        });
        return $this->coverage($request, $id);
    }

    public function uploadDocument(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        $this->editable($v);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['IDENTITY','PAN','ADDRESS','BANK','REGISTRATION','GST','LICENCE'])],
            'file' => ['required','file','max:2048','mimes:pdf,jpg,jpeg,png'],
        ]);
        abort_if(DB::table('vendor_documents')->where('vendor_id', $v->id)->where('application_version', $v->application_version)->where('kind', $data['kind'])->exists(), 409, 'Document kind already uploaded for this version.');
        $path = $data['file']->store('vendor-documents/'.$v->public_id, 'local');
        try {
            $docId = DB::table('vendor_documents')->insertGetId([
                'vendor_id' => $v->id, 'application_version' => $v->application_version,
                'kind' => $data['kind'], 'object_key' => $path,
                'original_name' => basename($data['file']->getClientOriginalName()),
                'mime_type' => $data['file']->getMimeType(), 'byte_size' => $data['file']->getSize(),
                'scan_status' => 'PENDING', 'uploaded_by' => $request->user()->id,
            ]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
        return response()->json(['data' => ['id' => $docId, 'kind' => $data['kind'], 'scan_status' => 'PENDING']], 201);
    }

    public function documents(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        return response()->json(['data' => DB::table('vendor_documents')->where('vendor_id', $v->id)
            ->get(['id', 'application_version', 'kind', 'original_name', 'scan_status', 'created_at'])]);
    }

    public function downloadDocument(Request $request, string $id, int $documentId)
    {
        $v = $this->vendor($request, $id, true);
        $doc = DB::table('vendor_documents')->where('vendor_id', $v->id)->where('id', $documentId)->first();
        abort_unless($doc, 404);
        abort_unless(Storage::disk('local')->exists($doc->object_key), 404);
        return Storage::disk('local')->download($doc->object_key, $doc->original_name);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        $this->editable($v);
        $data = $request->validate(['expected_version' => ['required','integer','min:1'], 'declaration_version' => ['required','string','max:40']]);
        abort_unless($v->application_version === $data['expected_version'], 409);
        abort_unless(DB::table('vendor_services')->where('vendor_id', $v->id)->where('is_active', true)->exists(), 422, 'At least one service is required.');
        $required = ['IDENTITY','PAN','ADDRESS','BANK'];
        if ($v->vendor_type === 'AGENCY') { $required[] = 'REGISTRATION'; }
        $docs = DB::table('vendor_documents')->where('vendor_id', $v->id)->where('application_version', $v->application_version)->pluck('kind')->all();
        abort_unless(count(array_diff($required, $docs)) === 0, 422, 'Required documents are missing.');
        DB::transaction(function () use ($v, $request, $data) {
            $updated = DB::table('vendors')->where('id', $v->id)->where('application_version', $v->application_version)
                ->whereIn('review_status', ['DRAFT','CHANGES_REQUESTED'])->update(['review_status' => 'PENDING']);
            abort_unless($updated === 1, 409);
            DB::table('vendor_reviews')->insert([
                'vendor_id' => $v->id, 'application_version' => $v->application_version,
                'actor_user_id' => $request->user()->id, 'decision' => 'SUBMITTED',
                'checklist_json' => json_encode(['declaration_version' => $data['declaration_version']]),
                'application_snapshot_json' => json_encode(['business_name' => $v->business_name, 'vendor_type' => $v->vendor_type]),
            ]);
        });
        return response()->json(['data' => ['id' => $id, 'review_status' => 'PENDING', 'application_version' => $v->application_version]]);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)->where('role_code', 'VERIFIER')->exists(), 403);
        $data = $request->validate([
            'version' => ['required','integer','min:1'],
            'decision' => ['required', Rule::in(['APPROVED','CHANGES_REQUESTED'])],
            'reason' => ['required_if:decision,CHANGES_REQUESTED','nullable','string','max:500'],
            'checklist' => ['required','array'],
        ]);
        $v = DB::table('vendors')->where('public_id', $id)->first();
        abort_unless($v, 404);
        $city = DB::table('service_areas')->where('id', $v->primary_area_id)->value('city_id');
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)->where('city_id', $city)->exists(), 403);
        abort_unless(!DB::table('vendor_members')->where('vendor_id', $v->id)->where('user_id', $request->user()->id)->exists(), 403);
        abort_unless($v->review_status === 'PENDING' && $v->application_version === $data['version'], 409);
        if ($data['decision'] === 'APPROVED') {
            $required = ['IDENTITY','PAN','ADDRESS','BANK'];
            if ($v->vendor_type === 'AGENCY') { $required[] = 'REGISTRATION'; }
            $clean = DB::table('vendor_documents')->where('vendor_id', $v->id)->where('application_version', $v->application_version)
                ->where('scan_status', 'CLEAN')->pluck('kind')->all();
            abort_unless(count(array_diff($required, $clean)) === 0, 422, 'Documents require a clean scan.');
        }
        DB::transaction(function () use ($v, $data, $request) {
            $changes = ['review_status' => $data['decision']];
            if ($data['decision'] === 'CHANGES_REQUESTED') { $changes['application_version'] = $v->application_version + 1; }
            abort_unless(DB::table('vendors')->where('id', $v->id)->where('review_status', 'PENDING')->where('application_version', $v->application_version)->update($changes) === 1, 409);
            DB::table('vendor_reviews')->insert([
                'vendor_id' => $v->id, 'application_version' => $v->application_version,
                'actor_user_id' => $request->user()->id, 'decision' => $data['decision'],
                'reason' => $data['reason'] ?? null, 'checklist_json' => json_encode($data['checklist']),
            ]);
        });
        return response()->json(['data' => ['id' => $id, 'review_status' => $data['decision'], 'application_version' => $data['decision'] === 'CHANGES_REQUESTED' ? $v->application_version + 1 : $v->application_version]]);
    }

    public function markDocumentScan(Request $request, string $id, int $documentId): JsonResponse
    {
        abort_unless(config('services.gumbox_manual_document_review'), 503, 'Manual document review is disabled.');
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)->where('role_code', 'VERIFIER')->exists(), 403);
        $data = $request->validate(['scan_status' => ['required', Rule::in(['CLEAN','REJECTED'])]]);
        $v = DB::table('vendors')->where('public_id', $id)->first();
        abort_unless($v, 404);
        $city = DB::table('service_areas')->where('id', $v->primary_area_id)->value('city_id');
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)->where('city_id', $city)->exists(), 403);
        abort_unless($v->review_status === 'PENDING', 409);
        $doc = DB::table('vendor_documents')->where('id', $documentId)->where('vendor_id', $v->id)
            ->where('application_version', $v->application_version)->first();
        abort_unless($doc, 404);
        abort_unless($doc->scan_status === 'PENDING', 409);
        DB::table('vendor_documents')->where('id', $doc->id)->update(['scan_status' => $data['scan_status']]);
        return response()->json(['data' => ['id' => $doc->id, 'scan_status' => $data['scan_status']]]);
    }

    public function availability(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id);
        abort_unless(DB::table('vendor_members')->where('vendor_id', $v->id)->where('user_id', $request->user()->id)
            ->whereIn('member_role', ['OWNER','MANAGER'])->where('is_active', true)->exists(), 403);
        return response()->json(['data' => [
            'is_online' => (bool) $v->is_online,
            'hours' => DB::table('vendor_hours')->where('vendor_id', $v->id)->orderBy('iso_weekday')->get(['iso_weekday','start_local','end_local','allow_immediate']),
            'blackouts' => DB::table('vendor_blackouts')->where('vendor_id', $v->id)->orderBy('start_at')->get(['id','resource_id','start_at','end_at','reason']),
        ]]);
    }

    public function updateAvailability(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id);
        abort_unless(DB::table('vendor_members')->where('vendor_id', $v->id)->where('user_id', $request->user()->id)
            ->whereIn('member_role', ['OWNER','MANAGER'])->where('is_active', true)->exists(), 403);
        $data = $request->validate([
            'is_online' => ['sometimes','boolean'],
            'hours' => ['sometimes','array','max:7'],
            'hours.*.iso_weekday' => ['required_with:hours','integer','between:1,7'],
            'hours.*.start_local' => ['required_with:hours','date_format:H:i'],
            'hours.*.end_local' => ['required_with:hours','date_format:H:i'],
            'hours.*.allow_immediate' => ['sometimes','boolean'],
            'blackouts' => ['sometimes', 'array', 'max:50'],
            'blackouts.*.start_at' => ['required_with:blackouts', 'date'],
            'blackouts.*.end_at' => ['required_with:blackouts', 'date'],
            'blackouts.*.resource_id' => ['nullable', 'integer'],
            'blackouts.*.reason' => ['nullable', 'string', 'max:140'],
        ]);
        if (array_key_exists('hours', $data)) {
            $days = array_column($data['hours'], 'iso_weekday');
            abort_unless(count($days) === count(array_unique($days)), 422, 'Duplicate weekday.');
            foreach ($data['hours'] as $hour) { abort_unless($hour['start_local'] < $hour['end_local'], 422, 'Working hours must have a positive window.'); }
        }
        $blackouts = [];
        foreach ($data['blackouts'] ?? [] as $item) {
            $start = CarbonImmutable::parse($item['start_at'])->setTimezone('UTC');
            $end = CarbonImmutable::parse($item['end_at'])->setTimezone('UTC');
            abort_unless($start->greaterThan(now()->subMinute()) && $start->lessThan($end), 422, 'Blackout must be a future interval.');
            if (isset($item['resource_id'])) {
                abort_unless(DB::table('vendor_resources')->where('vendor_id', $v->id)
                    ->where('id', $item['resource_id'])->exists(), 422, 'Resource does not belong to this vendor.');
            }
            $affected = DB::table('bookings')->where('vendor_id', $v->id)
                ->whereIn('status', ['CONFIRMED', 'EN_ROUTE', 'IN_PROGRESS'])
                ->where('scheduled_start_at', '<', $end)->where('occupied_until', '>', $start)
                ->when(isset($item['resource_id']), fn ($q) => $q->where('resource_id', $item['resource_id']))->exists();
            abort_unless(!$affected, 409, 'Reschedule affected bookings before adding this blackout.');
            $blackouts[] = ['vendor_id' => $v->id, 'resource_id' => $item['resource_id'] ?? null,
                'start_at' => $start, 'end_at' => $end, 'reason' => $item['reason'] ?? null];
        }
        if (!empty($data['is_online'])) {
            abort_unless($v->review_status === 'APPROVED' && $v->is_active, 409, 'Vendor is not approved.');
            abort_unless(array_key_exists('hours', $data) ? count($data['hours']) > 0 : DB::table('vendor_hours')->where('vendor_id', $v->id)->exists(), 409, 'Working hours required.');
            abort_unless(DB::table('subscription_terms')->join('subscription_orders', 'subscription_orders.id', '=', 'subscription_terms.subscription_order_id')
                ->where('subscription_orders.vendor_id', $v->id)->where('subscription_terms.status', 'GRANTED')
                ->where('subscription_terms.start_at', '<=', now())->where('subscription_terms.end_at', '>', now())->exists(), 409, 'Active subscription required.');
        }
        DB::transaction(function () use ($v, $data, $blackouts) {
            if (array_key_exists('blackouts', $data)) {
                DB::table('vendor_resources')->where('vendor_id', $v->id)->orderBy('id')->lockForUpdate()->get(['id']);
                foreach ($blackouts as $item) {
                    $affected = DB::table('bookings')->where('vendor_id', $v->id)
                        ->whereIn('status', ['CONFIRMED', 'EN_ROUTE', 'IN_PROGRESS'])
                        ->where('scheduled_start_at', '<', $item['end_at'])->where('occupied_until', '>', $item['start_at'])
                        ->when($item['resource_id'], fn ($q) => $q->where('resource_id', $item['resource_id']))->exists();
                    abort_unless(!$affected, 409, 'Reschedule affected bookings before adding this blackout.');
                }
            }
            if (array_key_exists('hours', $data)) {
                DB::table('vendor_hours')->where('vendor_id', $v->id)->delete();
                foreach ($data['hours'] as $h) { DB::table('vendor_hours')->insert(['vendor_id' => $v->id, 'iso_weekday' => $h['iso_weekday'], 'start_local' => $h['start_local'], 'end_local' => $h['end_local'], 'allow_immediate' => $h['allow_immediate'] ?? true]); }
            }
            if (array_key_exists('is_online', $data)) { DB::table('vendors')->where('id', $v->id)->update(['is_online' => $data['is_online']]); }
            if (array_key_exists('blackouts', $data)) {
                DB::table('vendor_blackouts')->where('vendor_id', $v->id)->delete();
                if ($blackouts) { DB::table('vendor_blackouts')->insert($blackouts); }
            }
        });
        return $this->availability($request, $id);
    }

    public function jobs(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id);
        $data = $request->validate(['status' => ['nullable', Rule::in(['CONFIRMED','EN_ROUTE','IN_PROGRESS','COMPLETED','CANCELLED','NO_SHOW'])]]);
        $query = DB::table('bookings')->where('vendor_id', $v->id);
        $memberRole = DB::table('vendor_members')->where('vendor_id', $v->id)->where('user_id', $request->user()->id)->value('member_role');
        if ($memberRole === 'TECHNICIAN') {
            $query->whereIn('resource_id', DB::table('vendor_resources')->where('vendor_id', $v->id)
                ->where('technician_user_id', $request->user()->id)->select('id'));
        }
        if (isset($data['status'])) { $query->where('status', $data['status']); }
        $serializer = app(BookingController::class);
        $rows = $query->orderByDesc('id')->limit(100)->get();
        return response()->json(['data' => $rows->map(fn ($b) => $serializer->serializeBooking($b))->values()]);
    }

    public function earnings(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        $rows = DB::table('bookings')->leftJoin('payment_intents', 'payment_intents.booking_id', '=', 'bookings.id')
            ->leftJoin('settlement_items', 'settlement_items.booking_id', '=', 'bookings.id')
            ->where('bookings.vendor_id', $v->id)->where('bookings.status', 'COMPLETED')
            ->orderByDesc('bookings.id')->limit(100)
            ->get(['bookings.public_id as booking_id','bookings.booking_code','bookings.quote_minor',
                'bookings.collection_mode','payment_intents.status as payment_status',
                'settlement_items.net_minor','settlement_items.status as settlement_status']);
        return response()->json(['data' => $rows]);
    }

    public function rateRequests(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        return response()->json(['data' => DB::table('vendor_rate_requests')->where('vendor_id', $v->id)
            ->orderByDesc('id')->limit(100)->get(['id','service_id','city_id','regular_minor','premium_minor','status','reason','created_at'])]);
    }

    public function createRateRequest(Request $request, string $id): JsonResponse
    {
        $v = $this->vendor($request, $id, true);
        abort_unless($v->review_status === 'APPROVED', 409);
        $data = $request->validate([
            'service_id' => ['required','integer', Rule::exists('services', 'id')->where('is_active', true)],
            'regular_minor' => ['required','integer','between:100,10000000'],
            'premium_minor' => ['required','integer','between:100,10000000'],
        ]);
        abort_unless($data['premium_minor'] >= $data['regular_minor'], 422);
        abort_unless(DB::table('vendor_services')->where('vendor_id', $v->id)->where('service_id', $data['service_id'])->where('is_active', true)->exists(), 422);
        $cityId = DB::table('service_areas')->where('id', $v->primary_area_id)->value('city_id');
        abort_if(DB::table('vendor_rate_requests')->where('vendor_id', $v->id)->where('service_id', $data['service_id'])
            ->where('city_id', $cityId)->where('status', 'PENDING')->exists(), 409, 'Rate review already pending.');
        $rateId = DB::table('vendor_rate_requests')->insertGetId([
            'vendor_id' => $v->id, 'service_id' => $data['service_id'], 'city_id' => $cityId,
            'regular_minor' => $data['regular_minor'], 'premium_minor' => $data['premium_minor'],
            'submitted_by' => $request->user()->id,
        ]);
        return response()->json(['data' => DB::table('vendor_rate_requests')->where('id', $rateId)->first()], 201);
    }

    public function publicProfile(string $id): JsonResponse
    {
        $v = DB::table('vendors')
            ->where('public_id', $id)
            ->where('review_status', 'APPROVED')
            ->where('is_active', true)
            ->first([
                'id', 'public_id', 'business_name', 'vendor_type',
                'primary_area_id', 'experience_years', 'team_size',
                'description', 'languages', 'website', 'is_online',
            ]);
        abort_unless($v, 404);

        $area = DB::table('service_areas')
            ->where('id', $v->primary_area_id)
            ->first(['city_id', 'name', 'pin']);
        $cityName = $area ? DB::table('cities')->where('id', $area->city_id)->value('name') : null;

        $services = DB::table('vendor_services')
            ->join('services', 'services.id', '=', 'vendor_services.service_id')
            ->where('vendor_services.vendor_id', $v->id)
            ->where('vendor_services.is_active', true)
            ->where('services.is_active', true)
            ->orderBy('services.name')
            ->pluck('services.name')
            ->values();

        $completedJobs = DB::table('bookings')
            ->where('vendor_id', $v->id)
            ->where('status', 'COMPLETED')
            ->count();

        $ratingAgg = DB::table('booking_ratings')
            ->join('bookings', 'bookings.id', '=', 'booking_ratings.booking_id')
            ->where('bookings.vendor_id', $v->id)
            ->selectRaw('COUNT(*) as cnt, AVG(booking_ratings.score) as avg_score')
            ->first();

        $reviewCount = (int) ($ratingAgg->cnt ?? 0);
        $avgRating = $reviewCount > 0 ? round((float) $ratingAgg->avg_score, 1) : null;

        $breakdownRows = DB::table('booking_ratings')
            ->join('bookings', 'bookings.id', '=', 'booking_ratings.booking_id')
            ->where('bookings.vendor_id', $v->id)
            ->selectRaw('booking_ratings.score, COUNT(*) as cnt')
            ->groupBy('booking_ratings.score')
            ->pluck('cnt', 'score');
        $breakdown = [];
        for ($s = 5; $s >= 1; $s--) {
            $breakdown[(string) $s] = (int) ($breakdownRows[$s] ?? 0);
        }

        $reviews = DB::table('booking_ratings')
            ->join('bookings', 'bookings.id', '=', 'booking_ratings.booking_id')
            ->join('users', 'users.id', '=', 'bookings.customer_user_id')
            ->leftJoin('services', 'services.id', '=', 'bookings.service_id')
            ->where('bookings.vendor_id', $v->id)
            ->orderByDesc('booking_ratings.created_at')
            ->limit(20)
            ->get([
                'booking_ratings.score',
                'booking_ratings.comment',
                'booking_ratings.created_at',
                'services.name as service_name',
                'users.display_name as customer_name',
            ])
            ->map(function ($r) {
                $first = explode(' ', trim((string) ($r->customer_name ?? 'Customer')))[0] ?: 'Customer';
                return [
                    'score' => (int) $r->score,
                    'comment' => $r->comment ?? '',
                    'service_name' => $r->service_name ?? 'Service',
                    'customer_name' => $first,
                    'created_at' => $r->created_at
                        ? CarbonImmutable::parse($r->created_at, 'UTC')->toIso8601ZuluString()
                        : null,
                ];
            })
            ->values();

        return response()->json(['data' => [
            'id' => $v->public_id,
            'business_name' => $v->business_name,
            'vendor_type' => $v->vendor_type,
            'experience_years' => (int) ($v->experience_years ?? 0),
            'team_size' => (int) ($v->team_size ?? 1),
            'description' => $v->description ?? '',
            'languages' => $v->languages ?? '',
            'website' => $v->website,
            'city_name' => $cityName ?? '',
            'area_label' => $area ? "{$area->name} · {$area->pin}" : '',
            'is_online' => (bool) $v->is_online,
            'completed_jobs' => $completedJobs,
            'avg_rating' => $avgRating,
            'review_count' => $reviewCount,
            'rating_breakdown' => $breakdown,
            'services' => $services,
            'reviews' => $reviews,
        ]]);
    }

    public function decideRateRequest(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)
            ->whereIn('role_code', ['OPERATIONS','SUPER_ADMIN'])->exists(), 403);
        $data = $request->validate(['decision' => ['required', Rule::in(['APPROVED','REJECTED'])],
            'reason' => ['required_if:decision,REJECTED','nullable','string','max:300']]);
        $rate = DB::table('vendor_rate_requests')->where('id', $id)->first();
        abort_unless($rate, 404);
        abort_unless(DB::table('staff_city_scopes')->where('user_id', $request->user()->id)
            ->where('city_id', $rate->city_id)->exists(), 403);
        abort_unless($rate->submitted_by !== $request->user()->id, 403);
        abort_unless(DB::table('vendor_rate_requests')->where('id', $id)->where('status', 'PENDING')->update([
            'status' => $data['decision'], 'reason' => $data['reason'] ?? null,
            'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
        ]) === 1, 409);
        return response()->json(['data' => DB::table('vendor_rate_requests')->where('id', $id)->first()]);
    }
}
