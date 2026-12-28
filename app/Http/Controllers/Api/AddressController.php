<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AddressController extends Controller
{
    private function requireCustomer(Request $request): void
    {
        abort_unless(DB::table('customer_profiles')->where('user_id', $request->user()->id)->exists(), 403);
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireCustomer($request);
        return response()->json(['data' => DB::table('customer_addresses')->where('customer_user_id', $request->user()->id)->where('is_active', true)->orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireCustomer($request);
        $data = $this->validateAddress($request);
        $data['customer_user_id'] = $request->user()->id;
        $id = DB::table('customer_addresses')->insertGetId($data);
        return response()->json(['data' => DB::table('customer_addresses')->where('id', $id)->first()], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->requireCustomer($request);
        $query = DB::table('customer_addresses')->where('id', $id)->where('customer_user_id', $request->user()->id);
        abort_unless($query->exists(), 404);
        $data = $this->validateAddress($request, true);
        if ($data !== []) { $query->update($data); }
        return response()->json(['data' => $query->first()]);
    }

    private function validateAddress(Request $request, bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';
        return $request->validate([
            'label' => [$presence,'string','min:1','max:40'],
            'area_id' => [$presence,'integer', Rule::exists('service_areas', 'id')->where(fn ($q) => $q->where('is_active', true)->whereIn('city_id', DB::table('cities')->where('is_active', true)->select('id')))],
            'address_line' => [$presence,'string','min:5','max:140'],
            'property_type' => [$presence, Rule::in(['HOME','APARTMENT','OFFICE','SHOP'])],
            'landmark' => ['nullable','string','max:100'],
            'contact_name' => ['nullable','string','max:80'],
            'contact_mobile' => [$presence,'regex:/^\+91[0-9]{10}$/'],
            'access_notes' => ['nullable','string','max:140'],
            'is_active' => ['sometimes','boolean'],
        ]);
    }
}
