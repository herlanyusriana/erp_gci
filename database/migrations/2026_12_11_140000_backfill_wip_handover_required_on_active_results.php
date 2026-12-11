<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            UPDATE production_results pr
            SET wip_handover_required = TRUE
            FROM work_orders wo
            WHERE wo.id = pr.work_order_id
              AND wo.status = 'in_progress'
              AND pr.deleted_at IS NULL
              AND pr.is_rollover = FALSE
              AND pr.wip_handover_required = FALSE
              AND pr.qty_good > 0
              AND EXISTS (
                  SELECT 1
                  FROM work_order_items woi
                  WHERE woi.work_order_id = pr.work_order_id
                    AND woi.child_part_id = pr.parent_part_id
              )
        ");
    }

    public function down(): void
    {
        // Data backfill tidak perlu di-revert.
    }
};
