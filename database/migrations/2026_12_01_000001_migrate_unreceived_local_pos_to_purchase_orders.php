<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $now = now();

            $unreceivedLocalPos = DB::table('incoming_arrivals as ia')
                ->whereNull('ia.deleted_at')
                ->where('ia.is_local', true)
                ->where('ia.arrival_no', 'like', 'LPO-%')
                ->whereNotExists(function ($q): void {
                    $q->select(DB::raw(1))
                        ->from('incoming_arrival_items as iai')
                        ->join('incoming_receives as ir', 'ir.arrival_item_id', '=', 'iai.id')
                        ->whereColumn('iai.arrival_id', 'ia.id')
                        ->whereNull('iai.deleted_at')
                        ->whereNull('ir.deleted_at');
                })
                ->orderBy('ia.id')
                ->get();

            foreach ($unreceivedLocalPos as $lpo) {
                $poNo = strtoupper(trim((string) ($lpo->po_no ?: $lpo->arrival_no)));
                $existingPo = DB::table('purchase_orders')->where('po_no', $poNo)->first();

                if ($existingPo === null) {
                    $poId = DB::table('purchase_orders')->insertGetId([
                        'po_no' => $poNo,
                        'supplier_id' => $lpo->supplier_id,
                        'status' => 'confirmed',
                        'currency' => strtoupper(trim((string) ($lpo->currency ?: 'IDR'))) ?: 'IDR',
                        'po_date' => $lpo->invoice_date,
                        'expected_date' => null,
                        'notes' => $lpo->notes,
                        'created_by' => $lpo->created_by,
                        'updated_by' => $lpo->updated_by,
                        'created_at' => $lpo->created_at ?? $now,
                        'updated_at' => $now,
                    ]);

                    $items = DB::table('incoming_arrival_items')
                        ->where('arrival_id', $lpo->id)
                        ->whereNull('deleted_at')
                        ->orderBy('id')
                        ->get();

                    foreach ($items as $item) {
                        DB::table('purchase_order_items')->insert([
                            'purchase_order_id' => $poId,
                            'part_id' => $item->part_id,
                            'size' => $item->size,
                            'qty' => $item->qty_goods,
                            'unit' => $item->unit_goods,
                            'price' => $item->price,
                            'notes' => $item->notes,
                            'created_at' => $item->created_at ?? $now,
                            'updated_at' => $now,
                        ]);
                    }
                } elseif ($existingPo->deleted_at !== null) {
                    continue;
                }

                DB::table('incoming_arrival_items')
                    ->where('arrival_id', $lpo->id)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => $now, 'updated_at' => $now]);

                DB::table('incoming_arrivals')
                    ->where('id', $lpo->id)
                    ->update(['deleted_at' => $now, 'updated_at' => $now]);
            }
        });
    }

    public function down(): void {}
};
