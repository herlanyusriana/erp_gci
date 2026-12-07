<?php

namespace Tests\Feature;

use App\Models\ConfigMaster;
use App\Models\Machine;
use App\Models\MachineDowntime;
use App\Models\Part;
use App\Models\PartType;
use App\Models\Process;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachineDay;
use App\Models\ProductionResult;
use App\Models\Role;
use App\Models\Uom;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ManufacturingDashboardTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_authorization_allows_production_viewers_and_blocks_forklift_operator(): void
    {
        $this->get(route('manufacturing-dashboard.index'))->assertOk();

        $productionRole = Role::where('name', 'production')->firstOrFail();
        $productionUser = User::factory()->create();
        $productionUser->roles()->sync([$productionRole->id]);
        $this->actingAs($productionUser)->get(route('manufacturing-dashboard.index'))->assertOk();

        $forkliftRole = Role::where('name', 'forklift-operator')->firstOrFail();
        $forkliftUser = User::factory()->create();
        $forkliftUser->roles()->sync([$forkliftRole->id]);
        $this->actingAs($forkliftUser)->get(route('manufacturing-dashboard.index'))->assertForbidden();
    }

    public function test_dashboard_computes_kpis_cumulative_periods_machine_status_reject_downtime_and_fixed_top_5_lines(): void
    {
        $date = '2026-12-07'; // Senin (weekday: Shift 1 = 7 jam = 420 menit, 7 periode)

        $tplKukil = Machine::where('machine_code', 'TPL_KUKIL')->firstOrFail();
        $autoCaulking = Machine::where('machine_code', 'AUTO_CAULKING')->firstOrFail();
        $rfAssy = Machine::where('machine_code', 'ASSEMBLING_RF')->firstOrFail();

        $fgType = PartType::firstOrCreate(['code' => 'FG'], ['name' => 'Finished Goods']);
        $pcsUom = Uom::firstOrCreate(['code' => 'PCS'], ['name' => 'PCS', 'is_active' => true]);

        $fgPart = Part::create([
            'part_number' => 'FG-DASH-'.strtoupper(uniqid()),
            'part_name' => 'Dashboard Bracket',
            'model' => 'MDL-DASH-01',
            'part_type_id' => $fgType->id,
            'uom_id' => $pcsUom->id,
            'is_active' => true,
        ]);

        $process = Process::firstOrCreate(['process_code' => 'PRC-DASH'], ['process_name' => 'Pressing']);

        $wo = WorkOrder::create([
            'wo_no' => 'WO-DASH-'.strtoupper(uniqid()),
            'part_id' => $fgPart->id,
            'qty' => 2000,
            'status' => 'in_progress',
            'created_by' => $this->admin->id,
        ]);

        $plan = ProductionPlan::firstOrCreate(['plan_date' => $date], ['created_by' => $this->admin->id]);

        // TPL Kukil: daily target 1400 across 2 shifts => 700/shift
        ProductionPlanMachineDay::updateOrCreate(
            ['production_plan_id' => $plan->id, 'machine_id' => $tplKukil->id],
            ['shift_count' => 2]
        );
        ProductionPlanItem::create([
            'production_plan_id' => $plan->id,
            'machine_id' => $tplKukil->id,
            'work_order_id' => $wo->id,
            'fg_part_id' => $fgPart->id,
            'wip_part_id' => $fgPart->id,
            'target_d' => 1400,
        ]);

        // Auto Caulking: daily target 300 across 1 shift => 300/shift (total target shift 1 = 1000)
        ProductionPlanMachineDay::updateOrCreate(
            ['production_plan_id' => $plan->id, 'machine_id' => $autoCaulking->id],
            ['shift_count' => 1]
        );
        ProductionPlanItem::create([
            'production_plan_id' => $plan->id,
            'machine_id' => $autoCaulking->id,
            'work_order_id' => $wo->id,
            'fg_part_id' => $fgPart->id,
            'wip_part_id' => $fgPart->id,
            'target_d' => 300,
        ]);

        // Results on Shift 1:
        // TPL Kukil: 500 good + 20 reject across 2 periods (07:30 and 08:30)
        ProductionResult::create([
            'work_order_id' => $wo->id,
            'parent_part_id' => $fgPart->id,
            'process_id' => $process->id,
            'machine_id' => $tplKukil->id,
            'result_date' => $date,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'qty_good' => 250,
            'qty_reject' => 10,
            'uom' => 'PCS',
            'reported_by' => $this->admin->id,
        ]);
        ProductionResult::create([
            'work_order_id' => $wo->id,
            'parent_part_id' => $fgPart->id,
            'process_id' => $process->id,
            'machine_id' => $tplKukil->id,
            'result_date' => $date,
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'qty_good' => 250,
            'qty_reject' => 10,
            'uom' => 'PCS',
            'reported_by' => $this->admin->id,
        ]);

        // RF Assy: 480 good + 0 reject (running)
        ProductionResult::create([
            'work_order_id' => $wo->id,
            'parent_part_id' => $fgPart->id,
            'process_id' => $process->id,
            'machine_id' => $rfAssy->id,
            'result_date' => $date,
            'shift' => '1',
            'period_start' => '08:30',
            'period_end' => '09:30',
            'qty_good' => 480,
            'qty_reject' => 0,
            'uom' => 'PCS',
            'reported_by' => $this->admin->id,
        ]);

        // Auto Caulking: active breakdown downtime 63 minutes => status Stopped
        MachineDowntime::create([
            'machine_id' => $autoCaulking->id,
            'work_order_id' => $wo->id,
            'part_id' => $fgPart->id,
            'downtime_date' => $date,
            'shift' => '1',
            'category' => MachineDowntime::CATEGORY_DOWNTIME,
            'reason' => 'machine_breakdown',
            'start_time' => '08:00',
            'end_time' => '09:03',
            'duration_minutes' => 63,
            'operator_name' => 'Operator A',
            'reported_by' => $this->admin->id,
        ]);

        // QDC 15 minutes (should NOT inflate downtime rate, tracked in qdc_minutes)
        MachineDowntime::create([
            'machine_id' => $tplKukil->id,
            'downtime_date' => $date,
            'shift' => '1',
            'category' => MachineDowntime::CATEGORY_QDC,
            'reason' => 'qdc',
            'start_time' => '07:30',
            'end_time' => '07:45',
            'duration_minutes' => 15,
            'reported_by' => $this->admin->id,
        ]);

        // Total active operating machines = 3 (TPL Kukil, Auto Caulking, RF Assy) => 3 * 420 = 1260 min
        // Downtime rate = 63 / 1260 * 100 = 5.0% => Utilization = 95.0%
        // Good = 980, Reject = 20, Total = 1000 => Quality = 98.0%, Reject Rate = 2.0%, Efficiency = 980 / 1000 = 98.0%
        $this->get(route('manufacturing-dashboard.index', ['date' => $date, 'shift' => '1']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/ManufacturingDashboard')
                ->where('dashboard.meta.date', $date)
                ->where('dashboard.meta.shift', '1')
                ->where('dashboard.kpis.production_output.actual', 980)
                ->where('dashboard.kpis.production_output.target', 1000)
                ->where('dashboard.kpis.production_output.pct', 98)
                ->where('dashboard.kpis.production_efficiency.value', 98)
                ->where('dashboard.kpis.machine_utilization.value', 95)
                ->where('dashboard.kpis.quality_rate.value', 98)
                ->where('dashboard.reject_rate.value', 2)
                ->where('dashboard.reject_rate.total_reject', 20)
                ->where('dashboard.reject_rate.details.0.model', 'MDL-DASH-01')
                ->where('dashboard.downtime_rate.value', 5)
                ->where('dashboard.downtime_rate.total_minutes', 63)
                ->where('dashboard.downtime_rate.qdc_minutes', 15)
                ->where('dashboard.machine_status.running', 2)
                ->where('dashboard.machine_status.stopped', 1)
                ->has('dashboard.production_overview.points', 7)
                ->where('dashboard.production_overview.points.0.short_label', '07:30')
                ->where('dashboard.production_overview.points.0.actual_cumulative', 250)
                ->where('dashboard.production_overview.points.1.actual_cumulative', 980)
                ->has('dashboard.top_lines', 5)
                ->where('dashboard.top_lines.0.label', 'TPL Kukil')
                ->where('dashboard.top_lines.0.actual', 500)
                ->where('dashboard.top_lines.1.label', 'Auto Caulking')
                ->where('dashboard.top_lines.1.actual', 0)
                ->where('dashboard.top_lines.2.label', 'RF Assy')
                ->where('dashboard.top_lines.2.actual', 480)
                ->where('dashboard.top_lines.3.label', 'TPL Dongshin')
                ->where('dashboard.top_lines.4.label', 'Assy TPL Dongshin')
            );
    }

    public function test_dashboard_respects_config_master_targets_and_all_shifts_mode(): void
    {
        ConfigMaster::updateOrCreate(
            ['group' => 'DASHBOARD', 'key' => 'efficiency_target'],
            ['value' => '92', 'data_type' => 'float', 'is_active' => true]
        );

        $this->get(route('manufacturing-dashboard.index', ['date' => '2026-12-07', 'shift' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Production/ManufacturingDashboard')
                ->where('dashboard.meta.shift', 'all')
                ->where('dashboard.kpis.production_efficiency.target', 92)
                ->has('dashboard.production_overview.points', 3)
            );
    }
}
