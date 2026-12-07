<?php

namespace Tests\Feature;

use App\Models\IncomingArrival;
use App\Models\Location;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartSubstitute;
use App\Models\PartType;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\TruckingCompany;
use App\Models\Uom;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class IncomingMigrationImportTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_authorization_enforces_incoming_create_and_policies(): void
    {
        $this->get(route('incoming-migrations.index'))->assertOk();

        $purchasingRole = Role::where('name', 'purchasing')->firstOrFail();
        $purchasingUser = User::factory()->create();
        $purchasingUser->roles()->sync([$purchasingRole->id]);
        $this->actingAs($purchasingUser)->get(route('incoming-migrations.index'))->assertOk();

        $warehouseRole = Role::where('name', 'warehouse')->firstOrFail();
        $warehouseUser = User::factory()->create();
        $warehouseUser->roles()->sync([$warehouseRole->id]);
        $this->actingAs($warehouseUser)->get(route('incoming-migrations.index'))->assertOk();

        $productionRole = Role::where('name', 'production')->firstOrFail();
        $productionUser = User::factory()->create();
        $productionUser->roles()->sync([$productionRole->id]);
        $this->actingAs($productionUser)->get(route('incoming-migrations.index'))->assertForbidden();
        $this->actingAs($productionUser)->get(route('incoming-migrations.template'))->assertForbidden();

        $qcRole = Role::where('name', 'qc')->firstOrFail();
        $qcUser = User::factory()->create();
        $qcUser->roles()->sync([$qcRole->id]);
        $this->actingAs($qcUser)->get(route('incoming-migrations.index'))->assertForbidden();
    }

    public function test_template_download_contains_expected_sheets_and_master_reference_with_model(): void
    {
        $response = $this->get(route('incoming-migrations.template'));
        $response->assertOk();

        $path = $response->getFile()->getPathname();
        $spreadsheet = IOFactory::load($path);

        $this->assertSame(
            ['1_PO', '2_Arrival', '3_Receive', '4_Referensi_Master'],
            $spreadsheet->getSheetNames()
        );

        $poSheet = $spreadsheet->getSheetByName('1_PO');
        $this->assertSame('po_no', $poSheet->getCell('A1')->getValue());
        $this->assertSame('part_number', $poSheet->getCell('H1')->getValue());
        $this->assertSame('A2', $poSheet->getFreezePane());

        $masterSheet = $spreadsheet->getSheetByName('4_Referensi_Master');
        $rows = $masterSheet->toArray();
        $partHeaderRow = collect($rows)->first(fn (array $row) => ($row[0] ?? null) === 'Supplier Code');
        $this->assertNotNull($partHeaderRow);
        $this->assertSame(['Part No', 'Part Name', 'Model'], [$partHeaderRow[4], $partHeaderRow[5], $partHeaderRow[6]]);
    }

    public function test_full_po_arrival_and_receive_migration_imports_atomically_for_import_coil_and_local_sheet(): void
    {
        [$importSupplier, $importPart] = $this->makeSupplierWithPart('import', 'COIL', 'STEEL-COIL-SUB');
        [$localSupplier, $localPart] = $this->makeSupplierWithPart('local', 'SHEET', 'LOCAL-SHEET-SUB');

        $location = Location::firstOrCreate(
            ['code' => 'MIG-RACK-1'],
            ['name' => 'Migration Rack 1', 'type' => Location::TYPE_STORAGE, 'is_active' => true]
        );
        $location->update(['type' => Location::TYPE_STORAGE, 'is_active' => true]);

        $trucking = TruckingCompany::firstOrCreate(
            ['company_code' => 'TRK-MIG-01'],
            ['company_name' => 'Migration Express', 'is_active' => true]
        );
        $trucking->update(['is_active' => true]);

        $poImportNo = 'PO-MIG-IMP-'.strtoupper(uniqid());
        $poLocalNo = 'PO-MIG-LOC-'.strtoupper(uniqid());
        $tagExplicit = 'TAG-COIL-01-'.strtoupper(uniqid());

        $response = $this->uploadMigrationWorkbook([
            '1_PO' => [
                ['po_no', 'supplier_code', 'po_date', 'expected_date', 'currency', 'status', 'part_number', 'qty', 'unit', 'price'],
                [$poImportNo, $importSupplier->supplier_code, '2026-11-01', '2026-11-10', '', 'confirmed', $importPart->part_number, 2000, 'KGM', 1.25],
                [$poLocalNo, $localSupplier->supplier_code, '2026-11-02', '2026-11-05', 'IDR', 'confirmed', $localPart->part_number, 500, 'SHEET', 15000],
            ],
            '2_Arrival' => [
                ['arrival_ref', 'po_no', 'invoice_no', 'invoice_date', 'delivery_note_no', 'vessel', 'eta_gci', 'trucking_code', 'containers', 'part_number', 'qty_goods', 'unit_goods', 'qty_bundle', 'unit_bundle', 'weight_nett', 'unit_weight', 'weight_gross', 'price'],
                ['ARV-IMP-1', $poImportNo, 'INV-IMP-01', '2026-11-08', '', 'MV KOREA', '2026-11-09', $trucking->company_code, 'MSCU1234567|SL-01|40HC; MSCU7654321||20FT', $importPart->part_number, 2, 'COIL', 2, 'COIL', 2000, 'KGM', 2080, 1250],
                ['ARV-LOC-1', $poLocalNo, 'INV-LOC-01', '2026-11-04', 'SJ-LOC-01', '', '2026-11-04', $trucking->company_code, '', $localPart->part_number, 500, 'SHEET', 5, 'PALLET', 1200, 'KGM', 1250, 15000],
            ],
            '3_Receive' => [
                ['arrival_ref', 'part_number', 'tag', 'qty', 'qty_unit', 'bundle_count', 'bundle_qty', 'bundle_unit', 'net_weight', 'gross_weight', 'location_code', 'received_at', 'truck_no', 'driver_name', 'qc_status'],
                ['ARV-IMP-1', $importPart->part_number, $tagExplicit, 1, 'COIL', 1, 1, 'COIL', 1050, 1090, 'mig-rack-1', '2026-11-09 08:30:00', 'B 1111 XX', 'Budi', 'pass'],
                ['ARV-IMP-1', $importPart->part_number, '', 1, 'COIL', 1, 1, 'COIL', 950, 990, $location->code, '2026-11-09 09:00:00', 'B 1111 XX', 'Budi', 'pass'],
                ['ARV-LOC-1', $localPart->part_number, 'TAG-SHT-01-'.strtoupper(uniqid()), 500, 'SHEET', 5, 100, 'PALLET', 1200, 1250, $location->code, '2026-11-04', 'B 2222 YY', 'Andi', 'pass'],
            ],
        ]);

        $response->assertRedirect(route('incoming-migrations.index'))
            ->assertSessionHasNoErrors();

        $summary = session('migration_summary');
        $this->assertSame(2, $summary['po_count']);
        $this->assertSame(2, $summary['po_items_count']);
        $this->assertSame(2, $summary['arrival_count']);
        $this->assertSame(2, $summary['containers_count']);
        $this->assertSame(3, $summary['receive_count']);

        $poImport = PurchaseOrder::where('po_no', $poImportNo)->with('items')->firstOrFail();
        $this->assertSame('USD', $poImport->currency);
        $this->assertSame('confirmed', $poImport->status);

        $arvImport = IncomingArrival::where('purchase_order_id', $poImport->id)->with(['containers', 'items.receives'])->firstOrFail();
        $this->assertFalse((bool) $arvImport->is_local);
        $this->assertSame(IncomingArrival::TYPE_IMPORT, $arvImport->arrival_type);
        $this->assertSame('passed', $arvImport->iqc_status);
        $this->assertSame('completed', $arvImport->status);
        $this->assertNotNull($arvImport->transaction_no);
        $this->assertSame(2, $arvImport->containers->count());
        $this->assertSame($trucking->id, $arvImport->trucking_company_id);

        $stockExplicit = PartStock::where('part_id', $importPart->id)->where('tag', $tagExplicit)->with('receive')->firstOrFail();
        $this->assertSame('KGM', $stockExplicit->qty_unit);
        $this->assertEqualsWithDelta(1050.0, (float) $stockExplicit->qty, 0.001);
        $this->assertSame('MIG-RACK-1', $stockExplicit->receive?->location_code);
        $this->assertSame('2026-11-09 08:30:00', $stockExplicit->received_at->format('Y-m-d H:i:s'));

        $autoGeneratedReceive = $arvImport->items->first()->receives->where('tag', '!=', $tagExplicit)->firstOrFail();
        $this->assertStringStartsWith('AUTO-', (string) $autoGeneratedReceive->tag);
        $this->assertDatabaseHas('part_stocks', [
            'part_id' => $importPart->id,
            'tag' => $autoGeneratedReceive->tag,
            'qty_unit' => 'KGM',
        ]);

        $poLocal = PurchaseOrder::where('po_no', $poLocalNo)->firstOrFail();
        $arvLocal = IncomingArrival::where('purchase_order_id', $poLocal->id)->firstOrFail();
        $this->assertTrue((bool) $arvLocal->is_local);
        $this->assertSame(IncomingArrival::TYPE_LOCAL, $arvLocal->arrival_type);
        $this->assertSame('SJ-LOC-01', $arvLocal->delivery_note_no);
        $this->assertSame('completed', $arvLocal->status);

        $stockSheet = PartStock::where('part_id', $localPart->id)->latest('id')->firstOrFail();
        $this->assertSame('SHEET', $stockSheet->qty_unit);
        $this->assertEqualsWithDelta(500.0, (float) $stockSheet->qty, 0.001);
    }

    public function test_progressive_import_supports_po_only_and_po_with_arrival_only(): void
    {
        [$supplier, $part] = $this->makeSupplierWithPart('local', 'PCS', 'PROG-SUB');
        $poOnlyNo = 'PO-ONLY-'.strtoupper(uniqid());
        $poArvNo = 'PO-ARV-'.strtoupper(uniqid());

        $this->uploadMigrationWorkbook([
            '1_PO' => [
                ['po_no', 'supplier_code', 'part_number', 'qty', 'unit'],
                [$poOnlyNo, $supplier->supplier_code, $part->part_number, 100, 'PCS'],
                [$poArvNo, $supplier->supplier_code, $part->part_number, 200, 'PCS'],
            ],
            '2_Arrival' => [
                ['arrival_ref', 'po_no', 'invoice_no', 'part_number', 'qty_goods', 'unit_goods'],
                ['ARV-PROG-1', $poArvNo, 'INV-PROG-1', $part->part_number, 150, 'PCS'],
            ],
            '3_Receive' => [
                ['arrival_ref', 'part_number', 'qty'],
            ],
        ])->assertRedirect(route('incoming-migrations.index'))->assertSessionHasNoErrors();

        $poOnly = PurchaseOrder::where('po_no', $poOnlyNo)->firstOrFail();
        $this->assertSame(0, $poOnly->arrivals()->count());

        $poArv = PurchaseOrder::where('po_no', $poArvNo)->firstOrFail();
        $arrival = IncomingArrival::where('purchase_order_id', $poArv->id)->firstOrFail();
        $this->assertSame('pending', $arrival->status);
        $this->assertSame('pending', $arrival->iqc_status);
        $this->assertNull($arrival->transaction_no);
        $this->assertSame(0, PartStock::where('part_id', $part->id)->count());
    }

    public function test_rejects_duplicate_po_unmapped_substitute_and_rolls_back_all_rows(): void
    {
        [$supplier, $mappedPart] = $this->makeSupplierWithPart('import', 'KGM', 'VALID-SUB');
        $unmappedPart = $this->createPart('MATERIAL', 'KGM', 'UNMAPPED-PART-');

        $existingPoNo = 'PO-EXISTING-'.uniqid();
        PurchaseOrder::create([
            'po_no' => $existingPoNo,
            'supplier_id' => $supplier->id,
            'status' => 'confirmed',
        ]);

        $validPoInSameFile = 'PO-SHOULD-ROLLBACK-'.strtoupper(uniqid());

        $response = $this->uploadMigrationWorkbook([
            '1_PO' => [
                ['po_no', 'supplier_code', 'part_number', 'qty', 'unit'],
                [$validPoInSameFile, $supplier->supplier_code, $mappedPart->part_number, 100, 'KGM'],
                [$existingPoNo, $supplier->supplier_code, $mappedPart->part_number, 50, 'KGM'],
                ['PO-BAD-SUB-'.uniqid(), $supplier->supplier_code, $unmappedPart->part_number, 50, 'KGM'],
            ],
        ]);

        $response->assertSessionHasErrors(['file', 'rows.0', 'rows.1']);
        $this->assertNull(PurchaseOrder::where('po_no', $validPoInSameFile)->first());
    }

    public function test_rejects_fg_part_duplicate_po_line_excess_arrival_excess_receive_missing_weight_and_invalid_location(): void
    {
        [$supplier, $coilPart] = $this->makeSupplierWithPart('import', 'COIL', 'COIL-LIM');
        $fgPart = $this->createPart('FG', 'PCS', 'FG-MIG-');

        PartSubstitute::create([
            'part_id' => $fgPart->id,
            'substitute_part_id' => $fgPart->id,
            'supplier_id' => $supplier->id,
            'is_active' => true,
        ]);

        $prepLocation = Location::firstOrCreate(
            ['code' => 'DELIVERY-PREP'],
            ['name' => 'Delivery Preparation Area', 'type' => Location::TYPE_DELIVERY_PREP, 'is_active' => true]
        );
        $prepLocation->update(['type' => Location::TYPE_DELIVERY_PREP, 'is_active' => true]);

        $poNo = 'PO-LIM-'.strtoupper(uniqid());

        $this->uploadMigrationWorkbook([
            '1_PO' => [
                ['po_no', 'supplier_code', 'part_number', 'qty', 'unit'],
                [$poNo, $supplier->supplier_code, $coilPart->part_number, 2, 'COIL'],
                ['PO-FG-'.uniqid(), $supplier->supplier_code, $fgPart->part_number, 10, 'PCS'],
                [$poNo, $supplier->supplier_code, $coilPart->part_number, 1, 'COIL'],
            ],
        ])->assertSessionHasErrors(['file', 'rows.0', 'rows.1']);

        $this->assertNull(PurchaseOrder::where('po_no', $poNo)->first());

        $this->uploadMigrationWorkbook([
            '1_PO' => [
                ['po_no', 'supplier_code', 'part_number', 'qty', 'unit'],
                [$poNo, $supplier->supplier_code, $coilPart->part_number, 2, 'COIL'],
            ],
            '2_Arrival' => [
                ['arrival_ref', 'po_no', 'part_number', 'qty_goods', 'unit_goods', 'weight_nett'],
                ['ARV-L1', $poNo, $coilPart->part_number, 2, 'COIL', 1500],
                ['ARV-L2', $poNo, $coilPart->part_number, 1, 'COIL', 800],
            ],
            '3_Receive' => [
                ['arrival_ref', 'part_number', 'qty', 'qty_unit', 'net_weight', 'location_code'],
                ['ARV-L1', $coilPart->part_number, 3, 'COIL', '', $prepLocation->code],
            ],
        ])->assertSessionHasErrors(['file', 'rows.0', 'rows.1', 'rows.2', 'rows.3']);

        $this->assertNull(PurchaseOrder::where('po_no', $poNo)->first());
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheetsData
     */
    private function uploadMigrationWorkbook(array $sheetsData)
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        foreach ($sheetsData as $title => $rows) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($title);
            $sheet->fromArray($rows, null, 'A1');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'mig_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tmpPath);

        try {
            $file = new UploadedFile(
                $tmpPath,
                'migration.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            return $this->post(route('incoming-migrations.import'), [
                'file' => $file,
            ]);
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * @return array{0: Supplier, 1: Part}
     */
    private function makeSupplierWithPart(string $source, string $uomCode, string $materialGroup): array
    {
        $supplier = Supplier::create([
            'supplier_code' => 'SUP-MIG-'.strtoupper(uniqid()),
            'supplier_name' => 'Migration Supplier '.uniqid(),
            'source' => $source,
            'is_active' => true,
        ]);

        $part = $this->createPart('MATERIAL', $uomCode, 'PART-MIG-');
        $mainPart = $this->createPart('MATERIAL', $uomCode, 'MAIN-MIG-');

        PartSubstitute::create([
            'part_id' => $mainPart->id,
            'substitute_part_id' => $part->id,
            'supplier_id' => $supplier->id,
            'material_group' => $materialGroup,
            'size' => '1.2x1000xC',
            'is_active' => true,
        ]);

        return [$supplier, $part];
    }

    private function createPart(string $typeCode, string $uomCode, string $prefix): Part
    {
        $partType = PartType::firstOrCreate(['code' => $typeCode], ['name' => $typeCode]);
        $uom = Uom::firstOrCreate(
            ['code' => $uomCode],
            ['name' => $uomCode, 'is_active' => true]
        );

        return Part::create([
            'part_number' => $prefix.strtoupper(uniqid()),
            'part_name' => 'Test Part '.uniqid(),
            'model' => 'MDL-MIG',
            'part_type_id' => $partType->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);
    }
}
