<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = DB::table('notifications')->where('user_id', $request->user()->id)
            ->orderByDesc('id')->limit(100)
            ->get(['id','title','message','target_type','target_public_id','read_at','created_at']);
        return response()->json(['data' => $rows]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $updated = DB::table('notifications')->where('id', $id)->where('user_id', $request->user()->id)
            ->whereNull('read_at')->update(['read_at' => now()]);
        abort_unless($updated || DB::table('notifications')->where('id', $id)->where('user_id', $request->user()->id)->exists(), 404);
        return response()->json(['data' => ['id' => $id, 'read' => true]]);
    }
}
