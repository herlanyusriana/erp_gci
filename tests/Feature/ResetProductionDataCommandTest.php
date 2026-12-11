<?php

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartType;
use App\Models\ProductionPlan;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WorkOrder;

test('erp:reset-production dry run leaves all data untouched', function () {
    $user = User::where('email', 'admin@geumcheon.local')->firstOrFail();
    $fgType = PartType::firstOrCreate(['code' => 'FG'], ['name' => 'Finished Good']);
    $fg = Part::create([
        'part_number' => 'FG-RST-'.uniqid(),
        'part_name' => 'FG RESET TEST',
        'part_type_id' => $fgType->id,
        'is_active' => true,
    ]);

    $wo = WorkOrder::create([
        'wo_no' => 'WO-RST-'.uniqid(),
        'part_id' => $fg->id,
        'qty' => 100,
        'status' => 'planned',
        'wo_date' => now()->toDateString(),
        'created_by' => $user->id,
        'updated_by' => $user->id,
    ]);

    $this->artisan('erp:reset-production')
        ->expectsOutputToContain('Dry run. Tidak ada data yang diubah.')
        ->assertSuccessful();

    expect(WorkOrder::find($wo->id))->not->toBeNull();
});

test('erp:reset-production --force clears production and rebuilds incoming stock to full available qty', function () {
    $user = User::where('email', 'admin@geumcheon.local')->firstOrFail();
    $rmType = PartType::firstOrCreate(['code' => 'MATERIAL'], ['name' => 'Raw Material']);
    $fgType = PartType::firstOrCreate(['code' => 'FG'], ['name' => 'Finished Good']);

    $rm = Part::create([
        'part_number' => 'RM-RST-'.uniqid(),
        'part_name' => 'RM RESET TEST',
        'part_type_id' => $rmType->id,
        'is_active' => true,
    ]);
    $fg = Part::create([
        'part_number' => 'FG-RST-'.uniqid(),
        'part_name' => 'FG RESET TEST',
        'part_type_id' => $fgType->id,
        'is_active' => true,
    ]);

    $supplier = Supplier::firstOrFail();
    $arrival = IncomingArrival::create([
        'arrival_no' => 'ARV-RST-'.uniqid(),
        'supplier_id' => $supplier->id,
        'arrival_type' => IncomingArrival::TYPE_LOCAL,
        'is_local' => true,
        'status' => 'received',
        'iqc_status' => 'passed',
        'created_by' => $user->id,
        'updated_by' => $user->id,
    ]);

    $arrivalItem = IncomingArrivalItem::create([
        'arrival_id' => $arrival->id,
        'part_id' => $rm->id,
        'qty_goods' => 500,
        'unit_goods' => 'PCS',
        'iqc_status' => 'passed',
    ]);

    $tag = 'TAG-RST-'.uniqid();
    $receive = IncomingReceive::create([
        'arrival_item_id' => $arrivalItem->id,
        'part_id' => $rm->id,
        'tag' => $tag,
        'qty' => 500,
        'qty_unit' => 'PCS',
        'location_code' => 'RACK-A1',
        'qc_status' => 'pass',
        'ata_date' => now()->subDay(),
    ]);

    // Simulasikan stok sudah terpotong sebagian (tinggal 120) + ada stok WIP hasil produksi
    PartStock::create([
        'part_id' => $rm->id,
        'tag' => $tag,
        'qty' => 120,
        'qty_unit' => 'PCS',
        'location_code' => 'RACK-A1',
        'received_at' => now()->subDay(),
        'receive_id' => $receive->id,
    ]);
    PartStock::create([
        'part_id' => $fg->id,
        'tag' => 'WO-RST#FG#R1',
        'qty' => 50,
        'qty_unit' => 'PCS',
        'received_at' => now(),
    ]);

    WorkOrder::create([
        'wo_no' => 'WO-RST-'.uniqid(),
        'part_id' => $fg->id,
        'qty' => 100,
        'status' => 'in_progress',
        'wo_date' => now()->toDateString(),
        'created_by' => $user->id,
        'updated_by' => $user->id,
    ]);
    ProductionPlan::create([
        'plan_date' => now()->toDateString(),
        'created_by' => $user->id,
    ]);

    $this->artisan('erp:reset-production', ['--force' => true])
        ->expectsOutputToContain('Selesai.')
        ->assertSuccessful();

    // Produksi & Plan bersih
    expect(WorkOrder::count())->toBe(0);
    expect(ProductionPlan::count())->toBe(0);

    // Incoming tetap utuh
    expect(IncomingReceive::find($receive->id))->not->toBeNull();

    // Stok material kembali 500 PCS utuh dengan lokasi asli; stok FG produksi hilang
    $restored = PartStock::where('part_id', $rm->id)->where('tag', $tag)->first();
    expect($restored)->not->toBeNull();
    expect((float) $restored->qty)->toBe(500.0);
    expect($restored->location_code)->toBe('RACK-A1');
    expect(PartStock::where('part_id', $fg->id)->count())->toBe(0);
});
