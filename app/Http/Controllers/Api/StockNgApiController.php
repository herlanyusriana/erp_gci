<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MaterialReturn;
use App\Models\PartStock;
use App\Models\StockNgUsage;
use App\Services\StockNgService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockNgApiController extends Controller
{
    public function __construct(
        private StockNgService $stockNgService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));

        $stocks = PartStock::query()
            ->ng()
            ->where('qty', '>', 0)
            ->with([
                'part:id,part_number,part_name,model',
                'materialReturn:id,return_no,ng_reason,work_order_id',
                'materialReturn.workOrder:id,wo_no',
            ])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('tag', 'ilike', "%{$search}%")
                        ->orWhere('location_code', 'ilike', "%{$search}%")
                        ->orWhereHas('part', fn ($p) => $p
                            ->where('part_number', 'ilike', "%{$search}%")
                            ->orWhere('part_name', 'ilike', "%{$search}%")
                            ->orWhere('model', 'ilike', "%{$search}%"));
                });
            })
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json([
            'ok' => true,
            'data' => $stocks->map(fn (PartStock $s) => $this->serializeNgStock($s))->values(),
        ]);
    }

    public function resolveTag(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tag' => ['required', 'string', 'max:2000'],
        ]);

        $rawTag = trim($data['tag']);
        if (str_starts_with($rawTag, '{')) {
            $decoded = json_decode($rawTag, true);
            if (is_array($decoded) && isset($decoded['tag'])) {
                $rawTag = trim((string) $decoded['tag']);
            }
        }

        $stock = PartStock::query()
            ->ng()
            ->where('qty', '>', 0)
            ->whereRaw("LOWER(COALESCE(tag, '')) = ?", [mb_strtolower($rawTag)])
            ->with([
                'part:id,part_number,part_name,model',
                'materialReturn:id,return_no,ng_reason,work_order_id',
                'materialReturn.workOrder:id,wo_no',
            ])
            ->first();

        if ($stock === null) {
            return response()->json([
                'ok' => false,
                'message' => __('Tag Stock NG tidak ditemukan atau saldo sudah habis.'),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'data' => $this->serializeNgStock($stock),
        ]);
    }

    public function executeUsage(Request $request): JsonResponse
    {
        $data = $request->validate([
            'part_stock_id' => ['nullable', 'integer', 'exists:part_stocks,id'],
            'tag' => ['nullable', 'string', 'max:2000'],
            'usage_type' => ['required', 'string', 'in:special_using,scrap,return_supplier'],
            'work_order_id' => ['nullable', 'integer', 'exists:work_orders,id'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);

        $neededPerm = $data['usage_type'] === StockNgUsage::TYPE_SPECIAL_USING
            ? 'stock_ng.special_use'
            : 'stock_ng.dispose';

        abort_unless(
            $request->user()?->hasPermission($neededPerm) ?? false,
            403,
            __('Tidak memiliki otorisasi untuk aksi Stock NG ini.'),
        );

        $usage = $this->stockNgService->executeUsage($data, (int) $request->user()->id);
        $usage->load(['part:id,part_number,part_name,model', 'workOrder:id,wo_no']);

        return response()->json([
            'ok' => true,
            'message' => __('Pengeluaran Stock NG :no berhasil dicatat.', ['no' => $usage->usage_no]),
            'data' => [
                'id' => $usage->id,
                'usage_no' => $usage->usage_no,
                'tag' => $usage->tag,
                'usage_type' => $usage->usage_type,
                'qty' => (float) $usage->qty,
                'uom' => $usage->uom,
                'reason' => $usage->reason,
                'wo_no' => $usage->workOrder?->wo_no,
                'part' => [
                    'part_number' => $usage->part?->part_number,
                    'part_name' => $usage->part?->part_name,
                    'model' => $usage->part?->model,
                ],
                'executed_at' => $usage->executed_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeNgStock(PartStock $s): array
    {
        $ngReason = $s->materialReturn?->ng_reason;

        return [
            'id' => $s->id,
            'part_id' => $s->part_id,
            'tag' => $s->tag,
            'qty' => (float) $s->qty,
            'uom' => $s->qty_unit,
            'location_code' => $s->location_code,
            'remarks' => $s->remarks,
            'return_no' => $s->materialReturn?->return_no,
            'wo_no' => $s->materialReturn?->workOrder?->wo_no,
            'ng_reason' => $ngReason,
            'ng_reason_label' => $ngReason ? (MaterialReturn::NG_REASONS[$ngReason] ?? $ngReason) : null,
            'part' => [
                'part_number' => $s->part?->part_number,
                'part_name' => $s->part?->part_name,
                'model' => $s->part?->model,
            ],
            'received_at' => $s->received_at?->toIso8601String(),
        ];
    }
}
