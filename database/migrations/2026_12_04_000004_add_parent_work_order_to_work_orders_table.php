<?php

declare(strict_types=1);

use App\Support\ReinforceSharedBlankSetup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->foreignId('parent_work_order_id')
                ->nullable()
                ->after('part_id')
                ->constrained('work_orders')
                ->nullOnDelete();

            $table->index('parent_work_order_id', 'wo_parent_work_order_idx');
        });

        if (app()->runningUnitTests()) {
            return;
        }

        // Hapus (soft-delete) WO Reinforce lama yang masih terpisah & belum jalan
        // agar user membuat paket 3 WO Reinforce baru yang saling terhubung.
        $reinforcePartNumbers = ReinforceSharedBlankSetup::allPartNumbers();
        if ($reinforcePartNumbers === []) {
            return;
        }

        $reinforcePartIds = DB::table('parts')
            ->whereIn('part_number', $reinforcePartNumbers)
            ->pluck('id')
            ->all();

        if ($reinforcePartIds === []) {
            return;
        }

        DB::transaction(function () use ($reinforcePartIds): void {
            $legacyWoIds = DB::table('work_orders as wo')
                ->whereIn('wo.part_id', $reinforcePartIds)
                ->whereNull('wo.parent_work_order_id')
                ->whereNull('wo.deleted_at')
                ->whereIn('wo.status', ['planned', 'cancelled'])
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('production_results as pr')->whereColumn('pr.work_order_id', 'wo.id')->whereNull('pr.deleted_at'))
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('material_issues as mi')->whereColumn('mi.work_order_id', 'wo.id'))
                ->pluck('wo.id')
                ->all();

            if ($legacyWoIds === []) {
                return;
            }

            DB::table('production_plan_items')
                ->whereIn('work_order_id', $legacyWoIds)
                ->delete();

            DB::table('work_order_material_bookings')
                ->whereIn('work_order_id', $legacyWoIds)
                ->where('status', 'booked')
                ->update([
                    'status' => 'released',
                    'updated_at' => now(),
                ]);

            DB::table('work_orders')
                ->whereIn('id', $legacyWoIds)
                ->update([
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table): void {
            $table->dropIndex('wo_parent_work_order_idx');
            $table->dropConstrainedForeignId('parent_work_order_id');
        });
    }
};
