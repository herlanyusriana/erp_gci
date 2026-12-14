<?php

namespace App\Console\Commands;

use App\Models\IncomingReceive;
use App\Models\PartStock;
use App\Models\WorkOrderMaterialBooking;
use App\Services\ReceiveMaterialService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Memecah baris part_stocks yang sebelumnya tergabung karena dua atau lebih
 * invoice memakai nomor tag yang sama untuk part yang sama (mis. TAG #1).
 *
 * Aman & idempoten: hanya memecah kelebihan stok di atas kontribusi receive
 * utama dan jumlah booking aktif, sehingga total stok global tidak pernah
 * berubah atau menjadi negatif.
 */
class SplitMergedPartStocks extends Command
{
    protected $signature = 'erp:split-merged-stocks
        {--force : Terapkan pemecahan stok ke database (tanpa flag ini hanya dry-run)}';

    protected $description = 'Pecah baris part_stocks yang tergabung antar invoice ber-tag sama menjadi 1 baris per receive_id';

    public function handle(ReceiveMaterialService $stockService): int
    {
        $force = (bool) $this->option('force');

        $stocks = PartStock::query()
            ->whereNotNull('receive_id')
            ->whereNotNull('tag')
            ->where('qty', '>', 0)
            ->with(['part:id,part_number,part_name', 'receive.arrivalItem'])
            ->orderBy('id')
            ->get();

        $existingReceiveIds = PartStock::query()
            ->whereNotNull('receive_id')
            ->pluck('receive_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->all();

        $planRows = [];
        $skippedRows = [];
        $actions = [];

        foreach ($stocks as $stock) {
            $missingReceives = IncomingReceive::query()
                ->where('part_id', $stock->part_id)
                ->where('tag', $stock->tag)
                ->where('qc_status', 'pass')
                ->where('id', '!=', $stock->receive_id)
                ->with('arrivalItem')
                ->orderByDesc('id')
                ->get()
                ->filter(static fn (IncomingReceive $r): bool => ! isset($existingReceiveIds[$r->id]))
                ->values();

            if ($missingReceives->isEmpty()) {
                continue;
            }

            $primaryReceive = $stock->receive;
            $ownContribution = $primaryReceive !== null
                ? $stockService->stockContribution($primaryReceive)[0]
                : 0.0;
            $bookedQty = (float) WorkOrderMaterialBooking::query()
                ->where('part_stock_id', $stock->id)
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->sum('qty');

            $floorQty = max($ownContribution, $bookedQty);
            $surplus = round((float) $stock->qty - $floorQty, 4);

            $splitsForStock = [];
            foreach ($missingReceives as $rec) {
                [$contribution, $unit] = $stockService->stockContribution($rec);
                if ($contribution <= 0) {
                    continue;
                }

                if ($contribution <= $surplus + 1e-6) {
                    $splitsForStock[] = [
                        'receive' => $rec,
                        'qty' => $contribution,
                        'unit' => $unit,
                    ];
                    $surplus = round($surplus - $contribution, 4);
                    $planRows[] = [
                        $stock->id,
                        $stock->part?->part_number ?? (string) $stock->part_id,
                        $stock->tag,
                        sprintf('#%d (%s)', $rec->id, $rec->invoice_no ?? '-'),
                        $contribution.' '.$unit,
                        'PECAH',
                    ];
                } else {
                    $skippedRows[] = [
                        $stock->id,
                        $stock->part?->part_number ?? (string) $stock->part_id,
                        $stock->tag,
                        sprintf('#%d (%s)', $rec->id, $rec->invoice_no ?? '-'),
                        $contribution.' '.$unit,
                        'LEWATI (surplus sisa '.$surplus.')',
                    ];
                }
            }

            if ($splitsForStock !== []) {
                $actions[] = [
                    'stock' => $stock,
                    'splits' => $splitsForStock,
                ];
            }
        }

        if ($planRows === [] && $skippedRows === []) {
            $this->info('Tidak ditemukan baris part_stocks yang tergabung antar invoice.');

            return self::SUCCESS;
        }

        $this->table(
            ['Stock ID', 'Part', 'Tag', 'Receive / Invoice', 'Qty', 'Aksi'],
            [...$planRows, ...$skippedRows],
        );

        if (! $force) {
            $this->warn('Dry run: belum ada data yang diubah. Jalankan dengan --force untuk memecah stok.');

            return self::SUCCESS;
        }

        $createdCount = 0;
        DB::transaction(function () use ($actions, &$createdCount): void {
            foreach ($actions as $action) {
                /** @var PartStock $stock */
                $stock = PartStock::query()->lockForUpdate()->findOrFail($action['stock']->id);
                $totalDeduct = 0.0;

                foreach ($action['splits'] as $split) {
                    /** @var IncomingReceive $rec */
                    $rec = $split['receive'];
                    $qty = (float) $split['qty'];
                    $unit = (string) $split['unit'];

                    PartStock::create([
                        'part_id' => $rec->part_id ?? $rec->arrivalItem?->part_id,
                        'tag' => $rec->tag,
                        'qty' => $qty,
                        'qty_unit' => $unit,
                        'received_at' => $rec->ata_date ?? now(),
                        'receive_id' => $rec->id,
                        'price' => $rec->arrivalItem?->price ?? null,
                        'remarks' => 'Split dari Stock #'.$stock->id.' (Receive #'.$rec->id.')',
                    ]);

                    $totalDeduct = round($totalDeduct + $qty, 4);
                    $createdCount++;
                }

                if ($totalDeduct > 0) {
                    $stock->decrement('qty', $totalDeduct);
                }
            }
        });

        $this->info(sprintf('Selesai: %d baris part_stocks baru dibuat untuk masing-masing invoice.', $createdCount));

        return self::SUCCESS;
    }
}
