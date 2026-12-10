<?php

namespace App\Http\Controllers;

use App\Models\MaterialReturn;
use App\Models\PartStock;
use App\Models\StockNgUsage;
use App\Support\QrSvg;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class StockNgController extends Controller
{
    public function index(Request $request): Response
    {
        $tab = (string) $request->input('tab', 'stocks');
        $tab = in_array($tab, ['stocks', 'usages'], true) ? $tab : 'stocks';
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
            ->paginate(20, ['*'], 'stocks_page')
            ->withQueryString();

        $usages = StockNgUsage::query()
            ->with([
                'part:id,part_number,part_name,model',
                'workOrder:id,wo_no',
                'authorizer:id,name',
                'executor:id,name',
            ])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('usage_no', 'ilike', "%{$search}%")
                        ->orWhere('tag', 'ilike', "%{$search}%")
                        ->orWhere('reason', 'ilike', "%{$search}%")
                        ->orWhereHas('part', fn ($p) => $p
                            ->where('part_number', 'ilike', "%{$search}%")
                            ->orWhere('part_name', 'ilike', "%{$search}%")
                            ->orWhere('model', 'ilike', "%{$search}%"));
                });
            })
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'usages_page')
            ->withQueryString();

        return Inertia::render('Production/StockNg/Index', [
            'tab' => $tab,
            'stocks' => $stocks,
            'usages' => $usages,
            'filters' => [
                'search' => $search,
            ],
            'ngReasons' => MaterialReturn::NG_REASONS,
        ]);
    }

    public function label(PartStock $partStock): HttpResponse
    {
        abort_unless($partStock->stock_category === PartStock::CATEGORY_NG, 404);

        $partStock->load([
            'part:id,part_number,part_name,model',
            'materialReturn:id,return_no,ng_reason,work_order_id',
            'materialReturn.workOrder:id,wo_no',
            'receive.arrivalItem.arrival.supplier',
        ]);

        $invoice = $partStock->receive?->invoice_no ?? '';
        $supplier = $partStock->receive?->arrivalItem?->arrival?->senderName() ?? '';
        $qrPayload = json_encode([
            'tag' => $partStock->tag,
            'part_id' => $partStock->part_id,
            'part_no' => $partStock->part?->part_number,
            'part_name' => $partStock->part?->part_name,
            'qty' => (float) $partStock->qty,
            'qty_unit' => $partStock->qty_unit,
            'stock_category' => 'ng',
            'return_no' => $partStock->materialReturn?->return_no,
        ], JSON_UNESCAPED_SLASHES);

        $qrSvg = QrSvg::make((string) $qrPayload, 160);
        $qrDataUri = $qrSvg !== '' ? 'data:image/svg+xml;base64,'.base64_encode($qrSvg) : '';
        $logoPath = public_path('images/logo.png');
        $logoDataUri = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath)) : '';
        $ngReasonKey = $partStock->materialReturn?->ng_reason;

        $pdf = Pdf::loadView('material-returns.label', [
            'tag' => $partStock->tag,
            'isNg' => true,
            'returnNo' => $partStock->materialReturn?->return_no ?? '-',
            'woNo' => $partStock->materialReturn?->workOrder?->wo_no ?? '-',
            'partNumber' => $partStock->part?->part_number ?? '-',
            'partName' => $partStock->part?->part_name ?? '-',
            'model' => $partStock->part?->model ?? '-',
            'qty' => (float) $partStock->qty,
            'uom' => $partStock->qty_unit ?? '-',
            'location' => $partStock->location_code ?? '-',
            'invoice' => $invoice !== '' ? $invoice : '-',
            'supplier' => $supplier !== '' ? $supplier : '-',
            'ngReason' => $ngReasonKey ? (MaterialReturn::NG_REASONS[$ngReasonKey] ?? $ngReasonKey) : null,
            'qrDataUri' => $qrDataUri,
            'logoDataUri' => $logoDataUri,
        ])->setPaper([0, 0, 283.46, 212.60]);

        return $pdf->stream("label-ng-{$partStock->tag}.pdf");
    }
}
