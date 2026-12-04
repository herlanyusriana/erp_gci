<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\MachineCycleTime;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachineDay;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\ReinforceSharedBlankSetup;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReinforceLinkedPackagePlanTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());
    }

    private function omegaParts(): array
    {
        return [
            'blank' => Part::where('part_number', 'AHF73269903A')->firstOrFail(),
            'right' => Part::where('part_number', 'AHF73269903')->firstOrFail(),
            'left' => Part::where('part_number', 'AHF73269912')->firstOrFail(),
            'wip4_right' => Part::where('part_number', 'AHF73269903-WIP4')->firstOrFail(),
            'wip4_left' => Part::where('part_number', 'AHF73269912-WIP4')->firstOrFail(),
            'wip5_right' => Part::where('part_number', 'AHF73269903-WIP5')->firstOrFail(),
            'wip5_left' => Part::where('part_number', 'AHF73269912-WIP5')->firstOrFail(),
            'wip6_right' => Part::where('part_number', 'AHF73269903-WIP6')->firstOrFail(),
            'wip6_left' => Part::where('part_number', 'AHF73269912-WIP6')->firstOrFail(),
        ];
    }

    private function clearOmegaWipStocks(): void
    {
        $partIds = Part::whereIn('part_number', [
            'AHF73269903-WIP4',
            'AHF73269903-WIP5',
            'AHF73269903-WIP6',
            'AHF73269912-WIP4',
            'AHF73269912-WIP5',
            'AHF73269912-WIP6',
        ])->pluck('id');

        if ($partIds->isNotEmpty()) {
            PartStock::whereIn('part_id', $partIds)->delete();
        }
    }

    /**
     * @return array{blank: WorkOrder, left: WorkOrder, right: WorkOrder}
     */
    private function createOmegaPackage(float $qty = 500, ?string $plannedDate = '2026-11-23'): array
    {
        $parts = $this->omegaParts();

        $this->post(route('work-orders.store'), [
            'part_id' => $parts['right']->id,
            'qty' => $qty,
            'planned_date' => $plannedDate,
        ])->assertRedirect();

        $blank = WorkOrder::query()
            ->where('part_id', $parts['blank']->id)
            ->latest('id')
            ->firstOrFail();

        $left = WorkOrder::query()
            ->where('parent_work_order_id', $blank->id)
            ->where('part_id', $parts['left']->id)
            ->firstOrFail();

        $right = WorkOrder::query()
            ->where('parent_work_order_id', $blank->id)
            ->where('part_id', $parts['right']->id)
            ->firstOrFail();

        return ['blank' => $blank, 'left' => $left, 'right' => $right];
    }

    public function test_creating_reinforce_wo_from_left_right_or_blank_creates_three_linked_wos_and_allows_single_side_opt_out(): void
    {
        $this->clearOmegaWipStocks();
        $parts = $this->omegaParts();

        $this->post(route('work-orders.store'), [
            'part_id' => $parts['left']->id,
            'qty' => 450,
            'planned_date' => '2026-11-23',
        ])->assertRedirect();

        $blankFromLeft = WorkOrder::where('part_id', $parts['blank']->id)->latest('id')->firstOrFail();
        $childrenFromLeft = WorkOrder::where('parent_work_order_id', $blankFromLeft->id)->get()->keyBy('part_id');

        $this->assertSame(450.0, (float) $blankFromLeft->qty);
        $this->assertNull($blankFromLeft->parent_work_order_id);
        $this->assertCount(2, $childrenFromLeft);
        $this->assertSame(450.0, (float) $childrenFromLeft->get($parts['left']->id)->qty);
        $this->assertSame(450.0, (float) $childrenFromLeft->get($parts['right']->id)->qty);

        // False WIP4 shortage warnings on newly spawned L/R WOs are suppressed during package creation.
        $rightWip4Warning = $childrenFromLeft->get($parts['right']->id)
            ->items()
            ->where('child_part_id', $parts['wip4_right']->id)
            ->first()?->warning_note;
        $this->assertNull($rightWip4Warning);

        // Selecting the Blank WIP part creates a full 3-WO package even if single_side=true is sent.
        $this->post(route('work-orders.store'), [
            'part_id' => $parts['blank']->id,
            'qty' => 250,
            'planned_date' => '2026-11-24',
            'single_side' => true,
        ])->assertRedirect();

        $blankDirect = WorkOrder::where('part_id', $parts['blank']->id)->where('id', '>', $blankFromLeft->id)->latest('id')->firstOrFail();
        $this->assertCount(2, WorkOrder::where('parent_work_order_id', $blankDirect->id)->get());

        // Choosing Left/Right with single_side=true spawns only 1 standalone WO.
        $countBefore = WorkOrder::count();
        $this->post(route('work-orders.store'), [
            'part_id' => $parts['left']->id,
            'qty' => 120,
            'planned_date' => '2026-11-25',
            'single_side' => true,
        ])->assertRedirect();

        $this->assertSame($countBefore + 1, WorkOrder::count());
        $standalone = WorkOrder::where('part_id', $parts['left']->id)->latest('id')->firstOrFail();
        $this->assertNull($standalone->parent_work_order_id);
    }

    public function test_reinforce_package_show_cancel_and_destroy_work_across_all_three_members(): void
    {
        $this->clearOmegaWipStocks();
        $pkg = $this->createOmegaPackage(400);

        $this->get(route('work-orders.show', $pkg['right']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/WorkOrder/Show')
                ->where('reinforceFamily', function ($members) use ($pkg) {
                    $col = collect($members);
                    $blank = $col->firstWhere('id', $pkg['blank']->id);
                    $right = $col->firstWhere('id', $pkg['right']->id);
                    $left = $col->firstWhere('id', $pkg['left']->id);

                    return $col->count() === 3
                        && $blank['role'] === 'blank' && $blank['is_current'] === false && $blank['part']['model'] !== null
                        && $right['role'] === 'right' && $right['is_current'] === true && $right['part']['model'] !== null
                        && $left['role'] === 'left' && $left['is_current'] === false && $left['part']['model'] !== null;
                }));

        // Index eager-loads parent/child links and includes Model column.
        $this->get(route('work-orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/WorkOrder/Index')
                ->where('workOrders.data', function ($rows) use ($pkg) {
                    $blankRow = collect($rows)->firstWhere('id', $pkg['blank']->id);
                    $leftRow = collect($rows)->firstWhere('id', $pkg['left']->id);

                    return $blankRow !== null
                        && count($blankRow['child_work_orders'] ?? []) === 2
                        && $leftRow !== null
                        && (int) ($leftRow['parent_work_order']['id'] ?? 0) === $pkg['blank']->id
                        && ($leftRow['part']['model'] ?? null) !== null;
                }));

        // Schedule parent Blank on TPL KUKIL: deleting child Right must be blocked while parent has active plan.
        $tplKukil = Machine::where('machine_name', 'TPL KUKIL')->firstOrFail();
        $plan = ProductionPlan::firstOrCreate(['plan_date' => '2026-11-23']);
        ProductionPlanItem::create([
            'production_plan_id' => $plan->id,
            'work_order_id' => $pkg['blank']->id,
            'machine_id' => $tplKukil->id,
            'item_type' => 'PROD',
            'sequence' => 1,
            'target_d' => 100,
        ]);

        $this->delete(route('work-orders.destroy', $pkg['right']))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertNotSoftDeleted('work_orders', ['id' => $pkg['blank']->id]);
        $this->assertNotSoftDeleted('work_orders', ['id' => $pkg['left']->id]);
        $this->assertNotSoftDeleted('work_orders', ['id' => $pkg['right']->id]);

        // Once active plan is cleared, deleting one member deletes the entire 3-WO package.
        ProductionPlanItem::where('work_order_id', $pkg['blank']->id)->delete();

        $this->delete(route('work-orders.destroy', $pkg['right']))
            ->assertRedirect(route('work-orders.index'))
            ->assertSessionHas('success');

        $this->assertSoftDeleted('work_orders', ['id' => $pkg['blank']->id]);
        $this->assertSoftDeleted('work_orders', ['id' => $pkg['left']->id]);
        $this->assertSoftDeleted('work_orders', ['id' => $pkg['right']->id]);

        // Cancel on any member cancels all 3 WOs together.
        $pkg2 = $this->createOmegaPackage(300, '2026-11-24');
        $this->post(route('work-orders.cancel', $pkg2['left']))
            ->assertRedirect(route('work-orders.show', $pkg2['left']))
            ->assertSessionHas('success');

        $this->assertSame('cancelled', $pkg2['blank']->fresh()->status);
        $this->assertSame('cancelled', $pkg2['left']->fresh()->status);
        $this->assertSame('cancelled', $pkg2['right']->fresh()->status);

        // If any member is already completed, cancelling any sibling is blocked.
        $pkg3 = $this->createOmegaPackage(200, '2026-11-25');
        $pkg3['right']->update(['status' => 'completed']);

        $this->post(route('work-orders.cancel', $pkg3['left']))
            ->assertStatus(422);

        $this->assertSame('planned', $pkg3['blank']->fresh()->status);
        $this->assertSame('planned', $pkg3['left']->fresh()->status);
    }

    public function test_reinforce_cross_wo_supply_gate_and_spot_welding_parallel_rollover_to_assembling_rf(): void
    {
        $this->clearOmegaWipStocks();
        $monday = '2026-11-23';
        $parts = $this->omegaParts();

        $tplKukil = Machine::where('machine_name', 'TPL KUKIL')->firstOrFail();
        $spot4 = Machine::where('machine_name', 'SPOT WELDING 4 -  40 KVA')->firstOrFail();
        $spot3 = Machine::where('machine_name', 'SPOT WELDING 3 -  40 KVA')->firstOrFail();
        $spot2 = Machine::where('machine_name', 'SPOT WELDING 2 -  40 KVA')->firstOrFail();
        $spot1 = Machine::where('machine_name', 'SPOT WELDING 1 -  40 KVA')->firstOrFail();
        $assyRf = Machine::where('machine_name', 'ASSEMBLING RF')->firstOrFail();

        // Create Reinforce package directly from Production Plan modal endpoint.
        $this->post(route('production-plans.store'), [
            'plan_date' => $monday,
            'fg_part_id' => $parts['right']->id,
            'qty' => 500,
        ])->assertRedirect();

        $blank = WorkOrder::where('part_id', $parts['blank']->id)->latest('id')->firstOrFail();
        $left = WorkOrder::where('parent_work_order_id', $blank->id)->where('part_id', $parts['left']->id)->firstOrFail();
        $right = WorkOrder::where('parent_work_order_id', $blank->id)->where('part_id', $parts['right']->id)->firstOrFail();

        // Before TPL KUKIL on parent Blank is planned, Spot 4 (Right) and Spot 2 (Left) are gated.
        $this->get(route('production-plans.index', ['date' => $monday]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('machines', function ($machines) use ($tplKukil, $spot4, $spot2, $blank, $right, $left) {
                    $byId = collect($machines)->keyBy('id');
                    $tplModal = collect($byId->get($tplKukil->id)['modal_rows'] ?? [])->firstWhere('work_order_id', $blank->id);
                    $spot4Modal = collect($byId->get($spot4->id)['modal_rows'] ?? [])->firstWhere('work_order_id', $right->id);
                    $spot2Modal = collect($byId->get($spot2->id)['modal_rows'] ?? [])->firstWhere('work_order_id', $left->id);

                    return $tplModal !== null
                        && (float) $tplModal['avail_qty'] === 500.0
                        && $spot4Modal === null
                        && $spot2Modal === null;
                }));

        // Plan parent Blank on TPL KUKIL: D=300, D+1=200.
        $this->put(route('production-plans.machines.save', $tplKukil), [
            'date' => $monday,
            'initial_qdc' => ['d' => false, 'd1' => false, 'd2' => false],
            'rows' => [
                [
                    'work_order_id' => $blank->id,
                    'd_seq' => 1,
                    'd_qty' => 300,
                    'd1_seq' => 1,
                    'd1_qty' => 200,
                    'd2_seq' => null,
                    'd2_qty' => null,
                ],
            ],
        ])->assertRedirect();

        // Both Spot 4 (Right) and Spot 2 (Left) unlock with D=300, D+1=500 supply caps.
        $this->get(route('production-plans.index', ['date' => $monday]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('machines', function ($machines) use ($spot4, $spot2, $spot3, $spot1, $assyRf, $right, $left) {
                    $byId = collect($machines)->keyBy('id');
                    $s4 = $byId->get($spot4->id);
                    $s2 = $byId->get($spot2->id);
                    $s3 = $byId->get($spot3->id);
                    $s1 = $byId->get($spot1->id);

                    $r4 = collect($s4['modal_rows'] ?? [])->firstWhere('work_order_id', $right->id);
                    $l2 = collect($s2['modal_rows'] ?? [])->firstWhere('work_order_id', $left->id);

                    return $r4 !== null
                        && $r4['has_upstream'] === true
                        && (float) $r4['day_caps']['d'] === 300.0
                        && (float) $r4['day_caps']['d1'] === 500.0
                        && $l2 !== null
                        && $l2['has_upstream'] === true
                        && (float) $l2['day_caps']['d'] === 300.0
                        && (int) ($s4['rollover_target']['id'] ?? 0) === $assyRf->id
                        && (int) ($s3['rollover_target']['id'] ?? 0) === $assyRf->id
                        && (int) ($s2['rollover_target']['id'] ?? 0) === $assyRf->id
                        && (int) ($s1['rollover_target']['id'] ?? 0) === $assyRf->id;
                }));

        // Schedule Spot 4 (D=200) and Spot 2 (D=250).
        $this->put(route('production-plans.machines.save', $spot4), [
            'date' => $monday,
            'initial_qdc' => ['d' => false, 'd1' => false, 'd2' => false],
            'rows' => [
                ['work_order_id' => $right->id, 'd_seq' => 1, 'd_qty' => 200, 'd1_seq' => null, 'd1_qty' => null, 'd2_seq' => null, 'd2_qty' => null],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->put(route('production-plans.machines.save', $spot2), [
            'date' => $monday,
            'initial_qdc' => ['d' => false, 'd1' => false, 'd2' => false],
            'rows' => [
                ['work_order_id' => $left->id, 'd_seq' => 1, 'd_qty' => 250, 'd1_seq' => null, 'd1_qty' => null, 'd2_seq' => null, 'd2_qty' => null],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Cross-WO downstream guard: cannot reduce TPL KUKIL Day D below Spot 2 (250) even though Spot 4 only uses 200!
        $this->put(route('production-plans.machines.save', $tplKukil), [
            'date' => $monday,
            'initial_qdc' => ['d' => false, 'd1' => false, 'd2' => false],
            'rows' => [
                ['work_order_id' => $blank->id, 'd_seq' => 1, 'd_qty' => 220, 'd1_seq' => 1, 'd1_qty' => 280, 'd2_seq' => null, 'd2_qty' => null],
            ],
        ])->assertSessionHasErrors();

        // Sync Spot 4 (Right -> rolls over into ASSEMBLING RF with QDC & shift_count=2)
        // and Spot 2 (Left -> rolls over into ASSEMBLING RF in parallel on same Seq=1 without QDC, shift_count=1).
        $this->put(route('production-plans.machines.save', $spot4), [
            'date' => $monday,
            'initial_qdc' => ['d' => true, 'd1' => false, 'd2' => false],
            'shift_counts' => ['d' => 2, 'd1' => 1, 'd2' => 1],
            'sync_downstream' => ['d' => true, 'd1' => false, 'd2' => false],
            'rows' => [
                ['work_order_id' => $right->id, 'd_seq' => 1, 'd_qty' => 200, 'd_qdc' => true, 'd1_seq' => null, 'd1_qty' => null, 'd2_seq' => null, 'd2_qty' => null],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->put(route('production-plans.machines.save', $spot2), [
            'date' => $monday,
            'initial_qdc' => ['d' => false, 'd1' => false, 'd2' => false],
            'shift_counts' => ['d' => 1, 'd1' => 1, 'd2' => 1],
            'sync_downstream' => ['d' => true, 'd1' => false, 'd2' => false],
            'rows' => [
                ['work_order_id' => $left->id, 'd_seq' => 1, 'd_qty' => 180, 'd_qdc' => false, 'd1_seq' => null, 'd1_qty' => null, 'd2_seq' => null, 'd2_qty' => null],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Add cycle times so ASSEMBLING RF calculates parallel timing cleanly without errors.
        MachineCycleTime::updateOrCreate(['machine_id' => $assyRf->id, 'part_id' => $parts['right']->id], ['cycle_time_seconds' => 30]);
        MachineCycleTime::updateOrCreate(['machine_id' => $assyRf->id, 'part_id' => $parts['left']->id], ['cycle_time_seconds' => 25]);

        $plan = ProductionPlan::whereDate('plan_date', $monday)->firstOrFail();

        $rfRight = ProductionPlanItem::query()
            ->where('production_plan_id', $plan->id)
            ->where('machine_id', $assyRf->id)
            ->where('work_order_id', $right->id)
            ->firstOrFail();
        $rfLeft = ProductionPlanItem::query()
            ->where('production_plan_id', $plan->id)
            ->where('machine_id', $assyRf->id)
            ->where('work_order_id', $left->id)
            ->firstOrFail();

        // Both Right & Left are preserved independently on ASSEMBLING RF at Seq 1, keeping their respective QDC flags.
        $this->assertSame(1, (int) $rfRight->sequence_d);
        $this->assertSame(200.0, (float) $rfRight->target_d);
        $this->assertTrue((bool) $rfRight->apply_qdc);

        $this->assertSame(1, (int) $rfLeft->sequence_d);
        $this->assertSame(180.0, (float) $rfLeft->target_d);
        $this->assertFalse((bool) $rfLeft->apply_qdc);

        // Shift count on ASSEMBLING RF uses max across active Spot sources: max(2, 1) = 2.
        $rfDay = ProductionPlanMachineDay::query()
            ->where('production_plan_id', $plan->id)
            ->where('machine_id', $assyRf->id)
            ->firstOrFail();
        $this->assertSame(2, (int) $rfDay->shift_count);

        // Board Inertia response renders both Right & Left on ASSEMBLING RF cleanly.
        $this->get(route('production-plans.index', ['date' => $monday]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('machines', function ($machines) use ($assyRf, $right, $left) {
                    $rf = collect($machines)->firstWhere('id', $assyRf->id);
                    $rows = collect($rf['planned_rows'] ?? []);
                    $rRow = $rows->firstWhere('work_order_id', $right->id);
                    $lRow = $rows->firstWhere('work_order_id', $left->id);

                    return $rRow !== null
                        && (float) $rRow['days']['d']['qty'] === 200.0
                        && $lRow !== null
                        && (float) $lRow['days']['d']['qty'] === 180.0;
                }));
    }

    public function test_spot_welding_5_does_not_rollover_to_assembling_rf(): void
    {
        $spot5 = Machine::where('machine_name', 'SPOT WELDING 5 - 35 KVA')->firstOrFail();
        $this->assertArrayNotHasKey($spot5->machine_name, Machine::ROLLOVER_TARGET_NAMES);

        $this->get(route('production-plans.index', ['date' => '2026-11-23']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('machines', function ($machines) use ($spot5) {
                    $s5 = collect($machines)->firstWhere('id', $spot5->id);

                    return $s5 !== null && $s5['rollover_target'] === null;
                }));
    }

    public function test_purge_reinforce_wos_command_deletes_only_unlinked_legacy_reinforce_wos(): void
    {
        $parts = $this->omegaParts();

        // Create a linked 3-WO package (must be preserved).
        $pkg = $this->createOmegaPackage(200);

        // Create an unlinked legacy Reinforce WO (single_side: true, planned, no parent/children).
        $this->post(route('work-orders.store'), [
            'part_id' => $parts['right']->id,
            'qty' => 150,
            'planned_date' => '2026-11-20',
            'single_side' => true,
        ])->assertRedirect();

        $legacy = WorkOrder::query()
            ->where('part_id', $parts['right']->id)
            ->whereNull('parent_work_order_id')
            ->latest('id')
            ->firstOrFail();

        $this->assertTrue(in_array($parts['right']->part_number, ReinforceSharedBlankSetup::allPartNumbers(), true));

        $this->artisan('erp:purge-reinforce-wos --force')
            ->assertExitCode(0);

        $this->assertSoftDeleted('work_orders', ['id' => $legacy->id]);
        $this->assertNotSoftDeleted('work_orders', ['id' => $pkg['blank']->id]);
        $this->assertNotSoftDeleted('work_orders', ['id' => $pkg['left']->id]);
        $this->assertNotSoftDeleted('work_orders', ['id' => $pkg['right']->id]);
    }
}
