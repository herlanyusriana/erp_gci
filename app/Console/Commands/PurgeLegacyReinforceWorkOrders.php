<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Part;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\WorkOrder;
use App\Services\ReceiveMaterialService;
use App\Support\ReinforceSharedBlankSetup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeLegacyReinforceWorkOrders extends Command
{
    protected $signature = 'erp:purge-reinforce-wos
        {--include-started : Sertakan WO yang sudah in_progress atau memiliki hasil produksi}
        {--force : Eksekusi penghapusan (tanpa --force hanya dry-run)}';

    protected $description = 'Hapus (soft-delete) WO Reinforce lama yang belum terhubung agar user membuat paket 3 WO baru';

    public function handle(ReceiveMaterialService $receiveService): int
    {
        $partIds = Part::query()
            ->whereIn('part_number', ReinforceSharedBlankSetup::allPartNumbers())
            ->pluck('id')
            ->all();

        if ($partIds === []) {
            $this->info('Tidak ada part Reinforce di master.');

            return self::SUCCESS;
        }

        $includeStarted = (bool) $this->option('include-started');
        $force = (bool) $this->option('force');

        $candidates = WorkOrder::query()
            ->whereIn('part_id', $partIds)
            ->whereNull('parent_work_order_id')
            ->whereDoesntHave('childWorkOrders')
            ->where('status', '!=', 'completed')
            ->when(! $includeStarted, fn ($q) => $q->whereIn('status', ['planned', 'cancelled']))
            ->with('part:id,part_number,model')
            ->orderBy('id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Tidak ada WO Reinforce lama yang terpisah.');

            return self::SUCCESS;
        }

        $rows = [];
        $deletableIds = [];
        foreach ($candidates as $wo) {
            $hasResults = ProductionResult::query()->where('work_order_id', $wo->id)->exists();
            $skip = ! $includeStarted && $hasResults;
            $rows[] = [
                $wo->id,
                $wo->wo_no,
                $wo->part?->part_number ?? '—',
                $wo->part?->model ?? '—',
                $wo->status,
                $hasResults ? 'ya' : 'tidak',
                $skip ? 'lewati (ada hasil)' : ($force ? 'hapus' : 'kandidat'),
            ];
            if (! $skip) {
                $deletableIds[] = $wo->id;
            }
        }

        $this->table(['ID', 'WO No', 'Part', 'Model', 'Status', 'Ada Hasil', 'Aksi'], $rows);

        if (! $force) {
            $this->comment('Mode dry-run. Tambahkan --force untuk menghapus kandidat di atas.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($deletableIds, $receiveService): void {
            ProductionPlanItem::query()->whereIn('work_order_id', $deletableIds)->delete();
            foreach ($deletableIds as $woId) {
                $receiveService->releaseBookings($woId);
            }
            WorkOrder::query()->whereIn('id', $deletableIds)->delete();
        });

        $this->info('Berhasil menghapus '.count($deletableIds).' WO Reinforce lama.');

        return self::SUCCESS;
    }
}
