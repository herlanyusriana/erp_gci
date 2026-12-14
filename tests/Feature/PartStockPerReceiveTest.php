<?php

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Services\ReceiveMaterialService;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

function createReceiveForInvoice(
    Part $part,
    Supplier $supplier,
    string $invoiceNo,
    string $tag,
    float $qty,
    ?string $ataDate = null,
): IncomingReceive {
    $arrival = IncomingArrival::create([
        'arrival_no' => 'ARV-TEST-'.uniqid(),
        'transaction_no' => 'TRX-TEST-'.uniqid(),
        'po_no' => 'PO-TEST-'.uniqid(),
        'invoice_no' => $invoiceNo,
        'supplier_id' => $supplier->id,
        'is_local' => true,
        'status' => 'received',
    ]);

    $item = IncomingArrivalItem::create([
        'arrival_id' => $arrival->id,
        'part_id' => $part->id,
        'qty_goods' => $qty,
        'unit_goods' => 'PCS',
    ]);

    return IncomingReceive::create([
        'arrival_item_id' => $item->id,
        'part_id' => $part->id,
        'tag' => $tag,
        'invoice_no' => $invoiceNo,
        'qty' => $qty,
        'qty_unit' => 'PCS',
        'qc_status' => 'pass',
        'ata_date' => $ataDate ?? now(),
    ]);
}

it('keeps separate part_stocks rows per receive when multiple invoices share the same tag', function (): void {
    $pcs = Uom::query()->where('code', 'PCS')->firstOrFail();
    $supplier = Supplier::query()->firstOrFail();
    $part = Part::create([
        'part_number' => 'SH48S-TEST-'.uniqid(),
        'part_name' => 'FOAM PU GREY',
        'part_type' => 'MATERIAL',
        'uom_id' => $pcs->id,
        'status' => 'active',
    ]);

    $service = app(ReceiveMaterialService::class);
    $rec1 = createReceiveForInvoice($part, $supplier, '2411/INV/XII/SWH/26', '1', 12000, '2026-12-01 03:43:14');
    $rec2 = createReceiveForInvoice($part, $supplier, '2454/INV/XII/SWH/26', '1', 40000, '2026-12-14 03:46:24');

    $service->postStock($rec1);
    $service->postStock($rec2);

    $stocks = PartStock::query()
        ->where('part_id', $part->id)
        ->orderBy('receive_id')
        ->get();

    expect($stocks)->toHaveCount(2);
    expect((float) $stocks[0]->qty)->toBe(12000.0);
    expect((int) $stocks[0]->receive_id)->toBe($rec1->id);
    expect((float) $stocks[1]->qty)->toBe(40000.0);
    expect((int) $stocks[1]->receive_id)->toBe($rec2->id);

    $admin = User::query()->where('email', 'admin@geumcheon.local')->firstOrFail();
    Sanctum::actingAs($admin);

    // Without receive_id, tag "1" on this part is ambiguous across invoices and returns 409 with invoice info.
    $this->postJson('/api/stock-tags/resolve', [
        'tag' => '1',
        'part_id' => $part->id,
    ])
        ->assertStatus(409)
        ->assertJsonCount(2, 'candidates')
        ->assertJsonPath('candidates.0.invoice', '2411/INV/XII/SWH/26')
        ->assertJsonPath('candidates.1.invoice', '2454/INV/XII/SWH/26');

    // With receive_id from QR payload, it resolves directly to the matching invoice stock.
    $this->postJson('/api/stock-tags/resolve', [
        'tag' => '1',
        'part_id' => $part->id,
        'receive_id' => $rec2->id,
    ])
        ->assertOk()
        ->assertJsonPath('data.receive_id', $rec2->id)
        ->assertJsonPath('data.invoice', '2454/INV/XII/SWH/26')
        ->assertJsonPath('data.qty', 40000);
});

it('splits legacy merged part_stocks rows back into per-invoice rows via erp:split-merged-stocks', function (): void {
    $pcs = Uom::query()->where('code', 'PCS')->firstOrFail();
    $supplier = Supplier::query()->firstOrFail();
    $part = Part::create([
        'part_number' => 'SH48S-SPLIT-'.uniqid(),
        'part_name' => 'FOAM PU GREY',
        'part_type' => 'MATERIAL',
        'uom_id' => $pcs->id,
        'status' => 'active',
    ]);

    $rec1 = createReceiveForInvoice($part, $supplier, '2411/INV/XII/SWH/26', '1', 12000, '2026-12-01 03:43:14');
    $rec2 = createReceiveForInvoice($part, $supplier, '2454/INV/XII/SWH/26', '1', 40000, '2026-12-14 03:46:24');
    $rec3 = createReceiveForInvoice($part, $supplier, '2481/INV/XII/SWH/26', '1', 32000, '2026-12-08 04:13:29');

    // Simulate legacy merged row (84,000 PCS on receive #1).
    PartStock::create([
        'part_id' => $part->id,
        'tag' => '1',
        'qty' => 84000,
        'qty_unit' => 'PCS',
        'received_at' => $rec1->ata_date,
        'receive_id' => $rec1->id,
    ]);

    $exitCode = Artisan::call('erp:split-merged-stocks', ['--force' => true]);
    expect($exitCode)->toBe(0);

    $stocks = PartStock::query()
        ->where('part_id', $part->id)
        ->orderBy('receive_id')
        ->get()
        ->keyBy('receive_id');

    expect($stocks)->toHaveCount(3);
    expect((float) $stocks[$rec1->id]->qty)->toBe(12000.0);
    expect((float) $stocks[$rec2->id]->qty)->toBe(40000.0);
    expect((float) $stocks[$rec3->id]->qty)->toBe(32000.0);
});
