<?php

namespace App\Services;

use App\Models\ConfigMaster;
use App\Models\CustomerPrice;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliveryScan;
use App\Models\Location;
use App\Models\PartStock;
use App\Models\ProductionResult;
use App\Models\Trolley;
use App\Support\ProductionPeriods;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengiriman barang jadi: validasi tag hasil pindai dan pemindahan barang ke
 * area pengiriman.
 *
 * Stok FG dipotong sekali saat barang dipindah ke area pengiriman (berdasarkan
 * tag yang dipindai), bukan saat submit outgoing. Submit hanya menutup dokumen.
 */
class DeliveryService
{
    /**
     * Sinkronkan harga jual dari master ke baris pengiriman yang belum dirilis.
     * Mode `onlyMissing` menjaga harga snapshot lama agar tidak tertimpa, hanya
     * mengisi baris yang masih `price = null`.
     */
    public function syncPricesFromMaster(Delivery $delivery, bool $onlyMissing = false): int
    {
        if ($delivery->isReleased() || $delivery->customer_id === null) {
            return 0;
        }

        $delivery->loadMissing('items');
        if ($delivery->items->isEmpty()) {
            return 0;
        }

        $partIds = $delivery->items->pluck('part_id')->unique()->values()->all();
        $prices = CustomerPrice::query()
            ->where('customer_id', $delivery->customer_id)
            ->whereIn('part_id', $partIds)
            ->where('is_active', true)
            ->pluck('price', 'part_id');

        if ($prices->isEmpty()) {
            return 0;
        }

        $updated = 0;

        DB::transaction(function () use ($delivery, $prices, $onlyMissing, &$updated): void {
            foreach ($delivery->items as $item) {
                if ($onlyMissing && $item->price !== null) {
                    continue;
                }

                if (! $prices->has($item->part_id)) {
                    continue;
                }

                $unitPrice = (float) $prices[$item->part_id];
                $totalPrice = round((float) $item->qty * $unitPrice, 4);

                if ($item->price !== null
                    && abs((float) $item->price - $unitPrice) < 1e-6
                    && abs((float) ($item->total_price ?? 0) - $totalPrice) < 1e-6) {
                    continue;
                }

                $item->update([
                    'price' => $unitPrice,
                    'total_price' => $totalPrice,
                ]);
                $updated++;
            }
        });

        return $updated;
    }

    /**
     * Isi harga pengiriman yang masih kosong untuk seluruh DO belum dirilis
     * milik customer tertentu sesaat setelah harga jual di master disimpan.
     */
    public function syncMissingPricesForCustomer(int $customerId): int
    {
        $deliveries = Delivery::query()
            ->where('customer_id', $customerId)
            ->where('status', '!=', Delivery::STATUS_RELEASED)
            ->whereHas('items', fn ($q) => $q->whereNull('price'))
            ->with('items')
            ->get();

        $totalUpdated = 0;
        foreach ($deliveries as $delivery) {
            $totalUpdated += $this->syncPricesFromMaster($delivery, onlyMissing: true);
        }

        return $totalUpdated;
    }

    /**
     * Pindahkan barang ke area pengiriman dan potong stok sekali.
     *
     * Dipanggil otomatis setelah pemindaian loading lengkap (seluruh rencana
     * qty tertutup tag + minimal satu troli). Potongan dihitung dari tag yang
     * benar-benar dipindai, bukan dari baris rencana.
     */
    public function moveToPreparation(Delivery $delivery): void
    {
        $prepCode = $this->deliveryPrepLocationCode();

        if ($prepCode === null) {
            throw ValidationException::withMessages([
                'status' => __('Lokasi Delivery Preparation Area belum diatur di master lokasi.'),
            ]);
        }

        if ($delivery->isReleased()) {
            throw ValidationException::withMessages([
                'status' => __('Outgoing sudah disubmit; barang tidak dapat dipindah lagi.'),
            ]);
        }

        $delivery->loadMissing('items');

        if ($delivery->items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => __('Tambahkan minimal satu barang sebelum memindahkan.'),
            ]);
        }

        // Pemindahan hanya sah setelah bukti pindai lengkap: seluruh rencana
        // qty tertutup tag FG dan minimal satu troli.
        if ($delivery->scannedTrolleyCount() === 0) {
            throw ValidationException::withMessages([
                'scans' => __('Pindai minimal satu label troli sebelum memindahkan barang.'),
            ]);
        }

        if (! $delivery->allTagsScanned()) {
            throw ValidationException::withMessages([
                'scans' => __('Masih ada :count baris FG yang belum tertutup tag terpindai.', [
                    'count' => count($delivery->uncoveredParts()),
                ]),
            ]);
        }

        DB::transaction(function () use ($delivery, $prepCode): void {
            // Kunci dokumen supaya tombol "Pindahkan" di web dan scan terakhir
            // dari APK tidak memotong stok bersamaan.
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            if ($delivery->isReleased()) {
                throw ValidationException::withMessages([
                    'status' => __('Outgoing sudah disubmit; barang tidak dapat dipindah lagi.'),
                ]);
            }

            // Potongan dijaga per scan (`deducted_qty`), bukan per dokumen:
            // setelah OQC menolak, tag pengganti tetap harus dipotong, dan
            // pemindahan ulang tidak boleh memotong tag yang sama dua kali.
            $delivery->loadMissing('scans');

            foreach ($delivery->scans as $scan) {
                if ($scan->scan_type !== DeliveryScan::TYPE_TAG || $scan->part_stock_id === null) {
                    continue;
                }

                if ($scan->deducted_qty !== null) {
                    continue;
                }

                $stock = PartStock::query()->lockForUpdate()->find($scan->part_stock_id);

                if ($stock === null) {
                    throw ValidationException::withMessages([
                        'scans' => __('Stok tag :tag tidak ditemukan; tag mungkin sudah dihapus.', [
                            'tag' => $scan->code,
                        ]),
                    ]);
                }

                if ($scan->origin_location_code === null) {
                    $scan->update(['origin_location_code' => $stock->location_code]);
                }

                $need = round((float) $scan->qty, 4);

                if ($need <= 0) {
                    continue;
                }

                $available = round((float) $stock->qty, 4);

                if ($available + 1e-9 < $need) {
                    throw ValidationException::withMessages([
                        'scans' => __('Stok tag :tag tidak mencukupi: butuh :need, tersedia :available.', [
                            'tag' => $stock->tag ?? $scan->code,
                            'need' => $need,
                            'available' => $available,
                        ]),
                    ]);
                }

                // Tag fisik (beserta labelnya) ikut pindah ke area kirim;
                // qty berkurang sebesar yang benar-benar diambil.
                $stock->update([
                    'qty' => round($available - $need, 4),
                    'location_code' => $prepCode,
                ]);

                $scan->update(['deducted_qty' => $need]);
            }

            $delivery->update([
                'status' => Delivery::STATUS_PICKED,
                'picked_at' => now(),
                'stock_deducted_at' => $delivery->stock_deducted_at ?? now(),
            ]);
        });
    }

    /**
     * Kembalikan barang ke lokasi asal dan pulihkan stok yang sudah dipotong.
     */
    public function returnToOrigin(Delivery $delivery): void
    {
        if ($delivery->isReleased()) {
            throw ValidationException::withMessages([
                'status' => __('Dokumen pengiriman sudah dirilis; barang tidak dapat dikembalikan.'),
            ]);
        }

        DB::transaction(function () use ($delivery): void {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            if ($delivery->isReleased()) {
                throw ValidationException::withMessages([
                    'status' => __('Dokumen pengiriman sudah dirilis; barang tidak dapat dikembalikan.'),
                ]);
            }

            $delivery->loadMissing('scans');

            foreach ($delivery->scans as $scan) {
                if ($scan->scan_type !== DeliveryScan::TYPE_TAG || $scan->part_stock_id === null) {
                    continue;
                }

                // Hanya scan yang benar-benar memotong stok yang dikembalikan.
                // Memakai `qty` sebagai cadangan akan menambah stok untuk scan
                // yang belum pernah dipotong.
                if ($scan->deducted_qty === null) {
                    continue;
                }

                $restore = round((float) $scan->deducted_qty, 4);

                $stock = PartStock::query()->withTrashed()->lockForUpdate()->find($scan->part_stock_id);

                if ($stock === null) {
                    continue;
                }

                if ($restore > 0) {
                    if ($stock->trashed()) {
                        $stock->restore();
                    }

                    $stock->update([
                        'qty' => round((float) $stock->qty + $restore, 4),
                        'location_code' => $scan->origin_location_code ?? $stock->location_code,
                    ]);
                }

                $scan->update(['deducted_qty' => null]);
            }

            $delivery->update([
                'status' => Delivery::STATUS_DRAFT,
                'picked_at' => null,
                'stock_deducted_at' => null,
                'qc_status' => Delivery::QC_PENDING,
                'qc_notes' => null,
                'qc_checked_at' => null,
                'qc_checked_by' => null,
            ]);
        });
    }

    /**
     * OQC per troli: tandai satu troli OK atau NG.
     */
    public function setTrolleyQc(
        Delivery $delivery,
        string $trolleyCode,
        string $status,
        ?int $inspectorId = null,
        ?string $notes = null,
    ): void {
        if ($delivery->isReleased()) {
            throw ValidationException::withMessages([
                'status' => __('Outgoing sudah disubmit; OQC ditutup.'),
            ]);
        }

        $code = $this->normalizeScanCode($trolleyCode);

        $scan = $delivery->scans()
            ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
            ->whereRaw('UPPER(code) = ?', [$code])
            ->first();

        if ($scan === null) {
            throw ValidationException::withMessages([
                'code' => __('Troli :code belum dipindai pada pengiriman ini.', ['code' => $code]),
            ]);
        }

        $scan->update([
            'qc_status' => $status,
            'qc_notes' => $notes,
            'qc_checked_at' => now(),
            'qc_checked_by' => $inspectorId,
        ]);
    }

    /**
     * Tahap 3 — OQC menyatakan seluruh troli lolos.
     */
    public function passQc(Delivery $delivery, ?int $inspectorId = null, ?string $notes = null): void
    {
        DB::transaction(function () use ($delivery, $inspectorId, $notes): void {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            if (! $delivery->isPicked()) {
                throw ValidationException::withMessages([
                    'status' => __('OQC hanya bisa dilakukan setelah barang berada di area pengiriman.'),
                ]);
            }

            $trolleys = $delivery->scans()->where('scan_type', DeliveryScan::TYPE_TROLLEY)->get();

            if ($trolleys->isEmpty()) {
                throw ValidationException::withMessages([
                    'status' => __('Belum ada troli yang dipindai.'),
                ]);
            }

            $unchecked = $trolleys->whereNull('qc_status')->count();
            if ($unchecked > 0) {
                throw ValidationException::withMessages([
                    'status' => __('Masih ada :count troli yang belum diperiksa OQC.', ['count' => $unchecked]),
                ]);
            }

            $rejected = $trolleys->where('qc_status', Delivery::QC_REJECTED)->count();
            if ($rejected > 0) {
                throw ValidationException::withMessages([
                    'status' => __('Masih ada :count troli berstatus NG.', ['count' => $rejected]),
                ]);
            }

            $delivery->update([
                'status' => Delivery::STATUS_QC_PASSED,
                'qc_status' => Delivery::QC_PASSED,
                'qc_notes' => $notes,
                'qc_checked_at' => now(),
                'qc_checked_by' => $inspectorId,
            ]);
        });
    }

    /**
     * QC menolak: status kembali ke draft agar picking diperbaiki.
     */
    public function rejectQc(Delivery $delivery, ?int $inspectorId = null, ?string $notes = null): void
    {
        DB::transaction(function () use ($delivery, $inspectorId, $notes): void {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            if (! $delivery->isPicked()) {
                throw ValidationException::withMessages([
                    'status' => __('QC hanya bisa dilakukan setelah barang berada di area pengiriman.'),
                ]);
            }

            $delivery->scans()
                ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
                ->update(['qc_status' => null, 'qc_notes' => null, 'qc_checked_at' => null, 'qc_checked_by' => null]);

            $delivery->update([
                'status' => Delivery::STATUS_DRAFT,
                'qc_status' => Delivery::QC_REJECTED,
                'qc_notes' => $notes,
                'qc_checked_at' => now(),
                'qc_checked_by' => $inspectorId,
                'picked_at' => null,
            ]);
        });
    }

    /**
     * Rilis data pengiriman ke CEISA.
     *
     * Nomor PEN/AJU terbit dari CEISA, jadi tahap ini harus dilalui sebelum
     * nomor tersebut boleh diisi dan outgoing disubmit.
     */
    public function releaseCeisa(Delivery $delivery, ?int $userId = null): void
    {
        DB::transaction(function () use ($delivery, $userId): void {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            if ($delivery->isReleased()) {
                throw ValidationException::withMessages([
                    'status' => __('Outgoing sudah disubmit; data CEISA tidak dapat dirilis ulang.'),
                ]);
            }

            if (! $delivery->isQcPassed()) {
                throw ValidationException::withMessages([
                    'status' => __('Data CEISA dirilis setelah OQC lolos.'),
                ]);
            }

            if ($delivery->ceisaReleased()) {
                throw ValidationException::withMessages([
                    'status' => __('Data CEISA sudah dirilis untuk pengiriman ini.'),
                ]);
            }

            $delivery->update([
                'ceisa_released_at' => now(),
                'ceisa_released_by' => $userId,
            ]);
        });
    }

    /**
     * Tahap akhir — catat sebagai outgoing.
     *
     * Syarat: OQC lolos dan No. PEN/AJU terisi. Stok sudah dipotong saat
     * barang dipindah ke area pengiriman; submit hanya menutup dokumen.
     */
    public function submitOutgoing(Delivery $delivery): void
    {
        DB::transaction(function () use ($delivery): void {
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            if ($delivery->isReleased()) {
                throw ValidationException::withMessages([
                    'status' => __('Outgoing ini sudah disubmit.'),
                ]);
            }

            if (! $delivery->isQcPassed()) {
                throw ValidationException::withMessages([
                    'status' => __('Outgoing hanya bisa disubmit setelah OQC lolos.'),
                ]);
            }

            if (! $delivery->ceisaReleased()) {
                throw ValidationException::withMessages([
                    'status' => __('Rilis data CEISA dulu sebelum mengisi PEN/AJU dan submit.'),
                ]);
            }

            if (trim((string) $delivery->pen_no) === '' || trim((string) $delivery->aju_no) === '') {
                throw ValidationException::withMessages([
                    'pen_no' => __('No. PEN dan No. AJU wajib diisi sebelum submit.'),
                ]);
            }

            $delivery->loadMissing('items');

            if ($delivery->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => __('Tambahkan minimal satu barang sebelum submit.'),
                ]);
            }

            $delivery->update([
                'status' => Delivery::STATUS_RELEASED,
                'released_at' => now(),
            ]);
        });
    }

    /**
     * Resolusi hasil pindai: QR troli, QR label FG produksi, atau tag stok FG.
     *
     * @return array{scan_type: string, code: string, part_stock_id: int|null}
     *
     * @throws ValidationException bila kode tidak sah untuk pengiriman ini
     */
    public function resolveScan(Delivery $delivery, string $raw): array
    {
        $raw = trim($raw);

        if ($raw === '') {
            throw ValidationException::withMessages([
                'code' => __('Kode hasil pindai kosong.'),
            ]);
        }

        $payload = $this->decodeScanPayload($raw);
        $payloadType = $payload['type'] ?? null;

        // QR troli dari aplikasi Trolley Scan berbentuk:
        // {"code":"B001","type":"external","status":"in","generated_at":"..."}
        // `type` di sana berarti jenis troli (internal/external), bukan penanda
        // dokumen. Jadi selain QR produksi (fg/wip), payload berisi `code`
        // diperlakukan sebagai troli.
        if ($payloadType === 'trolley' || (isset($payload['code']) && ! in_array($payloadType, ['fg', 'wip'], true))) {
            return $this->resolveTrolley($delivery, trim((string) ($payload['code'] ?? $raw)));
        }

        // QR label FG produksi: {type: 'fg', result_id, part_id}
        $stockId = null;

        if (in_array($payload['type'] ?? null, ['fg', 'wip'], true) && isset($payload['result_id'])) {
            $stockId = ProductionResult::query()
                ->whereKey((int) $payload['result_id'])
                ->value('output_part_stock_id');
        }

        $stock = $stockId !== null
            ? PartStock::query()->with('part:id,part_number,part_name,part_type_id', 'part.partType:id,code')->find((int) $stockId)
            : $this->findStockByTag($raw);

        if ($stock === null) {
            // Bukan label FG yang dikenal: perlakukan sebagai kode troli.
            return $this->resolveTrolley($delivery, $raw);
        }

        $stock = PartStock::query()
            ->with('part:id,part_number,part_name,part_type_id', 'part.partType:id,code')
            ->lockForUpdate()
            ->find($stock->id);

        if ($stock === null) {
            return $this->resolveTrolley($delivery, $raw);
        }

        // Baris pengiriman berupa rencana (part + qty), bukan tag. Tag sah bila
        // part-nya termasuk dalam rencana pengiriman ini.
        $planned = (float) $delivery->items()->where('part_id', $stock->part_id)->sum('qty');

        if ($planned <= 0) {
            throw ValidationException::withMessages([
                'code' => __('Tag :tag bukan bagian dari pengiriman ini.', ['tag' => $stock->tag ?? '-']),
            ]);
        }

        // Satu tag FG hanya boleh diklaim satu dokumen yang belum dirilis.
        // Dokumen lain yang masih draft/picked/qc_passed menahan tag tersebut.
        $claiming = DeliveryScan::query()
            ->where('scan_type', DeliveryScan::TYPE_TAG)
            ->where('part_stock_id', $stock->id)
            ->where('delivery_id', '!=', $delivery->id)
            ->whereHas('delivery', fn ($query) => $query->where('status', '!=', Delivery::STATUS_RELEASED))
            ->with('delivery:id,delivery_no')
            ->first();

        if ($claiming !== null) {
            throw ValidationException::withMessages([
                'code' => __('Tag :tag sudah dipakai pengiriman :no.', [
                    'tag' => $stock->tag ?? '-',
                    'no' => $claiming->delivery?->delivery_no ?? '-',
                ]),
            ]);
        }

        return [
            'scan_type' => DeliveryScan::TYPE_TAG,
            'code' => $this->normalizeScanCode((string) $stock->tag),
            'part_stock_id' => (int) $stock->id,
        ];
    }

    /**
     * Catat hasil pindai. Idempoten: kode yang sama tidak digandakan.
     *
     * @return array{scan_type: string, code: string, duplicate: bool, loading_complete: bool}
     */
    public function recordScan(Delivery $delivery, string $raw, ?int $userId = null, ?float $qty = null): array
    {
        return DB::transaction(function () use ($delivery, $raw, $userId, $qty): array {
            // Kunci dokumen supaya pemindaian terakhir dari APK dan tombol
            // "Pindahkan" di web tidak memotong stok bersamaan.
            $delivery = Delivery::query()->lockForUpdate()->findOrFail($delivery->id);

            // Pemindaian hanya pada tahap sebelum barang dipindah. Setelah pindah,
            // stok sudah dipotong sehingga scan tambahan akan membuat selisih.
            if (! $delivery->isDraft()) {
                throw ValidationException::withMessages([
                    'code' => __('Pemindaian hanya tersedia sebelum barang dipindah ke area pengiriman.'),
                ]);
            }

            $payload = $this->decodeScanPayload($raw);
            $payloadType = $payload['type'] ?? null;
            $multiResultIds = $this->extractMultiResultIds($payload);

            if (in_array($payloadType, ['fg', 'wip'], true) && count($multiResultIds) > 1) {
                return $this->recordMultiResultScan($delivery, $multiResultIds, $userId, $qty);
            }

            $resolved = $this->resolveScan($delivery, $raw);

            $existing = $delivery->scans()
                ->where('scan_type', $resolved['scan_type'])
                ->where('code', $resolved['code'])
                ->first();

            if ($existing !== null) {
                return [
                    'scan_type' => $resolved['scan_type'],
                    'code' => $resolved['code'],
                    'duplicate' => true,
                    'loading_complete' => $delivery->loadingComplete(),
                    'status' => (string) $delivery->status,
                ];
            }

            $scanQty = $resolved['scan_type'] === DeliveryScan::TYPE_TAG
                ? $this->resolveScanQty($delivery, (int) $resolved['part_stock_id'], $qty)
                : null;

            DeliveryScan::create([
                'delivery_id' => $delivery->id,
                'scan_type' => $resolved['scan_type'],
                'code' => $resolved['code'],
                'part_stock_id' => $resolved['part_stock_id'],
                'qty' => $scanQty,
                'scanned_by' => $userId,
                'scanned_at' => now(),
            ]);

            $fresh = $delivery->fresh();

            // Begitu seluruh rencana qty tertutup dan minimal satu troli terpindai,
            // barang dianggap sudah berada di area pengiriman dan stok dipotong.
            if ($fresh->loadingComplete()) {
                $this->moveToPreparation($fresh);
                $fresh = $delivery->fresh();
            }

            return [
                'scan_type' => $resolved['scan_type'],
                'code' => $resolved['code'],
                'duplicate' => false,
                'loading_complete' => $fresh->loadingComplete(),
                'status' => (string) $fresh->status,
            ];
        });
    }

    /**
     * Qty tag yang boleh diambil: tidak melebihi stok tag dan sisa rencana.
     */
    private function resolveScanQty(Delivery $delivery, int $stockId, ?float $qty): float
    {
        $stock = PartStock::query()->find($stockId);

        if ($stock === null) {
            throw ValidationException::withMessages([
                'code' => __('Tag tidak ditemukan.'),
            ]);
        }

        $available = round((float) $stock->qty, 4);

        if ($available <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Tag :tag sudah tidak punya stok.', ['tag' => $stock->tag ?? '-']),
            ]);
        }

        $planned = (float) $delivery->items()->where('part_id', $stock->part_id)->sum('qty');
        $remaining = round($planned - ($delivery->scannedQtyByPart()[$stock->part_id] ?? 0.0), 4);

        if ($remaining <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Rencana qty part ini sudah terpenuhi.'),
            ]);
        }

        // Tanpa qty eksplisit (scan cadangan web), ambil seperlunya saja.
        $requested = $qty !== null ? round($qty, 4) : min($available, $remaining);

        if ($requested <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Qty hasil pindai harus lebih dari 0.'),
            ]);
        }

        if ($requested > $available + 1e-9) {
            throw ValidationException::withMessages([
                'qty' => __('Qty :qty melebihi stok tag :tag (:available).', [
                    'qty' => $requested,
                    'tag' => $stock->tag ?? '-',
                    'available' => $available,
                ]),
            ]);
        }

        if ($requested > $remaining + 1e-9) {
            throw ValidationException::withMessages([
                'qty' => __('Qty :qty melebihi sisa rencana :remaining.', [
                    'qty' => $requested,
                    'remaining' => $remaining,
                ]),
            ]);
        }

        return $requested;
    }

    /**
     * @return list<int>
     */
    private function extractMultiResultIds(?array $payload): array
    {
        if ($payload === null || ! isset($payload['result_ids']) || ! is_array($payload['result_ids'])) {
            return [];
        }

        return collect($payload['result_ids'])
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Catat pemindaian label FG/WIP gabungan dari beberapa periode produksi.
     *
     * @param  list<int>  $resultIds
     * @return array{scan_type: string, code: string, duplicate: bool, loading_complete: bool, status: string}
     */
    private function recordMultiResultScan(Delivery $delivery, array $resultIds, ?int $userId, ?float $qty): array
    {
        $resultsById = ProductionResult::query()
            ->whereIn('id', $resultIds)
            ->whereNotNull('output_part_stock_id')
            ->get(['id', 'output_part_stock_id'])
            ->keyBy('id');

        $stockIds = collect($resultIds)
            ->map(fn (int $id) => $resultsById->get($id)?->output_part_stock_id)
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($stockIds === []) {
            throw ValidationException::withMessages([
                'code' => __('Stok hasil produksi untuk label ini belum tersedia.'),
            ]);
        }

        $stocksById = PartStock::query()
            ->with('part:id,part_number,part_name,part_type_id', 'part.partType:id,code')
            ->whereIn('id', $stockIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $orderedStocks = collect($stockIds)
            ->map(fn (int $id) => $stocksById->get($id))
            ->filter()
            ->values();

        if ($orderedStocks->isEmpty()) {
            throw ValidationException::withMessages([
                'code' => __('Stok hasil produksi untuk label ini tidak ditemukan.'),
            ]);
        }

        $primaryStock = $orderedStocks->first();
        $planned = (float) $delivery->items()->where('part_id', $primaryStock->part_id)->sum('qty');

        if ($planned <= 0) {
            throw ValidationException::withMessages([
                'code' => __('Tag :tag bukan bagian dari pengiriman ini.', ['tag' => $primaryStock->tag ?? '-']),
            ]);
        }

        $claimedByOther = DeliveryScan::query()
            ->where('scan_type', DeliveryScan::TYPE_TAG)
            ->whereIn('part_stock_id', $orderedStocks->pluck('id')->all())
            ->where('delivery_id', '!=', $delivery->id)
            ->whereHas('delivery', fn ($query) => $query->where('status', '!=', Delivery::STATUS_RELEASED))
            ->with('delivery:id,delivery_no')
            ->get()
            ->keyBy('part_stock_id');

        $unclaimed = $orderedStocks->reject(fn (PartStock $stock): bool => $claimedByOther->has($stock->id))->values();

        if ($unclaimed->isEmpty()) {
            $firstClaim = $claimedByOther->first();
            $claimedStock = $orderedStocks->firstWhere('id', $firstClaim?->part_stock_id) ?? $primaryStock;

            throw ValidationException::withMessages([
                'code' => __('Tag :tag sudah dipakai pengiriman :no.', [
                    'tag' => $claimedStock->tag ?? '-',
                    'no' => $firstClaim?->delivery?->delivery_no ?? '-',
                ]),
            ]);
        }

        $existingScans = $delivery->scans()
            ->where('scan_type', DeliveryScan::TYPE_TAG)
            ->whereIn('part_stock_id', $unclaimed->pluck('id')->all())
            ->get()
            ->keyBy('part_stock_id');

        $usableMap = [];
        foreach ($unclaimed as $stock) {
            $alreadyScanned = (float) ($existingScans->get($stock->id)?->qty ?? 0.0);
            $usableMap[$stock->id] = max(0.0, round((float) $stock->qty - $alreadyScanned, 4));
        }

        $totalUsable = round(array_sum($usableMap), 4);

        if ($totalUsable <= 0) {
            if ($existingScans->isNotEmpty()) {
                return [
                    'scan_type' => DeliveryScan::TYPE_TAG,
                    'code' => $this->normalizeScanCode((string) $primaryStock->tag),
                    'duplicate' => true,
                    'loading_complete' => $delivery->loadingComplete(),
                    'status' => (string) $delivery->status,
                ];
            }

            throw ValidationException::withMessages([
                'qty' => __('Tag :tag sudah tidak punya stok.', ['tag' => $primaryStock->tag ?? '-']),
            ]);
        }

        $remainingPlanned = round($planned - ($delivery->scannedQtyByPart()[$primaryStock->part_id] ?? 0.0), 4);

        if ($remainingPlanned <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Rencana qty part ini sudah terpenuhi.'),
            ]);
        }

        $requested = $qty !== null ? round($qty, 4) : min($totalUsable, $remainingPlanned);

        if ($requested <= 0) {
            throw ValidationException::withMessages([
                'qty' => __('Qty hasil pindai harus lebih dari 0.'),
            ]);
        }

        if ($requested > $totalUsable + 1e-9) {
            throw ValidationException::withMessages([
                'qty' => __('Qty :qty melebihi stok tag :tag (:available).', [
                    'qty' => $requested,
                    'tag' => $primaryStock->tag ?? '-',
                    'available' => $totalUsable,
                ]),
            ]);
        }

        if ($requested > $remainingPlanned + 1e-9) {
            throw ValidationException::withMessages([
                'qty' => __('Qty :qty melebihi sisa rencana :remaining.', [
                    'qty' => $requested,
                    'remaining' => $remainingPlanned,
                ]),
            ]);
        }

        $toAllocate = $requested;
        $lastCode = $this->normalizeScanCode((string) $primaryStock->tag);

        foreach ($unclaimed as $stock) {
            if ($toAllocate <= 1e-9) {
                break;
            }

            $usable = $usableMap[$stock->id] ?? 0.0;
            if ($usable <= 1e-9) {
                continue;
            }

            $take = round(min($toAllocate, $usable), 4);
            $code = $this->normalizeScanCode((string) $stock->tag);
            $existingScan = $existingScans->get($stock->id);

            if ($existingScan !== null) {
                $existingScan->update([
                    'qty' => round((float) $existingScan->qty + $take, 4),
                    'scanned_by' => $userId,
                    'scanned_at' => now(),
                ]);
            } else {
                DeliveryScan::create([
                    'delivery_id' => $delivery->id,
                    'scan_type' => DeliveryScan::TYPE_TAG,
                    'code' => $code,
                    'part_stock_id' => $stock->id,
                    'qty' => $take,
                    'scanned_by' => $userId,
                    'scanned_at' => now(),
                ]);
            }

            $lastCode = $code;
            $toAllocate = round($toAllocate - $take, 4);
        }

        $fresh = $delivery->fresh();

        if ($fresh->loadingComplete()) {
            $this->moveToPreparation($fresh);
            $fresh = $delivery->fresh();
        }

        return [
            'scan_type' => DeliveryScan::TYPE_TAG,
            'code' => $lastCode,
            'duplicate' => false,
            'loading_complete' => $fresh->loadingComplete(),
            'status' => (string) $fresh->status,
        ];
    }

    /**
     * Kartu label pengiriman per Lot Delivery (sequence), maks. 3 part per kartu.
     * Menggabungkan part yang sama, menyertakan daftar No. WO penyusunnya tanpa
     * sufiks part/periode, serta membawa Troli No (L/No), Inspection Shift, dan
     * tanggal produksi. Bila belum ada scan, diringkas dari baris rencana.
     *
     * @return list<array<string, mixed>>
     */
    public function labelEntries(Delivery $delivery): array
    {
        $delivery->loadMissing(['items.part:id,part_number,part_name,model', 'scans']);

        $trolleyCodes = $delivery->scans
            ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
            ->sortBy('id')
            ->pluck('code')
            ->map(fn ($code): string => trim((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $lNo = $trolleyCodes !== [] ? implode(', ', $trolleyCodes) : '—';

        $supplierCode = trim((string) ConfigMaster::getValue('SYSTEM', 'supplier_code', 'GCI'));
        $supplier = $supplierCode !== '' ? $supplierCode : 'GCI';

        $timezone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', config('app.timezone', 'Asia/Jakarta'));
        $qcCheckedAt = $delivery->qc_checked_at
            ?? $delivery->scans->pluck('qc_checked_at')->filter()->sort()->last();
        $inspectionShift = $qcCheckedAt !== null
            ? 'Shift '.ProductionPeriods::currentShift(Carbon::parse($qcCheckedAt)->timezone($timezone), $timezone)
            : '—';

        $deliveryDate = $delivery->delivery_date?->format('d/m/Y') ?? '—';

        $scans = $delivery->scans
            ->where('scan_type', DeliveryScan::TYPE_TAG)
            ->filter(fn (DeliveryScan $scan): bool => $scan->part_stock_id !== null)
            ->sortBy('id')
            ->values();

        $stockIds = $scans->pluck('part_stock_id')
            ->merge($delivery->items->pluck('part_stock_id'))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $stocks = $stockIds !== []
            ? PartStock::query()
                ->with('part:id,part_number,part_name,model')
                ->whereIn('id', $stockIds)
                ->get()
                ->keyBy('id')
            : collect();

        $resultsByStockId = $stockIds !== []
            ? ProductionResult::query()
                ->whereIn('output_part_stock_id', $stockIds)
                ->with('workOrder:id,wo_no')
                ->get(['id', 'work_order_id', 'output_part_stock_id', 'result_date'])
                ->keyBy('output_part_stock_id')
            : collect();

        $sortedItems = $delivery->items
            ->sortBy(fn (DeliveryItem $item): array => [
                $item->sequence === null ? PHP_INT_MAX : (int) $item->sequence,
                (int) $item->id,
            ])
            ->values();

        $rawRows = $scans->isNotEmpty()
            ? $this->buildRowsFromScans($sortedItems, $this->buildScannedMetaByPart($scans, $stocks, $resultsByStockId, $sortedItems))
            : $this->buildRowsFromItems($sortedItems, $stocks, $resultsByStockId);

        if ($rawRows->isEmpty()) {
            return [];
        }

        $cards = [];

        $groupedBySequence = $rawRows->groupBy(fn (array $row): string => $row['sequence'] === null ? '__none__' : (string) $row['sequence']);

        foreach ($groupedBySequence as $seqRows) {
            $seqValue = $seqRows->first()['sequence'];

            $mergedRows = $seqRows
                ->groupBy('part_id')
                ->map(function (Collection $partRows): array {
                    $first = $partRows->first();

                    return [
                        'sequence' => $first['sequence'],
                        'part_id' => $first['part_id'],
                        'part_stock_id' => $first['part_stock_id'],
                        'tag' => $first['tag'],
                        'part_number' => $first['part_number'],
                        'part_name' => $first['part_name'],
                        'model' => $first['model'],
                        'qty' => round((float) $partRows->sum('qty'), 4),
                        'qty_unit' => $first['qty_unit'],
                        'wo_nos' => $partRows->flatMap(fn (array $row): array => $row['wo_nos'])->filter()->unique()->values()->all(),
                        'prod_dates' => $partRows->flatMap(fn (array $row): array => $row['prod_dates'])->filter()->unique()->values()->all(),
                    ];
                })
                ->values();

            foreach ($mergedRows->chunk(3) as $chunk) {
                $cardRows = $chunk->map(fn (array $row): array => [
                    'part_id' => $row['part_id'],
                    'part_stock_id' => $row['part_stock_id'],
                    'tag' => $row['tag'],
                    'part_number' => $row['part_number'],
                    'part_name' => $row['part_name'],
                    'model' => $row['model'],
                    'qty' => $row['qty'],
                    'qty_unit' => $row['qty_unit'],
                    'wo_nos' => $row['wo_nos'],
                ])->values()->all();

                $firstRow = $cardRows[0];
                $totalQty = round((float) collect($cardRows)->sum('qty'), 4);
                $woNos = $chunk->flatMap(fn (array $row): array => $row['wo_nos'])->filter()->unique()->values()->all();
                $prodDate = $this->formatProductionDate(
                    $chunk->flatMap(fn (array $row): array => $row['prod_dates'])->filter()->unique()->sort()->values()->all()
                );

                $names = $chunk->pluck('part_name')->map(fn ($name): string => trim((string) $name))->filter()->unique()->values();
                $description = $names->isNotEmpty() ? $names->implode(' / ') : '—';
                $lotDelivery = $seqValue !== null ? 'Seq '.$seqValue : '—';

                $qrPayload = (string) json_encode([
                    'type' => 'delivery_label',
                    'delivery_no' => $delivery->delivery_no,
                    'sequence' => $seqValue,
                    'l_no' => $trolleyCodes,
                    'total_qty' => $totalQty,
                    'wo_nos' => $woNos,
                    'parts' => collect($cardRows)->map(fn (array $row): array => [
                        'part_no' => $row['part_number'],
                        'qty' => $row['qty'],
                        'model' => $row['model'],
                        'wo' => $row['wo_nos'],
                    ])->all(),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $cards[] = [
                    'tag' => $firstRow['tag'],
                    'wo_no' => implode(', ', $woNos),
                    'wo_nos' => $woNos,
                    'part_stock_id' => $firstRow['part_stock_id'],
                    'part_id' => $firstRow['part_id'],
                    'part_number' => $firstRow['part_number'],
                    'part_name' => $firstRow['part_name'],
                    'model' => $firstRow['model'],
                    'description' => $description,
                    'supplier' => $supplier,
                    'cntr_code' => 'LORRY',
                    'l_no' => $lNo,
                    'sequence' => $seqValue,
                    'lot_delivery' => $lotDelivery,
                    'inspection_shift' => $inspectionShift,
                    'production_date' => $prodDate,
                    'delivery_date' => $deliveryDate,
                    'qty' => $totalQty,
                    'qty_unit' => $firstRow['qty_unit'],
                    'rows' => $cardRows,
                    'qr_payload' => $qrPayload,
                ];
            }
        }

        return $cards;
    }

    /**
     * Ringkasan scan tag FG per part beserta daftar No. WO dan tanggal produksi.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildScannedMetaByPart(
        Collection $scans,
        Collection $stocks,
        Collection $resultsByStockId,
        Collection $items,
    ): array {
        $plannedUnits = $items->pluck('qty_unit', 'part_id')->filter()->all();
        $plannedParts = $items->mapWithKeys(fn (DeliveryItem $item): array => [(int) $item->part_id => $item->part])->all();

        $meta = [];

        foreach ($scans->groupBy(fn (DeliveryScan $scan): int => (int) ($stocks->get($scan->part_stock_id)?->part_id ?? 0)) as $partId => $group) {
            $firstScan = $group->first();
            $firstStock = $stocks->get($firstScan->part_stock_id);
            $part = $firstStock?->part ?? ($plannedParts[$partId] ?? null);

            $woNos = $group
                ->map(fn (DeliveryScan $scan): string => $this->resolveScanWoNo(
                    $resultsByStockId->get($scan->part_stock_id),
                    (string) ($stocks->get($scan->part_stock_id)?->tag ?? $scan->code)
                ))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $prodDates = $group
                ->map(fn (DeliveryScan $scan): ?string => $this->resolveStockProductionDate(
                    $resultsByStockId->get($scan->part_stock_id),
                    $stocks->get($scan->part_stock_id),
                    $scan->scanned_at
                ))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $rawTags = $group
                ->map(fn (DeliveryScan $scan): string => (string) ($stocks->get($scan->part_stock_id)?->tag ?? $scan->code))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $meta[(int) $partId] = [
                'part_id' => (int) $partId,
                'part_stock_id' => (int) $firstScan->part_stock_id,
                'tag' => $rawTags[0] ?? '',
                'part_number' => $part?->part_number,
                'part_name' => $part?->part_name,
                'model' => $part?->model,
                'scanned_qty' => round((float) $group->sum('qty'), 4),
                'qty_unit' => (string) ($firstStock?->qty_unit ?? ($plannedUnits[$partId] ?? 'PCS')),
                'wo_nos' => $woNos,
                'prod_dates' => $prodDates,
            ];
        }

        return $meta;
    }

    /**
     * Petakan hasil scan ke urutan sequence rencana pengiriman agar tiap kartu
     * mengikuti Lot Delivery (Seq) sekaligus membagi qty bila part sama muncul
     * di lebih dari satu sequence.
     *
     * @param  array<int, array<string, mixed>>  $scannedMetaByPart
     */
    private function buildRowsFromScans(Collection $sortedItems, array $scannedMetaByPart): Collection
    {
        $remainingQty = [];
        foreach ($scannedMetaByPart as $partId => $entry) {
            $remainingQty[$partId] = (float) $entry['scanned_qty'];
        }

        $occurrenceCount = $sortedItems
            ->groupBy('part_id')
            ->map(fn (Collection $group): int => $group->count())
            ->all();
        $seenCount = [];

        $rows = collect();

        foreach ($sortedItems as $item) {
            $partId = (int) $item->part_id;
            if (! isset($scannedMetaByPart[$partId])) {
                continue;
            }

            $seenCount[$partId] = ($seenCount[$partId] ?? 0) + 1;
            $isLastOccurrence = $seenCount[$partId] >= ($occurrenceCount[$partId] ?? 1);
            $available = (float) ($remainingQty[$partId] ?? 0.0);
            if ($available <= 0.0) {
                continue;
            }

            $allocated = $isLastOccurrence ? $available : min((float) $item->qty, $available);
            $allocated = round($allocated, 4);
            if ($allocated <= 0.0) {
                continue;
            }

            $remainingQty[$partId] = round(max(0.0, $available - $allocated), 4);
            $entry = $scannedMetaByPart[$partId];

            $rows->push([
                'sequence' => $item->sequence !== null ? (int) $item->sequence : null,
                'part_id' => $partId,
                'part_stock_id' => $entry['part_stock_id'],
                'tag' => $entry['tag'],
                'part_number' => $item->part?->part_number ?? $entry['part_number'],
                'part_name' => $item->part?->part_name ?? $entry['part_name'],
                'model' => $item->part?->model ?? $entry['model'],
                'qty' => $allocated,
                'qty_unit' => $entry['qty_unit'] ?: ($item->qty_unit ?: 'PCS'),
                'wo_nos' => $entry['wo_nos'],
                'prod_dates' => $entry['prod_dates'],
            ]);
        }

        foreach ($remainingQty as $partId => $leftover) {
            if ($leftover <= 0.0) {
                continue;
            }
            $entry = $scannedMetaByPart[$partId];
            $rows->push([
                'sequence' => null,
                'part_id' => $partId,
                'part_stock_id' => $entry['part_stock_id'],
                'tag' => $entry['tag'],
                'part_number' => $entry['part_number'],
                'part_name' => $entry['part_name'],
                'model' => $entry['model'],
                'qty' => round($leftover, 4),
                'qty_unit' => $entry['qty_unit'],
                'wo_nos' => $entry['wo_nos'],
                'prod_dates' => $entry['prod_dates'],
            ]);
        }

        return $rows;
    }

    /** Fallback baris label dari rencana pengiriman ketika belum ada scan tag. */
    private function buildRowsFromItems(Collection $sortedItems, Collection $stocks, Collection $resultsByStockId): Collection
    {
        return $sortedItems->map(function (DeliveryItem $item) use ($stocks, $resultsByStockId): array {
            $stock = $item->part_stock_id !== null ? $stocks->get($item->part_stock_id) : null;
            $result = $item->part_stock_id !== null ? $resultsByStockId->get($item->part_stock_id) : null;
            $woNo = $this->resolveScanWoNo($result, (string) ($item->tag ?? $stock?->tag ?? ''));
            $prodDate = $this->resolveStockProductionDate($result, $stock, null);

            return [
                'sequence' => $item->sequence !== null ? (int) $item->sequence : null,
                'part_id' => (int) $item->part_id,
                'part_stock_id' => (int) ($item->part_stock_id ?? 0),
                'tag' => (string) ($item->tag ?? ''),
                'part_number' => $item->part?->part_number ?? $stock?->part?->part_number,
                'part_name' => $item->part?->part_name ?? $stock?->part?->part_name,
                'model' => $item->part?->model ?? $stock?->part?->model,
                'qty' => round((float) $item->qty, 4),
                'qty_unit' => (string) ($item->qty_unit ?: 'PCS'),
                'wo_nos' => $woNo !== '' ? [$woNo] : [],
                'prod_dates' => $prodDate !== null ? [$prodDate] : [],
            ];
        });
    }

    private function resolveScanWoNo(?ProductionResult $result, string $rawTag): string
    {
        $wo = trim((string) ($result?->workOrder?->wo_no ?? ''));

        return $wo !== '' ? $wo : $this->extractWoNumber($rawTag);
    }

    private function resolveStockProductionDate(?ProductionResult $result, ?PartStock $stock, mixed $fallbackAt): ?string
    {
        $dateValue = $result?->result_date ?? $stock?->received_at ?? $fallbackAt;

        return $dateValue !== null ? Carbon::parse($dateValue)->toDateString() : null;
    }

    /** @param  list<string>  $dates */
    private function formatProductionDate(array $dates): string
    {
        if ($dates === []) {
            return '—';
        }

        $first = Carbon::parse($dates[0])->format('d/m/Y');
        if (count($dates) === 1) {
            return $first;
        }

        $last = Carbon::parse($dates[count($dates) - 1])->format('d/m/Y');

        return $first === $last ? $first : $first.' - '.$last;
    }

    private function extractWoNumber(string $rawTag): string
    {
        $trimmed = trim($rawTag);
        if ($trimmed === '') {
            return '';
        }

        if (str_contains($trimmed, '#')) {
            return trim((string) strstr($trimmed, '#', true));
        }

        return $trimmed;
    }

    /**
     * Ringkasan progres loading untuk layar scan.
     *
     * `items[].scanned_qty` adalah angka **per part**, bukan per baris: satu tag
     * terikat ke `part_stock_id`, jadi seluruh baris dengan part yang sama
     * menerima nilai identik. Progres yang bisa dipakai mengunci loading ada di
     * `part_progress[]` (satu entri per part).
     *
     * @return array<string, mixed>
     */
    public function loadingContext(Delivery $delivery): array
    {
        $delivery->loadMissing([
            'customer:id,customer_code,customer_name',
            'pickingList:id,picking_no',
            'items.part:id,part_number,part_name,model',
        ]);

        $items = $delivery->items->sortBy('sequence')->values();
        $scannedByPart = $delivery->scannedQtyByPart();

        // Status per part: qty part dianggap tertutup bila total tag terpindai
        // untuk part itu sudah mencapai total rencana seluruh barisnya.
        $plannedByPart = $items
            ->groupBy('part_id')
            ->map(fn (Collection $rows): float => (float) $rows->sum('qty'));

        $covered = $plannedByPart
            ->map(fn (float $planned, $partId): bool => ($scannedByPart[$partId] ?? 0.0) + 1e-9 >= $planned)
            ->all();

        $partProgress = $items
            ->groupBy('part_id')
            ->map(function (Collection $rows, $partId) use ($scannedByPart, $plannedByPart, $covered): array {
                $plannedQty = (float) ($plannedByPart[$partId] ?? 0.0);
                $scannedQty = (float) ($scannedByPart[$partId] ?? 0.0);
                $part = $rows->first()->part;

                return [
                    'part_id' => (int) $partId,
                    'part_number' => $part?->part_number,
                    'part_name' => $part?->part_name,
                    'model' => $part?->model,
                    'planned_qty' => round($plannedQty, 4),
                    'scanned_qty' => round($scannedQty, 4),
                    'remaining_qty' => round(max(0.0, $plannedQty - $scannedQty), 4),
                    'covered' => (bool) ($covered[$partId] ?? false),
                ];
            })
            ->values()
            ->all();

        return [
            'delivery_id' => (int) $delivery->id,
            'delivery_no' => (string) $delivery->delivery_no,
            'picking_no' => $delivery->pickingList?->picking_no,
            'status' => (string) $delivery->status,
            'qc_status' => (string) $delivery->qc_status,
            'qc_notes' => $delivery->qc_notes,
            'customer_name' => $delivery->customer?->customer_name,
            'truck_no' => $delivery->truck_no,
            'driver_name' => $delivery->driver_name,
            'scanned_tag_list' => $delivery->scans()
                ->where('scan_type', DeliveryScan::TYPE_TAG)
                ->with(['partStock:id,part_id,tag,qty_unit', 'partStock.part:id,part_number,part_name,model'])
                ->orderBy('id')
                ->get()
                ->map(fn (DeliveryScan $scan): array => [
                    'id' => (int) $scan->id,
                    'tag' => (string) ($scan->partStock?->tag ?: $scan->code),
                    'part_id' => $scan->partStock?->part_id !== null ? (int) $scan->partStock->part_id : null,
                    'part_number' => $scan->partStock?->part?->part_number,
                    'part_name' => $scan->partStock?->part?->part_name,
                    'model' => $scan->partStock?->part?->model,
                    'qty' => round((float) $scan->qty, 4),
                    'uom' => $scan->partStock?->qty_unit,
                    'scanned_at' => $scan->created_at?->toIso8601String(),
                ])
                ->all(),
            'trolleys' => $delivery->scans()
                ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
                ->orderBy('id')
                ->get()
                ->map(fn (DeliveryScan $scan): array => [
                    'code' => (string) $scan->code,
                    'qc_status' => $scan->qc_status,
                    'qc_notes' => $scan->qc_notes,
                ])
                ->all(),
            'trolley_codes' => $delivery->scans()
                ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
                ->orderBy('id')
                ->pluck('code')
                ->all(),
            'pen_no' => $delivery->pen_no,
            'aju_no' => $delivery->aju_no,
            'items' => $items->map(fn ($item): array => [
                'id' => (int) $item->id,
                'sequence' => (int) $item->sequence,
                'is_picked' => (bool) $item->is_picked,
                'part_id' => (int) $item->part_id,
                'part_stock_id' => $item->part_stock_id !== null ? (int) $item->part_stock_id : 0,
                'tag' => (string) ($item->tag ?? ''),
                'part_no' => $item->part?->part_number,
                'part_name' => $item->part?->part_name,
                'model' => $item->part?->model,
                'qty' => round((float) $item->qty, 4),
                'uom' => $item->qty_unit,
                // Per part, bukan per baris — lihat PHPDoc method ini.
                'scanned_qty' => round($scannedByPart[$item->part_id] ?? 0.0, 4),
                'scanned' => (bool) ($covered[$item->part_id] ?? false),
            ])->values()->all(),
            'part_progress' => $partProgress,
            'scanned_tags' => count(array_filter($covered)),
            'total_tags' => count($covered),
            // Nama jujur untuk angka di atas: satuannya part, bukan baris/tag.
            'covered_parts' => count(array_filter($covered)),
            'total_parts' => count($covered),
            'loading_complete' => $delivery->loadingComplete(),
        ];
    }

    /**
     * Validasi kode troli terhadap master hasil sinkronisasi aplikasi Trolley
     * Scan. Bila master belum pernah disinkronkan, kode diterima apa adanya
     * supaya loading tidak terkunci sebelum integrasi disiapkan.
     *
     * @return array{scan_type: string, code: string, part_stock_id: null}
     */
    private function resolveTrolley(Delivery $delivery, string $code): array
    {
        $normalized = $this->normalizeScanCode($code);

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'code' => __('Kode troli kosong.'),
            ]);
        }

        // Satu troli fisik hanya boleh dipakai satu dokumen yang belum dirilis.
        $claiming = DeliveryScan::query()
            ->where('scan_type', DeliveryScan::TYPE_TROLLEY)
            ->where('code', $normalized)
            ->where('delivery_id', '!=', $delivery->id)
            ->whereHas('delivery', fn ($query) => $query->where('status', '!=', Delivery::STATUS_RELEASED))
            ->with('delivery:id,delivery_no')
            ->first();

        if ($claiming !== null) {
            throw ValidationException::withMessages([
                'code' => __('Troli :code sudah dipakai pengiriman :no.', [
                    'code' => $normalized,
                    'no' => $claiming->delivery?->delivery_no ?? '-',
                ]),
            ]);
        }

        if (! config('trolley.require_master') || $this->trolleyMasterIsEmpty()) {
            return [
                'scan_type' => DeliveryScan::TYPE_TROLLEY,
                'code' => $normalized,
                'part_stock_id' => null,
            ];
        }

        $trolley = Trolley::query()
            ->whereRaw('UPPER(code) = ?', [$normalized])
            ->first();

        if ($trolley === null) {
            throw ValidationException::withMessages([
                'code' => __('Troli :code tidak terdaftar di master troli.', ['code' => $normalized]),
            ]);
        }

        if (! $trolley->is_active) {
            throw ValidationException::withMessages([
                'code' => __('Troli :code sedang tidak aktif; hubungi admin master troli.', ['code' => $normalized]),
            ]);
        }

        return [
            'scan_type' => DeliveryScan::TYPE_TROLLEY,
            'code' => $normalized,
            'part_stock_id' => null,
        ];
    }

    /** Apakah master troli belum pernah disinkronkan? */
    public function trolleyMasterIsEmpty(): bool
    {
        // Dihitung dari SEMUA baris, bukan hanya yang aktif: mode longgar hanya
        // untuk master yang belum pernah diisi. Kalau semua troli dinonaktifkan,
        // validasi tetap berlaku sehingga pindai ditolak, bukan diterima bebas.
        return ! Trolley::query()->exists();
    }

    /**
     * Troli yang bisa dipakai, diutamakan yang jenisnya cocok dengan model FG
     * pada pengiriman (kind: reinforce / backplate / compbase).
     *
     * @return list<array<string, mixed>>
     */
    public function availableTrolleys(?string $preferredKind = null, int $limit = 500): array
    {
        return Trolley::query()
            ->active()
            ->when($preferredKind !== null && $preferredKind !== '', fn ($q) => $q->orderByRaw(
                'CASE WHEN LOWER(kind) = ? THEN 0 ELSE 1 END',
                [strtolower($preferredKind)],
            ))
            ->orderBy('code')
            ->limit($limit)
            ->get()
            ->map(fn (Trolley $trolley): array => [
                'code' => (string) $trolley->code,
                'kind' => $trolley->kind,
                'kind_label' => $trolley->kindLabel(),
                'location' => $trolley->location,
                'capacity' => $trolley->capacity,
            ])
            ->values()
            ->all();
    }

    /** Cari stok FG berdasarkan tag (case-insensitive). */
    private function findStockByTag(string $tag): ?PartStock
    {
        return PartStock::query()
            ->with('part:id,part_number,part_name,part_type_id', 'part.partType:id,code')
            ->whereRaw('LOWER(COALESCE(tag, \'\')) = ?', [mb_strtolower(trim($tag))])
            ->first();
    }

    /** @return array<string, mixed> */
    private function decodeScanPayload(string $raw): array
    {
        if (! str_starts_with($raw, '{')) {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (\JsonException) {
            return [];
        }
    }

    private function normalizeScanCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * Invoice hanya pelengkap dokumen; nomornya boleh diisi sebelum cetak.
     */
    public function setInvoiceNo(Delivery $delivery, ?string $invoiceNo): void
    {
        if ($delivery->isReleased()) {
            throw ValidationException::withMessages([
                'invoice_no' => __('Outgoing sudah disubmit; invoice tidak dapat diubah.'),
            ]);
        }

        $delivery->update(['invoice_no' => $invoiceNo !== null ? trim($invoiceNo) : null]);
    }

    /**
     * Simpan dokumen kepabeanan. No. PEN/AJU hanya boleh diisi setelah data
     * dirilis ke CEISA.
     *
     * @param  array{pen_no?: string|null, aju_no?: string|null, invoice_no?: string|null}  $data
     */
    public function saveDocuments(Delivery $delivery, array $data, ?int $userId = null): void
    {
        if ($delivery->isReleased()) {
            throw ValidationException::withMessages([
                'status' => __('Outgoing sudah disubmit; dokumen tidak dapat diubah.'),
            ]);
        }

        $penNo = trim((string) ($data['pen_no'] ?? ''));
        $ajuNo = trim((string) ($data['aju_no'] ?? ''));

        if (($penNo !== '' || $ajuNo !== '') && ! $delivery->ceisaReleased()) {
            throw ValidationException::withMessages([
                'pen_no' => __('Rilis data CEISA dulu sebelum mengisi No. PEN/AJU.'),
            ]);
        }

        $delivery->update([
            'pen_no' => $penNo !== '' ? $penNo : null,
            'aju_no' => $ajuNo !== '' ? $ajuNo : null,
            'invoice_no' => array_key_exists('invoice_no', $data)
                ? (trim((string) $data['invoice_no']) !== '' ? trim((string) $data['invoice_no']) : null)
                : $delivery->invoice_no,
            'updated_by' => $userId,
        ]);
    }

    /** Kode lokasi bertipe area pengiriman. */
    public function deliveryPrepLocationCode(): ?string
    {
        return Location::query()
            ->where('type', Location::TYPE_DELIVERY_PREP)
            ->where('is_active', true)
            ->orderBy('code')
            ->value('code');
    }
}
