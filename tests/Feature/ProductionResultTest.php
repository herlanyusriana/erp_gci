<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueItem;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\ProductionResult;
use App\Models\ProductionWipReceipt;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderConsumption;
use App\Models\WorkOrderItem;
use App\Models\WorkOrderMaterialBooking;
use App\Services\ProductionReceiptService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfInterceptor;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductionResultTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfInterceptor::class);
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());
    }

    private function releasedWorkOrder(bool $receive = true): WorkOrder
    {
        $fg = Part::where('part_number', 'AAN30056405')->firstOrFail();

        $this->post(route('work-orders.store'), [
            'part_id' => $fg->id,
            'qty' => 10,
            'planned_date' => now()->toDateString(),
        ])->assertRedirect();

        $wo = WorkOrder::latest('id')->firstOrFail();

        foreach ([
            'CBKG07256C' => ['KGM', 20],
            '4000W4A003A' => ['PCS', 20],
            'PINCB01' => ['PCS', 80],
            '5040JA3071C' => ['PCS', 80],
        ] as $pn => $d) {
            PartStock::create([
                'part_id' => Part::where('part_number', $pn)->value('id'),
                'tag' => 'R-'.$pn, 'qty' => $d[1], 'qty_unit' => $d[0], 'received_at' => now(),
            ]);
        }

        $this->post(route('work-orders.release', $wo))->assertRedirect();

        if ($receive) {
            $this->receiveMaterials($wo);
        }

        return $wo->fresh();
    }

    private function receiveMaterials(WorkOrder $wo): void
    {
        $issue = MaterialIssue::create(['issue_no' => 'MI-RESULT-'.uniqid(), 'work_order_id' => $wo->id, 'issue_date' => now(), 'status' => 'posted']);
        foreach (WorkOrderMaterialBooking::where('work_order_id', $wo->id)->where('status', 'booked')->get() as $booking) {
            $row = $wo->items()->findOrFail($booking->work_order_item_id);
            $machineId = $wo->items()->where('parent_part_id', $row->parent_part_id)->first()->machine_id;
            if ($machineId === null) {
                $machineId = Machine::where('is_active', true)->value('id');
                $wo->items()->where('parent_part_id', $row->parent_part_id)->update(['machine_id' => $machineId]);
            }
            $item = MaterialIssueItem::create([
                'material_issue_id' => $issue->id, 'work_order_item_id' => $row->id,
                'part_id' => $booking->part_id, 'part_stock_id' => $booking->part_stock_id,
                'tag' => $booking->tag, 'qty' => $booking->qty, 'uom' => $booking->uom,
            ]);
            app(ProductionReceiptService::class)->confirm(null, $machineId, materialIssueItemId: $item->id);
        }
    }

    private function stepIds(WorkOrder $wo): Collection
    {
        return $wo->items()
            ->get()
            ->groupBy('parent_part_id')
            ->map(fn ($rows) => $rows->sortBy('sequence')->first())
            ->sortBy(fn ($r) => [$r->sequence ?? 0, $r->id])
            ->map(fn ($r) => ['parent_part_id' => (int) $r->parent_part_id, 'step' => $r])
            ->values();
    }

    public function test_results_index_lists_running_work_orders(): void
    {
        $wo = $this->releasedWorkOrder();

        $this->get(route('production-results.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/Result/Index')
                ->where('workOrders.data', fn ($list) => collect($list)->pluck('id')->contains($wo->id)));
    }

    public function test_create_page_renders_for_released_work_order(): void
    {
        $wo = $this->releasedWorkOrder();

        $this->get(route('production-results.create', $wo))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/Result/Create')
                ->where('workOrder.id', $wo->id));
    }

    public function test_create_page_only_calls_existing_route_names(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Production/Result/Create.vue'));
        $this->assertNotFalse($source);

        preg_match_all("/route\(\s*['\"]([^'\"]+)['\"]/", $source, $matches);

        $this->assertNotEmpty($matches[1], 'Create.vue should call route() with literal names.');

        foreach (array_unique($matches[1]) as $name) {
            $this->assertTrue(Route::has($name), "Route name [{$name}] used by Create.vue does not exist.");
        }
    }

    public function test_report_step_posts_wip_output(): void
    {
        $wo = $this->releasedWorkOrder();
        $steps = $this->stepIds($wo);

        // Step pertama: WIP1 ← RM (tidak konsumsi WIP).
        $first = $steps->first()['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 10,
        ])->assertRedirect();

        $this->assertDatabaseHas('production_results', [
            'work_order_id' => $wo->id,
            'parent_part_id' => $first,
            'qty_good' => 10,
        ]);

        // Output WIP1 masuk stok.
        $wipStock = PartStock::where('part_id', $first)->where('qty', '>', 0)->sum('qty');
        $this->assertEqualsWithDelta(10.0, (float) $wipStock, 0.001);
    }

    public function test_delete_result_reverses_output_and_soft_deletes_row(): void
    {
        $wo = $this->releasedWorkOrder();
        $first = $this->stepIds($wo)->first()['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 10,
        ])->assertSessionHasNoErrors();

        $result = $wo->results()->latest('id')->firstOrFail();

        $this->delete(route('production-results.destroy', [$wo, $result]))
            ->assertRedirect(route('production-results.create', $wo))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('production_results', ['id' => $result->id]);
        $this->assertEqualsWithDelta(0.0, (float) PartStock::where('part_id', $first)->sum('qty'), 0.001);
    }

    public function test_reporting_step_without_previous_wip_is_rejected(): void
    {
        $wo = $this->releasedWorkOrder();
        $steps = $this->stepIds($wo);

        // Step kedua butuh WIP1 yang belum diproduksi.
        $second = $steps[1]['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $second,
            'qty_good' => 5,
        ])->assertSessionHasErrors('qty_good');
    }

    public function test_full_sequence_produces_fg(): void
    {
        $wo = $this->releasedWorkOrder();
        $steps = $this->stepIds($wo);

        foreach ($steps as $row) {
            $this->post(route('production-results.store', $wo), [
                'parent_part_id' => $row['parent_part_id'],
                'qty_good' => 10,
            ])->assertSessionHasNoErrors();

            // Terima WIP di mesin proses berikutnya sebelum melapor step lanjutan.
            $latestResult = ProductionResult::where('work_order_id', $wo->id)
                ->where('parent_part_id', $row['parent_part_id'])
                ->latest('id')
                ->first();
            $nextItem = $wo->items()->where('child_part_id', $row['parent_part_id'])->first();
            if ($latestResult !== null && $nextItem !== null && $nextItem->machine_id !== null) {
                ProductionWipReceipt::create([
                    'production_result_id' => $latestResult->id,
                    'part_stock_id' => $latestResult->output_part_stock_id,
                    'work_order_id' => $wo->id,
                    'part_id' => $row['parent_part_id'],
                    'source_machine_id' => $latestResult->machine_id,
                    'target_machine_id' => $nextItem->machine_id,
                    'qty' => 10,
                    'qty_consumed' => 0,
                    'uom' => $latestResult->uom ?: 'PCS',
                    'is_rollover' => false,
                    'received_at' => now(),
                ]);
            }
        }

        $fgStock = PartStock::where('part_id', $wo->part_id)->where('qty', '>', 0)->sum('qty');
        $this->assertEqualsWithDelta(10.0, (float) $fgStock, 0.001);

        // Complete tanpa kekurangan.
        $this->post(route('work-orders.complete', $wo))->assertSessionHas('success');
    }

    public function test_release_books_stock_and_result_consumes_it(): void
    {
        $wo = $this->releasedWorkOrder(false);
        $rmId = (int) Part::where('part_number', 'CBKG07256C')->value('id');

        // Setelah release: stok fisik utuh, hanya di-book, belum ada konsumsi.
        $this->assertEqualsWithDelta(20.0, (float) PartStock::where('part_id', $rmId)->sum('qty'), 0.001);
        $this->assertGreaterThan(0.0, (float) WorkOrderMaterialBooking::where('work_order_id', $wo->id)->where('status', 'booked')->sum('qty'));
        $this->assertSame(0, $wo->consumptions()->count());

        $this->receiveMaterials($wo);
        $warehouseAfterReceipt = (float) PartStock::where('part_id', $rmId)->sum('qty');
        $first = $this->stepIds($wo)->first()['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 10,
        ])->assertSessionHasNoErrors();

        $this->assertLessThan(20.0, (float) PartStock::where('part_id', $rmId)->sum('qty'));
        $this->assertEqualsWithDelta($warehouseAfterReceipt, (float) PartStock::where('part_id', $rmId)->sum('qty'), 0.001);
        $this->assertGreaterThan(0, $wo->consumptions()->count());
        $this->assertSame(
            0.0,
            (float) WorkOrderMaterialBooking::where('work_order_id', $wo->id)
                ->where('part_id', $rmId)->where('status', 'booked')->sum('qty'),
        );
        $this->assertDatabaseHas('work_order_material_bookings', [
            'work_order_id' => $wo->id,
            'part_id' => $rmId,
            'status' => 'transferred',
        ]);
    }

    public function test_reject_qty_consumes_input_material_while_only_good_qty_is_output(): void
    {
        $wo = $this->releasedWorkOrder();
        $rmId = (int) Part::where('part_number', 'CBKG07256C')->value('id');
        $firstStep = $this->stepIds($wo)->first();
        $first = $firstStep['parent_part_id'];
        $unitNeed = (float) $firstStep['step']->child_qty;
        $stockBefore = (float) PartStock::where('part_id', $rmId)->sum('qty');

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 9,
            'qty_reject' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta($stockBefore, (float) PartStock::where('part_id', $rmId)->sum('qty'), 0.001);
        $this->assertEqualsWithDelta(10 * $unitNeed, (float) ProductionMaterialReceipt::where('work_order_id', $wo->id)->where('part_id', $rmId)->sum('qty_consumed'), 0.001);
        $this->assertSame(
            0.0,
            (float) WorkOrderMaterialBooking::where('work_order_id', $wo->id)
                ->where('part_id', $rmId)->where('status', 'booked')->sum('qty'),
        );

        // Hanya hasil good yang diposting sebagai output; WO masih menyisakan 1 good unit.
        $this->assertEqualsWithDelta(9.0, (float) PartStock::where('part_id', $first)->sum('qty'), 0.001);
    }

    public function test_report_rejects_over_production(): void
    {
        $wo = $this->releasedWorkOrder();
        $first = $this->stepIds($wo)->first()['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 10,
        ])->assertSessionHasNoErrors();

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 1,
        ])->assertSessionHasErrors('qty_good');
    }

    public function test_tpl_press_line_reports_final_wip_directly_consuming_raw_material(): void
    {
        $wo = $this->releasedWorkOrder(true);
        $wip5 = Part::where('part_number', 'AAN30056405-WIP5')->firstOrFail();
        $rmId = (int) Part::where('part_number', 'CBKG07256C')->value('id');

        // Belum ada laporan WIP1, WIP2, WIP3, maupun WIP4.
        // Di mesin TPL KUKIL, operator langsung melapor WIP5 (final WIP).
        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $wip5->id,
            'qty_good' => 8,
            'qty_reject' => 2,
        ])->assertSessionHasNoErrors();

        // Hasil produksi WIP5 tersimpan
        $this->assertDatabaseHas('production_results', [
            'work_order_id' => $wo->id,
            'parent_part_id' => $wip5->id,
            'qty_good' => 8,
            'qty_reject' => 2,
        ]);

        // Stok fisik langsung tercipta untuk WIP5 sebesar 8 pcs
        $wip5Stock = (float) PartStock::where('part_id', $wip5->id)->where('qty', '>', 0)->sum('qty');
        $this->assertEqualsWithDelta(8.0, $wip5Stock, 0.001);

        // Intermediate WIP (WIP1..WIP4) TIDAK memiliki stok fisik sama sekali
        foreach (['AAN30056405-WIP1', 'AAN30056405-WIP2', 'AAN30056405-WIP3', 'AAN30056405-WIP4'] as $pn) {
            $wipId = Part::where('part_number', $pn)->value('id');
            $stock = (float) PartStock::where('part_id', $wipId)->where('qty', '>', 0)->sum('qty');
            $this->assertEqualsWithDelta(0.0, $stock, 0.001);
        }

        // Raw Material (CBKG07256C) di mesin TPL terpotong sebesar (8+2) * 1.09 = 10.9 KG
        $consumed = (float) ProductionMaterialReceipt::where('work_order_id', $wo->id)
            ->where('part_id', $rmId)->sum('qty_consumed');
        $this->assertEqualsWithDelta(10.9, $consumed, 0.001);
    }

    public function test_consumption_records_the_source_invoice_for_traceability(): void
    {
        $wo = $this->releasedWorkOrder(true);

        // Beri invoice pada semua penerimaan material di mesin.
        ProductionMaterialReceipt::where('work_order_id', $wo->id)->update([
            'invoice' => 'HCGCI 26-0901',
            'supplier' => 'YONGXIN METAL',
        ]);

        $first = $this->stepIds($wo)->first()['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 10,
        ])->assertSessionHasNoErrors();

        $consumptions = WorkOrderConsumption::where('work_order_id', $wo->id)->get();

        $this->assertNotEmpty($consumptions);
        foreach ($consumptions as $row) {
            $this->assertSame('HCGCI 26-0901', $row->invoice_no);
            $this->assertSame('YONGXIN METAL', $row->supplier_name);
            $this->assertNotNull($row->source_tag);
        }
    }

    public function test_consuming_wip_step_ignores_uom_rm_mismatch_in_bom(): void
    {
        $wo = $this->releasedWorkOrder(true);
        $steps = $this->stepIds($wo);

        $wip1 = $steps[0]['parent_part_id'];
        $wip2 = $steps[1]['parent_part_id'];

        // Lapor step 1 -> menghasilkan stok WIP1 bersatuan PCS
        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $wip1,
            'qty_good' => 10,
        ])->assertSessionHasNoErrors();

        // Sengaja ubah uom_rm pada item step 2 menjadi 'SHEET' (simulasi ketidaksesuaian data legacy)
        $step2Item = $wo->items()->where('parent_part_id', $wip2)->where('child_part_id', $wip1)->firstOrFail();
        $step2Item->update(['uom_rm' => 'SHEET']);

        $wip1Result = ProductionResult::where('work_order_id', $wo->id)
            ->where('parent_part_id', $wip1)
            ->latest('id')
            ->firstOrFail();
        ProductionWipReceipt::create([
            'production_result_id' => $wip1Result->id,
            'part_stock_id' => $wip1Result->output_part_stock_id,
            'work_order_id' => $wo->id,
            'part_id' => $wip1,
            'source_machine_id' => $wip1Result->machine_id,
            'target_machine_id' => $step2Item->machine_id,
            'qty' => 10,
            'qty_consumed' => 0,
            'uom' => 'PCS',
            'is_rollover' => false,
            'received_at' => now(),
        ]);

        // Lapor step 2: harus sukses mengonsumsi WIP1 (PCS) tanpa melempar error UOM mismatch
        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $wip2,
            'qty_good' => 10,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('production_results', [
            'work_order_id' => $wo->id,
            'parent_part_id' => $wip2,
            'qty_good' => 10,
        ]);
    }

    public function test_reject_only_report_is_saved_consumes_material_and_can_be_reversed(): void
    {
        $wo = $this->releasedWorkOrder();
        $rmId = (int) Part::where('part_number', 'CBKG07256C')->value('id');
        $firstStep = $this->stepIds($wo)->first();
        $first = $firstStep['parent_part_id'];
        $unitNeed = (float) $firstStep['step']->child_qty;

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 0,
            'qty_reject' => 5,
        ])->assertSessionHasNoErrors();

        $result = $wo->results()->latest('id')->firstOrFail();
        $this->assertSame(0.0, (float) $result->qty_good);
        $this->assertSame(5.0, (float) $result->qty_reject);
        // Tanpa good tidak ada output, jadi tidak ada baris stok ber-qty 0.
        $this->assertNull($result->output_part_stock_id);
        $this->assertEqualsWithDelta(0.0, (float) PartStock::where('part_id', $first)->sum('qty'), 0.001);
        // Material tetap terpakai sebesar reject.
        $this->assertEqualsWithDelta(
            5 * $unitNeed,
            (float) ProductionMaterialReceipt::where('work_order_id', $wo->id)->where('part_id', $rmId)->sum('qty_consumed'),
            0.001,
        );

        // Laporan reject saja tetap bisa dibatalkan.
        $this->delete(route('production-results.destroy', [$wo, $result]))
            ->assertRedirect(route('production-results.create', $wo));

        $this->assertSoftDeleted('production_results', ['id' => $result->id]);
        $this->assertEqualsWithDelta(
            0.0,
            (float) ProductionMaterialReceipt::where('work_order_id', $wo->id)->where('part_id', $rmId)->sum('qty_consumed'),
            0.001,
        );
    }

    public function test_report_rejects_a_result_with_neither_good_nor_reject(): void
    {
        $wo = $this->releasedWorkOrder();
        $first = $this->stepIds($wo)->first()['parent_part_id'];

        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 0,
            'qty_reject' => 0,
        ])->assertSessionHasErrors('qty_good');

        $this->assertSame(0, $wo->results()->count());
    }

    public function test_report_rejects_good_plus_reject_above_the_work_order_qty(): void
    {
        $wo = $this->releasedWorkOrder();
        $first = $this->stepIds($wo)->first()['parent_part_id'];

        // WO berisi 10; satu laporan 8 + 3 sudah mustahil.
        $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $first,
            'qty_good' => 8,
            'qty_reject' => 3,
        ])->assertSessionHasErrors('qty_reject');

        $this->assertSame(0, $wo->results()->count());
    }

    public function test_api_report_with_the_same_key_creates_one_row_and_one_output(): void
    {
        $wo = $this->releasedWorkOrder();
        $first = $this->stepIds($wo)->first()['parent_part_id'];
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail(), 'sanctum');

        $payload = [
            'parent_part_id' => $first,
            'qty_good' => 10,
            'idempotency_key' => 'result-key-'.uniqid(),
        ];

        $created = $this->postJson("/api/work-orders/{$wo->id}/results", $payload)->assertOk();

        // Retry setelah timeout: baris yang sama dikembalikan, bukan baris baru.
        $this->postJson("/api/work-orders/{$wo->id}/results", $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $created->json('data.id'));

        $this->assertSame(1, ProductionResult::where('work_order_id', $wo->id)->count());
        // Output WIP hanya diposting sekali.
        $this->assertEqualsWithDelta(10.0, (float) PartStock::where('part_id', $first)->sum('qty'), 0.001);
    }

    public function test_api_report_with_different_keys_creates_two_rows(): void
    {
        $wo = $this->releasedWorkOrder();
        $first = $this->stepIds($wo)->first()['parent_part_id'];
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail(), 'sanctum');

        foreach (['a', 'b'] as $suffix) {
            $this->postJson("/api/work-orders/{$wo->id}/results", [
                'parent_part_id' => $first,
                'qty_good' => 5,
                'idempotency_key' => 'result-key-'.$suffix.'-'.uniqid(),
            ])->assertOk();
        }

        $this->assertSame(2, ProductionResult::where('work_order_id', $wo->id)->count());
        $this->assertEqualsWithDelta(10.0, (float) PartStock::where('part_id', $first)->sum('qty'), 0.001);
    }

    public function test_migration_fixes_aan30029904_bom_and_open_wo_to_consume_wip7_for_fg(): void
    {
        $fg = Part::where('part_number', 'AAN30029904')->firstOrFail();
        $wip6 = Part::where('part_number', 'AAN30029904-WIP6')->firstOrFail();
        $wip7 = Part::where('part_number', 'AAN30029904-WIP7')->firstOrFail();

        $wo = WorkOrder::create([
            'wo_no' => 'WO-FIX-WIP7-'.uniqid(),
            'part_id' => $fg->id,
            'qty' => 350,
            'status' => 'in_progress',
        ]);

        // Simulasikan WO lama yang sempat mewarisi item FG -> WIP6 dari BOM sebelum diperbaiki.
        $fgItem = WorkOrderItem::create([
            'work_order_id' => $wo->id,
            'sequence' => 9,
            'parent_part_id' => $fg->id,
            'parent_qty' => 1,
            'parent_uom' => 'PCS',
            'child_part_id' => $wip6->id,
            'selected_part_id' => $wip6->id,
            'child_part_name' => 'Assembly Pin',
            'child_qty' => 1,
            'uom_rm' => 'PCS',
            'qty_required' => 350,
            'source' => 'Prod',
        ]);

        $migration = require database_path('migrations/2026_11_30_130000_fix_bom_and_open_wo_wip_links.php');
        $migration->up();

        $fgItem->refresh();
        $this->assertSame($wip7->id, (int) $fgItem->child_part_id);
        $this->assertSame($wip7->id, (int) $fgItem->selected_part_id);
        $this->assertDatabaseMissing('bom_items', [
            'parent_part_id' => $fg->id,
            'child_part_id' => $wip6->id,
        ]);
        $this->assertDatabaseHas('bom_items', [
            'parent_part_id' => $fg->id,
            'child_part_id' => $wip7->id,
        ]);
    }

    public function test_insufficient_wip_message_displays_zero_available_qty(): void
    {
        $wo = $this->releasedWorkOrder();
        $second = $this->stepIds($wo)->get(1)['parent_part_id'];

        $response = $this->post(route('production-results.store', $wo), [
            'parent_part_id' => $second,
            'qty_good' => 5,
            'qty_reject' => 0,
        ]);

        $response->assertSessionHasErrors('qty_good');
        $error = session('errors')->first('qty_good');
        $this->assertStringContainsString('(di mesin baru ada 0 ', $error);
    }
}
