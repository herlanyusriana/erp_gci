<?php

namespace Tests\Feature;

use App\Models\IncomingArrivalItem;
use App\Models\Part;
use App\Models\PartSubstitute;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ReceiveMaterialService;
use App\Support\UomCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UomCatalogTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        UomCatalog::flush();
    }

    public function test_master_uoms_are_seeded_and_complete(): void
    {
        $codes = UomCatalog::codes();

        foreach (['KGM', 'PCS', 'ROLL', 'SHEET', 'COIL', 'SET', 'EA', 'UOM', 'PALLET'] as $expected) {
            $this->assertContains($expected, $codes, "Master UOM tidak memuat {$expected}.");
        }
    }

    public function test_existence_check_is_case_insensitive(): void
    {
        $this->assertTrue(UomCatalog::exists('pcs'));
        $this->assertTrue(UomCatalog::exists(' Kgm '));
        $this->assertFalse(UomCatalog::exists('NOT-A-UOM'));
        $this->assertFalse(UomCatalog::exists(null));
    }

    public function test_normalize_trims_and_uppercases(): void
    {
        $this->assertSame('KGM', UomCatalog::normalize(' kgm '));
        $this->assertNull(UomCatalog::normalize('   '));
        $this->assertNull(UomCatalog::normalize(null));
    }

    public function test_default_code_follows_config_master(): void
    {
        $this->assertSame('PCS', UomCatalog::defaultCode());
    }

    public function test_packing_catalog_includes_coil_for_bundle_and_packing_type(): void
    {
        $this->assertContains('COIL', UomCatalog::packingUnits());
        $this->assertContains('COIL', UomCatalog::packingTypes());
        $this->assertSame(UomCatalog::packingUnits(), UomCatalog::packingTypes());
    }

    public function test_local_po_rejects_unit_outside_master(): void
    {
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());

        $supplier = Supplier::firstOrFail();
        $supplier->forceFill(['source' => Supplier::SOURCE_LOCAL])->saveQuietly();
        $part = Part::whereHas('partType', fn ($q) => $q->whereRaw('LOWER(code) != ?', ['fg']))->firstOrFail();

        $response = $this->post(route('local-pos.store'), [
            'po_no' => 'LPO-UOM-TEST-1',
            'po_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'items' => [[
                'part_id' => $part->id,
                'size' => 'TEST',
                'qty_goods' => 1,
                'unit_goods' => 'NOT-A-UOM',
                'weight_nett' => 1,
                'price' => 1,
            ]],
        ]);

        $response->assertSessionHasErrors('items.0.unit_goods');
    }

    public function test_local_po_accepts_unit_from_master(): void
    {
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());

        // Part harus dipasok supplier ini (aturan strict part-per-supplier).
        $mapping = PartSubstitute::query()
            ->where('is_active', true)
            ->whereNotNull('supplier_id')
            ->firstOrFail();

        $supplier = Supplier::findOrFail($mapping->supplier_id);
        $supplier->forceFill(['source' => Supplier::SOURCE_LOCAL])->saveQuietly();
        $part = Part::findOrFail($mapping->substitute_part_id);

        $response = $this->post(route('local-pos.store'), [
            'po_no' => 'LPO-UOM-TEST-2',
            'po_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'items' => [[
                'part_id' => $part->id,
                'size' => 'TEST',
                'qty_goods' => 1,
                'unit_goods' => 'coil',
                'weight_nett' => 1,
                'price' => 1,
            ]],
        ]);

        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('purchase_order_items', [
            'part_id' => $part->id,
            'unit' => 'COIL',
        ]);
    }

    public function test_pcs_and_ea_are_canonicalized_as_equivalent(): void
    {
        $this->assertSame('PCS', UomCatalog::canonical('ea'));
        $this->assertSame('PCS', UomCatalog::canonical('EACH'));
        $this->assertSame('PCS', UomCatalog::canonical('pcs'));
        $this->assertSame('KGM', UomCatalog::canonical('kgm'));

        $this->assertTrue(UomCatalog::areEquivalent('PCS', 'EA'));
        $this->assertTrue(UomCatalog::areEquivalent('ea', 'piece'));
        $this->assertFalse(UomCatalog::areEquivalent('PCS', 'KGM'));
    }

    public function test_receive_with_ea_posts_stock_as_pcs_and_matches_pcs_fifo(): void
    {
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());

        $mapping = PartSubstitute::query()
            ->where('is_active', true)
            ->whereNotNull('supplier_id')
            ->firstOrFail();
        $supplier = Supplier::findOrFail($mapping->supplier_id);
        $supplier->forceFill(['source' => Supplier::SOURCE_LOCAL])->saveQuietly();
        $part = Part::findOrFail($mapping->substitute_part_id);

        $this->post(route('local-pos.store'), [
            'po_no' => 'LPO-EA-TO-PCS-1',
            'po_date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'items' => [[
                'part_id' => $part->id,
                'size' => 'STD',
                'qty_goods' => 100,
                'unit_goods' => 'EA',
                'price' => 10,
            ]],
        ])->assertSessionHasNoErrors();

        $po = PurchaseOrder::where('po_no', 'LPO-EA-TO-PCS-1')->firstOrFail();

        $this->post(route('incoming-arrivals.store'), [
            'is_local' => true,
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'invoice_date' => now()->toDateString(),
            'items' => [[
                'part_id' => $part->id,
                'qty_goods' => 100,
                'unit_goods' => 'EA',
                'weight_nett' => 5,
            ]],
        ])->assertSessionHasNoErrors();

        $arrivalItem = IncomingArrivalItem::whereHas('arrival', fn ($q) => $q->where('purchase_order_id', $po->id))
            ->where('part_id', $part->id)
            ->latest('id')
            ->firstOrFail();
        $arrivalItem->arrival()->update(['iqc_status' => 'passed']);

        $this->post(route('receive.store', $arrivalItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 1234 GCI',
            'tags' => [[
                'tag' => 'TAG-EA-EQUIV-1',
                'qty' => 100,
                'qty_unit' => 'EA',
            ]],
        ])->assertRedirect();

        $this->assertDatabaseHas('part_stocks', [
            'part_id' => $part->id,
            'tag' => 'TAG-EA-EQUIV-1',
            'qty_unit' => 'PCS',
        ]);

        $availPcs = app(ReceiveMaterialService::class)->availableFifo($part->id, 'PCS');
        $availEa = app(ReceiveMaterialService::class)->availableFifo($part->id, 'EA');
        $this->assertGreaterThanOrEqual(100.0, $availPcs);
        $this->assertEqualsWithDelta($availPcs, $availEa, 0.0001);
    }
}
