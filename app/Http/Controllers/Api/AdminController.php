<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    private function requireRole(Request $request, array $allowed): void
    {
        abort_unless(DB::table('user_roles')->where('user_id', $request->user()->id)->whereIn('role_code', $allowed)->exists(), 403);
    }

    private function scopedCities(Request $request)
    {
        return DB::table('staff_city_scopes')->where('user_id', $request->user()->id)->select('city_id');
    }

    public function customers(Request $request): JsonResponse
    {
        $this->requireRole($request, ['SUPPORT', 'OPERATIONS', 'SUPER_ADMIN']);
        $input = $request->validate(['city_id' => ['nullable', 'integer', 'min:1'], 'cursor' => ['nullable', 'string'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $query = DB::table('customer_profiles')->join('users', 'users.id', '=', 'customer_profiles.user_id')->join('cities', 'cities.id', '=', 'customer_profiles.default_city_id')
            ->whereIn('customer_profiles.default_city_id', $this->scopedCities($request));
        if (isset($input['city_id'])) {
            $query->where('customer_profiles.default_city_id', $input['city_id']);
        }
        $rows = $query->orderBy('users.id')->cursorPaginate($input['limit'] ?? 25, ['users.id as cursor_id', 'users.public_id', 'users.display_name', 'users.status', 'cities.name as city'], 'cursor', $input['cursor'] ?? null);
        $items = collect($rows->items())->map(function ($row) {
            unset($row->cursor_id);
            return $row;
        })->all();
        return response()->json(['data' => $items, 'meta' => ['next_cursor' => $rows->nextCursor()?->encode()]]);
    }

    public function catalog(Request $request): JsonResponse
    {
        $this->requireRole($request, ['OPERATIONS', 'SUPER_ADMIN']);
        $services = DB::table('services')->join('categories', 'categories.id', '=', 'services.category_id')->orderBy('categories.sort_order')->orderBy('services.id')
            ->get(['services.id', 'services.name', 'categories.name as category', 'services.duration_minutes', 'services.is_active']);
        $areas = DB::table('service_areas')->join('cities', 'cities.id', '=', 'service_areas.city_id')->whereIn('service_areas.city_id', $this->scopedCities($request))
            ->orderBy('cities.name')->orderBy('service_areas.name')->get(['service_areas.id', 'service_areas.name', 'service_areas.pin', 'service_areas.is_active', 'cities.name as city']);
        return response()->json(['data' => ['services' => $services, 'areas' => $areas]]);
    }
}
