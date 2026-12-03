<?php

namespace Tests\Feature;

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\Part;
use App\Models\PartSubstitute;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class IncomingPoArrivalTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_purchase_order_can_be_created_for_local_and_import_suppliers(): void
    {
        $localSupp = Supplier::where('source', 'local')->where('is_active', true)->firstOrFail();
        $importSupp = Supplier::where('source', 'import')->where('is_active', true)->firstOrFail();

        // 1. PO Supplier Lokal
        $resLocal = $this->get(route('purchase-orders.create'))->assertOk();
        $resLocal->assertSee($localSupp->supplier_name);
        $resLocal->assertSee($importSupp->supplier_name);

        $partLocal = $localSupp->partSubstitutes()->where('is_active', true)->first()?->substitutePart;
        if ($partLocal) {
            $this->post(route('purchase-orders.store'), [
                'po_no' => 'PO-LOC-'.uniqid(),
                'supplier_id' => $localSupp->id,
                'status' => 'confirmed',
                'items' => [
                    ['part_id' => $partLocal->id, 'qty' => 500, 'unit' => 'KGM', 'price' => 1000],
                ],
            ])->assertRedirect();
        }

        // 2. PO Supplier Impor
        $partImport = $importSupp->partSubstitutes()->where('is_active', true)->first()?->substitutePart;
        if ($partImport) {
            $this->post(route('purchase-orders.store'), [
                'po_no' => 'PO-IMP-'.uniqid(),
                'supplier_id' => $importSupp->id,
                'status' => 'confirmed',
                'items' => [
                    ['part_id' => $partImport->id, 'qty' => 1000, 'unit' => 'KGM', 'price' => 2000],
                ],
            ])->assertRedirect();
        }
    }

    public function test_arrival_local_stores_pen_aju_and_delivery_note_without_containers(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $part = Part::whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))->firstOrFail();

        $po = PurchaseOrder::create([
            'po_no' => 'PO-ARRV-'.uniqid(),
            'supplier_id' => $supplier->id,
            'status' => 'confirmed',
        ]);

        $response = $this->post(route('incoming-arrivals.store'), [
            'is_local' => true,
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'delivery_note_no' => 'SJ-LOCAL-2026-001',
            'pen_no' => 'PEN-998877',
            'aju_no' => 'AJU-112233',
            'invoice_date' => now()->toDateString(),
            'items' => [
                [
                    'part_id' => $part->id,
                    'qty_goods' => 450,
                    'unit_goods' => 'KGM',
                    'weight_nett' => 450,
                ],
            ],
        ]);

        $response->assertRedirect();

        $arrival = IncomingArrival::where('delivery_note_no', 'SJ-LOCAL-2026-001')->firstOrFail();
        $this->assertTrue((bool) $arrival->is_local);
        $this->assertSame('PEN-998877', $arrival->pen_no);
        $this->assertSame('AJU-112233', $arrival->aju_no);
        $this->assertSame('pending', $arrival->iqc_status);
        $this->assertSame(0, $arrival->containers()->count());
    }

    public function test_arrival_item_group_comes_from_supplier_mapping_not_part_number(): void
    {
        $mapping = PartSubstitute::where('is_active', true)
            ->whereNotNull('supplier_id')
            ->whereNotNull('material_group')
            ->whereRaw("TRIM(material_group) <> ''")
            ->with('substitutePart')
            ->firstOrFail();

        $supplier = Supplier::findOrFail($mapping->supplier_id);
        $part = $mapping->substitutePart;

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => false,
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-GROUP-'.uniqid(),
            'invoice_date' => now()->toDateString(),
            'items' => [
                [
                    'part_id' => $part->id,
                    'qty_goods' => 10,
                    'unit_goods' => 'KGM',
                ],
            ],
            'containers' => [],
        ])->assertSessionHasNoErrors();

        $item = IncomingArrivalItem::latest('id')->firstOrFail();

        // Kelompok material harus dari pemetaan substitute supplier, bukan part number.
        $this->assertSame($mapping->material_group, $item->material_group);
        $this->assertNotSame($part->part_number, $item->material_group);
    }

    public function test_arrival_stores_port_of_loading(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $part = Part::whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))->firstOrFail();
        $invoiceNo = 'INV-POL-'.uniqid();

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => false,
            'supplier_id' => $supplier->id,
            'invoice_no' => $invoiceNo,
            'invoice_date' => now()->toDateString(),
            'port_of_loading' => 'BUSAN',
            'items' => [
                [
                    'part_id' => $part->id,
                    'qty_goods' => 10,
                    'unit_goods' => 'KGM',
                ],
            ],
            'containers' => [],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('incoming_arrivals', [
            'invoice_no' => $invoiceNo,
            'port_of_loading' => 'BUSAN',
        ]);
    }

    public function test_arrival_invoice_prints_package_count_and_model_instead_of_part_name(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();

        // Part dengan model terisi, agar kolom DESCRIPTION memakai model.
        $part = Part::whereNotNull('model')
            ->whereRaw('TRIM(model) NOT IN (?, ?)', ['', '-'])
            ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
            ->firstOrFail();

        $invoiceNo = 'INV-MODEL-'.uniqid();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-MODEL-'.uniqid(),
            'supplier_id' => $supplier->id,
            'invoice_no' => $invoiceNo,
            'invoice_date' => now()->toDateString(),
            'is_local' => false,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);

        IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'material_group' => 'STEEL IN SHEET',
            'size' => '1.2MM',
            'qty_goods' => 1000,
            'unit_goods' => 'KGM',
            'qty_bundle' => 4,
            'unit_bundle' => 'PALLET',
            'weight_nett' => 1000,
            'unit_weight' => 'KGM',
        ]);

        $response = $this->get(route('incoming-arrivals.invoice', $arrival))->assertOk();

        // Jumlah kemasan tampil sebagai "NO. OF PKGS : 4", bukan rentang nomor.
        $response->assertSee('NO. OF PKGS : 4');

        // Description of goods memakai size barang, bukan material group yang
        // sudah menjadi judul grup di atasnya. Tanpa model dan tanpa part number.
        $response->assertSee('1.2MM');
        $response->assertDontSee(strtoupper((string) $part->model).' (MODEL)');
        $response->assertDontSee(strtoupper((string) $part->part_number));

        // Kolom MARKS memakai nama barang + model, bukan part number.
        $response->assertSee(strtoupper(trim((string) $part->part_name).' '.trim((string) $part->model)));
    }

    public function test_arrival_invoice_description_falls_back_to_material_group_when_size_is_empty(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();

        $part = Part::where(function ($q) {
            $q->whereNull('size')->orWhereRaw('TRIM(size) IN (?, ?)', ['', '-']);
        })
            ->whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))
            ->firstOrFail();

        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-NOSIZE-'.uniqid(),
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-NOSIZE-'.uniqid(),
            'invoice_date' => now()->toDateString(),
            'is_local' => false,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);

        IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'material_group' => 'STEEL IN COIL',
            'size' => null,
            'qty_goods' => 500,
            'unit_goods' => 'KGM',
            'qty_bundle' => 1,
            'unit_bundle' => 'BUNDLE',
            'weight_nett' => 500,
            'unit_weight' => 'KGM',
        ]);

        $html = $this->get(route('incoming-arrivals.invoice', $arrival))->assertOk()->getContent();

        // Sel DESCRIPTION baris item tidak boleh kosong saat size tidak ada.
        $this->assertMatchesRegularExpression(
            '/<td class="ci-center">\s*STEEL IN COIL\s*<\/td>/',
            $html,
        );
    }

    public function test_receive_is_blocked_if_iqc_rejected(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $part = Part::whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))->firstOrFail();

        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-GATE-'.uniqid(),
            'supplier_id' => $supplier->id,
            'status' => 'pending',
            'iqc_status' => 'rejected',
        ]);

        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 100,
            'unit_goods' => 'KGM',
            'weight_nett' => 100,
        ]);

        // 1. Jika IQC Rejected: receive create diblokir 422
        $this->get(route('receive.create', $item->id))->assertStatus(422);

        // 2. Jika IQC Pass: receive create lolos 200
        $arrival->update(['iqc_status' => 'passed']);
        $this->get(route('receive.create', $item->id))->assertOk();
    }

    public function test_arrival_stores_and_updates_bundle_packaging_and_gross_weight(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $part = Part::whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))->firstOrFail();

        $invNo = 'INV-BUNDLE-'.uniqid();
        $response = $this->post(route('incoming-arrivals.store'), [
            'is_local' => false,
            'supplier_id' => $supplier->id,
            'invoice_no' => $invNo,
            'invoice_date' => now()->toDateString(),
            'items' => [
                [
                    'part_id' => $part->id,
                    'qty_goods' => 500,
                    'unit_goods' => 'KGM',
                    'qty_bundle' => 2,
                    'unit_bundle' => 'PALLET',
                    'weight_nett' => 500,
                    'weight_gross' => 520,
                    'price' => 1500,
                    'total_price' => 750000,
                ],
            ],
            'containers' => [
                ['container_no' => 'TGHU1234567', 'seal_code' => 'SEAL-01', 'size' => '40 HC'],
            ],
        ]);

        $response->assertRedirect();

        $arrival = IncomingArrival::where('invoice_no', $invNo)->firstOrFail();
        $item = $arrival->items()->firstOrFail();

        $this->assertEquals(2, $item->qty_bundle);
        $this->assertSame('PALLET', $item->unit_bundle);
        $this->assertEquals(500, $item->weight_nett);
        $this->assertEquals(520, $item->weight_gross);

        // Update test
        $this->put(route('incoming-arrivals.update', $arrival), [
            'is_local' => false,
            'supplier_id' => $supplier->id,
            'status' => 'pending',
            'invoice_no' => $arrival->invoice_no,
            'invoice_date' => now()->toDateString(),
            'items' => [
                [
                    'id' => $item->id,
                    'part_id' => $part->id,
                    'qty_goods' => 600,
                    'unit_goods' => 'KGM',
                    'qty_bundle' => 3,
                    'unit_bundle' => 'BOX',
                    'weight_nett' => 600,
                    'weight_gross' => 625,
                ],
            ],
            'containers' => [
                ['container_no' => 'TGHU1234567', 'seal_code' => 'SEAL-01', 'size' => '40 HC'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $item->refresh();
        $this->assertEquals(3, $item->qty_bundle);
        $this->assertSame('BOX', $item->unit_bundle);
        $this->assertEquals(600, $item->qty_goods);
        $this->assertEquals(600, $item->weight_nett);
        $this->assertEquals(625, $item->weight_gross);
    }

    public function test_arrival_edit_keeps_the_stored_gross_weight(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $part = Part::whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))->firstOrFail();

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => false,
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-KEEP-GROSS',
            'invoice_date' => now()->toDateString(),
            'items' => [
                [
                    'part_id' => $part->id,
                    'qty_goods' => 500,
                    'unit_goods' => 'KGM',
                    'weight_nett' => 500,
                    'weight_gross' => 520,
                ],
            ],
            'containers' => [],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $arrival = IncomingArrival::where('invoice_no', 'INV-KEEP-GROSS')->firstOrFail();
        $item = $arrival->items()->firstOrFail();

        // Form sudah tidak mengirim gross weight; edit tidak boleh menghapusnya
        // karena kolom itu masih dicetak di invoice & export.
        $this->put(route('incoming-arrivals.update', $arrival), [
            'is_local' => false,
            'supplier_id' => $supplier->id,
            'status' => 'pending',
            'invoice_no' => $arrival->invoice_no,
            'invoice_date' => now()->toDateString(),
            'items' => [
                [
                    'id' => $item->id,
                    'part_id' => $part->id,
                    'qty_goods' => 600,
                    'unit_goods' => 'KGM',
                    'weight_nett' => 600,
                ],
            ],
            'containers' => [],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertEquals(600, $item->fresh()->weight_nett);
        $this->assertEqualsWithDelta(520, (float) $item->fresh()->weight_gross, 0.01);
    }

    public function test_backfill_replaces_part_number_with_the_supplier_material_group(): void
    {
        $mapping = PartSubstitute::query()
            ->where('is_active', true)
            ->whereNotNull('supplier_id')
            ->whereNotNull('material_group')
            ->whereRaw("TRIM(material_group) <> ''")
            ->with('substitutePart')
            ->firstOrFail();

        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-BACKFILL-'.uniqid(),
            'supplier_id' => $mapping->supplier_id,
            'is_local' => false,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);

        // Data lama: kolom kelompok berisi part number.
        $broken = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $mapping->substitute_part_id,
            'material_group' => $mapping->substitutePart->part_number,
            'size' => '1.2MM',
            'qty_goods' => 10,
            'unit_goods' => 'KGM',
            'weight_nett' => 10,
            'unit_weight' => 'KGM',
        ]);

        // Baris yang sudah benar tidak boleh diubah.
        $correct = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $mapping->substitute_part_id,
            'material_group' => 'SUDAH BENAR',
            'size' => '1.2MM',
            'qty_goods' => 5,
            'unit_goods' => 'KGM',
            'weight_nett' => 5,
            'unit_weight' => 'KGM',
        ]);

        $migration = require database_path('migrations/2026_11_16_050000_backfill_material_group_on_arrival_items.php');
        $migration->up();

        $this->assertSame($mapping->material_group, $broken->fresh()->material_group);
        $this->assertSame('SUDAH BENAR', $correct->fresh()->material_group);

        // Idempoten: dijalankan ulang tidak mengubah apa pun.
        $migration->up();
        $this->assertSame($mapping->material_group, $broken->fresh()->material_group);
    }

    public function test_arrival_invoice_constrains_supplier_signature_image_dimensions(): void
    {
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $supplier->update(['signature_path' => 'signatures/test-hwirim.png']);

        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-SIGN-'.uniqid(),
            'supplier_id' => $supplier->id,
            'invoice_no' => 'INV-SIGN-'.uniqid(),
            'invoice_date' => now()->toDateString(),
            'is_local' => false,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);

        $response = $this->get(route('incoming-arrivals.invoice', $arrival))->assertOk();
        $html = $response->getContent();

        $this->assertSame(2, substr_count($html, '<img class="ci-signature"'));
        $response->assertSee('img.ci-signature', false)
            ->assertSee('max-height: 140px;', false)
            ->assertSee('max-width: 215px;', false)
            ->assertDontSee('.ci-signature img', false);
    }
}
