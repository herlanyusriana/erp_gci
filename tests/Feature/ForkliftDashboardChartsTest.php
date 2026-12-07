<?php

namespace Tests\Feature;

use App\Models\Forklift;
use App\Models\ForkliftBatteryCharging;
use App\Models\ForkliftInspection;
use App\Models\ForkliftOperator;
use App\Models\ForkliftUsageLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ForkliftDashboardChartsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_forklift_operations_dashboard_exposes_chart_aggregates_and_kpis(): void
    {
        $admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($admin);

        $today = now()->timezone('Asia/Jakarta')->toDateString();

        $forklift = Forklift::create([
            'code' => 'FL-CHRT-'.strtoupper(uniqid()),
            'name' => 'Chart Forklift 1',
            'power_type' => Forklift::POWER_ELECTRIC,
            'capacity_ton' => 2.5,
            'ownership' => Forklift::OWNERSHIP_OWNED,
            'current_hour_meter' => 120.5,
            'status' => Forklift::STATUS_AVAILABLE,
        ]);

        $opUser = User::factory()->create();
        $operator = ForkliftOperator::create([
            'user_id' => $opUser->id,
            'sio_number' => 'SIO-CHRT-'.strtoupper(uniqid()),
            'sio_class' => 'II',
            'max_capacity_ton' => 15.0,
            'sio_expired_date' => now()->addYear()->toDateString(),
            'is_active' => true,
        ]);

        $inspection = ForkliftInspection::create([
            'forklift_id' => $forklift->id,
            'operator_id' => $operator->id,
            'shift' => '1',
            'work_date' => $today,
            'overall_result' => ForkliftInspection::RESULT_PASSED,
            'critical_ng_count' => 0,
            'minor_ng_count' => 0,
            'idempotency_key' => 'insp-'.uniqid(),
            'inspected_at' => now(),
        ]);

        ForkliftUsageLog::create([
            'usage_no' => 'FL-LOG-'.strtoupper(uniqid()),
            'forklift_id' => $forklift->id,
            'operator_id' => $operator->id,
            'inspection_id' => $inspection->id,
            'work_date' => $today,
            'shift' => '1',
            'activity_type' => ForkliftUsageLog::ACTIVITY_DELIVERY_LOADING,
            'status' => ForkliftUsageLog::STATUS_COMPLETED,
            'checked_in_at' => now()->subHours(2),
            'checked_out_at' => now(),
            'shift_end_at' => now()->addHours(4),
            'duration_minutes' => 120,
            'hour_meter_start' => 118.5,
            'hour_meter_end' => 120.5,
            'hm_delta' => 2.0,
            'checkin_idempotency_key' => 'chk-'.uniqid(),
        ]);

        ForkliftBatteryCharging::create([
            'charging_no' => 'FL-CHG-'.strtoupper(uniqid()),
            'forklift_id' => $forklift->id,
            'started_by_operator_id' => $operator->id,
            'started_by_user_id' => $admin->id,
            'finished_by_operator_id' => $operator->id,
            'finished_by_user_id' => $admin->id,
            'work_date' => $today,
            'shift' => '1',
            'charging_area' => 'Charging Bay A',
            'status' => ForkliftBatteryCharging::STATUS_COMPLETED,
            'final_status' => ForkliftBatteryCharging::FINAL_STATUS_FULL,
            'started_at' => now()->subHour(),
            'ended_at' => now(),
            'duration_minutes' => 60,
            'initial_battery_pct' => 25,
            'final_battery_pct' => 100,
            'socket_cable_status' => ForkliftBatteryCharging::CHECK_OK,
            'battery_water_status' => ForkliftBatteryCharging::WATER_OK,
            'area_cleanliness_status' => ForkliftBatteryCharging::CHECK_OK,
            'start_idempotency_key' => 'chg-'.uniqid(),
        ]);

        $this->get(route('forklift-operations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Forklift/Operations/Index')
                ->has('charts.trend_7d', 7)
                ->where('charts.today.sessions', fn ($v) => $v >= 1)
                ->where('charts.today.operating_hours', fn ($v) => $v >= 2.0)
                ->where('charts.today.charging_sessions', fn ($v) => $v >= 1)
                ->where('charts.p2h_7d.passed', fn ($v) => $v >= 1)
                ->has('charts.top_units_7d')
            );
    }
}
