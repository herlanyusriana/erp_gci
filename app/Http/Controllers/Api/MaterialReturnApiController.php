<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MaterialReturn;
use App\Services\MaterialReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MaterialReturnApiController extends Controller
{
    public function __construct(
        private MaterialReturnService $returnService,
    ) {}

    public function resolveTag(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tag' => ['required', 'string', 'max:2000'],
        ]);

        $matches = $this->returnService->resolveTag($data['tag']);

        if ($matches === []) {
            return response()->json([
                'ok' => false,
                'message' => __('Tag tidak ditemukan pada daftar Material Issue yang aktif atau seluruh qty sudah di-return.'),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'data' => $matches,
            'ng_reasons' => MaterialReturn::NG_REASONS,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->input('status', '');
        $scope = (string) $request->input('scope', '');
        $search = trim((string) $request->input('search', ''));

        $query = MaterialReturn::query()
            ->with([
                'workOrder:id,wo_no,status',
                'part:id,part_number,part_name,model',
                'requester:id,name',
                'iqcVerifier:id,name',
                'receiver:id,name',
            ])
            ->when($status !== '' && in_array($status, MaterialReturn::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($scope === 'my', fn ($q) => $q->where('requested_by', $request->user()->id))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('return_no', 'ilike', "%{$search}%")
                        ->orWhere('source_tag', 'ilike', "%{$search}%")
                        ->orWhere('result_tag', 'ilike', "%{$search}%")
                        ->orWhereHas('workOrder', fn ($wo) => $wo->where('wo_no', 'ilike', "%{$search}%"))
                        ->orWhereHas('part', fn ($p) => $p
                            ->where('part_number', 'ilike', "%{$search}%")
                            ->orWhere('part_name', 'ilike', "%{$search}%")
                            ->orWhere('model', 'ilike', "%{$search}%"));
                });
            })
            ->orderByDesc('id');

        $rows = $query->limit(min(max((int) $request->input('limit', 100), 1), 300))->get();

        return response()->json([
            'ok' => true,
            'data' => $rows->map(fn (MaterialReturn $r) => $this->serializeReturn($r))->values(),
            'ng_reasons' => MaterialReturn::NG_REASONS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'material_issue_item_id' => ['required', 'integer', 'exists:material_issue_items,id'],
            'qty' => ['required', 'numeric', 'gt:0'],
            'condition' => ['required', 'string', 'in:ok,ng'],
            'ng_reason' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'replacement_requested' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'photos' => ['nullable', 'array', 'max:5'],
            'photos.*' => ['file', 'image', 'max:5120'],
        ]);

        $photoPaths = [];
        if ($request->hasFile('photos')) {
            foreach ($request->file('photos') as $file) {
                $photoPaths[] = $file->store('material-returns/ng', 'local');
            }
        }

        $return = $this->returnService->createReturn([
            'material_issue_item_id' => (int) $data['material_issue_item_id'],
            'qty' => $data['qty'],
            'condition' => $data['condition'],
            'ng_reason' => $data['ng_reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'photo_paths' => $photoPaths,
            'replacement_requested' => $request->boolean('replacement_requested', $data['condition'] === MaterialReturn::CONDITION_NG),
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ], (int) $request->user()->id);

        $return->load([
            'workOrder:id,wo_no,status',
            'part:id,part_number,part_name,model',
            'requester:id,name',
        ]);

        return response()->json([
            'ok' => true,
            'message' => __('Return Material :no berhasil diajukan.', ['no' => $return->return_no]),
            'data' => $this->serializeReturn($return),
        ], 201);
    }

    public function verifyIqc(Request $request, MaterialReturn $materialReturn): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', 'in:release_ok,stock_ng'],
            'location_code' => ['nullable', 'string', 'max:64'],
            'iqc_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->returnService->verifyIqc(
            return: $materialReturn,
            decision: $data['decision'],
            locationCode: $data['location_code'] ?? null,
            iqcNotes: $data['iqc_notes'] ?? null,
            userId: (int) $request->user()->id,
        );

        $updated->load([
            'workOrder:id,wo_no,status',
            'part:id,part_number,part_name,model',
            'requester:id,name',
            'iqcVerifier:id,name',
            'receiver:id,name',
        ]);

        return response()->json([
            'ok' => true,
            'message' => $data['decision'] === 'release_ok'
                ? __('Material di-release sebagai Stok OK — menunggu penerimaan Gudang.')
                : __('Material dikonfirmasi masuk Stock NG (:tag).', ['tag' => $updated->result_tag]),
            'data' => $this->serializeReturn($updated),
        ]);
    }

    public function receive(Request $request, MaterialReturn $materialReturn): JsonResponse
    {
        $data = $request->validate([
            'received_qty' => ['required', 'numeric', 'gt:0'],
            'location_code' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->returnService->receiveWarehouse(
            return: $materialReturn,
            receivedQty: (float) $data['received_qty'],
            locationCode: $data['location_code'],
            notes: $data['notes'] ?? null,
            userId: (int) $request->user()->id,
        );

        $updated->load([
            'workOrder:id,wo_no,status',
            'part:id,part_number,part_name,model',
            'requester:id,name',
            'iqcVerifier:id,name',
            'receiver:id,name',
        ]);

        $isNewTag = $updated->result_tag !== null && $updated->result_tag !== $updated->source_tag;

        return response()->json([
            'ok' => true,
            'message' => $isNewTag
                ? __('Diterima Gudang dengan Tag Sisa baru :tag (silakan cetak label QR di Web).', ['tag' => $updated->result_tag])
                : __('Diterima Gudang kembali pada Tag :tag.', ['tag' => $updated->result_tag]),
            'data' => $this->serializeReturn($updated),
        ]);
    }

    public function photo(MaterialReturn $materialReturn, int $index): BinaryFileResponse
    {
        $paths = $materialReturn->photo_paths ?? [];
        if (! isset($paths[$index]) || ! Storage::disk('local')->exists($paths[$index])) {
            abort(404);
        }

        return response()->file(Storage::disk('local')->path($paths[$index]));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeReturn(MaterialReturn $r): array
    {
        $photoCount = is_array($r->photo_paths) ? count($r->photo_paths) : 0;
        $photoUrls = [];
        for ($i = 0; $i < $photoCount; $i++) {
            $photoUrls[] = route('api.material-returns.photo', ['materialReturn' => $r->id, 'index' => $i], false);
        }

        return [
            'id' => $r->id,
            'return_no' => $r->return_no,
            'work_order_id' => $r->work_order_id,
            'wo_no' => $r->workOrder?->wo_no,
            'wo_status' => $r->workOrder?->status,
            'part_id' => $r->part_id,
            'part' => [
                'part_number' => $r->part?->part_number,
                'part_name' => $r->part?->part_name,
                'model' => $r->part?->model,
            ],
            'source_tag' => $r->source_tag,
            'result_tag' => $r->result_tag,
            'needs_new_label' => $r->result_tag !== null && $r->result_tag !== $r->source_tag,
            'return_type' => $r->return_type,
            'condition' => $r->condition,
            'final_condition' => $r->final_condition,
            'qty' => (float) $r->qty,
            'received_qty' => $r->received_qty !== null ? (float) $r->received_qty : null,
            'uom' => $r->uom,
            'status' => $r->status,
            'ng_reason' => $r->ng_reason,
            'ng_reason_label' => $r->ng_reason ? (MaterialReturn::NG_REASONS[$r->ng_reason] ?? $r->ng_reason) : null,
            'notes' => $r->notes,
            'photo_urls' => $photoUrls,
            'replacement_requested' => (bool) $r->replacement_requested,
            'replacement_fulfilled_qty' => (float) $r->replacement_fulfilled_qty,
            'remaining_replacement_qty' => $r->remainingReplacementQty(),
            'destination_location_code' => $r->destination_location_code,
            'requested_by_name' => $r->requester?->name,
            'requested_at' => $r->requested_at?->toIso8601String(),
            'iqc_verified_by_name' => $r->iqcVerifier?->name,
            'iqc_verified_at' => $r->iqc_verified_at?->toIso8601String(),
            'iqc_notes' => $r->iqc_notes,
            'received_by_name' => $r->receiver?->name,
            'received_at' => $r->received_at?->toIso8601String(),
        ];
    }
}
