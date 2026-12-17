<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Housekeeping\Services\RoomServiceFlagService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Oda otomasyonu / KNX ağ geçidi / Node-RED için oda servis işaretleri (docs/11-web-api.md §11.6). Anahtarın "rooms" kapsamı olmalı.
 *  - GET  /api/v1/rooms/service-flags: işaretli odalar (MUR / DND).
 *  - POST /api/v1/rooms/{oda no}/service-flags {"flag": "MUR"|"DND", "state": "on"|"off"}: idempotent; kaynak "api" ve istemci adıyla kaydedilir.
 */
class RoomServiceFlagApiController extends Controller
{
    public function index(): JsonResponse
    {
        $p = app(Property::class);
        $rows = DB::table('pms_rooms')->where('property_id', $p->id)->where('is_pseudo', false)->whereNull('deleted_at')->whereNotNull('service_flag')
            ->orderBy('number')->get(['number', 'service_flag', 'service_flag_at', 'service_flag_source', 'service_flag_source_name']);

        return response()->json(['data' => $rows->map(fn ($r) => $this->present($r))->values(), 'as_of' => now()->toIso8601String()]);
    }

    public function update(Request $request, string $room, RoomServiceFlagService $flags): JsonResponse
    {
        $p = app(Property::class);
        $request->merge(['flag' => strtolower((string) $request->input('flag')), 'state' => strtolower((string) $request->input('state'))]);
        $data = $request->validate(['flag' => ['required', Rule::in(RoomServiceFlagService::FLAGS)], 'state' => ['required', Rule::in(['on', 'off'])]]);
        $row = DB::table('pms_rooms')->where('property_id', $p->id)->where('number', $room)->where('is_pseudo', false)->whereNull('deleted_at')->first();
        if (! $row) {
            return response()->json(['error' => 'not_found', 'message' => 'Unknown room.'], 404);
        }
        $client = AuthenticateApiClient::client($request);
        try {
            $changed = $flags->set($p->id, (int) $row->id, $data['flag'], $data['state'] === 'on',
                ['source' => 'api', 'source_name' => $client?->name, 'api_client_id' => $client?->id]);
        } catch (HousekeepingException $e) {
            return response()->json(['error' => 'validation', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->present(DB::table('pms_rooms')->where('id', $row->id)->first()), 'changed' => $changed]);
    }

    /** @return array<string, mixed> */
    private function present(object $r): array
    {
        return ['room' => $r->number, 'flag' => $r->service_flag ? strtoupper($r->service_flag) : null,
            'set_at' => $r->service_flag_at ? \Illuminate\Support\Carbon::parse($r->service_flag_at)->toIso8601String() : null,
            'source' => $r->service_flag_source, 'source_name' => $r->service_flag_source_name];
    }
}
