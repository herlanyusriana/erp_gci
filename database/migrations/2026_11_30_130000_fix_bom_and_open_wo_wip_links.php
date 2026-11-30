<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<array{fg: string, wrong_child: string, right_child: string}> */
    private array $fixes = [
        [
            'fg' => 'AAN30029904',
            'wrong_child' => 'AAN30029904-WIP6',
            'right_child' => 'AAN30029904-WIP7',
        ],
        [
            'fg' => 'AAN30029906',
            'wrong_child' => 'AAN30029906-WIP6',
            'right_child' => 'AAN30029906-WIP7',
        ],
        [
            'fg' => 'MBN63922904',
            'wrong_child' => 'MBN63922904-WIP5',
            'right_child' => 'MBN63922904-WIP6',
        ],
    ];

    public function up(): void
    {
        foreach ($this->fixes as $fix) {
            $parts = DB::table('parts')
                ->whereIn('part_number', [$fix['fg'], $fix['wrong_child'], $fix['right_child']])
                ->pluck('id', 'part_number');

            $fgId = $parts[$fix['fg']] ?? null;
            $wrongId = $parts[$fix['wrong_child']] ?? null;
            $rightId = $parts[$fix['right_child']] ?? null;

            if ($fgId === null || $wrongId === null || $rightId === null) {
                continue;
            }

            DB::table('bom_items')
                ->whereIn('bom_id', DB::table('boms')->where('part_id', $fgId)->select('id'))
                ->where('parent_part_id', $fgId)
                ->where('child_part_id', $wrongId)
                ->update(['child_part_id' => $rightId]);

            $openWoIds = DB::table('work_orders')
                ->whereNull('deleted_at')
                ->where('part_id', $fgId)
                ->whereIn('status', ['planned', 'release', 'released', 'in_progress'])
                ->pluck('id');

            if ($openWoIds->isEmpty()) {
                continue;
            }

            DB::table('work_order_items')
                ->whereIn('work_order_id', $openWoIds)
                ->where('parent_part_id', $fgId)
                ->where('child_part_id', $wrongId)
                ->update([
                    'child_part_id' => $rightId,
                    'child_part_name' => DB::table('parts')->where('id', $rightId)->value('part_name'),
                ]);

            DB::table('work_order_items')
                ->whereIn('work_order_id', $openWoIds)
                ->where('parent_part_id', $fgId)
                ->where('selected_part_id', $wrongId)
                ->update(['selected_part_id' => $rightId]);

            DB::table('production_plan_items')
                ->whereIn('work_order_id', $openWoIds)
                ->where('wip_part_id', $fgId)
                ->where('input_part_id', $wrongId)
                ->update(['input_part_id' => $rightId]);
        }
    }

    public function down(): void
    {
        // Perbaikan data BOM/WO tidak perlu dikembalikan ke relasi WIP yang salah.
    }
};
