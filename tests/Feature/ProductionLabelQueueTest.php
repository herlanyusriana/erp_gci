<?php

namespace Tests\Feature;

use App\Models\Part;
use App\Models\ProductionResult;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderConsumption;
use App\Models\WorkOrderItem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductionLabelQueueTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private WorkOrder $wo;

    private Part $part;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);

        $this->part = Part::where('part_number', 'PINCB01')->firstOrFail();
        $this->wo = WorkOrder::create([
            'wo_no' => 'WO-LBL-'.uniqid(),
            'part_id' => Part::where('part_number', 'AAN30056405')->value('id'),
            'qty' => 1000,
            'status' => 'in_progress',
        ]);
    }

    private function woItemId(): int
    {
        return (int) WorkOrderItem::firstOrCreate(
            [
                'work_order_id' => $this->wo->id,
                'parent_part_id' => $this->part->id,
                'sequence' => 99,
            ],
            [
                'child_part_name' => 'COIL',
                'uom_rm' => 'KGM',
                'qty_required' => 1000,
                'qty_consumed' => 0,
                'source' => 'Vendor',
            ],
        )->id;
    }

    private function makeResult(float $good, float $reject, string $status = 'pending', bool $backfilled = false): ProductionResult
    {
        return ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->part->id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'is_backfilled' => $backfilled,
            'label_status' => $status,
            'qty_good' => $good,
            'qty_reject' => $reject,
            'uom' => 'PCS',
        ]);
    }

    public function test_queue_lists_reports_waiting_for_a_label(): void
    {
        $this->makeResult(500, 12);
        $this->makeResult(300, 0, status: 'delivered');

        // Default menampilkan seluruh baris hari itu agar data yang sudah
        // pernah dibuka cetak tidak mendadak hilang dari pandangan pengguna.
        $this->get(route('production-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/Label/Index')
                ->has('rows', 2));

        $this->get(route('production-labels.index', ['status' => 'pending']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.wo_no', $this->wo->wo_no)
                ->where('rows.0.qty_good', 500)
                ->where('rows.0.label_status', 'pending'));
    }

    public function test_queue_can_filter_by_label_status(): void
    {
        $this->makeResult(500, 12);
        $this->makeResult(300, 0, status: 'delivered');

        $this->get(route('production-labels.index', ['status' => 'delivered']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('rows', 1));
    }

    public function test_queue_marks_a_backfilled_period(): void
    {
        $this->makeResult(100, 5, backfilled: true);

        $this->get(route('production-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.0.is_backfilled', true)
                ->where('rows.0.period_label', '07:30 - 08:30'));
    }

    public function test_printing_good_moves_status_to_printed(): void
    {
        $result = $this->makeResult(500, 12);

        $this->get(route('production-labels.print', [$result, 'good']))
            ->assertOk()
            ->assertSee('LABEL WIP')
            ->assertSee($this->wo->wo_no)
            ->assertSee('TAG:')
            ->assertSee('QUANTITY (PCS - BOX)')
            ->assertSee('window.print()', false);

        $this->assertSame('printed', $result->fresh()->label_status);
    }

    public function test_printing_ng_also_moves_status_to_printed(): void
    {
        $result = $this->makeResult(500, 12);

        $this->get(route('production-labels.print', [$result, 'ng']))->assertOk();

        $this->assertSame('printed', $result->fresh()->label_status);
    }

    public function test_printing_is_rejected_when_that_side_has_no_quantity(): void
    {
        $result = $this->makeResult(500, 0);

        $this->get(route('production-labels.print', [$result, 'ng']))->assertNotFound();

        $this->assertSame('pending', $result->fresh()->label_status);
    }

    public function test_printing_an_unknown_kind_is_rejected(): void
    {
        $result = $this->makeResult(500, 12);

        $this->get(route('production-labels.print', [$result, 'other']))->assertNotFound();
    }

    public function test_marking_delivered_moves_status_from_printed_to_delivered(): void
    {
        $result = $this->makeResult(500, 12, status: 'printed');

        $this->post(route('production-labels.deliver', $result))->assertRedirect();

        $this->assertSame('delivered', $result->fresh()->label_status);
    }

    public function test_a_pending_label_cannot_be_marked_delivered_before_printing(): void
    {
        $result = $this->makeResult(500, 12);

        $this->post(route('production-labels.deliver', $result))->assertSessionHasErrors('label_status');

        $this->assertSame('pending', $result->fresh()->label_status);
    }

    public function test_label_lists_every_invoice_consumed_by_the_period(): void
    {
        $result = $this->makeResult(352, 0);

        WorkOrderConsumption::create([
            'work_order_id' => $this->wo->id, 'work_order_item_id' => $this->woItemId(),
            'part_stock_id' => 1, 'part_id' => $this->part->id,
            'qty' => 260, 'uom' => 'KGM',
            'invoice_no' => 'HCGCI 26-0901', 'supplier_name' => 'YONGXIN METAL',
            'production_result_id' => $result->id,
        ]);
        WorkOrderConsumption::create([
            'work_order_id' => $this->wo->id, 'work_order_item_id' => $this->woItemId(),
            'part_stock_id' => 2, 'part_id' => $this->part->id,
            'qty' => 92, 'uom' => 'KGM',
            'invoice_no' => 'HCGCI 26-0902', 'supplier_name' => 'TAIZHOU',
            'production_result_id' => $result->id,
        ]);

        $this->get(route('production-labels.print', [$result, 'good']))
            ->assertOk()
            ->assertSee('HCGCI 26-0901')
            ->assertSee('HCGCI 26-0902');
    }

    public function test_label_shows_a_single_invoice_without_listing_when_only_one_source(): void
    {
        $result = $this->makeResult(120, 0);

        WorkOrderConsumption::create([
            'work_order_id' => $this->wo->id, 'work_order_item_id' => $this->woItemId(),
            'part_stock_id' => 1, 'part_id' => $this->part->id,
            'qty' => 120, 'uom' => 'KGM',
            'invoice_no' => 'HCGCI 26-0901', 'supplier_name' => 'YONGXIN METAL',
            'production_result_id' => $result->id,
        ]);

        $this->get(route('production-labels.print', [$result, 'good']))
            ->assertOk()
            ->assertSee('HCGCI 26-0901')
            ->assertDontSee('SUMBER:');
    }

    public function test_queue_requires_permission(): void
    {
        $stranger = User::create([
            'name' => 'No Role',
            'email' => 'norole-'.uniqid().'@example.test',
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $this->actingAs($stranger);

        $this->get(route('production-labels.index'))->assertForbidden();
    }

    public function test_multi_container_printing_generates_numbered_label_sheets(): void
    {
        $result = $this->makeResult(352, 0);

        // 352 pcs kemasan BOX @ 100 dengan sisa dicetak sekarang -> 4 label
        $this->get(route('production-labels.print', [
            'result' => $result,
            'kind' => 'good',
            'packing_type' => 'BOX',
            'packing_qty' => 100,
            'defer_remainder' => false,
        ]))
            ->assertOk()
            ->assertSee('LABEL 1 / 4')
            ->assertSee('LABEL 2 / 4')
            ->assertSee('LABEL 3 / 4')
            ->assertSee('LABEL 4 / 4')
            ->assertSee('QUANTITY (PCS - BOX)');
    }

    public function test_deferring_remainder_records_carry_over_qty_and_prints_only_full_packs(): void
    {
        $result = $this->makeResult(352, 0);

        // 352 pcs kemasan BOX @ 100 dengan sisa ditunda -> hanya 3 label @ 100
        $this->get(route('production-labels.print', [
            'result' => $result,
            'kind' => 'good',
            'packing_type' => 'BOX',
            'packing_qty' => 100,
            'defer_remainder' => true,
        ]))
            ->assertOk()
            ->assertSee('LABEL 1 / 3')
            ->assertSee('LABEL 3 / 3')
            ->assertDontSee('LABEL 4 /');

        $this->assertEqualsWithDelta(52.0, (float) $result->fresh()->label_carried_over_qty, 0.001);
    }

    public function test_next_period_absorbs_carried_over_qty_from_previous_period(): void
    {
        $p1 = $this->makeResult(352, 0);
        $p1->update(['label_carried_over_qty' => 52]);

        $p2 = $this->makeResult(248, 0);

        // Periode 2 (248 pcs) menyerap sisa 52 pcs dari periode 1 -> total 300 pcs @ 100 = 3 label pas
        $this->get(route('production-labels.print', [
            'result' => $p2,
            'kind' => 'good',
            'packing_type' => 'BOX',
            'packing_qty' => 100,
        ]))
            ->assertOk()
            ->assertSee('LABEL 1 / 3')
            ->assertSee('LABEL 3 / 3')
            ->assertSee('100');

        $this->assertEqualsWithDelta(0.0, (float) $p1->fresh()->label_carried_over_qty, 0.001);
        $this->assertSame($p1->id, $p2->fresh()->label_carry_over_source_id);
    }

    public function test_accumulated_ng_prints_total_rejects_across_periods(): void
    {
        $this->makeResult(100, 3);
        $this->makeResult(120, 5);

        $this->get(route('production-labels.print-accumulated-ng', [
            'date' => now()->toDateString(),
            'work_order_id' => $this->wo->id,
        ]))
            ->assertOk()
            ->assertSee('LABEL WIP (NG)')
            ->assertSee('AKUMULASI NG')
            ->assertSee('8'); // 3 + 5
    }

    public function test_queue_provides_operator_list_from_users(): void
    {
        $this->get(route('production-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('operators')
                ->where('operators', fn ($ops) => collect($ops)->contains('name', 'SUHARJA')));
    }

    public function test_printing_uses_selected_operator_name(): void
    {
        $result = $this->makeResult(100, 0);

        $this->get(route('production-labels.print', [
            'result' => $result,
            'kind' => 'good',
            'operator_name' => 'SUHARJA',
        ]))
            ->assertOk()
            ->assertSee('OPERATOR: SUHARJA');
    }

    public function test_final_step_prints_a_finish_good_label(): void
    {
        $result = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            // Proses terakhir: output adalah part FG milik WO.
            'parent_part_id' => $this->wo->part_id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'label_status' => 'pending',
            'qty_good' => 100,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);

        $this->get(route('production-labels.print', [$result, 'good']))
            ->assertOk()
            ->assertSee('LABEL FINISH GOOD')
            ->assertDontSee('LABEL WIP')
            ->assertSee($this->wo->wo_no)
            ->assertSee('QUANTITY (PCS - BOX)');
    }

    public function test_label_only_shows_invoice_and_tag_of_the_main_material(): void
    {
        $result = $this->makeResult(100, 0);

        $auxItem = WorkOrderItem::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->part->id,
            'sequence' => 100,
            'child_part_name' => 'OPP TAPE',
            'uom_rm' => 'ROLL',
            'qty_required' => 10,
            'qty_consumed' => 0,
        ]);

        WorkOrderConsumption::create([
            'work_order_id' => $this->wo->id, 'work_order_item_id' => $this->woItemId(),
            'part_id' => $this->part->id,
            'qty' => 260, 'uom' => 'KGM',
            'invoice_no' => 'INV-MAIN-1', 'supplier_name' => 'MAIN SUPPLIER',
            'source_tag' => 'TAG-MAIN-1',
            'production_result_id' => $result->id,
        ]);
        WorkOrderConsumption::create([
            'work_order_id' => $this->wo->id, 'work_order_item_id' => $auxItem->id,
            'part_id' => $this->part->id,
            'qty' => 5, 'uom' => 'ROLL',
            'invoice_no' => 'INV-OPP-9', 'supplier_name' => 'TAPE SUPPLIER',
            'source_tag' => 'TAG-OPP-9',
            'production_result_id' => $result->id,
        ]);

        $this->get(route('production-labels.print', [$result, 'good']))
            ->assertOk()
            ->assertSee('INV-MAIN-1')
            ->assertSee('TAG-MAIN-1')
            ->assertDontSee('INV-OPP-9')
            ->assertDontSee('TAG-OPP-9');
    }

    public function test_deferring_below_capacity_saves_carry_over_without_printing_and_survives_reprint(): void
    {
        $p1 = $this->makeResult(40, 0);
        $p2 = $this->makeResult(60, 0);
        $p3 = $this->makeResult(50, 0);

        $this->post(route('production-labels.defer'), [
            'result_ids' => [$p1->id],
            'packing_type' => 'BOX',
            'packing_qty' => 100,
        ])->assertRedirect();

        $p1->refresh();
        $this->assertEqualsWithDelta(40.0, (float) $p1->label_carried_over_qty, 0.001);
        $this->assertSame('pending', $p1->label_status);

        // Hanya periode pending pertama berikutnya (P2) yang mendapat pratinjau carry-over, bukan P3.
        $this->get(route('production-labels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 3)
                ->where('rows.1.id', $p2->id)
                ->where('rows.1.carry_over_in', 40)
                ->where('rows.2.id', $p3->id)
                ->where('rows.2.carry_over_in', 0));

        // Cetak P2 menyerap sisa P1 (40 + 60 = 100 PCS -> 1 box pas) & mengubah P1 jadi printed.
        $this->get(route('production-labels.print', [
            'result' => $p2,
            'kind' => 'good',
            'packing_type' => 'BOX',
            'packing_qty' => 100,
        ]))
            ->assertOk()
            ->assertSee('LABEL 1 / 1')
            ->assertDontSee('LABEL 2 /')
            ->assertSee('100')
            ->assertSee('2 PERIODE');

        $this->assertEqualsWithDelta(0.0, (float) $p1->fresh()->label_carried_over_qty, 0.001);
        $this->assertSame('printed', $p1->fresh()->label_status);
        $this->assertSame('printed', $p2->fresh()->label_status);
        $this->assertEqualsWithDelta(40.0, (float) $p2->fresh()->label_carry_over_qty_in, 0.001);
        $this->assertSame([$p1->id, $p2->id], $p2->fresh()->label_source_result_ids);

        // Cetak ulang P2 tetap menjaga angka 100 (carry-over tidak hilang).
        $this->get(route('production-labels.print', [
            'result' => $p2,
            'kind' => 'good',
            'packing_type' => 'BOX',
            'packing_qty' => 100,
        ]))
            ->assertOk()
            ->assertSee('LABEL 1 / 1')
            ->assertSee('100');
    }

    public function test_batch_printing_combines_fg_periods_across_dates_and_defers_remainder(): void
    {
        $yesterday = now()->subDay()->toDateString();
        $today = now()->toDateString();

        $r1 = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->wo->part_id,
            'result_date' => $yesterday,
            'shift' => '3',
            'period_start' => '23:30',
            'period_end' => '00:30',
            'label_status' => 'pending',
            'qty_good' => 40,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);
        $r2 = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->wo->part_id,
            'result_date' => $today,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'label_status' => 'pending',
            'qty_good' => 60,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);
        $r3 = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->wo->part_id,
            'result_date' => $today,
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'label_status' => 'pending',
            'qty_good' => 30,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);

        // Rentang tanggal from-to + filter FG menampilkan ketiga periode lintas hari.
        $this->get(route('production-labels.index', [
            'from' => $yesterday,
            'to' => $today,
            'part_type' => 'FG',
        ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('rows', 3));

        // Gabung 40 + 60 + 30 = 130 PCS @ 100, tunda sisa 30 -> 1 label @ 100 PCS.
        $this->get(route('production-labels.print-batch', [
            'result_ids' => "{$r1->id},{$r2->id},{$r3->id}",
            'packing_type' => 'BOX',
            'packing_qty' => 100,
            'defer_remainder' => true,
        ]))
            ->assertOk()
            ->assertSee('LABEL FINISH GOOD')
            ->assertSee('LABEL 1 / 1')
            ->assertSee('3 PERIODE')
            ->assertSee('100');

        $this->assertSame('printed', $r1->fresh()->label_status);
        $this->assertSame('printed', $r2->fresh()->label_status);
        $this->assertSame('printed', $r3->fresh()->label_status);
        $this->assertEqualsWithDelta(0.0, (float) $r1->fresh()->label_carried_over_qty, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $r2->fresh()->label_carried_over_qty, 0.001);
        $this->assertEqualsWithDelta(30.0, (float) $r3->fresh()->label_carried_over_qty, 0.001);
        $this->assertSame([$r1->id, $r2->id, $r3->id], $r3->fresh()->label_source_result_ids);
    }

    public function test_batch_print_of_partial_printed_carry_over_uses_remaining_qty_only(): void
    {
        $r1 = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->wo->part_id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'label_status' => 'printed',
            'label_carried_over_qty' => 52,
            'qty_good' => 352,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);
        $r2 = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->wo->part_id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'label_status' => 'pending',
            'qty_good' => 48,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);

        // R1 (printed, sisa 52) + R2 (48) = 100 PCS -> 1 label, bukan 400 PCS.
        $this->get(route('production-labels.print-batch', [
            'result_ids' => "{$r1->id},{$r2->id}",
            'packing_type' => 'BOX',
            'packing_qty' => 100,
        ]))
            ->assertOk()
            ->assertSee('LABEL 1 / 1')
            ->assertDontSee('LABEL 2 /')
            ->assertSee('100');

        $this->assertEqualsWithDelta(0.0, (float) $r1->fresh()->label_carried_over_qty, 0.001);
        $this->assertSame('printed', $r2->fresh()->label_status);
    }

    public function test_batch_print_rejects_mixing_different_parts(): void
    {
        $wip = $this->makeResult(40, 0);
        $fg = ProductionResult::create([
            'work_order_id' => $this->wo->id,
            'parent_part_id' => $this->wo->part_id,
            'result_date' => now()->toDateString(),
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'label_status' => 'pending',
            'qty_good' => 60,
            'qty_reject' => 0,
            'uom' => 'PCS',
        ]);

        $this->get(route('production-labels.print-batch', [
            'result_ids' => "{$wip->id},{$fg->id}",
            'packing_type' => 'BOX',
            'packing_qty' => 100,
        ]))->assertSessionHasErrors('result_ids');
    }
}
