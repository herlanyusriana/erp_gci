<?php

namespace App\Http\Controllers;

use App\Models\ConfigMaster;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliveryScan;
use App\Services\DeliveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengiriman barang jadi per customer.
 *
 * Dokumen lahir dari picking list (satu customer = satu dokumen), bukan dibuat
 * manual. Operator memindai tag FG di area asal; stok dipotong saat barang
 * dipindah ke area pengiriman.
 */
class DeliveryController extends Controller
{
    public function __construct(private DeliveryService $deliveryService) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Delivery::class);

        $deliveries = Delivery::query()
            ->with(['customer:id,customer_code,customer_name'])
            ->withCount('items')
            ->when($request->input('search'), fn ($q, $s) => $q
                ->where(fn ($w) => $w
                    ->where('delivery_no', 'ilike', "%{$s}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('customer_name', 'ilike', "%{$s}%"))))
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->input('from'), fn ($q, $d) => $q->whereDate('delivery_date', '>=', $d))
            ->when($request->input('to'), fn ($q, $d) => $q->whereDate('delivery_date', '<=', $d))
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('Outgoing/Delivery/Index', [
            'deliveries' => $deliveries,
            'filters' => $request->only('search', 'status', 'from', 'to'),
            'statuses' => Delivery::STATUSES,
        ]);
    }

    public function show(Delivery $delivery): Response
    {
        Gate::authorize('view', $delivery);

        if (! $delivery->isReleased()) {
            $this->deliveryService->syncPricesFromMaster($delivery, onlyMissing: true);
        }

        $delivery->load([
            'customer',
            'items.part:id,part_number,part_name,model,nett_weight',
            'scans.part:id,part_number,part_name,model',
            'scans.scanner:id,name',
        ]);

        return Inertia::render('Outgoing/Delivery/Show', [
            'delivery' => $delivery,
            // Tag hasil pindai per part; baris rencana sendiri tidak memegang tag.
            'scannedTags' => $delivery->scannedTagsByPart(),
            'prepLocation' => $this->deliveryService->deliveryPrepLocationCode(),
            'loading' => $this->deliveryService->loadingContext($delivery),
            'trolleys' => $this->deliveryService->availableTrolleys($this->preferredTrolleyKind($delivery)),
            'trolleyMasterEmpty' => $this->deliveryService->trolleyMasterIsEmpty(),
            'can' => [
                'oqc' => Gate::allows('oqc', $delivery),
            ],
        ]);
    }

    public function destroy(Delivery $delivery): RedirectResponse
    {
        Gate::authorize('delete', $delivery);

        if ($delivery->isReleased()) {
            return back()->with('error', __('Pengiriman yang dokumennya sudah dirilis tidak dapat dihapus.'));
        }

        // Barang yang sudah dipindah (dan stoknya dipotong) dikembalikan dulu.
        if ($delivery->stockDeducted()) {
            $this->deliveryService->returnToOrigin($delivery);
        }

        $delivery->delete();

        return redirect()->route('deliveries.index')->with('success', __('Pengiriman dihapus.'));
    }

    /** Pindahkan seluruh tag ke area pengiriman. */
    public function pick(Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $this->deliveryService->moveToPreparation($delivery);

        return back()->with('success', __('Barang dipindah ke area pengiriman.'));
    }

    /** Kembalikan tag ke lokasi asal (batal picking). */
    public function returnToOrigin(Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $this->deliveryService->returnToOrigin($delivery);

        return back()->with('success', __('Barang dikembalikan ke lokasi asal.'));
    }

    /** Tahap 3 — QC menyatakan barang lolos. */
    public function passQc(Request $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('oqc', $delivery);

        $validated = $request->validate([
            'qc_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->deliveryService->passQc(
            $delivery,
            $request->user()?->id,
            $validated['qc_notes'] ?? null,
        );

        return back()->with('success', __('QC lolos. Label pengiriman bisa dirilis.'));
    }

    /** Tahap 3 — QC menolak, picking harus diperbaiki. */
    public function rejectQc(Request $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('oqc', $delivery);

        $validated = $request->validate([
            'qc_notes' => ['required', 'string', 'max:500'],
        ], [
            'qc_notes.required' => __('Isi alasan penolakan QC.'),
        ]);

        $this->deliveryService->rejectQc(
            $delivery,
            $request->user()?->id,
            $validated['qc_notes'],
        );

        return back()->with('success', __('QC menolak. Perbaiki picking lalu ulangi QC.'));
    }

    /** Pindai manual dari web (cadangan bila kamera APK tidak dipakai). */
    public function scan(Request $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:1000'],
            'qty' => ['nullable', 'numeric', 'min:0.0001'],
            'part_id' => ['nullable', 'integer', 'exists:parts,id'],
        ]);

        $this->deliveryService->recordScan(
            $delivery,
            $validated['code'],
            $request->user()?->id,
            isset($validated['qty']) ? (float) $validated['qty'] : null,
            isset($validated['part_id']) ? (int) $validated['part_id'] : null,
        );

        return back()->with('success', __('Hasil pindai tersimpan.'));
    }

    /** Hapus satu hasil pindai yang salah. */
    public function destroyScan(Delivery $delivery, DeliveryScan $scan): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        abort_unless((int) $scan->delivery_id === (int) $delivery->id, 404);

        // Setelah pindah, stok sudah dipotong; hapus scan akan membuat selisih.
        if (! $delivery->isDraft()) {
            return back()->with('error', __('Scan hanya dapat dihapus sebelum barang dipindah ke area pengiriman.'));
        }

        // Scan yang stoknya sudah dipotong (mis. setelah OQC ditolak) tidak boleh
        // dihapus begitu saja: stoknya harus dipulihkan dulu lewat "Kembalikan".
        if ($scan->deducted_qty !== null) {
            return back()->with('error', __('Scan ini sudah memotong stok. Kembalikan barang ke lokasi asal sebelum menghapusnya.'));
        }

        $scan->delete();

        return back()->with('success', __('Hasil pindai dihapus.'));
    }

    /** Picking: centang/lepas centang "FG sudah diambil". */
    public function toggleItemPicked(Delivery $delivery, DeliveryItem $item): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        abort_unless((int) $item->delivery_id === (int) $delivery->id, 404);

        if (! $delivery->isDraft()) {
            return back()->with('error', __('Centang pengambilan hanya bisa diubah pada tahap picking.'));
        }

        $item->update(['is_picked' => ! $item->is_picked]);

        return back();
    }

    /** Simpan No. PEN / AJU / Invoice / Packing List & metadata dokumen sebelum submit. */
    public function updateDocuments(Request $request, Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $validated = $request->validate([
            'pen_no' => ['nullable', 'string', 'max:255'],
            'aju_no' => ['nullable', 'string', 'max:255'],
            'invoice_no' => ['nullable', 'string', 'max:255'],
            'packing_list_no' => ['nullable', 'string', 'max:255'],
            'lc_no' => ['nullable', 'string', 'max:255'],
            'lc_bank' => ['nullable', 'string', 'max:255'],
            'port_of_loading' => ['nullable', 'string', 'max:255'],
            'carrier' => ['nullable', 'string', 'max:255'],
            'sailing_date' => ['nullable', 'date'],
            'document_remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->deliveryService->saveDocuments($delivery, $validated, $request->user()?->id);

        return back()->with('success', __('Dokumen pengiriman disimpan.'));
    }

    /** Rilis data pengiriman ke CEISA (syarat input No. PEN/AJU). */
    public function releaseCeisa(Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $this->deliveryService->releaseCeisa($delivery, request()->user()?->id);

        return back()->with('success', __('Data CEISA dirilis. Isi No. PEN dan No. AJU.'));
    }

    /** Submit outgoing: barang keluar, stok berkurang, dokumen bisa dicetak. */
    public function submitOutgoing(Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        $this->deliveryService->submitOutgoing($delivery);

        return back()->with('success', __('Outgoing tercatat. Stok sudah berkurang.'));
    }

    /** Label pengiriman per Lot Delivery (Lorry / Troli): mendukung kertas stiker & A4. */
    public function printLabel(Request $request, Delivery $delivery)
    {
        Gate::authorize('view', $delivery);

        abort_unless($delivery->labelPrintable(), 403, __('Label dicetak setelah barang dipindah ke area pengiriman.'));

        $delivery->load(['customer', 'items.part:id,part_number,part_name,model', 'scans']);

        $companyName = (string) ConfigMaster::getValue('SYSTEM', 'company_name', 'PT. GEUM CHEON INDO');
        $paper = $request->string('paper')->toString();

        return view('deliveries.label', [
            'delivery' => $delivery,
            'companyName' => $companyName,
            'labels' => $this->deliveryService->labelEntries($delivery),
            'paper' => in_array($paper, ['sticker', 'a4'], true) ? $paper : 'sticker',
            'lineOverride' => trim($request->string('line')->toString()),
            'cntrOverride' => trim($request->string('cntr_code')->toString()),
            'descriptionOverride' => trim($request->string('description')->toString()),
        ]);
    }

    /** Surat jalan — hanya setelah dokumen dirilis. */
    public function print(Delivery $delivery)
    {
        Gate::authorize('view', $delivery);

        abort_unless($delivery->documentsPrintable(), 403, __('Dokumen dicetak setelah OQC lolos.'));

        $delivery->load(['customer', 'items.part:id,part_number,part_name,model']);

        $companyName = (string) ConfigMaster::getValue('SYSTEM', 'company_name', 'PT. GEUM CHEON INDO');

        return view('deliveries.surat-jalan', compact('delivery', 'companyName'));
    }

    /** Tarik / perbarui harga jual dari master untuk pengiriman yang belum dirilis. */
    public function syncPrices(Delivery $delivery): RedirectResponse
    {
        Gate::authorize('update', $delivery);

        if ($delivery->isReleased()) {
            return back()->with('error', __('Harga pengiriman yang sudah dirilis tidak dapat diubah.'));
        }

        $updated = $this->deliveryService->syncPricesFromMaster($delivery, onlyMissing: false);

        return back()->with(
            $updated > 0 ? 'success' : 'error',
            $updated > 0
                ? __('Harga jual diperbarui untuk :count baris.', ['count' => $updated])
                : __('Harga jual aktif untuk customer ini belum diatur atau sudah sama.'),
        );
    }

    /** Invoice — cetak commercial invoice (otomatis mengisi nomor bila kosong). */
    public function printInvoice(Request $request, Delivery $delivery)
    {
        Gate::authorize('view', $delivery);

        abort_unless($delivery->documentsPrintable(), 403, __('Dokumen dicetak setelah OQC lolos.'));

        if (! $delivery->isReleased()) {
            $this->deliveryService->syncPricesFromMaster($delivery, onlyMissing: true);
        }

        $this->deliveryService->ensureDocumentNumbers($delivery);

        $summary = $this->deliveryService->documentSummary($delivery, $request->only([
            'invoice_no',
            'packing_list_no',
            'doc_date',
            'port_of_loading',
            'final_destination',
            'carrier',
            'sailing_date',
            'buyer',
            'notify_party',
            'lc_no',
            'lc_bank',
            'remarks',
            'director_name',
        ]));

        return view('deliveries.invoice', [
            'delivery' => $delivery,
            'summary' => $summary,
            'companyName' => $summary['shipper']['name'],
        ]);
    }

    /** Packing list — cetak packing list resmi dengan berat troli/rack. */
    public function printPackingList(Request $request, Delivery $delivery)
    {
        Gate::authorize('view', $delivery);

        abort_unless($delivery->documentsPrintable(), 403, __('Dokumen dicetak setelah OQC lolos.'));

        $this->deliveryService->ensureDocumentNumbers($delivery);

        $summary = $this->deliveryService->documentSummary($delivery, $request->only([
            'invoice_no',
            'packing_list_no',
            'doc_date',
            'port_of_loading',
            'final_destination',
            'carrier',
            'sailing_date',
            'buyer',
            'notify_party',
            'lc_no',
            'lc_bank',
            'remarks',
            'director_name',
        ]));

        return view('deliveries.packing-list', [
            'delivery' => $delivery,
            'summary' => $summary,
            'companyName' => $summary['shipper']['name'],
        ]);
    }

    /**
     * Jenis troli yang paling cocok untuk pengiriman ini, diambil dari model
     * part FG pertama (mis. "CompBase" -> compbase).
     */
    private function preferredTrolleyKind(Delivery $delivery): ?string
    {
        $model = $delivery->items()
            ->join('parts', 'parts.id', '=', 'delivery_items.part_id')
            ->value('parts.model');

        $model = strtolower(trim((string) $model));
        if ($model === '') {
            return null;
        }

        foreach (['reinforce', 'backplate', 'compbase'] as $kind) {
            if (str_contains($model, $kind)) {
                return $kind;
            }
        }

        return null;
    }
}
