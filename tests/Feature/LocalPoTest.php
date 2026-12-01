<?php

namespace Tests\Feature;

use App\Exports\LocalPoDetailExport;
use App\Exports\LocalPoExport;
use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartSubstitute;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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
            'invoice_no' => 'INV-LOCAL-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'part_id' => Part::where('part_number', 'CBKG07256C')->value('id'),
                'size' => 'L',
                'qty_goods' => 100,
                'unit_goods' => 'BAG',
                'qty_bundle' => 100,
                'unit_bundle' => 'BAG',
                'weight_nett' => 2500,
                'weight_gross' => 2600,
                'price' => 1000,
            ]],
        ], $overrides);
    }

    public function test_local_po_stores_po_no_and_invoice_no_separately(): void
    {
        $this->post(route('local-pos.store'), $this->payload())->assertRedirect();

        $this->assertDatabaseHas('incoming_arrivals', [
            'po_no' => 'LPO-TEST-001',
            'invoice_no' => 'INV-LOCAL-001',
            'is_local' => true,
        ]);

        $this->assertDatabaseHas('incoming_arrival_items', [
            'qty_goods' => 100,
            'unit_goods' => 'BAG',
            'qty_bundle' => 100,
            'unit_bundle' => 'BAG',
            'weight_nett' => 2500,
        ]);
    }

    public function test_local_po_rejects_duplicate_po_no(): void
    {
        $this->post(route('local-pos.store'), $this->payload())->assertRedirect();

        $this->post(route('local-pos.store'), $this->payload(['invoice_no' => 'INV-LOCAL-002']))
            ->assertSessionHasErrors('po_no');
    }

    public function test_local_po_stores_without_invoice_packing_or_net_weight(): void
    {
        $payload = [
            'po_no' => 'LPO-MINIMAL-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'part_id' => Part::where('part_number', 'CBKG07256C')->value('id'),
                'size' => 'L',
                'qty_goods' => 100,
                'unit_goods' => 'BAG',
                'price' => 1000,
            ]],
        ];

        $this->post(route('local-pos.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $arrival = IncomingArrival::where('po_no', 'LPO-MINIMAL-001')->firstOrFail();
        $this->assertNull($arrival->invoice_no);

        $item = $arrival->items()->firstOrFail();
        $this->assertEqualsWithDelta(100, (float) $item->qty_goods, 0.01);
        $this->assertEqualsWithDelta(0, (float) $item->qty_bundle, 0.01);
        $this->assertNull($item->unit_bundle);
        $this->assertEqualsWithDelta(0, (float) $item->weight_nett, 0.01);
    }

    public function test_local_po_kgm_defaults_weight_nett_from_qty_and_can_be_received(): void
    {
        $payload = [
            'po_no' => 'LPO-KGM-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'part_id' => Part::where('part_number', 'CBKG07256C')->value('id'),
                'size' => 'L',
                'qty_goods' => 500,
                'unit_goods' => 'KGM',
                'price' => 2000,
            ]],
        ];

        $this->post(route('local-pos.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $item = IncomingArrival::where('po_no', 'LPO-KGM-001')->firstOrFail()->items()->firstOrFail();
        $this->assertEqualsWithDelta(500, (float) $item->weight_nett, 0.01);

        $this->post(route('receive.store', $item), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'tags' => [[
                'tag' => 'T-LOCAL-KGM-001',
                'qty' => 500,
                'qty_unit' => 'KGM',
                'net_weight' => 500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $stock = PartStock::where('tag', 'T-LOCAL-KGM-001')->firstOrFail();
        $this->assertSame('KGM', $stock->qty_unit);
        $this->assertEqualsWithDelta(500.0, (float) $stock->qty, 0.001);
    }

    public function test_local_po_stores_without_gross_weight(): void
    {
        // Bentuk payload yang benar-benar dikirim form sekarang: gross weight
        // tidak ada sama sekali, bukan dikirim sebagai 0.
        $payload = $this->payload(['po_no' => 'LPO-NO-GROSS']);
        unset($payload['items'][0]['weight_gross']);

        $this->post(route('local-pos.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $item = IncomingArrival::where('po_no', 'LPO-NO-GROSS')->firstOrFail()->items()->firstOrFail();
        $this->assertEqualsWithDelta(0, (float) $item->weight_gross, 0.01);
        $this->assertEqualsWithDelta(2500, (float) $item->weight_nett, 0.01);
    }

    public function test_local_po_edit_keeps_stored_invoice_packing_and_weights(): void
    {
        $this->post(route('local-pos.store'), $this->payload())->assertRedirect();

        $arrival = IncomingArrival::where('po_no', 'LPO-TEST-001')->firstOrFail();
        $item = $arrival->items()->firstOrFail();
        $this->assertSame('INV-LOCAL-001', $arrival->invoice_no);
        $this->assertEqualsWithDelta(2600, (float) $item->weight_gross, 0.01);

        // Form sudah tidak mengirim invoice_no, packing qty/type, net/gross weight;
        // edit tidak boleh menghapus nilai historis yang sudah tersimpan.
        $payload = $this->payload();
        unset(
            $payload['invoice_no'],
            $payload['items'][0]['qty_bundle'],
            $payload['items'][0]['unit_bundle'],
            $payload['items'][0]['weight_nett'],
            $payload['items'][0]['weight_gross'],
        );
        $payload['items'][0]['id'] = $item->id;

        $this->put(route('local-pos.update', $arrival), $payload)->assertRedirect();

        $arrival->refresh();
        $item->refresh();
        $this->assertSame('INV-LOCAL-001', $arrival->invoice_no);
        $this->assertEqualsWithDelta(100, (float) $item->qty_bundle, 0.01);
        $this->assertSame('BAG', $item->unit_bundle);
        $this->assertEqualsWithDelta(2500, (float) $item->weight_nett, 0.01);
        $this->assertEqualsWithDelta(2600, (float) $item->weight_gross, 0.01);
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
            ->assertSessionHasErrors('items.0.part_id');

        $this->assertDatabaseMissing('incoming_arrivals', ['po_no' => 'LPO-GUARD-001']);
    }

    public function test_local_receive_uses_original_uom_for_non_coil_and_weight_basis_for_coil(): void
    {
        $this->post(route('local-pos.store'), $this->payload())->assertRedirect();

        $bagItem = IncomingArrivalItem::query()
            ->whereHas('arrival', fn ($q) => $q->where('po_no', 'LPO-TEST-001'))
            ->firstOrFail();

        // Non-coil (BAG): receive mengikuti UOM asli (100 BAG), tidak memaksa input net_weight manual.
        $this->post(route('receive.store', $bagItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'tags' => [['tag' => 'T-LOCAL-BAG', 'qty' => 100, 'qty_unit' => 'BAG']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $bagStock = PartStock::where('tag', 'T-LOCAL-BAG')->firstOrFail();
        $this->assertSame('BAG', $bagStock->qty_unit);
        $this->assertEqualsWithDelta(100.0, (float) $bagStock->qty, 0.001);

        // COIL / berat: tetap memakai basis berat dan wajib net_weight.
        $coilPayload = $this->payload([
            'po_no' => 'LPO-COIL-001',
            'invoice_no' => 'INV-LOCAL-COIL',
            'items' => [[
                'part_id' => Part::where('part_number', 'CBKG07256C')->value('id'),
                'size' => 'L',
                'qty_goods' => 2,
                'unit_goods' => 'COIL',
                'qty_bundle' => 2,
                'unit_bundle' => 'COIL',
                'weight_nett' => 2500,
                'weight_gross' => 2600,
                'price' => 1000,
            ]],
        ]);
        $this->post(route('local-pos.store'), $coilPayload)->assertRedirect();

        $coilItem = IncomingArrivalItem::query()
            ->whereHas('arrival', fn ($q) => $q->where('po_no', 'LPO-COIL-001'))
            ->firstOrFail();

        $this->post(route('receive.store', $coilItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'tags' => [['tag' => 'T-LOCAL-COIL', 'qty' => 2, 'qty_unit' => 'COIL']],
        ])->assertSessionHasErrors('tags.0.net_weight');

        $this->post(route('receive.store', $coilItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'tags' => [[
                'tag' => 'T-LOCAL-COIL',
                'qty' => 2,
                'qty_unit' => 'COIL',
                'net_weight' => 2500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $arrival = IncomingArrival::where('po_no', 'LPO-TEST-001')->firstOrFail();
        $this->assertNotNull($arrival->arrival_no);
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

        $this->assertDatabaseMissing('incoming_arrivals', ['po_no' => 'LPO-UID-001']);
    }

    public function test_local_po_coil_without_net_weight_requires_net_weight_on_receive_posts_kgm_stock_and_saves_receive_invoice(): void
    {
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');
        $this->post(route('local-pos.store'), [
            'po_no' => 'LPO-COIL-MIN-1',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'part_id' => $partId,
                'size' => 'STD',
                'qty_goods' => 2,
                'unit_goods' => 'COIL',
                'price' => 15000,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $coilItem = IncomingArrivalItem::query()
            ->whereHas('arrival', fn ($q) => $q->where('po_no', 'LPO-COIL-MIN-1'))
            ->firstOrFail();

        $this->get(route('receive.create', $coilItem))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('requiresNetWeight', true)
                ->where('remainingQty', 2));

        // Unit COIL wajib isi Net Weight saat Receive walaupun Local PO tidak punya Net Weight.
        $this->post(route('receive.store', $coilItem), [
            'receive_date' => now()->toDateString(),
            'invoice_no' => 'sj-local-coil-01',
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

        $this->get(route('receive.label', $receive))
            ->assertOk()
            ->assertSee('SJ-LOCAL-COIL-01');
    }

    public function test_local_po_exports_exclude_invoice_packing_and_net_weight_columns(): void
    {
        $partId = Part::where('part_number', 'CBKG07256C')->value('id');
        $this->post(route('local-pos.store'), [
            'po_no' => 'LPO-EXP-001',
            'po_date' => now()->toDateString(),
            'supplier_id' => $this->localSupplier()->id,
            'currency' => 'IDR',
            'items' => [[
                'part_id' => $partId,
                'size' => 'STD',
                'qty_goods' => 20,
                'unit_goods' => 'BAG',
                'price' => 500,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $arrival = IncomingArrival::where('po_no', 'LPO-EXP-001')->firstOrFail();

        $summaryHeadings = (new LocalPoExport)->headings();
        $detailHeadings = (new LocalPoDetailExport($arrival))->headings();

        $this->assertNotContains('Invoice No', $summaryHeadings);
        foreach (['Invoice No', 'Qty Bundle', 'Unit Bundle', 'Packing Qty', 'Packing Type', 'Weight Nett (KG)', 'Weight Gross (KG)'] as $removed) {
            $this->assertNotContains($removed, $detailHeadings);
        }

        $this->get(route('local-pos.export'))->assertOk();
        $this->get(route('local-pos.export-detail', $arrival))->assertOk();
    }
}
