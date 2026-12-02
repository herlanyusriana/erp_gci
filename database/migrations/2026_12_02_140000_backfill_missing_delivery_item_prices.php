<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $missingItems = DB::table('delivery_items as di')
                ->join('deliveries as d', 'd.id', '=', 'di.delivery_id')
                ->join('customer_prices as cp', function ($join): void {
                    $join->on('cp.customer_id', '=', 'd.customer_id')
                        ->on('cp.part_id', '=', 'di.part_id');
                })
                ->where('d.status', '!=', 'released')
                ->whereNull('d.deleted_at')
                ->whereNull('di.price')
                ->where('cp.is_active', true)
                ->get(['di.id', 'di.qty', 'cp.price']);

            foreach ($missingItems as $row) {
                $unitPrice = (float) $row->price;
                $totalPrice = round((float) $row->qty * $unitPrice, 4);

                DB::table('delivery_items')
                    ->where('id', $row->id)
                    ->update([
                        'price' => $unitPrice,
                        'total_price' => $totalPrice,
                        'updated_at' => now(),
                    ]);
            }
        });
    }

    public function down(): void {}
};
