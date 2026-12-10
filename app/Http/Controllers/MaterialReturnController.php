<?php

namespace App\Http\Controllers;

use App\Exports\MaterialReturnExport;
use App\Models\MaterialReturn;
use App\Support\QrSvg;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MaterialReturnController extends Controller
{
    public function index(Request $request): Response
    {
        $status = (string) $request->input('status', '');
        $condition = (string) $request->input('condition', '');
        $search = trim((string) $request->input('search', ''));

        $returns = MaterialReturn::query()
            ->with([
                'workOrder:id,wo_no,status',
                'part:id,part_number,part_name,model',
                'requester:id,name',
                'iqcVerifier:id,name',
                'receiver:id,name',
            ])
            ->when($status !== '' && in_array($status, MaterialReturn::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($condition !== '' && in_array($condition, ['ok', 'ng'], true), fn ($q) => $q->where('condition', $condition))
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
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $summary = [
            'pending_iqc' => MaterialReturn::query()->where('status', MaterialReturn::STATUS_PENDING_IQC)->count(),
            'pending_warehouse' => MaterialReturn::query()->where('status', MaterialReturn::STATUS_PENDING_WAREHOUSE)->count(),
            'received_ok' => MaterialReturn::query()->where('status', MaterialReturn::STATUS_RECEIVED_OK)->count(),
            'received_ng' => MaterialReturn::query()->where('status', MaterialReturn::STATUS_RECEIVED_NG)->count(),
            'replacement_pending' => MaterialReturn::query()
                ->where('replacement_requested', true)
                ->where('status', '!=', MaterialReturn::STATUS_CANCELLED)
                ->whereColumn('replacement_fulfilled_qty', '<', 'qty')
                ->count(),
        ];

        return Inertia::render('Production/MaterialReturn/Index', [
            'returns' => $returns,
            'summary' => $summary,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'condition' => $condition,
            ],
            'statuses' => MaterialReturn::STATUSES,
            'ngReasons' => MaterialReturn::NG_REASONS,
        ]);
    }

    public function show(MaterialReturn $materialReturn): Response
    {
        $materialReturn->load([
            'workOrder:id,wo_no,status,part_id',
            'workOrder.part:id,part_number,part_name,model',
            'materialIssue:id,issue_no,issue_date',
            'part:id,part_number,part_name,model',
            'requester:id,name',
            'iqcVerifier:id,name',
            'receiver:id,name',
            'resultStock:id,tag,qty,qty_unit,location_code,stock_category',
        ]);

        $photoCount = is_array($materialReturn->photo_paths) ? count($materialReturn->photo_paths) : 0;
        $photoUrls = [];
        for ($i = 0; $i < $photoCount; $i++) {
            $photoUrls[] = route('material-returns.photo', ['materialReturn' => $materialReturn->id, 'index' => $i]);
        }

        return Inertia::render('Production/MaterialReturn/Show', [
            'materialReturn' => $materialReturn,
            'photoUrls' => $photoUrls,
            'ngReasons' => MaterialReturn::NG_REASONS,
        ]);
    }

    public function print(MaterialReturn $materialReturn): HttpResponse
    {
        $materialReturn->load([
            'workOrder:id,wo_no,status',
            'materialIssue:id,issue_no,issue_date',
            'part:id,part_number,part_name,model',
            'requester:id,name',
            'iqcVerifier:id,name',
            'receiver:id,name',
        ]);

        $pdf = Pdf::loadView('material-returns.print', [
            'materialReturn' => $materialReturn,
            'ngReasons' => MaterialReturn::NG_REASONS,
        ])->setPaper('a5', 'landscape');

        return $pdf->stream("{$materialReturn->return_no}.pdf");
    }

    public function label(MaterialReturn $materialReturn): HttpResponse
    {
        $materialReturn->load([
            'workOrder:id,wo_no',
            'part:id,part_number,part_name,model',
            'resultStock.receive.arrivalItem.arrival.supplier',
            'sourceStock.receive.arrivalItem.arrival.supplier',
        ]);

        $stock = $materialReturn->resultStock ?? $materialReturn->sourceStock;
        $tag = $materialReturn->result_tag ?? $materialReturn->source_tag;
        $isNg = $materialReturn->status === MaterialReturn::STATUS_RECEIVED_NG
            || ($stock?->stock_category === 'ng');
        $qty = (float) ($materialReturn->received_qty ?? $materialReturn->qty);
        $receive = $stock?->receive;
        $invoice = $receive?->invoice_no ?? '';
        $supplier = $receive?->arrivalItem?->arrival?->senderName() ?? '';

        $qrPayload = json_encode([
            'tag' => $tag,
            'receive_id' => $stock?->receive_id,
            'part_id' => $materialReturn->part_id,
            'part_no' => $materialReturn->part?->part_number,
            'part_name' => $materialReturn->part?->part_name,
            'qty' => $qty,
            'qty_unit' => $materialReturn->uom,
            'invoice' => $invoice,
            'supplier' => $supplier,
            'stock_category' => $isNg ? 'ng' : 'ok',
            'return_no' => $materialReturn->return_no,
        ], JSON_UNESCAPED_SLASHES);

        $qrSvg = QrSvg::make((string) $qrPayload, 160);
        $qrDataUri = $qrSvg !== '' ? 'data:image/svg+xml;base64,'.base64_encode($qrSvg) : '';
        $logoPath = public_path('images/logo.png');
        $logoDataUri = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath)) : '';

        $pdf = Pdf::loadView('material-returns.label', [
            'tag' => $tag,
            'isNg' => $isNg,
            'returnNo' => $materialReturn->return_no,
            'woNo' => $materialReturn->workOrder?->wo_no ?? '-',
            'partNumber' => $materialReturn->part?->part_number ?? '-',
            'partName' => $materialReturn->part?->part_name ?? '-',
            'model' => $materialReturn->part?->model ?? '-',
            'qty' => $qty,
            'uom' => $materialReturn->uom,
            'location' => $materialReturn->destination_location_code ?? '-',
            'invoice' => $invoice !== '' ? $invoice : '-',
            'supplier' => $supplier !== '' ? $supplier : '-',
            'ngReason' => $materialReturn->ng_reason ? (MaterialReturn::NG_REASONS[$materialReturn->ng_reason] ?? $materialReturn->ng_reason) : null,
            'qrDataUri' => $qrDataUri,
            'logoDataUri' => $logoDataUri,
        ])->setPaper([0, 0, 283.46, 212.60]); // 100mm x 75mm

        return $pdf->stream("label-{$tag}.pdf");
    }

    public function photo(MaterialReturn $materialReturn, int $index): BinaryFileResponse
    {
        $paths = $materialReturn->photo_paths ?? [];
        if (! isset($paths[$index]) || ! Storage::disk('local')->exists($paths[$index])) {
            abort(404);
        }

        return response()->file(Storage::disk('local')->path($paths[$index]));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $status = (string) $request->input('status', '');
        $condition = (string) $request->input('condition', '');
        $search = trim((string) $request->input('search', ''));

        return Excel::download(
            new MaterialReturnExport($status, $condition, $search),
            'material-returns-'.now()->format('Ymd-His').'.xlsx',
        );
    }
}
