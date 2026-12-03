<?php

namespace Tests\Feature;

use App\Exports\LocalPoDetailExport;
use App\Exports\LocalPoExport;
use App\Models\IncomingArrival;
use App\Models\IncomingReceive;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartSubstitute;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LocalPoTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());

        PartSubstitute::firstOrCreate([
            'part_id' => Part::where('part_number', '4000W4A003A')->value('id'),
            'substitute_part_id' => Part::where('part_number', 'CBKG07256C')->value('id'),
            'supplier_id' => $this->localSupplier()->id,
        ], ['is_active' => true]);
    }

    /** Local PO hanya menerima supplier berkategori local. */
    private function localSupplier(): Supplier
    {
        return Supplier::where('source', Supplier::SOURCE_LOCAL)->orderBy('id')->firstOrFail();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'po_no' => 'LPO-TEST-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => Part::where('part_number', 'CBKG07256C')->value('id'),
                'size' => 'L',
                'qty_goods' => 100,
                'unit_goods' => 'BAG',
                'price' => 1000,
            ]],
        ], $overrides);
    }

    public function test_local_po_stores_as_confirmed_purchase_order_and_appears_in_arrival_form(): void
    {
        $this->post(route('local-pos.store'), $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('purchase_orders', [
            'po_no' => 'LPO-TEST-001',
            'supplier_id' => $this->localSupplier()->id,
            'status' => 'confirmed',
            'currency' => 'IDR',
        ]);

        $this->assertDatabaseMissing('incoming_arrivals', [
            'po_no' => 'LPO-TEST-001',
        ]);

        $po = PurchaseOrder::where('po_no', 'LPO-TEST-001')->firstOrFail();

        $this->assertDatabaseHas('purchase_order_items', [
            'purchase_order_id' => $po->id,
            'qty' => 100,
            'unit' => 'BAG',
        ]);

        $this->get(route('incoming-arrivals.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incoming/Arrival/Form')
                ->where('purchaseOrders', fn ($pos) => collect($pos)->pluck('po_no')->contains('LPO-TEST-001')));
    }

    public function test_local_po_index_excludes_local_arrivals_without_po_and_shows_only_local_pos(): void
    {
        $supplier = $this->localSupplier();
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');

        $standaloneArrival = IncomingArrival::create([
            'arrival_no' => 'ARV-LOCAL-ONLY-01',
            'invoice_no' => 'INV-STANDALONE-01',
            'invoice_date' => '2026-11-17',
            'supplier_id' => $supplier->id,
            'is_local' => true,
            'arrival_type' => IncomingArrival::TYPE_LOCAL,
            'status' => 'pending',
        ]);

        $this->post(route('local-pos.store'), $this->payload([
            'po_no' => 'PO/1126/00340',
            'po_date' => '2026-11-01',
            'items' => [[
                'uid' => 1,
                'part_id' => $partId,
                'qty_goods' => 180000,
                'unit_goods' => 'PCS',
                'price' => 250,
            ]],
        ]))->assertRedirect();

        $this->get(route('local-pos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incoming/LocalPo/Index')
                ->where('localPos.data', function ($rows) use ($standaloneArrival) {
                    $collection = collect($rows);

                    return $collection->pluck('po_no')->contains('PO/1126/00340')
                        && ! $collection->pluck('arrival_no')->contains($standaloneArrival->arrival_no);
                }));
    }

    public function test_local_po_rejects_duplicate_po_no(): void
    {
        $this->post(route('local-pos.store'), $this->payload())->assertRedirect();

        $this->post(route('local-pos.store'), $this->payload())
            ->assertSessionHasErrors('po_no');
    }

    public function test_local_po_rejects_part_not_mapped_to_supplier(): void
    {
        $supplier = Supplier::create([
            'supplier_code' => 'SUP-LPO-GUARD',
            'supplier_name' => 'Local PO Guard Supplier',
            'source' => Supplier::SOURCE_LOCAL,
            'is_active' => true,
        ]);
        $payload = $this->payload([
            'po_no' => 'LPO-GUARD-001',
            'supplier_id' => $supplier->id,
        ]);

        $this->post(route('local-pos.store'), $payload)
            ->assertSessionHasErrors('items.1.part_id');

        $this->assertDatabaseMissing('purchase_orders', ['po_no' => 'LPO-GUARD-001']);
    }

    public function test_local_po_flows_through_local_arrival_iqc_and_receive_for_bag_and_coil(): void
    {
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');
        $supplier = $this->localSupplier();

        $this->post(route('local-pos.store'), [
            'po_no' => 'PO/LOCAL/FLOW-01',
            'po_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => $partId,
                'size' => 'STD',
                'qty_goods' => 100,
                'unit_goods' => 'BAG',
                'price' => 1000,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $bagPo = PurchaseOrder::where('po_no', 'PO/LOCAL/FLOW-01')->firstOrFail();

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => true,
            'purchase_order_id' => $bagPo->id,
            'supplier_id' => $supplier->id,
            'invoice_date' => now()->toDateString(),
            'invoice_no' => 'INV-BAG-01',
            'delivery_note_no' => 'SJ-BAG-01',
            'items' => [[
                'part_id' => $partId,
                'qty_goods' => 100,
                'unit_goods' => 'BAG',
                'weight_nett' => 0,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $bagArrival = IncomingArrival::where('purchase_order_id', $bagPo->id)->firstOrFail();
        $this->post(route('incoming-quality.pass-all', $bagArrival))->assertRedirect();
        $bagItem = $bagArrival->items()->firstOrFail();

        $this->post(route('receive.store', $bagItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'tags' => [['tag' => 'T-LOCAL-BAG', 'qty' => 100, 'qty_unit' => 'BAG']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $bagStock = PartStock::where('tag', 'T-LOCAL-BAG')->firstOrFail();
        $this->assertSame('BAG', $bagStock->qty_unit);
        $this->assertEqualsWithDelta(100.0, (float) $bagStock->qty, 0.001);

        // COIL via Local PO -> Local Arrival -> Receive (wajib net_weight -> KGM stock)
        $this->post(route('local-pos.store'), [
            'po_no' => 'PO/LOCAL/COIL-01',
            'po_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => $partId,
                'size' => 'STD',
                'qty_goods' => 2,
                'unit_goods' => 'COIL',
                'price' => 15000,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $coilPo = PurchaseOrder::where('po_no', 'PO/LOCAL/COIL-01')->firstOrFail();

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => true,
            'purchase_order_id' => $coilPo->id,
            'supplier_id' => $supplier->id,
            'invoice_date' => now()->toDateString(),
            'delivery_note_no' => 'SJ-COIL-01',
            'items' => [[
                'part_id' => $partId,
                'qty_goods' => 2,
                'unit_goods' => 'COIL',
                'weight_nett' => 2500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $coilArrival = IncomingArrival::where('purchase_order_id', $coilPo->id)->firstOrFail();
        $this->post(route('incoming-quality.pass-all', $coilArrival))->assertRedirect();
        $coilItem = $coilArrival->items()->firstOrFail();

        $this->post(route('receive.store', $coilItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'tags' => [['tag' => 'T-LPO-COIL-MIN', 'qty' => 2, 'qty_unit' => 'COIL']],
        ])->assertSessionHasErrors('tags.0.net_weight');

        $this->post(route('receive.store', $coilItem), [
            'receive_date' => now()->toDateString(),
            'invoice_no' => 'sj-local-coil-01',
            'truck_no' => 'B 9001 GCI',
            'tags' => [[
                'tag' => 'T-LPO-COIL-MIN',
                'qty' => 2,
                'qty_unit' => 'COIL',
                'net_weight' => 2500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $receive = IncomingReceive::where('tag', 'T-LPO-COIL-MIN')->firstOrFail();
        $this->assertSame('SJ-LOCAL-COIL-01', $receive->invoice_no);

        $stock = PartStock::where('tag', 'T-LPO-COIL-MIN')->firstOrFail();
        $this->assertSame('KGM', $stock->qty_unit);
        $this->assertEqualsWithDelta(2500.0, (float) $stock->qty, 0.001);

        $this->get(route('local-pos.show', $bagPo))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Incoming/LocalPo/Show')
                ->where('purchaseOrder.remaining_qty', 0));
    }

    public function test_local_po_keys_row_errors_by_uid_not_payload_index(): void
    {
        $mapped = Part::where('part_number', 'CBKG07256C')->value('id');
        $payload = $this->payload([
            'po_no' => 'LPO-UID-001',
            'items' => [
                ['uid' => 4, 'part_id' => $mapped, 'size' => 'L', 'qty_goods' => 10, 'unit_goods' => 'BAG'],
                ['uid' => 21, 'part_id' => $mapped, 'size' => 'L', 'unit_goods' => 'BAG'],
            ],
        ]);

        // Baris uid 21 tanpa qty → error ber-key uid (21), bukan index 1.
        $this->post(route('local-pos.store'), $payload)
            ->assertSessionHasErrors('items.21.qty_goods')
            ->assertSessionDoesntHaveErrors('items.1.qty_goods')
            ->assertSessionDoesntHaveErrors('items.4.qty_goods');

        $this->assertDatabaseMissing('purchase_orders', ['po_no' => 'LPO-UID-001']);
    }

    public function test_local_po_exports_exclude_invoice_packing_and_net_weight_columns_and_include_model(): void
    {
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');
        $this->post(route('local-pos.store'), [
            'po_no' => 'LPO-EXP-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => $partId,
                'size' => 'STD',
                'qty_goods' => 20,
                'unit_goods' => 'BAG',
                'price' => 500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $po = PurchaseOrder::where('po_no', 'LPO-EXP-001')->firstOrFail();

        $summaryHeadings = (new LocalPoExport)->headings();
        $detailHeadings = (new LocalPoDetailExport($po))->headings();

        $this->assertContains('Model', $summaryHeadings);
        $this->assertContains('Model', $detailHeadings);
        $this->assertNotContains('Invoice No', $summaryHeadings);
        foreach (['Invoice No', 'Qty Bundle', 'Unit Bundle', 'Packing Qty', 'Packing Type', 'Weight Nett (KG)', 'Weight Gross (KG)'] as $removed) {
            $this->assertNotContains($removed, $detailHeadings);
        }

        $this->get(route('local-pos.export'))->assertOk();
        $this->get(route('local-pos.export-detail', $po))->assertOk();
    }

    public function test_local_po_update_rejects_removing_part_with_active_arrival_and_supplier_change(): void
    {
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');
        $secondPartId = Part::where('part_number', 'PINCB01')->value('id')
            ?? Part::where('part_number', '4000W4A003A')->value('id');
        $supplier = $this->localSupplier();
        $otherSupplier = Supplier::create([
            'supplier_code' => 'SUP-LPO-ALT',
            'supplier_name' => 'Alt Local Supplier',
            'source' => Supplier::SOURCE_LOCAL,
            'is_active' => true,
        ]);

        PartSubstitute::firstOrCreate([
            'part_id' => Part::where('part_number', '4000W4A003A')->value('id'),
            'substitute_part_id' => $partId,
            'supplier_id' => $otherSupplier->id,
        ], ['is_active' => true]);

        PartSubstitute::firstOrCreate([
            'part_id' => Part::where('part_number', '4000W4A003A')->value('id'),
            'substitute_part_id' => $secondPartId,
            'supplier_id' => $supplier->id,
        ], ['is_active' => true]);

        $this->post(route('local-pos.store'), [
            'po_no' => 'PO/LOCAL/UPD-01',
            'po_date' => '2026-11-01',
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => $partId,
                'qty_goods' => 100,
                'unit_goods' => 'PCS',
                'price' => 500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $po = PurchaseOrder::where('po_no', 'PO/LOCAL/UPD-01')->firstOrFail();

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => true,
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'invoice_date' => '2026-11-02',
            'delivery_note_no' => 'SJ-UPD-01',
            'items' => [[
                'part_id' => $partId,
                'qty_goods' => 40,
                'unit_goods' => 'PCS',
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        // Tidak boleh ganti supplier
        $this->put(route('local-pos.update', $po), [
            'po_no' => 'PO/LOCAL/UPD-01',
            'po_date' => '2026-11-01',
            'supplier_id' => $otherSupplier->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => $partId,
                'qty_goods' => 100,
                'unit_goods' => 'PCS',
            ]],
        ])->assertSessionHasErrors('supplier_id');

        // Tidak boleh hapus part yang sudah ada Arrival
        $this->put(route('local-pos.update', $po), [
            'po_no' => 'PO/LOCAL/UPD-01',
            'po_date' => '2026-11-01',
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'items' => [[
                'uid' => 1,
                'part_id' => $secondPartId,
                'qty_goods' => 50,
                'unit_goods' => 'PCS',
            ]],
        ])->assertSessionHasErrors('items');
    }

    public function test_migration_converts_unreceived_lpo_arrivals_to_purchase_orders_and_keeps_received_lpos(): void
    {
        $supplier = $this->localSupplier();
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');

        $unreceivedLpo = IncomingArrival::create([
            'arrival_no' => 'LPO-MIGRATE-001',
            'po_no' => 'PO/MIG/00340',
            'invoice_date' => '2026-11-01',
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'is_local' => true,
            'arrival_type' => IncomingArrival::TYPE_LOCAL,
            'status' => 'pending',
        ]);
        $unreceivedLpo->items()->create([
            'part_id' => $partId,
            'qty_goods' => 180000,
            'unit_goods' => 'PCS',
            'price' => 120,
        ]);

        $receivedLpo = IncomingArrival::create([
            'arrival_no' => 'LPO-MIGRATE-002',
            'po_no' => 'PO/MIG/RECEIVED',
            'invoice_date' => '2026-10-15',
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'is_local' => true,
            'arrival_type' => IncomingArrival::TYPE_LOCAL,
            'status' => 'completed',
        ]);
        $receivedItem = $receivedLpo->items()->create([
            'part_id' => $partId,
            'qty_goods' => 50,
            'unit_goods' => 'PCS',
            'price' => 120,
        ]);
        IncomingReceive::create([
            'arrival_item_id' => $receivedItem->id,
            'part_id' => $partId,
            'tag' => 'TAG-MIG-OLD-01',
            'qty' => 50,
            'qty_unit' => 'PCS',
        ]);

        $migration = require database_path('migrations/2026_12_01_000001_migrate_unreceived_local_pos_to_purchase_orders.php');
        $migration->up();

        $this->assertDatabaseHas('purchase_orders', [
            'po_no' => 'PO/MIG/00340',
            'supplier_id' => $supplier->id,
            'status' => 'confirmed',
        ]);

        $migratedPo = PurchaseOrder::where('po_no', 'PO/MIG/00340')->firstOrFail();
        $this->assertSame('2026-11-01', $migratedPo->po_date?->toDateString());
        $this->assertEqualsWithDelta(180000, (float) $migratedPo->items()->firstOrFail()->qty, 0.01);

        $this->assertSoftDeleted('incoming_arrivals', ['id' => $unreceivedLpo->id]);
        $this->assertNotSoftDeleted('incoming_arrivals', ['id' => $receivedLpo->id]);
        $this->assertFalse(DB::table('purchase_orders')->where('po_no', 'PO/MIG/RECEIVED')->exists());
    }

    public function test_soft_deleted_local_po_number_can_be_reused(): void
    {
        $this->post(route('local-pos.store'), $this->payload(['po_no' => 'PO/0926/00310']))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $po = PurchaseOrder::where('po_no', 'PO/0926/00310')->firstOrFail();

        $this->delete(route('local-pos.destroy', $po))
            ->assertRedirect(route('local-pos.index'));

        $this->assertSoftDeleted('purchase_orders', ['id' => $po->id]);

        $this->post(route('local-pos.store'), $this->payload(['po_no' => 'PO/0926/00310']))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(1, PurchaseOrder::where('po_no', 'PO/0926/00310')->count());
        $this->assertSame(2, PurchaseOrder::withTrashed()->where('po_no', 'PO/0926/00310')->count());
    }
}
