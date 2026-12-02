<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PartStock;
use App\Services\LabelHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * API traceability label untuk APK Material Tracker.
 *
 * Satu endpoint untuk memindai QR label produksi (FG/WIP), label pengiriman
 * lorry, label receive material, maupun tag fisik polos guna menampilkan
 * riwayat lengkap mesin, waktu produksi, operator, dan asal material.
 */
class LabelHistoryApiController extends Controller
{
    public function __construct(
        private LabelHistoryService $labelHistoryService,
    ) {}

    public function resolve(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', PartStock::class);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:4096'],
        ]);

        $history = $this->labelHistoryService->resolve((string) $data['code']);

        if ($history === null) {
            return response()->json([
                'ok' => false,
                'message' => __('Label atau tag tidak ditemukan di riwayat sistem.'),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'data' => $history,
        ]);
    }
}
