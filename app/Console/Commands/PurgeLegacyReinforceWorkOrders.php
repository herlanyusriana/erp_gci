<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeliveryScan;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueFifoOverride;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\WorkOrder;
use App\Models\WorkOrderConsumption;
use App\Models\WorkOrderMaterialBooking;
use App\Services\ProductionResultService;
use App\Services\ReceiveMaterialService;
use App\Support\ReinforceSharedBlankSetup;
use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PurgeLegacyReinforceWorkOrders extends Command
{
    protected $signature = 'erp:purge-reinforce-wos
        {--include-started : Sertakan WO yang sudah released/in_progress atau memiliki hasil produksi}
        {--include-linked : Sertakan paket 3 WO Reinforce yang sudah terhubung}
        {--all : Hapus semua WO Reinforce non-completed (sama dengan --include-started --include-linked)}
        {--force : Eksekusi penghapusan (tanpa --force hanya dry-run)}';

    protected $description = 'Hapus (soft-delete) WO Reinforce non-completed, balikkan hasil FG/WIP, dan kembalikan saldo material ke mesin/gudang';

    public function handle(
        ReceiveMaterialService $receiveService,
        ProductionResultService $resultService,
    ): int {
        $partIds = Part::query()
            ->whereIn('part_number', ReinforceSharedBlankSetup::allPartNumbers())
            ->pluck('id')
            ->all();

        if ($partIds === []) {
            $this->info('Tidak ada part Reinforce di master.');

            return self::SUCCESS;
        }

        $includeAll = (bool) $this->option('all');
        $includeStarted = $includeAll || (bool) $this->option('include-started');
        $includeLinked = $includeAll || (bool) $this->option('include-linked');
        $force = (bool) $this->option('force');

        $candidates = WorkOrder::query()
            ->whereIn('part_id', $partIds)
            ->where('status', '!=', 'completed')
            ->when(! $includeLinked, fn ($q) => $q->whereNull('parent_work_order_id')->whereDoesntHave('childWorkOrders'))
            ->when(! $includeStarted, fn ($q) => $q->whereIn('status', ['planned', 'cancelled']))
            ->with([
                'part:id,part_number,part_name,model',
                'childWorkOrders:id,parent_work_order_id,status',
                'parentWorkOrder:id,status',
            ])
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Tidak ada kandidat WO Reinforce yang perlu dihapus.');

            return self::SUCCESS;
        }

        $candidateIds = $candidates->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $resultsByWo = ProductionResult::query()
            ->whereIn('work_order_id', $candidateIds)
            ->with('companionResults')
            ->orderByDesc('id')
            ->get()
            ->groupBy('work_order_id');

        $receiptsByWo = ProductionMaterialReceipt::query()
            ->whereIn('work_order_id', $candidateIds)
            ->where('transfer_status', 'transferred')
            ->get()
            ->groupBy('work_order_id');

        $bookingsByWo = WorkOrderMaterialBooking::query()
            ->whereIn('work_order_id', $candidateIds)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->get()
            ->groupBy('work_order_id');

        $completedFamilyRoots = [];
        if ($includeLinked) {
            $rootIds = $candidates
                ->map(fn (WorkOrder $wo): int => (int) ($wo->parent_work_order_id ?? $wo->id))
                ->unique()
                ->values()
                ->all();

            $completedFamilyRoots = WorkOrder::query()
                ->where(function ($q) use ($rootIds): void {
                    $q->whereIn('id', $rootIds)->orWhereIn('parent_work_order_id', $rootIds);
                })
                ->where('status', 'completed')
                ->get(['id', 'parent_work_order_id'])
                ->map(fn (WorkOrder $wo): int => (int) ($wo->parent_work_order_id ?? $wo->id))
                ->unique()
                ->flip()
                ->all();
        }

        $initialBlockers = $this->preflightBlockers(
            $candidates,
            $resultsByWo,
            $candidateIds,
            $includeStarted,
            $completedFamilyRoots,
        );

        // Jika satu anggota paket 3-WO diblokir (mis. DeliveryScan), jangan hapus sebagian paket.
        $blockedRoots = [];
        foreach ($candidates as $wo) {
            if (isset($initialBlockers[$wo->id]) && ($wo->parent_work_order_id !== null || $wo->childWorkOrders->isNotEmpty())) {
                $rootId = (int) ($wo->parent_work_order_id ?? $wo->id);
                $blockedRoots[$rootId] = $initialBlockers[$wo->id];
            }
        }

        $rows = [];
        $deletableIds = [];
        $skippedReasons = [];

        foreach ($candidates as $wo) {
            $woResults = $resultsByWo->get($wo->id, collect());
            $woReceipts = $receiptsByWo->get($wo->id, collect());
            $woBookings = $bookingsByWo->get($wo->id, collect());

            $rootId = (int) ($wo->parent_work_order_id ?? $wo->id);
            $blocker = $initialBlockers[$wo->id]
                ?? (($wo->parent_work_order_id !== null || $wo->childWorkOrders->isNotEmpty()) ? ($blockedRoots[$rootId] ?? null) : null);

            $goodSum = (float) $woResults->sum('qty_good');
            $machineSummary = $woReceipts->isNotEmpty()
                ? $woReceipts->count().' rec ('.rtrim(rtrim(number_format((float) $woReceipts->sum('qty'), 2, '.', ''), '0'), '.').')'
                : ($woBookings->isNotEmpty() ? $woBookings->count().' booking gudang' : '—');

            $rows[] = [
                $wo->id,
                $wo->wo_no,
                $wo->part?->part_number ?? '—',
                $wo->part?->model ?? '—',
                $wo->status,
                $woResults->isNotEmpty() ? $woResults->count().'x ('.rtrim(rtrim(number_format($goodSum, 2, '.', ''), '0'), '.').')' : 'tidak',
                $machineSummary,
                $blocker !== null ? "lewati ({$blocker})" : ($force ? 'hapus + rollback' : 'kandidat'),
            ];

            if ($blocker !== null) {
                $skippedReasons[$wo->id] = $blocker;
            } else {
                $deletableIds[] = (int) $wo->id;
            }
        }

        $this->table(['ID', 'WO No', 'Part', 'Model', 'Status', 'Hasil FG/WIP', 'Material Mesin/Gudang', 'Aksi'], $rows);

        if ($deletableIds === []) {
            $this->warn('Tidak ada WO yang dapat dihapus setelah pengecekan blocker.');

            return self::SUCCESS;
        }

        if (! $force) {
            $this->comment('Mode dry-run. Tambahkan --force untuk menghapus '.count($deletableIds).' WO di atas (hasil FG/WIP akan di-reverse dan material kembali ke mesin/gudang).');

            return self::SUCCESS;
        }

        $summary = [
            'deleted_wos' => 0,
            'reversed_results' => 0,
            'reversed_good_qty' => 0.0,
            'released_bookings' => 0,
            'cancelled_issues' => 0,
        ];

        DB::transaction(function () use ($deletableIds, $receiveService, $resultService, &$summary): void {
            /** @var Collection<int, WorkOrder> $woMap */
            $woMap = WorkOrder::query()
                ->whereIn('id', $deletableIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedIds = $woMap
                ->filter(fn (WorkOrder $wo): bool => $wo->status !== 'completed')
                ->keys()
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            if ($lockedIds === []) {
                return;
            }

            ProductionPlanItem::query()->whereIn('work_order_id', $lockedIds)->delete();

            foreach ($lockedIds as $woId) {
                $summary['released_bookings'] += $receiveService->releaseBookings($woId);
            }

            MaterialIssueFifoOverride::query()
                ->whereIn('work_order_id', $lockedIds)
                ->where('status', MaterialIssueFifoOverride::STATUS_PENDING)
                ->update([
                    'status' => MaterialIssueFifoOverride::STATUS_REJECTED,
                    'decided_at' => now(),
                    'decision_notes' => 'WO Reinforce dihapus melalui erp:purge-reinforce-wos',
                ]);

            $summary['cancelled_issues'] = MaterialIssue::query()
                ->whereIn('work_order_id', $lockedIds)
                ->where('status', 'posted')
                ->update(['status' => 'cancelled']);

            $remaining = ProductionResult::query()
                ->whereIn('work_order_id', $lockedIds)
                ->whereNull('parent_result_id')
                ->with('companionResults')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            $batchOutputStockIds = $this->collectOutputStockIds($remaining);

            while ($remaining->isNotEmpty()) {
                $progressed = $this->rollbackFreeBatchWipReceipts($batchOutputStockIds);
                $nextRemaining = collect();

                foreach ($remaining as $result) {
                    if (! $this->resultOutputsAreFreeNow($result)) {
                        $nextRemaining->push($result);

                        continue;
                    }

                    $ownerWo = $woMap->get((int) $result->work_order_id);
                    if ($ownerWo === null) {
                        continue;
                    }

                    $groupQty = (float) $result->qty_good + (float) $result->companionResults->sum('qty_good');
                    $groupCount = 1 + $result->companionResults->count();

                    $resultService->reverse($ownerWo, $result);
                    $summary['reversed_results'] += $groupCount;
                    $summary['reversed_good_qty'] += $groupQty;
                    $progressed = true;
                }

                if (! $progressed && $nextRemaining->isNotEmpty()) {
                    $stuck = $nextRemaining->first();
                    $ownerWo = $woMap->get((int) $stuck->work_order_id);
                    $resultService->reverse($ownerWo, $stuck);
                }

                $remaining = $nextRemaining;
            }

            foreach ($woMap as $wo) {
                if ($wo->status === 'completed') {
                    continue;
                }
                if ($wo->status !== 'cancelled') {
                    $wo->update(['status' => 'cancelled']);
                }
                $wo->delete();
                $summary['deleted_wos']++;
            }
        });

        $this->info(sprintf(
            'Selesai: %d WO dihapus, %d hasil FG/WIP (%s qty) di-reverse, %d bon issue dibatalkan, %d booking gudang dilepas.',
            $summary['deleted_wos'],
            $summary['reversed_results'],
            rtrim(rtrim(number_format($summary['reversed_good_qty'], 4, '.', ''), '0'), '.') ?: '0',
            $summary['cancelled_issues'],
            $summary['released_bookings'],
        ));

        $machineBalances = ProductionMaterialReceipt::query()
            ->whereIn('work_order_id', $deletableIds)
            ->where('transfer_status', 'transferred')
            ->whereColumn('qty', '>', 'qty_consumed')
            ->with(['machine:id,machine_name', 'part:id,part_number,part_name,model'])
            ->orderBy('machine_id')
            ->orderBy('part_id')
            ->get();

        if ($machineBalances->isNotEmpty()) {
            $balanceRows = $machineBalances
                ->groupBy(fn (ProductionMaterialReceipt $r): string => $r->machine_id.'|'.$r->part_id.'|'.($r->uom ?? ''))
                ->map(function (Collection $group): array {
                    /** @var ProductionMaterialReceipt $first */
                    $first = $group->first();
                    $available = (float) $group->sum(fn (ProductionMaterialReceipt $r): float => max(0.0, (float) $r->qty - (float) $r->qty_consumed));

                    return [
                        $first->machine?->machine_name ?? '—',
                        $first->part?->part_number ?? '—',
                        $first->part?->model ?? '—',
                        rtrim(rtrim(number_format($available, 4, '.', ''), '0'), '.').' '.($first->uom ?? ''),
                    ];
                })
                ->values()
                ->all();

            $this->line('Saldo material yang kembali tersedia di mesin:');
            $this->table(['Mesin', 'Part No', 'Model', 'Tersedia'], $balanceRows);
        }

        if ($skippedReasons !== []) {
            $this->warn(count($skippedReasons).' WO dilewati karena blocker (lihat tabel di atas).');
        }

        return self::SUCCESS;
    }

    /**
     * Kembalikan transfer WIP hasil batch (`WIP4` dsb.) yang sudah diterima di mesin tujuan
     * bila konsumsinya sudah 0, agar stok output WIP dapat di-reverse dan RM hulu tetap di mesin asal.
     *
     * @param  list<int>  $batchOutputStockIds
     */
    private function rollbackFreeBatchWipReceipts(array $batchOutputStockIds): bool
    {
        if ($batchOutputStockIds === []) {
            return false;
        }

        $wipReceipts = ProductionMaterialReceipt::query()
            ->whereIn('part_stock_id', $batchOutputStockIds)
            ->where('transfer_status', 'transferred')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $rolledBack = false;
        foreach ($wipReceipts as $receipt) {
            if ((float) $receipt->qty_consumed > 1e-9) {
                continue;
            }
            if (WorkOrderConsumption::query()->where('production_material_receipt_id', $receipt->id)->exists()) {
                continue;
            }
            if ($receipt->part_stock_id !== null) {
                $stock = PartStock::withTrashed()->lockForUpdate()->find((int) $receipt->part_stock_id);
                if ($stock !== null) {
                    $restoredQty = BigDecimal::of($stock->trashed() ? 0 : $stock->getRawOriginal('qty'))
                        ->plus(BigDecimal::of($receipt->getRawOriginal('qty') ?? 0));
                    PartStock::withTrashed()->whereKey($stock->id)->update(['qty' => (string) $restoredQty]);
                    if ($stock->trashed()) {
                        $stock->restore();
                    }
                }
            }

            if ($receipt->work_order_id !== null && $receipt->part_stock_id !== null) {
                WorkOrderMaterialBooking::query()
                    ->where('work_order_id', $receipt->work_order_id)
                    ->when($receipt->work_order_item_id !== null, fn ($q) => $q->where('work_order_item_id', $receipt->work_order_item_id))
                    ->where('part_stock_id', $receipt->part_stock_id)
                    ->where('status', WorkOrderMaterialBooking::STATUS_TRANSFERRED)
                    ->update([
                        'status' => WorkOrderMaterialBooking::STATUS_RELEASED,
                        'updated_at' => now(),
                    ]);
            }

            $receipt->delete();
            $rolledBack = true;
        }

        return $rolledBack;
    }

    /**
     * @param  Collection<int, ProductionResult>  $primaryResults
     * @return list<int>
     */
    private function collectOutputStockIds(Collection $primaryResults): array
    {
        $ids = [];
        foreach ($primaryResults as $res) {
            if ($res->output_part_stock_id !== null) {
                $ids[] = (int) $res->output_part_stock_id;
            }
            foreach ($res->companionResults as $comp) {
                if ($comp->output_part_stock_id !== null) {
                    $ids[] = (int) $comp->output_part_stock_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  Collection<int, WorkOrder>  $candidates
     * @param  Collection<int, Collection<int, ProductionResult>>  $resultsByWo
     * @param  list<int>  $candidateIds
     * @param  array<int, int>  $completedFamilyRoots
     * @return array<int, string>
     */
    private function preflightBlockers(
        Collection $candidates,
        Collection $resultsByWo,
        array $candidateIds,
        bool $includeStarted,
        array $completedFamilyRoots,
    ): array {
        $blockers = [];

        $allOutputStockIds = [];
        foreach ($resultsByWo as $woResults) {
            $allOutputStockIds = array_merge($allOutputStockIds, $this->collectOutputStockIds($woResults));
        }
        $allOutputStockIds = array_values(array_unique($allOutputStockIds));

        $stocksById = $allOutputStockIds !== []
            ? PartStock::withTrashed()->whereIn('id', $allOutputStockIds)->get(['id', 'qty', 'deleted_at'])->keyBy('id')
            : collect();

        $deliveryScansByStock = $allOutputStockIds !== []
            ? DeliveryScan::query()->whereIn('part_stock_id', $allOutputStockIds)->with('delivery:id,delivery_no')->get()->groupBy('part_stock_id')
            : collect();

        $extBookingsByStock = $allOutputStockIds !== []
            ? WorkOrderMaterialBooking::query()
                ->whereIn('part_stock_id', $allOutputStockIds)
                ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
                ->whereNotIn('work_order_id', $candidateIds)
                ->with('workOrder:id,wo_no')
                ->get()
                ->groupBy('part_stock_id')
            : collect();

        $receiptsByStock = $allOutputStockIds !== []
            ? ProductionMaterialReceipt::query()
                ->whereIn('part_stock_id', $allOutputStockIds)
                ->where('transfer_status', 'transferred')
                ->with('workOrder:id,wo_no')
                ->get()
                ->groupBy('part_stock_id')
            : collect();

        $receiptIds = $receiptsByStock->flatten()->pluck('id')->all();
        $extReceiptConsumptions = $receiptIds !== []
            ? WorkOrderConsumption::query()
                ->whereIn('production_material_receipt_id', $receiptIds)
                ->whereNotIn('work_order_id', $candidateIds)
                ->with('workOrder:id,wo_no')
                ->get()
                ->groupBy('production_material_receipt_id')
            : collect();

        $consumptionsByStock = $allOutputStockIds !== []
            ? WorkOrderConsumption::query()
                ->whereIn('part_stock_id', $allOutputStockIds)
                ->with('workOrder:id,wo_no')
                ->get()
                ->groupBy('part_stock_id')
            : collect();

        foreach ($candidates as $wo) {
            $rootId = (int) ($wo->parent_work_order_id ?? $wo->id);
            if (isset($completedFamilyRoots[$rootId])) {
                $blockers[$wo->id] = 'paket memiliki WO completed';

                continue;
            }

            $woResults = $resultsByWo->get($wo->id, collect());
            if (! $includeStarted && $woResults->isNotEmpty()) {
                $blockers[$wo->id] = 'ada hasil produksi';

                continue;
            }

            foreach ($woResults as $res) {
                if ($res->parent_result_id === null && (float) $res->qty_good > 0 && $res->output_part_stock_id === null) {
                    $blockers[$wo->id] = 'hasil lama tanpa output stok';
                    break;
                }

                $checkList = collect([$res])->concat($res->companionResults);
                foreach ($checkList as $checkRes) {
                    if ($checkRes->output_part_stock_id === null) {
                        continue;
                    }
                    $stockId = (int) $checkRes->output_part_stock_id;

                    $scans = $deliveryScansByStock->get($stockId, collect());
                    if ($scans->isNotEmpty()) {
                        $doNo = $scans->first()?->delivery?->delivery_no ?? 'DO';
                        $blockers[$wo->id] = "output sudah discan {$doNo}";
                        break 2;
                    }

                    $extBookings = $extBookingsByStock->get($stockId, collect());
                    if ($extBookings->isNotEmpty()) {
                        $otherWo = $extBookings->first()?->workOrder?->wo_no ?? 'WO lain';
                        $blockers[$wo->id] = "dibooking {$otherWo}";
                        break 2;
                    }

                    $stockReceipts = $receiptsByStock->get($stockId, collect());
                    $extReceipt = $stockReceipts->first(
                        fn (ProductionMaterialReceipt $r): bool => ! in_array((int) $r->work_order_id, $candidateIds, true),
                    );
                    if ($extReceipt !== null) {
                        $otherWo = $extReceipt->workOrder?->wo_no ?? 'WO lain';
                        $blockers[$wo->id] = "diterima di mesin {$otherWo}";
                        break 2;
                    }

                    foreach ($stockReceipts as $sr) {
                        $extOnReceipt = $extReceiptConsumptions->get($sr->id, collect())->first();
                        if ($extOnReceipt !== null) {
                            $otherWo = $extOnReceipt->workOrder?->wo_no ?? 'WO lain';
                            $blockers[$wo->id] = "dipakai {$otherWo}";
                            break 3;
                        }
                    }

                    $stockConsumptions = $consumptionsByStock->get($stockId, collect());
                    $extConsumption = $stockConsumptions->first(
                        fn (WorkOrderConsumption $c): bool => ! in_array((int) $c->work_order_id, $candidateIds, true),
                    );
                    if ($extConsumption !== null) {
                        $otherWo = $extConsumption->workOrder?->wo_no ?? 'WO lain';
                        $blockers[$wo->id] = "dipakai {$otherWo}";
                        break 2;
                    }

                    $stock = $stocksById->get($stockId);
                    $currentQty = $stock === null || $stock->trashed() ? 0.0 : (float) $stock->qty;
                    $intraTransferredQty = (float) $stockReceipts->sum('qty');
                    $intraDirectConsumed = (float) $stockConsumptions
                        ->filter(fn (WorkOrderConsumption $c): bool => $c->production_material_receipt_id === null
                            && in_array((int) $c->work_order_id, $candidateIds, true))
                        ->sum('qty');
                    if ($currentQty + $intraTransferredQty + $intraDirectConsumed + 1e-6 < (float) $checkRes->qty_good) {
                        $blockers[$wo->id] = 'stok output kurang dari qty hasil';
                        break 2;
                    }
                }
            }
        }

        return $blockers;
    }

    private function resultOutputsAreFreeNow(ProductionResult $result): bool
    {
        $stockIds = collect([$result->output_part_stock_id])
            ->concat($result->companionResults->pluck('output_part_stock_id'))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($stockIds === []) {
            return true;
        }

        if (WorkOrderConsumption::query()->whereIn('part_stock_id', $stockIds)->exists()) {
            return false;
        }

        if (ProductionMaterialReceipt::query()->whereIn('part_stock_id', $stockIds)->where('transfer_status', 'transferred')->exists()) {
            return false;
        }

        if (WorkOrderMaterialBooking::query()
            ->whereIn('part_stock_id', $stockIds)
            ->where('status', WorkOrderMaterialBooking::STATUS_BOOKED)
            ->exists()) {
            return false;
        }

        return ! DeliveryScan::query()->whereIn('part_stock_id', $stockIds)->exists();
    }
}
