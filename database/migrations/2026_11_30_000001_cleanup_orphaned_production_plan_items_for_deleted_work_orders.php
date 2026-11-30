<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('production_plan_items')
            ->whereIn('work_order_id', function ($query): void {
                $query->select('id')
                    ->from('work_orders')
                    ->whereNotNull('deleted_at');
            })
            ->delete();
    }

    public function down(): void
    {
        // Tidak ada rollback untuk pembersihan data yatim dari WO yang sudah dihapus.
    }
};
