<?php

namespace App\Console\Commands;

use App\Models\IncomingReceive;
use App\Models\PartStock;
use App\Services\ReceiveMaterialService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Reset seluruh data produksi, WO, production plan, issue, return, dan delivery,
 * lalu mengembalikan `part_stocks` persis seperti hasil penerimaan incoming awal
 * (seluruh stok material kembali available 100%, stok WIP/FG dihapus).
 *
 * Data yang DIPERTAHANKAN:
 * - Master data (part, supplier, customer, BOM, mesin, proses, lokasi, user/role, dll)
 * - Incoming (PO, Arrival, Container, Receive, Packing)
 * - Forklift & sesi login
 *
 * Tanpa `--force` perintah ini hanya menampilkan rencana (dry run).
 */
class ResetProductionData extends Command
{
    protected $signature = 'erp:reset-production
        {--force : Benar-benar hapus & rebuild stok (tanpa ini hanya dry run)}
        {--i-know : Konfirmasi tambahan untuk menjalankan di luar local/testing}';

    protected $description = 'Reset data produksi, WO, & production plan lalu kembalikan stok material seperti awal';

    /** @var list<string> */
    private const SAFE_ENVIRONMENTS = ['local', 'testing'];

    /**
     * Tabel produksi & hilir yang dikosongkan.
     *
     * @var list<string>
     */
    private const TABLES_TO_RESET = [
        // Pengiriman barang jadi & picking
        'delivery_scans',
        'delivery_items',
        'deliveries',
        'picking_list_items',
        'picking_lists',
        // Return Material & Stock NG
        'stock_ng_usages',
        'material_returns',
        // Issue material
        'material_issue_fifo_overrides',
        'material_issue_items',
        'material_issues',
        // Produksi, WO, & Production Plan
        'production_material_receipts',
        'production_wip_receipts',
        'production_results',
        'production_plan_machine_days',
        'production_plan_histories',
        'production_plan_items',
        'production_plans',
        'work_order_consumptions',
        'work_order_material_bookings',
        'work_order_item_allocations',
        'work_order_items',
        'work_orders',
        'machine_downtimes',
    ];

    public function handle(ReceiveMaterialService $receiveMaterialService): int
    {
        $force = (bool) $this->option('force');

        $tables = array_values(array_filter(
            self::TABLES_TO_RESET,
            static fn (string $t): bool => Schema::hasTable($t),
        ));

        $passedReceivesCount = IncomingReceive::query()
            ->where('qc_status', 'pass')
            ->count();
        $currentStockCount = (int) DB::table('part_stocks')->count();

        $this->info('Rencana reset produksi & pemulihan stok awal:');
        $this->line(sprintf('Database   : %s', (string) config('database.connections.'.config('database.default').'.database')));
        $this->line(sprintf('Environment: %s', app()->environment()));
        $this->newLine();

        $rows = [];
        $total = 0;
        foreach ($tables as $table) {
            $count = (int) DB::table($table)->count();
            $total += $count;
            $rows[] = [$table, $count, 'hapus (reset)'];
        }
        $rows[] = ['part_stocks', $currentStockCount, "rebuild dari {$passedReceivesCount} receive pass"];

        $this->table(['Tabel', 'Baris Saat Ini', 'Aksi'], $rows);
        $this->line(sprintf('Total %d baris produksi akan dihapus; %d receive incoming akan di-rebuild ke part_stocks.', $total, $passedReceivesCount));
        $this->line('Data yang TETAP UTUH: Master Data, Purchase Orders, Arrivals, Receives, Forklift, dan sesi login.');

        if (! $force) {
            $this->newLine();
            $this->warn('Dry run. Tidak ada data yang diubah.');

            if ($this->requiresExplicitConfirmation()) {
                $this->warn(sprintf(
                    'APP_ENV=%s: di luar local/testing, tambahkan --force --i-know.',
                    app()->environment(),
                ));
            } else {
                $this->line('Tambahkan --force untuk benar-benar menjalankan reset produksi.');
            }

            return self::SUCCESS;
        }

        if ($this->requiresExplicitConfirmation() && ! (bool) $this->option('i-know')) {
            $this->error(sprintf(
                'Ditolak: APP_ENV=%s bukan environment pengembangan. Jalankan dengan --force --i-know bila Anda yakin.',
                app()->environment(),
            ));

            return self::FAILURE;
        }

        try {
            $rebuilt = 0;
            $skipped = 0;

            DB::transaction(function () use ($tables, $receiveMaterialService, &$rebuilt, &$skipped): void {
                $toTruncate = [...$tables, 'part_stocks'];
                $quoted = implode(', ', array_map(static fn (string $t): string => '"'.$t.'"', $toTruncate));
                DB::statement("TRUNCATE TABLE {$quoted} RESTART IDENTITY CASCADE");

                $receives = IncomingReceive::query()
                    ->where('qc_status', 'pass')
                    ->with('arrivalItem')
                    ->orderBy('id')
                    ->get();

                foreach ($receives as $receive) {
                    $partId = $receive->part_id ?? $receive->arrivalItem?->part_id;
                    if ($partId === null) {
                        $skipped++;

                        continue;
                    }

                    try {
                        $receiveMaterialService->postStock($receive);
                        if ($receive->location_code !== null && trim((string) $receive->location_code) !== '') {
                            PartStock::query()
                                ->where('part_id', $partId)
                                ->where('tag', $receive->tag)
                                ->update(['location_code' => $receive->location_code]);
                        }
                        $rebuilt++;
                    } catch (Throwable $e) {
                        $skipped++;
                        Log::warning('erp:reset-production melewati receive saat rebuild stok', [
                            'receive_id' => $receive->id,
                            'tag' => $receive->tag,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

            Log::warning('erp:reset-production dijalankan', [
                'database' => config('database.connections.'.config('database.default').'.database'),
                'environment' => app()->environment(),
                'tables_reset' => count($tables),
                'stocks_rebuilt' => $rebuilt,
                'stocks_skipped' => $skipped,
            ]);

            $this->newLine();
            $this->info(sprintf(
                'Selesai. %d tabel produksi dikosongkan; %d stok material dikembalikan utuh (available 100%%).%s',
                count($tables),
                $rebuilt,
                $skipped > 0 ? " ({$skipped} baris receive dilewati karena qty/part kosong)" : '',
            ));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Gagal reset produksi: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function requiresExplicitConfirmation(): bool
    {
        return ! in_array((string) app()->environment(), self::SAFE_ENVIRONMENTS, true);
    }
}
