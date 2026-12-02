<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliveryScan;
use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Machine;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartType;
use App\Models\ProductionResult;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderConsumption;
use App\Models\WorkOrderItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LabelHistoryApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/labels/history', ['code' => 'TAG-ANY'])
            ->assertUnauthorized();
    }

    public function test_production_and_warehouse_roles_can_trace_fg_and_wip_and_delivery_and_material_labels(): void
    {
        $prodUser = User::where('email', 'production@geumcheon.local')->first() ?? $this->admin;
        Sanctum::actingAs($prodUser);

        $fgType = PartType::where('code', 'FG')->firstOrFail();
        $wipType = PartType::where('code', 'WIP')->firstOrFail();
        $rmType = PartType::where('code', 'MATERIAL')->firstOrFail();

        $baseFg = Part::where('part_number', 'AAN30056405')->firstOrFail();

        $fg = Part::create([
            'part_number' => 'FG-TR-'.uniqid(),
            'part_name' => 'BASE ASSEMBLY,COMPRESSOR',
            'model' => 'VT 18',
            'part_type_id' => $fgType->id,
            'uom_id' => $baseFg->uom_id,
            'is_active' => true,
        ]);

        $wip = Part::create([
            'part_number' => 'WIP-TR-'.uniqid(),
            'part_name' => 'BASE COMP BENDING',
            'model' => 'VT 18',
            'part_type_id' => $wipType->id,
            'uom_id' => $baseFg->uom_id,
            'is_active' => true,
        ]);

        $rm = Part::create([
            'part_number' => 'RM-COIL-'.uniqid(),
            'part_name' => 'EGI COIL 1.2MM',
            'model' => 'VT 18',
            'part_type_id' => $rmType->id,
            'uom_id' => $baseFg->uom_id,
            'is_active' => true,
        ]);

        $supplier = Supplier::create([
            'supplier_code' => 'SUP-TR-'.uniqid(),
            'supplier_name' => 'PT. POSCO KOREA',
            'source' => Supplier::SOURCE_IMPORT,
            'is_active' => true,
        ]);

        $arrival = IncomingArrival::create([
            'arrival_no' => IncomingArrival::generateArrivalNo(),
            'invoice_no' => 'INV-HIST-001',
            'supplier_id' => $supplier->id,
            'is_local' => false,
            'arrival_type' => IncomingArrival::TYPE_IMPORT,
            'eta_gci' => '2026-11-26',
            'status' => 'completed',
        ]);

        $arrivalItem = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $rm->id,
            'qty_goods' => 500,
            'unit_goods' => 'KGM',
            'weight_nett' => 500,
        ]);

        $receive = IncomingReceive::create([
            'arrival_item_id' => $arrivalItem->id,
            'part_id' => $rm->id,
            'tag' => 'COIL-TAG-'.uniqid(),
            'qty' => 500,
            'qty_unit' => 'KGM',
            'invoice_no' => 'INV-HIST-001',
            'ata_date' => '2026-11-27 10:15:00',
            'qc_status' => 'pass',
        ]);

        // Qty dibuat 0 untuk membuktikan history tetap terlacak walau stok habis terpakai.
        $rmStock = PartStock::create([
            'part_id' => $rm->id,
            'tag' => $receive->tag,
            'qty' => 0,
            'qty_unit' => 'KGM',
            'receive_id' => $receive->id,
            'received_at' => '2026-11-27 10:15:00',
        ]);

        $machineWip = Machine::firstOrCreate(
            ['machine_code' => 'M-TPL-TR'],
            ['machine_name' => 'TPL KUKIL', 'is_active' => true],
        );

        $machineFg = Machine::firstOrCreate(
            ['machine_code' => 'M-ASSY-TR'],
            ['machine_name' => 'ASSY. TPL KUKIL 2', 'is_active' => true],
        );

        $wo = WorkOrder::create([
            'wo_no' => 'WO-TR-'.uniqid(),
            'part_id' => $fg->id,
            'qty' => 220,
            'status' => 'in_progress',
        ]);

        $woItemWip = WorkOrderItem::create([
            'work_order_id' => $wo->id,
            'sequence' => 1,
            'machine_id' => $machineWip->id,
            'parent_part_id' => $wip->id,
            'child_part_id' => $rm->id,
            'qty_required' => 220,
        ]);

        $woItemFg = WorkOrderItem::create([
            'work_order_id' => $wo->id,
            'sequence' => 2,
            'machine_id' => $machineFg->id,
            'parent_part_id' => $fg->id,
            'child_part_id' => $wip->id,
            'qty_required' => 220,
        ]);

        $wipStock = PartStock::create([
            'part_id' => $wip->id,
            'tag' => $wo->wo_no.'#'.$wip->part_number.'#R1',
            'qty' => 0,
            'qty_unit' => 'PCS',
            'received_at' => '2026-11-29 08:30:00',
        ]);

        $wipResult = ProductionResult::create([
            'work_order_id' => $wo->id,
            'parent_part_id' => $wip->id,
            'machine_id' => $machineWip->id,
            'result_date' => '2026-11-29',
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'qty_good' => 220,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'operator_name' => 'Siti Aminah',
            'reported_by' => $prodUser->id,
            'output_part_stock_id' => $wipStock->id,
        ]);

        WorkOrderConsumption::create([
            'work_order_id' => $wo->id,
            'work_order_item_id' => $woItemWip->id,
            'production_result_id' => $wipResult->id,
            'part_stock_id' => $rmStock->id,
            'part_id' => $rm->id,
            'qty' => 180,
            'uom' => 'KGM',
            'invoice_no' => 'INV-HIST-001',
            'supplier_name' => 'PT. POSCO KOREA',
            'source_tag' => $receive->tag,
        ]);

        $fgStock = PartStock::create([
            'part_id' => $fg->id,
            'tag' => $wo->wo_no.'#'.$fg->part_number.'#R2',
            'qty' => 215,
            'qty_unit' => 'PCS',
            'received_at' => '2026-12-01 16:30:00',
        ]);

        $fgResult = ProductionResult::create([
            'work_order_id' => $wo->id,
            'parent_part_id' => $fg->id,
            'machine_id' => $machineFg->id,
            'result_date' => '2026-12-01',
            'shift' => '2',
            'period_start' => '15:30',
            'period_end' => '16:30',
            'qty_good' => 215,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'operator_name' => 'Budi Santoso',
            'reported_by' => $prodUser->id,
            'output_part_stock_id' => $fgStock->id,
        ]);

        WorkOrderConsumption::create([
            'work_order_id' => $wo->id,
            'work_order_item_id' => $woItemFg->id,
            'production_result_id' => $fgResult->id,
            'part_stock_id' => $wipStock->id,
            'part_id' => $wip->id,
            'qty' => 215,
            'uom' => 'PCS',
            'invoice_no' => 'INV-HIST-001',
            'source_tag' => $wipStock->tag,
        ]);

        // 1. Scan QR label FG -> trace FG + upstream WIP + root RM Arrival & Invoice.
        $fgQr = json_encode([
            'type' => 'fg',
            'wo_id' => $wo->id,
            'part_id' => $fg->id,
            'result_id' => $fgResult->id,
            'kind' => 'good',
        ]);

        $this->postJson('/api/labels/history', ['code' => $fgQr])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.scan_type', 'fg')
            ->assertJsonPath('data.header.part_number', $fg->part_number)
            ->assertJsonPath('data.header.fg_part_name', 'BASE ASSEMBLY,COMPRESSOR')
            ->assertJsonPath('data.header.model', 'VT 18')
            ->assertJsonPath('data.productions.0.machine_name', 'ASSY. TPL KUKIL 2')
            ->assertJsonPath('data.productions.0.operator_name', 'Budi Santoso')
            ->assertJsonPath('data.productions.0.production_time_display', '01/12/2026 · Shift 2 · 15:30–16:30')
            ->assertJsonPath('data.upstream_productions.0.part_number', $wip->part_number)
            ->assertJsonPath('data.upstream_productions.0.machine_name', 'TPL KUKIL')
            ->assertJsonPath('data.upstream_productions.0.operator_name', 'Siti Aminah')
            ->assertJsonPath('data.materials.0.invoice_no', 'INV-HIST-001')
            ->assertJsonPath('data.materials.0.material_part_number', $rm->part_number)
            ->assertJsonPath('data.materials.0.arrival_date_display', '27/11/2026');

        // 2. Scan QR label WIP -> tampil Part No WIP beserta FG Part Name & Model.
        $wipQr = json_encode([
            'type' => 'wip',
            'wo_id' => $wo->id,
            'part_id' => $wip->id,
            'result_id' => $wipResult->id,
            'kind' => 'good',
        ]);

        $this->postJson('/api/labels/history', ['code' => $wipQr])
            ->assertOk()
            ->assertJsonPath('data.scan_type', 'wip')
            ->assertJsonPath('data.header.part_number', $wip->part_number)
            ->assertJsonPath('data.header.fg_part_name', 'BASE ASSEMBLY,COMPRESSOR')
            ->assertJsonPath('data.header.model', 'VT 18')
            ->assertJsonPath('data.productions.0.machine_name', 'TPL KUKIL')
            ->assertJsonPath('data.productions.0.operator_name', 'Siti Aminah')
            ->assertJsonPath('data.materials.0.invoice_no', 'INV-HIST-001')
            ->assertJsonPath('data.materials.0.material_part_number', $rm->part_number);

        // 3. Scan QR Delivery Lorry label -> resolve DO + FG production + RM history.
        $customer = Customer::create([
            'customer_code' => 'C-TR-'.uniqid(),
            'customer_name' => 'PT. LG ELECTRONICS INDONESIA',
            'is_active' => true,
        ]);
        $delivery = Delivery::create([
            'delivery_no' => Delivery::generateDeliveryNo(now()),
            'customer_id' => $customer->id,
            'delivery_date' => '2026-12-02',
            'status' => Delivery::STATUS_PICKED,
            'created_by' => $this->admin->id,
        ]);
        DeliveryItem::create([
            'delivery_id' => $delivery->id,
            'part_id' => $fg->id,
            'qty' => 215,
            'qty_unit' => 'PCS',
            'sequence' => 1,
        ]);
        DeliveryScan::create([
            'delivery_id' => $delivery->id,
            'scan_type' => DeliveryScan::TYPE_TROLLEY,
            'code' => 'B001',
            'scanned_at' => now(),
        ]);
        DeliveryScan::create([
            'delivery_id' => $delivery->id,
            'scan_type' => DeliveryScan::TYPE_TAG,
            'code' => (string) $fgStock->tag,
            'part_stock_id' => $fgStock->id,
            'qty' => 215,
            'scanned_at' => now(),
        ]);

        $deliveryQr = json_encode([
            'type' => 'delivery_label',
            'delivery_no' => $delivery->delivery_no,
            'sequence' => 1,
            'l_no' => ['B001'],
            'total_qty' => 215,
            'wo_nos' => [$wo->wo_no],
            'parts' => [[
                'part_no' => $fg->part_number,
                'qty' => 215,
                'model' => 'VT 18',
                'wo' => [$wo->wo_no],
            ]],
        ]);

        $this->postJson('/api/labels/history', ['code' => $deliveryQr])
            ->assertOk()
            ->assertJsonPath('data.scan_type', 'delivery_label')
            ->assertJsonPath('data.header.delivery.delivery_no', $delivery->delivery_no)
            ->assertJsonPath('data.header.delivery.customer_name', 'PT. LG ELECTRONICS INDONESIA')
            ->assertJsonPath('data.productions.0.operator_name', 'Budi Santoso')
            ->assertJsonPath('data.materials.0.material_part_number', $rm->part_number);

        // 4. Scan label receive material -> info arrival + WO/mesin pemakainya.
        $matQr = json_encode([
            'tag' => $receive->tag,
            'receive_id' => $receive->id,
            'part_id' => $rm->id,
            'invoice' => 'INV-HIST-001',
        ]);

        $this->postJson('/api/labels/history', ['code' => $matQr])
            ->assertOk()
            ->assertJsonPath('data.scan_type', 'material')
            ->assertJsonPath('data.materials.0.invoice_no', 'INV-HIST-001')
            ->assertJsonPath('data.materials.0.material_part_number', $rm->part_number)
            ->assertJsonPath('data.materials.0.arrival_date_display', '27/11/2026')
            ->assertJsonPath('data.productions.0.machine_name', 'TPL KUKIL');

        // 5. Tag tidak dikenal -> 404.
        $this->postJson('/api/labels/history', ['code' => 'TAG-TIDAK-ADA-999'])
            ->assertNotFound();
    }
}
