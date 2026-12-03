<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DeliveryScan;
use App\Models\Location;
use App\Models\Machine;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionResult;
use App\Models\Trolley;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\DeliveryService;
use App\Services\WipInventoryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private Customer $customer;

    private Location $machineLocation;

    private Location $prepLocation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);

        $this->customer = Customer::create([
            'customer_code' => 'CUST-'.uniqid(),
            'customer_name' => 'Budi Jaya',
            'address' => 'Jl. Industri 1',
            'is_active' => true,
        ]);

        // Master troli produksi ikut terpakai di database dev; bersihkan dulu
        // (di dalam transaksi test) lalu sediakan troli yang dipakai helper.
        Trolley::query()->delete();
        Trolley::create([
            'code' => 'TRL-1',
            'type' => 'internal',
            'kind' => 'compbase',
        ]);

        // Lokasi mesin dan area pengiriman (seeder sudah membuatnya; pastikan ada).
        $this->machineLocation = Location::firstOrCreate(
            ['code' => 'TPL_DONGSHIN'],
            ['name' => 'TPL DONGSHIN', 'type' => Location::TYPE_MACHINE, 'is_active' => true],
        );
        $this->machineLocation->update(['type' => Location::TYPE_MACHINE, 'is_active' => true]);

        $this->prepLocation = Location::firstOrCreate(
            ['code' => 'DELIVERY-PREP'],
            ['name' => 'Delivery Preparation Area', 'type' => Location::TYPE_DELIVERY_PREP, 'is_active' => true],
        );
        $this->prepLocation->update(['type' => Location::TYPE_DELIVERY_PREP, 'is_active' => true]);
    }

    private function fgPart(): Part
    {
        return Part::where('part_number', 'AAN30056405')->firstOrFail();
    }

    /** Stok barang jadi dengan lokasi mesin pembuat. */
    private function fgStock(string $tag, float $qty, ?string $locationCode = null): PartStock
    {
        return PartStock::create([
            'part_id' => $this->fgPart()->id,
            'tag' => $tag,
            'qty' => $qty,
            'qty_unit' => 'PCS',
            'location_code' => $locationCode ?? $this->machineLocation->code,
            'received_at' => now(),
        ]);
    }

    public function test_delivery_number_is_sequential_and_not_reused_after_delete(): void
    {
        $first = Delivery::generateDeliveryNo(now());
        Delivery::create([
            'delivery_no' => $first,
            'customer_id' => $this->customer->id,
            'delivery_date' => now()->toDateString(),
            'status' => Delivery::STATUS_DRAFT,
        ]);

        $second = Delivery::generateDeliveryNo(now());
        $this->assertNotSame($first, $second);

        Delivery::where('delivery_no', $first)->firstOrFail()->delete();

        $third = Delivery::generateDeliveryNo(now());
        $this->assertNotSame($first, $third, 'Nomor yang sudah dihapus tidak boleh dipakai ulang');
    }

    public function test_pick_moves_stock_to_preparation_and_marks_picked(): void
    {
        $stock = $this->fgStock('TAG-PICK-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        // Scan lewat web (cadangan) lalu tombol pindah.
        $this->post(route('deliveries.scan', $delivery), ['code' => 'TRL-1'])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $stock->tag])->assertRedirect();

        $this->post(route('deliveries.pick', $delivery))->assertRedirect();

        $this->assertSame($this->prepLocation->code, $stock->fresh()->location_code);
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->picked_at);
        $this->assertSame(
            $this->machineLocation->code,
            $delivery->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->value('origin_location_code'),
        );
    }

    public function test_pick_is_blocked_until_every_tag_and_a_trolley_are_scanned(): void
    {
        $stock = $this->fgStock('TAG-PICK-GATE-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        // Belum ada scan sama sekali.
        $this->post(route('deliveries.pick', $delivery))->assertSessionHasErrors('scans');
        $this->assertSame(Delivery::STATUS_DRAFT, $delivery->fresh()->status);

        // Hanya troli, tag FG belum.
        $this->post(route('deliveries.scan', $delivery), ['code' => 'TRL-1'])->assertRedirect();
        $this->post(route('deliveries.pick', $delivery))->assertSessionHasErrors('scans');
        $this->assertSame(Delivery::STATUS_DRAFT, $delivery->fresh()->status);

        // Troli + semua tag: baru boleh pindah.
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $stock->tag])->assertRedirect();
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
    }

    public function test_return_to_origin_restores_location_and_status(): void
    {
        $stock = $this->fgStock('TAG-RET-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6);

        $this->post(route('deliveries.return', $delivery))->assertRedirect();

        $this->assertEqualsWithDelta(40.0, (float) $stock->fresh()->qty, 1e-6);
        $this->assertSame($this->machineLocation->code, $stock->fresh()->location_code);
        $this->assertSame(Delivery::STATUS_DRAFT, $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->picked_at);
    }

    public function test_second_delivery_cannot_move_the_same_tag_when_stock_is_gone(): void
    {
        $stock = $this->fgStock('TAG-SHARED-'.uniqid(), 25);

        // Dua dokumen sudah memindai tag yang sama; pemotongan baru terjadi
        // saat dokumen dipindah ke area pengiriman.
        $first = $this->makeScannedDelivery($stock, 25);
        $second = $this->makeScannedDelivery($stock, 25);

        $service = app(DeliveryService::class);
        $service->moveToPreparation($first);
        $this->assertEqualsWithDelta(0.0, (float) $stock->fresh()->qty, 1e-6);

        try {
            $service->moveToPreparation($second);
            $this->fail('Pemindahan dokumen kedua seharusnya ditolak karena stok habis.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('scans', $e->errors());
        }

        $this->assertEqualsWithDelta(0.0, (float) $stock->fresh()->qty, 1e-6, 'Stok tidak boleh negatif');
        $this->assertSame(Delivery::STATUS_DRAFT, $second->fresh()->status);
    }

    public function test_tag_cannot_be_scanned_into_two_deliveries(): void
    {
        $stock = $this->fgStock('TAG-EXCL-'.uniqid(), 40);
        $first = $this->makeDelivery($stock, 25);
        $second = $this->makeDelivery($stock, 25);

        $this->post(route('deliveries.scan', $first), ['code' => (string) $stock->tag])->assertRedirect();

        $this->post(route('deliveries.scan', $second), ['code' => (string) $stock->tag])
            ->assertSessionHasErrors('code');

        $this->assertSame(0, $second->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->count());
    }

    public function test_returned_tag_can_be_reassigned_after_its_scan_is_removed(): void
    {
        $stock = $this->fgStock('TAG-MOVE-'.uniqid(), 40);
        $first = $this->makeDelivery($stock, 25);
        $second = $this->makeDelivery($stock, 25);

        // Pindah lalu kembalikan: stok pulih, tetapi scan masih menahan tag.
        $this->scanTrolley($first, (string) $stock->tag);
        $this->post(route('deliveries.return', $first))->assertRedirect();
        $this->assertEqualsWithDelta(40.0, (float) $stock->fresh()->qty, 1e-6);

        // Selama scan lama ada, dokumen lain tetap ditolak (tag masih diklaim).
        $this->post(route('deliveries.scan', $second), ['code' => (string) $stock->tag])
            ->assertSessionHasErrors('code');

        // Setelah scan lama dihapus (diizinkan karena potongannya sudah dibalik),
        // tag bisa dipakai dokumen lain.
        $oldScan = $first->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->firstOrFail();
        $this->delete(route('deliveries.scans.destroy', [$first, $oldScan]))->assertSessionHas('success');

        $this->post(route('deliveries.scan', $second), ['code' => (string) $stock->tag])->assertRedirect();
        $this->assertSame(1, $second->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->count());
    }

    public function test_trolley_cannot_be_used_by_two_deliveries(): void
    {
        $stock = $this->fgStock('TAG-TRL-EXCL-'.uniqid(), 40);
        $first = $this->makeDelivery($stock, 25);
        $second = $this->makeDelivery($stock, 25);

        $this->post(route('deliveries.scan', $first), ['code' => 'TRL-1'])->assertRedirect();

        $this->post(route('deliveries.scan', $second), ['code' => 'TRL-1'])
            ->assertSessionHasErrors('code');

        $this->assertSame(0, $second->scans()->where('scan_type', DeliveryScan::TYPE_TROLLEY)->count());
    }

    public function test_return_restores_the_deducted_qty_not_the_scan_qty(): void
    {
        $stock = $this->fgStock('TAG-PARTIAL-'.uniqid(), 25);
        $delivery = $this->makeScannedDelivery($stock, 25);

        // Simulasikan potongan parsial: hanya 10 yang benar-benar dipotong
        // walau qty scan 25.
        $scan = $delivery->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->firstOrFail();
        $scan->update(['deducted_qty' => 10, 'origin_location_code' => $this->machineLocation->code]);
        $stock->update(['qty' => 15, 'location_code' => $this->prepLocation->code]);
        $delivery->update([
            'status' => Delivery::STATUS_PICKED,
            'picked_at' => now(),
            'stock_deducted_at' => now(),
        ]);

        $this->post(route('deliveries.return', $delivery))->assertRedirect();

        // 15 + 10 (qty potong nyata), bukan 15 + 25 (qty scan).
        $this->assertEqualsWithDelta(25.0, (float) $stock->fresh()->qty, 1e-6);
        $this->assertSame($this->machineLocation->code, $stock->fresh()->location_code);
        $this->assertNull($scan->fresh()->deducted_qty);
    }

    public function test_moving_to_preparation_twice_deducts_only_once(): void
    {
        $stock = $this->fgStock('TAG-TWICE-PICK-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6);

        app(DeliveryService::class)->moveToPreparation($delivery->fresh());

        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6, 'Stok tidak boleh dipotong dua kali');
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
    }

    public function test_deleting_a_draft_does_not_change_stock_location(): void
    {
        $stock = $this->fgStock('TAG-DEL-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->delete(route('deliveries.destroy', $delivery))->assertRedirect(route('deliveries.index'));

        $this->assertSame($this->machineLocation->code, $stock->fresh()->location_code);
    }

    public function test_submitted_outgoing_contributes_to_fg_issue_in_wip_inventory(): void
    {
        $stock = $this->fgStock('TAG-WIP-'.uniqid(), 40);
        $delivery = $this->releasedDelivery($stock, 25, 'INV/WIP/1');

        $machine = Machine::where('machine_code', $this->machineLocation->code)->firstOrFail();
        $today = now()->toDateString();

        $rows = app(WipInventoryService::class)
            ->forRange($today, $today, $machine->id, WipInventoryService::CATEGORY_WIP_FG);

        $row = collect($rows)->firstWhere('part_id', $this->fgPart()->id);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(25.0, (float) $row['issued_qty'], 1e-6);
    }

    public function test_full_flow_from_picking_to_submitted_outgoing(): void
    {
        $tag = 'TAG-FLOW-'.uniqid();
        $stock = $this->fgStock($tag, 40);

        // 1. Picking (web)
        $delivery = $this->makeDelivery($stock, 25, invoiceNo: 'INV/FLOW/001');
        $this->assertSame(Delivery::STATUS_DRAFT, $delivery->status);

        // 2. Pindah ke area pengiriman: scan label FG + scan troli
        $this->scanTrolley($delivery, $tag);
        $fresh = $delivery->fresh();
        $this->assertSame(Delivery::STATUS_PICKED, $fresh->status);
        $this->assertNotNull($fresh->picked_at);
        $this->assertSame($this->prepLocation->code, $stock->fresh()->location_code);

        // 3. OQC per troli lalu dinyatakan lolos
        $this->passOqc($delivery);
        $fresh = $delivery->fresh();
        $this->assertSame(Delivery::STATUS_QC_PASSED, $fresh->status);
        $this->assertSame(Delivery::QC_PASSED, $fresh->qc_status);

        // 4. Cetak dokumen (SJ/INV/PL) sudah boleh di tahap ini.
        $this->get(route('deliveries.print', $delivery))->assertOk();
        $this->get(route('deliveries.invoice', $delivery))->assertOk();
        $this->get(route('deliveries.packing-list', $delivery))->assertOk();

        // 5. Rilis data CEISA
        $this->post(route('deliveries.release-ceisa', $delivery))->assertRedirect();
        $this->assertNotNull($delivery->fresh()->ceisa_released_at);

        // 6. Isi PEN/AJU lalu submit
        $this->put(route('deliveries.documents.update', $delivery), [
            'pen_no' => 'PEN-99',
            'aju_no' => 'AJU-99',
            'invoice_no' => 'INV/FLOW/001',
        ])->assertRedirect();

        $this->post(route('deliveries.submit', $delivery))->assertRedirect();

        $fresh = $delivery->fresh();
        $this->assertSame(Delivery::STATUS_RELEASED, $fresh->status);
        $this->assertNotNull($fresh->released_at);
        $this->assertSame('PEN-99', $fresh->pen_no);
        $this->assertSame('AJU-99', $fresh->aju_no);

        // 5. Stok berkurang sebesar qty yang dikirim (40 - 25).
        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6);
    }

    public function test_oqc_cannot_run_before_goods_are_in_the_delivery_area(): void
    {
        $stock = $this->fgStock('TAG-QC-EARLY-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->post(route('deliveries.qc.pass', $delivery))->assertSessionHasErrors('status');
        $this->assertSame(Delivery::STATUS_DRAFT, $delivery->fresh()->status);
    }

    public function test_oqc_rejection_returns_delivery_to_draft_with_reason(): void
    {
        $stock = $this->fgStock('TAG-QC-REJ-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->post(route('deliveries.qc.reject', $delivery), ['qc_notes' => 'Kemasan rusak'])->assertRedirect();

        $fresh = $delivery->fresh();
        $this->assertSame(Delivery::STATUS_DRAFT, $fresh->status);
        $this->assertSame(Delivery::QC_REJECTED, $fresh->qc_status);
        $this->assertSame('Kemasan rusak', $fresh->qc_notes);
        $this->assertNull($fresh->picked_at);
    }

    public function test_oqc_rejection_requires_a_reason(): void
    {
        $stock = $this->fgStock('TAG-QC-NOREASON-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->post(route('deliveries.qc.reject', $delivery), ['qc_notes' => ''])->assertSessionHasErrors('qc_notes');

        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
    }

    public function test_qc_role_can_pass_oqc_from_web(): void
    {
        $qc = User::where('email', 'qc@geumcheon.local')->firstOrFail();
        $stock = $this->fgStock('TAG-QC-WEB-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);
        app(DeliveryService::class)->setTrolleyQc($delivery->fresh(), 'TRL-1', Delivery::QC_PASSED, $qc->id);

        $this->actingAs($qc)
            ->post(route('deliveries.qc.pass', $delivery), ['qc_notes' => 'Sesuai spesifikasi'])
            ->assertRedirect();

        $fresh = $delivery->fresh();
        $this->assertSame(Delivery::STATUS_QC_PASSED, $fresh->status);
        $this->assertSame($qc->id, (int) $fresh->qc_checked_by);
    }

    public function test_role_without_oqc_permission_is_forbidden(): void
    {
        $outsider = User::where('email', 'production@geumcheon.local')->firstOrFail();
        $stock = $this->fgStock('TAG-QC-FORBID-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);

        $this->actingAs($outsider)->post(route('deliveries.qc.pass', $delivery))->assertForbidden();
        $this->actingAs($outsider)
            ->post(route('deliveries.qc.reject', $delivery), ['qc_notes' => 'Coba tolak'])
            ->assertForbidden();

        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
    }

    public function test_reject_requires_a_note_from_qc_role(): void
    {
        $qc = User::where('email', 'qc@geumcheon.local')->firstOrFail();
        $stock = $this->fgStock('TAG-QC-NOTE-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);

        $this->actingAs($qc)
            ->post(route('deliveries.qc.reject', $delivery), ['qc_notes' => ''])
            ->assertSessionHasErrors('qc_notes');

        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
    }

    public function test_submit_requires_pen_and_aju(): void
    {
        $stock = $this->fgStock('TAG-NOPEN-'.uniqid(), 40);
        $delivery = $this->qcPassedDelivery($stock, 25);

        $this->post(route('deliveries.release-ceisa', $delivery))->assertRedirect();

        $this->post(route('deliveries.submit', $delivery))->assertSessionHasErrors('pen_no');
        $this->assertSame(Delivery::STATUS_QC_PASSED, $delivery->fresh()->status);
    }

    public function test_pen_and_aju_cannot_be_filled_before_ceisa_is_released(): void
    {
        $stock = $this->fgStock('TAG-CEISA-EARLY-'.uniqid(), 40);
        $delivery = $this->qcPassedDelivery($stock, 25);

        $this->put(route('deliveries.documents.update', $delivery), [
            'pen_no' => 'PEN-1',
            'aju_no' => 'AJU-1',
        ])->assertSessionHasErrors('pen_no');

        $this->assertNull($delivery->fresh()->pen_no);
    }

    public function test_submit_requires_ceisa_release(): void
    {
        $stock = $this->fgStock('TAG-CEISA-SUBMIT-'.uniqid(), 40);
        $delivery = $this->qcPassedDelivery($stock, 25);

        $this->post(route('deliveries.submit', $delivery))->assertSessionHasErrors('status');
        $this->assertSame(Delivery::STATUS_QC_PASSED, $delivery->fresh()->status);
    }

    public function test_submit_requires_oqc_to_pass_first(): void
    {
        $stock = $this->fgStock('TAG-SUBMIT-EARLY-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);

        $this->put(route('deliveries.documents.update', $delivery), [
            'pen_no' => 'PEN-1',
            'aju_no' => 'AJU-1',
        ])->assertRedirect();

        $this->post(route('deliveries.submit', $delivery))->assertSessionHasErrors('status');
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
    }

    public function test_trolley_qc_must_be_complete_and_ok_before_passing(): void
    {
        $stock = $this->fgStock('TAG-QC-CHECK-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);

        // Belum ada checklist troli -> belum boleh lolos.
        $this->post(route('deliveries.qc.pass', $delivery))->assertSessionHasErrors('status');

        // Troli ditandai NG -> tetap tidak boleh lolos.
        app(DeliveryService::class)->setTrolleyQc($delivery->fresh(), 'TRL-1', Delivery::QC_REJECTED, $this->admin->id);
        $this->post(route('deliveries.qc.pass', $delivery))->assertSessionHasErrors('status');

        // Semua OK -> lolos.
        app(DeliveryService::class)->setTrolleyQc($delivery->fresh(), 'TRL-1', Delivery::QC_PASSED, $this->admin->id);
        $this->post(route('deliveries.qc.pass', $delivery))->assertRedirect();
        $this->assertSame(Delivery::STATUS_QC_PASSED, $delivery->fresh()->status);
    }

    public function test_outgoing_cannot_be_submitted_twice(): void
    {
        $stock = $this->fgStock('TAG-TWICE-'.uniqid(), 40);
        $delivery = $this->releasedDelivery($stock, 25, 'INV/TWICE/1');

        $this->post(route('deliveries.submit', $delivery))->assertSessionHasErrors('status');

        // Stok hanya berkurang sekali.
        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6);
    }

    public function test_documents_cannot_be_printed_before_release(): void
    {
        $stock = $this->fgStock('TAG-PRINT-EARLY-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25, invoiceNo: 'INV/EARLY/2');

        $this->get(route('deliveries.print', $delivery))->assertForbidden();
        $this->get(route('deliveries.invoice', $delivery))->assertForbidden();
        $this->get(route('deliveries.packing-list', $delivery))->assertForbidden();
    }

    public function test_released_delivery_prints_note_invoice_and_packing_list(): void
    {
        $tag = 'TAG-SJ-'.uniqid();
        $stock = $this->fgStock($tag, 40);
        $delivery = $this->releasedDelivery($stock, 25, 'INV/SJ/001');
        $part = $this->fgPart();

        $this->get(route('deliveries.print', $delivery))
            ->assertOk()
            ->assertSee('SURAT JALAN')
            ->assertSee($delivery->delivery_no)
            ->assertSee($this->customer->customer_name)
            ->assertSee($tag);

        $this->get(route('deliveries.invoice', $delivery))
            ->assertOk()
            ->assertSee('COMMERCIAL')
            ->assertSee('INVOICE')
            ->assertSee('INV/SJ/001')
            ->assertSee($part->part_number)
            ->assertSee((string) $part->model)
            ->assertSee('HWANG MINHA')
            ->assertDontSee($tag);

        $this->get(route('deliveries.packing-list', $delivery))
            ->assertOk()
            ->assertSee('PACKING LIST')
            ->assertSee('/GCI/F/')
            ->assertSee($part->part_number)
            ->assertSee((string) $part->model)
            ->assertSee('Net Weight')
            ->assertSee('Gross Weight')
            ->assertSee('HWANG MINHA')
            ->assertDontSee($tag);
    }

    public function test_delivery_label_is_available_after_picking(): void
    {
        $tag = 'TAG-LBL-'.uniqid();
        $stock = $this->fgStock($tag, 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, $tag);
        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);

        $this->get(route('deliveries.label', $delivery))
            ->assertOk()
            ->assertSee('LABEL PENGIRIMAN')
            ->assertSee($tag)
            ->assertSee($delivery->delivery_no);
    }

    public function test_delivery_label_combines_same_part_into_one_card_with_multiple_wo_numbers_only(): void
    {
        $fg = $this->fgPart();

        $wo1 = WorkOrder::create([
            'wo_no' => 'WO-LBL1-'.uniqid(),
            'part_id' => $fg->id,
            'qty' => 300,
            'status' => 'in_progress',
        ]);
        $wo2 = WorkOrder::create([
            'wo_no' => 'WO-LBL2-'.uniqid(),
            'part_id' => $fg->id,
            'qty' => 100,
            'status' => 'in_progress',
        ]);

        $tagR19 = $wo1->wo_no.'#'.$fg->part_number.'#R19';
        $tagR20 = $wo1->wo_no.'#'.$fg->part_number.'#R20';
        $tagR21 = $wo2->wo_no.'#'.$fg->part_number.'#R21';

        $stock1 = $this->fgStock($tagR19, 120);
        $stock2 = $this->fgStock($tagR20, 80);
        $stock3 = $this->fgStock($tagR21, 20);

        ProductionResult::create([
            'work_order_id' => $wo1->id,
            'parent_part_id' => $fg->id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'qty_good' => 120,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'output_part_stock_id' => $stock1->id,
        ]);
        ProductionResult::create([
            'work_order_id' => $wo1->id,
            'parent_part_id' => $fg->id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'qty_good' => 80,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'output_part_stock_id' => $stock2->id,
        ]);
        ProductionResult::create([
            'work_order_id' => $wo2->id,
            'parent_part_id' => $fg->id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '09:30',
            'period_end' => '10:30',
            'qty_good' => 20,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'output_part_stock_id' => $stock3->id,
        ]);

        $delivery = $this->makeDelivery($stock1, 220);

        $this->post(route('deliveries.scan', $delivery), ['code' => 'TRL-1'])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => $tagR19])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => $tagR20])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => $tagR21])->assertRedirect();

        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);

        $this->get(route('deliveries.label', $delivery))
            ->assertOk()
            ->assertSee('No. WO')
            ->assertSee($wo1->wo_no.', '.$wo2->wo_no)
            ->assertDontSee('#R19')
            ->assertDontSee('#R20')
            ->assertDontSee('#R21')
            ->assertSee('220')
            ->assertSee('LABEL 1 / 1')
            ->assertDontSee('LABEL 2 /');
    }

    public function test_delivery_label_groups_lot_delivery_with_lorry_fields_and_a4_paper_mode(): void
    {
        $baseFg = $this->fgPart();

        $fg1 = Part::create([
            'part_number' => 'AHF73710101-'.uniqid(),
            'part_name' => 'REINFORCE ASSY',
            'model' => 'VT 6.7',
            'part_type_id' => $baseFg->part_type_id,
            'uom_id' => $baseFg->uom_id,
            'is_active' => true,
        ]);

        $fg2 = Part::create([
            'part_number' => 'AHF73710102-'.uniqid(),
            'part_name' => 'REINFORCE ASSY',
            'model' => 'VT 6.7',
            'part_type_id' => $baseFg->part_type_id,
            'uom_id' => $baseFg->uom_id,
            'is_active' => true,
        ]);

        $wo1 = WorkOrder::create([
            'wo_no' => 'WO-LOR1-'.uniqid(),
            'part_id' => $fg1->id,
            'qty' => 350,
            'status' => 'in_progress',
        ]);

        $wo2 = WorkOrder::create([
            'wo_no' => 'WO-LOR2-'.uniqid(),
            'part_id' => $fg2->id,
            'qty' => 350,
            'status' => 'in_progress',
        ]);

        $stock1 = PartStock::create([
            'part_id' => $fg1->id,
            'tag' => $wo1->wo_no.'#'.$fg1->part_number.'#R1',
            'qty' => 350,
            'qty_unit' => 'PCS',
            'location_code' => $this->machineLocation->code,
            'received_at' => '2026-11-30',
        ]);

        $stock2 = PartStock::create([
            'part_id' => $fg2->id,
            'tag' => $wo2->wo_no.'#'.$fg2->part_number.'#R2',
            'qty' => 350,
            'qty_unit' => 'PCS',
            'location_code' => $this->machineLocation->code,
            'received_at' => '2026-12-01',
        ]);

        ProductionResult::create([
            'work_order_id' => $wo1->id,
            'parent_part_id' => $fg1->id,
            'result_date' => '2026-11-30',
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'qty_good' => 350,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'output_part_stock_id' => $stock1->id,
        ]);

        ProductionResult::create([
            'work_order_id' => $wo2->id,
            'parent_part_id' => $fg2->id,
            'result_date' => '2026-12-01',
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'qty_good' => 350,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'output_part_stock_id' => $stock2->id,
        ]);

        $delivery = Delivery::create([
            'delivery_no' => Delivery::generateDeliveryNo(now()),
            'customer_id' => $this->customer->id,
            'delivery_date' => '2026-12-02',
            'status' => Delivery::STATUS_DRAFT,
            'created_by' => $this->admin->id,
        ]);

        DeliveryItem::create([
            'delivery_id' => $delivery->id,
            'part_id' => $fg1->id,
            'qty' => 350,
            'qty_unit' => 'PCS',
            'sequence' => 1,
            'is_picked' => false,
        ]);

        DeliveryItem::create([
            'delivery_id' => $delivery->id,
            'part_id' => $fg2->id,
            'qty' => 350,
            'qty_unit' => 'PCS',
            'sequence' => 1,
            'is_picked' => false,
        ]);

        $this->post(route('deliveries.scan', $delivery), ['code' => 'TRL-1'])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $stock1->tag])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $stock2->tag])->assertRedirect();

        $this->passOqc($delivery);

        $this->get(route('deliveries.label', ['delivery' => $delivery, 'paper' => 'a4', 'line' => 'R2']))
            ->assertOk()
            ->assertSee('paper-a4')
            ->assertSee('R2')
            ->assertSee('REINFORCE ASSY')
            ->assertSee('700')
            ->assertSee($fg1->part_number)
            ->assertSee($fg2->part_number)
            ->assertSee('350')
            ->assertSee('VT 6.7')
            ->assertSee('LORRY')
            ->assertSee('TRL-1')
            ->assertSee('Seq 1')
            ->assertSee('Shift ')
            ->assertSee('30/11/2026 - 01/12/2026')
            ->assertSee('02/12/2026')
            ->assertSee($wo1->wo_no.', '.$wo2->wo_no)
            ->assertSee('LABEL 1 / 1')
            ->assertDontSee('LABEL 2 /');
    }

    public function test_creating_a_picking_requires_permission(): void
    {
        // QC boleh melihat daftar, tetapi tidak boleh membuat picking/pengiriman.
        $noAccess = User::where('email', 'qc@geumcheon.local')->firstOrFail();

        $this->actingAs($noAccess)->get(route('deliveries.index'))->assertOk();
        $this->actingAs($noAccess)->get(route('picking-lists.create'))->assertForbidden();
    }

    public function test_customer_master_can_be_created_and_updated(): void
    {
        $code = 'CUST-NEW-'.uniqid();

        $this->post(route('customers.store'), [
            'customer_code' => $code,
            'customer_name' => 'Customer Baru',
            'address' => 'Jl. Baru 2',
            'is_active' => true,
        ])->assertRedirect(route('customers.index'));

        $customer = Customer::where('customer_code', $code)->firstOrFail();

        $this->put(route('customers.update', $customer), [
            'customer_code' => $code,
            'customer_name' => 'Customer Diubah',
            'is_active' => true,
        ])->assertRedirect(route('customers.index'));

        $this->assertSame('Customer Diubah', $customer->fresh()->customer_name);
    }

    public function test_replacement_tag_is_deducted_after_qc_rejection(): void
    {
        $first = $this->fgStock('TAG-REJ-A-'.uniqid(), 40);
        $second = $this->fgStock('TAG-REJ-B-'.uniqid(), 40);
        $delivery = $this->makeDelivery($first, 25);

        // Pindah pertama: tag A terpotong.
        $this->scanTrolley($delivery, (string) $first->tag);
        $this->assertEqualsWithDelta(15.0, (float) $first->fresh()->qty, 1e-6);

        // OQC menolak: dokumen kembali draft, stok tetap terpotong.
        $this->post(route('deliveries.qc.reject', $delivery), ['qc_notes' => 'Kemasan rusak'])->assertRedirect();
        $this->assertSame(Delivery::STATUS_DRAFT, $delivery->fresh()->status);
        $this->assertEqualsWithDelta(15.0, (float) $first->fresh()->qty, 1e-6);

        // Kembalikan ke asal: stok A pulih, penanda potong hilang.
        $this->post(route('deliveries.return', $delivery))->assertRedirect();
        $this->assertEqualsWithDelta(40.0, (float) $first->fresh()->qty, 1e-6);
        $this->assertNull($delivery->fresh()->stock_deducted_at);

        // Scan tag lama boleh dihapus setelah dikembalikan (deducted_qty kosong).
        $oldScan = $delivery->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->firstOrFail();
        $this->delete(route('deliveries.scans.destroy', [$delivery, $oldScan]))->assertSessionHas('success');

        // Scan tag pengganti lalu pindah lagi: tag B harus dipotong.
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $second->tag])->assertRedirect();

        $this->assertSame(Delivery::STATUS_PICKED, $delivery->fresh()->status);
        $this->assertEqualsWithDelta(15.0, (float) $second->fresh()->qty, 1e-6, 'Tag pengganti harus dipotong');
        $this->assertEqualsWithDelta(40.0, (float) $first->fresh()->qty, 1e-6, 'Tag lama sudah dikembalikan');
    }

    public function test_scan_that_already_deducted_stock_cannot_be_deleted(): void
    {
        $stock = $this->fgStock('TAG-DEL-DED-'.uniqid(), 40);
        $delivery = $this->makeDelivery($stock, 25);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6);

        $this->post(route('deliveries.qc.reject', $delivery), ['qc_notes' => 'Salah tag'])->assertRedirect();

        $scan = $delivery->scans()->where('scan_type', DeliveryScan::TYPE_TAG)->firstOrFail();

        $this->delete(route('deliveries.scans.destroy', [$delivery, $scan]))
            ->assertSessionHas('error');

        $this->assertNotNull($scan->fresh(), 'Scan ber-potongan tidak boleh terhapus');
        $this->assertEqualsWithDelta(15.0, (float) $stock->fresh()->qty, 1e-6, 'Stok tidak boleh berubah');
    }

    /** Scan satu troli dan satu tag FG lewat endpoint web (tahap pindah ke prep). */
    private function scanTrolley(Delivery $delivery, string $tag, string $trolleyCode = 'TRL-1'): void
    {
        $this->post(route('deliveries.scan', $delivery), ['code' => $trolleyCode])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => $tag])->assertRedirect();
    }

    /** OQC: tandai semua troli OK lalu nyatakan lolos. */
    private function passOqc(Delivery $delivery): void
    {
        $service = app(DeliveryService::class);

        foreach ($delivery->scans()->where('scan_type', DeliveryScan::TYPE_TROLLEY)->pluck('code') as $code) {
            $service->setTrolleyQc($delivery->fresh(), $code, Delivery::QC_PASSED, $this->admin->id);
        }

        $this->post(route('deliveries.qc.pass', $delivery))->assertRedirect();
    }

    /** Delivery yang sudah sampai tahap OQC lolos, siap submit. */
    private function qcPassedDelivery(PartStock $stock, float $qty, string $invoiceNo = 'INV/FLOW/001'): Delivery
    {
        $delivery = $this->makeDelivery($stock, $qty, $invoiceNo);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->passOqc($delivery);

        return $delivery->fresh();
    }

    /** Delivery yang sudah disubmit (dokumen terkunci). */
    private function releasedDelivery(PartStock $stock, float $qty, string $invoiceNo): Delivery
    {
        $delivery = $this->qcPassedDelivery($stock, $qty, $invoiceNo);

        $this->post(route('deliveries.release-ceisa', $delivery))->assertRedirect();

        $this->put(route('deliveries.documents.update', $delivery), [
            'pen_no' => 'PEN-1',
            'aju_no' => 'AJU-1',
            'invoice_no' => $invoiceNo,
        ])->assertRedirect();

        $this->post(route('deliveries.submit', $delivery))->assertRedirect();

        return $delivery->fresh();
    }

    /**
     * Dokumen lahir dari picking list, jadi test menyiapkan baris rencana
     * langsung (part + qty) tanpa tag.
     */
    private function makeDelivery(PartStock $stock, float $qty, ?string $invoiceNo = null): Delivery
    {
        $delivery = Delivery::create([
            'delivery_no' => Delivery::generateDeliveryNo(now()),
            'customer_id' => $this->customer->id,
            'delivery_date' => now()->toDateString(),
            'status' => Delivery::STATUS_DRAFT,
            'invoice_no' => $invoiceNo,
            'created_by' => $this->admin->id,
        ]);

        DeliveryItem::create([
            'delivery_id' => $delivery->id,
            'part_stock_id' => null,
            'part_id' => $stock->part_id,
            'tag' => null,
            'qty' => $qty,
            'qty_unit' => $stock->qty_unit,
            'sequence' => 1,
            'is_picked' => false,
        ]);

        return $delivery;
    }

    /**
     * Delivery draft yang troli dan tag FG-nya sudah tercatat, tanpa memicu
     * pemindahan otomatis — dipakai untuk menguji jalur moveToPreparation.
     */
    private function makeScannedDelivery(PartStock $stock, float $qty): Delivery
    {
        $delivery = $this->makeDelivery($stock, $qty);

        DeliveryScan::create([
            'delivery_id' => $delivery->id,
            'scan_type' => DeliveryScan::TYPE_TROLLEY,
            'code' => 'TRL-1',
            'scanned_at' => now(),
        ]);

        DeliveryScan::create([
            'delivery_id' => $delivery->id,
            'scan_type' => DeliveryScan::TYPE_TAG,
            'code' => strtoupper((string) $stock->tag),
            'part_stock_id' => $stock->id,
            'qty' => $qty,
            'scanned_at' => now(),
        ]);

        return $delivery->fresh();
    }

    public function test_packing_list_and_invoice_numbers_auto_generate_when_blank_and_respect_manual_save(): void
    {
        $stock = $this->fgStock('TAG-AUTO-'.uniqid(), 20);
        $delivery = $this->makeDelivery($stock, 10, null);
        $delivery->items()->firstOrFail()->update([
            'price' => 32245,
            'total_price' => 322450,
        ]);

        $this->scanTrolley($delivery, (string) $stock->tag);
        $this->passOqc($delivery);

        $this->get(route('deliveries.packing-list', $delivery))
            ->assertOk()
            ->assertSee('PACKING LIST')
            ->assertSee('001/GCI/F/');

        $this->get(route('deliveries.invoice', $delivery))
            ->assertOk()
            ->assertSee('COMMERCIAL')
            ->assertSee('001/GCI-ACC/F/')
            ->assertSee('32,245')
            ->assertSee('322,450');

        $fresh = $delivery->fresh();
        $this->assertMatchesRegularExpression('/^\d{3}\/GCI\/F\/[IVX]+\/\d{4}$/', (string) $fresh->packing_list_no);
        $this->assertMatchesRegularExpression('/^\d{3}\/GCI-ACC\/F\/[IVX]+\/\d{4}$/', (string) $fresh->invoice_no);

        // Simpan manual nomor & metadata dokumen sebelum CEISA dirilis tetap diizinkan.
        $this->put(route('deliveries.documents.update', $fresh), [
            'packing_list_no' => '041/GCI/F/XII/2026',
            'invoice_no' => '053/GCI-ACC/F/XII/2026',
            'lc_no' => 'LC-999',
            'lc_bank' => 'KEB HANA BANK',
            'port_of_loading' => 'TG. PRIOK',
            'carrier' => 'EVERGREEN',
            'document_remarks' => 'PRIORITAS KIRIM',
        ])->assertRedirect();

        $this->get(route('deliveries.invoice', $fresh))
            ->assertOk()
            ->assertSee('053/GCI-ACC/F/XII/2026')
            ->assertSee('LC-999')
            ->assertSee('KEB HANA BANK')
            ->assertSee('TG. PRIOK')
            ->assertSee('EVERGREEN')
            ->assertSee('PRIORITAS KIRIM');
    }

    public function test_packing_list_calculates_net_and_gross_weight_from_bound_trolley_weights(): void
    {
        $partA = $this->fgPart();
        $partA->update(['nett_weight' => 1.5]);

        $partB = Part::create([
            'part_number' => 'FG-SIBLING-'.uniqid(),
            'part_name' => 'REINFORCE,ASSEMBLY',
            'model' => 'OMEGA TEST',
            'part_type_id' => $partA->part_type_id,
            'uom' => 'PCS',
            'nett_weight' => 0.5,
            'is_active' => true,
        ]);

        Trolley::where('code', 'TRL-1')->update(['weight' => 50]);
        Trolley::create([
            'code' => 'TRL-2',
            'type' => 'external',
            'kind' => 'compbase',
            'weight' => 65,
            'is_active' => true,
        ]);

        $stockA = $this->fgStock('TAG-WA-'.uniqid(), 10);
        $stockB = PartStock::create([
            'part_id' => $partB->id,
            'tag' => 'TAG-WB-'.uniqid(),
            'qty' => 20,
            'qty_unit' => 'PCS',
            'location_code' => $this->machineLocation->code,
            'received_at' => now(),
        ]);

        $delivery = $this->makeDelivery($stockA, 10, '053/GCI-ACC/F/XII/2026');
        DeliveryItem::create([
            'delivery_id' => $delivery->id,
            'part_stock_id' => null,
            'part_id' => $partB->id,
            'tag' => null,
            'qty' => 20,
            'qty_unit' => 'PCS',
            'sequence' => 2,
            'is_picked' => false,
        ]);

        // Dua troli (50 Kg + 65 Kg = 115 Kg) diikat eksplisit ke partA; partB 0 troli.
        $this->post(route('deliveries.scan', $delivery), [
            'code' => 'TRL-1',
            'part_id' => $partA->id,
        ])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), [
            'code' => 'TRL-2',
            'part_id' => $partA->id,
        ])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $stockA->tag])->assertRedirect();
        $this->post(route('deliveries.scan', $delivery), ['code' => (string) $stockB->tag])->assertRedirect();

        $this->passOqc($delivery->fresh());

        $summary = app(DeliveryService::class)->documentSummary($delivery->fresh());
        $this->assertCount(2, $summary['rows']);

        $rowA = collect($summary['rows'])->firstWhere('part_id', $partA->id);
        $rowB = collect($summary['rows'])->firstWhere('part_id', $partB->id);

        $this->assertSame(2, $rowA['rack_count']);
        $this->assertEqualsWithDelta(15.0, $rowA['net_weight'], 0.01);
        $this->assertEqualsWithDelta(130.0, $rowA['gross_weight'], 0.01);

        $this->assertSame(0, $rowB['rack_count']);
        $this->assertEqualsWithDelta(10.0, $rowB['net_weight'], 0.01);
        $this->assertEqualsWithDelta(10.0, $rowB['gross_weight'], 0.01);

        $this->assertSame(2, $summary['totals']['racks']);
        $this->assertEqualsWithDelta(25.0, $summary['totals']['net_weight'], 0.01);
        $this->assertEqualsWithDelta(140.0, $summary['totals']['gross_weight'], 0.01);

        $this->get(route('deliveries.packing-list', $delivery))
            ->assertOk()
            ->assertSee('130.00')
            ->assertSee('140.00');
    }

    public function test_api_scan_binds_trolley_to_specific_part_and_exposes_weight(): void
    {
        $partA = $this->fgPart();
        $partB = Part::create([
            'part_number' => 'FG-API-B-'.uniqid(),
            'part_name' => 'PLATE ASSEMBLY,REAR',
            'model' => 'VT 12',
            'part_type_id' => $partA->part_type_id,
            'uom' => 'PCS',
            'is_active' => true,
        ]);
        $unrelated = Part::create([
            'part_number' => 'FG-API-OUT-'.uniqid(),
            'part_name' => 'OTHER PART',
            'model' => 'OTHER',
            'part_type_id' => $partA->part_type_id,
            'uom' => 'PCS',
            'is_active' => true,
        ]);

        Trolley::where('code', 'TRL-1')->update(['weight' => 57.5]);

        $stockA = $this->fgStock('TAG-AA-'.uniqid(), 10);
        $delivery = $this->makeDelivery($stockA, 10);
        DeliveryItem::create([
            'delivery_id' => $delivery->id,
            'part_stock_id' => null,
            'part_id' => $partB->id,
            'tag' => null,
            'qty' => 15,
            'qty_unit' => 'PCS',
            'sequence' => 2,
            'is_picked' => false,
        ]);

        $this->postJson("/api/deliveries/{$delivery->id}/scan", [
            'code' => 'TRL-1',
            'part_id' => $partB->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.part_id', $partB->id)
            ->assertJsonPath('data.context.trolleys.0.part_id', $partB->id)
            ->assertJsonPath('data.context.trolleys.0.part_number', $partB->part_number)
            ->assertJsonPath('data.context.trolleys.0.weight', 57.5);

        $this->postJson("/api/deliveries/{$delivery->id}/scan", [
            'code' => 'TRL-1',
            'part_id' => $unrelated->id,
        ])->assertStatus(422);
    }
}
