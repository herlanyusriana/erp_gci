<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WipInventoryService;
use App\Services\WipStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Papan Stok Produksi untuk APK Material Tracker.
 *
 * Menampilkan stok Material di mesin (raw material yang sudah diterima di mesin
 * dan belum habis dikonsumsi), WIP (hasil produksi antar-step), dan FG.
 */
class WipBoardApiController extends Controller
{
    public function __construct(
        private WipStockService $wipStock,
        private WipInventoryService $wipInventory,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->hasPermission('production.view')
                || $request->user()?->hasPermission('stock.issue')
                || $request->user()?->hasPermission('work_order.view'),
            403,
            __('Tidak berwenang melihat papan WIP.'),
        );

        $type = strtoupper((string) $request->input('type', 'WIP'));

        if ($type === 'MATERIAL') {
            $today = now()->toDateString();
            $materialRows = $this->wipInventory->forRange($today, $today, null, WipInventoryService::CATEGORY_MATERIAL);

            $grouped = [];
            foreach ($materialRows as $row) {
                $endingQty = round((float) ($row['ending_qty'] ?? 0), 4);
                if ($endingQty <= 1e-6) {
                    continue;
                }

                $key = ((int) $row['part_id']).'|'.strtoupper((string) ($row['uom'] ?? ''));
                if (! isset($grouped[$key])) {
                    $grouped[$key] = [
                        'part_id' => (int) $row['part_id'],
                        'part_number' => $row['part_number'],
                        'part_name' => $row['part_name'],
                        'model' => $row['model'],
                        'size' => $row['size'],
                        'qty' => 0.0,
                        'uom' => $row['uom'],
                        'invoices' => [],
                        'tags' => [],
                    ];
                }

                $grouped[$key]['qty'] = round($grouped[$key]['qty'] + $endingQty, 4);

                $machineLabel = (string) ($row['machine_name'] ?? '—');
                $loc = trim((string) ($row['location_code'] ?? ''));
                if ($loc !== '' && strcasecmp($loc, $machineLabel) !== 0) {
                    $machineLabel .= " ({$loc})";
                }

                $grouped[$key]['tags'][] = [
                    'machine_id' => (int) $row['machine_id'],
                    'machine_name' => $row['machine_name'],
                    'location_code' => $row['location_code'],
                    'tag' => $machineLabel,
                    'qty' => $endingQty,
                    'uom' => $row['uom'],
                    'received_at' => null,
                ];

                $rawInv = trim((string) ($row['invoice'] ?? ''));
                if ($rawInv !== '') {
                    foreach (explode('|', $rawInv) as $inv) {
                        $inv = trim($inv);
                        if ($inv !== '' && ! in_array($inv, $grouped[$key]['invoices'], true)) {
                            $grouped[$key]['invoices'][] = $inv;
                        }
                    }
                }
            }

            return response()->json([
                'ok' => true,
                'data' => [
                    'type' => 'MATERIAL',
                    'parts' => array_values($grouped),
                ],
            ]);
        }

        // Sumber tunggal bersama halaman WIP Inventory di Web.
        $rows = $this->wipStock->current($type);

        return response()->json([
            'ok' => true,
            'data' => [
                'type' => $type,
                'parts' => $rows,
            ],
        ]);
    }
}
