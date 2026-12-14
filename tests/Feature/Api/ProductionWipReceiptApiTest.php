<?php

use App\Models\Machine;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueItem;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\PartType;
use App\Models\Process;
use App\Models\ProductionMaterialReceipt;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionResult;
use App\Models\ProductionWipReceipt;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Services\ProductionResultService;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

function wipReceiptSeed(): array
{
    $user = User::where('email', 'admin@geumcheon.local')->firstOrFail();
    Sanctum::actingAs($user);

    $fgType = PartType::firstOrCreate(['code' => 'FG'], ['name' => 'Finished Good']);
    $wipType = PartType::firstOrCreate(['code' => 'WIP'], ['name' => 'Work In Progress']);
    $rmType = PartType::firstOrCreate(['code' => 'MATERIAL'], ['name' => 'Raw Material']);

    $fg = Part::create([
        'part_number' => 'FG-WIP-TEST-'.uniqid(),
        'part_name' => 'FG WIP HANDOVER TEST',
        'model' => 'TEST-MODEL',
        'part_type_id' => $fgType->id,
        'is_active' => true,
    ]);
    $wip = Part::create([
        'part_number' => 'WIP-TEST-'.uniqid(),
        'part_name' => 'WIP PRESS TEST',
        'model' => 'TEST-MODEL',
        'part_type_id' => $wipType->id,
        'is_active' => true,
    ]);
    $rm = Part::create([
        'part_number' => 'RM-TEST-'.uniqid(),
        'part_name' => 'RM COIL TEST',
        'model' => 'TEST-MODEL',
        'part_type_id' => $rmType->id,
        'is_active' => true,
    ]);

    $pressMachine = Machine::firstOrCreate(
        ['machine_code' => 'TPL_KUKIL'],
        ['machine_name' => 'TPL KUKIL', 'is_active' => true],
    );
    $assyMachine = Machine::firstOrCreate(
        ['machine_code' => 'ASSY_TPL_KUKIL_1'],
        ['machine_name' => 'ASSY. TPL KUKIL 1', 'is_active' => true],
    );
    $otherMachine = Machine::firstOrCreate(
        ['machine_code' => 'UNRELATED_MCH_'.uniqid()],
        ['machine_name' => 'UNRELATED MACHINE', 'is_active' => true],
    );

    $pressProc = Process::firstOrCreate(['process_name' => 'Press']);
    $assyProc = Process::firstOrCreate(['process_name' => 'Assembling Full']);

    $wo = WorkOrder::create([
        'wo_no' => 'WO-WIP-'.uniqid(),
        'part_id' => $fg->id,
        'qty' => 200,
        'status' => 'in_progress',
        'wo_date' => now()->toDateString(),
        'created_by' => $user->id,
        'updated_by' => $user->id,
    ]);

    $step1 = WorkOrderItem::create([
        'work_order_id' => $wo->id,
        'sequence' => 1,
        'parent_part_id' => $wip->id,
        'parent_uom' => 'PCS',
        'child_part_id' => $rm->id,
        'process_id' => $pressProc->id,
        'machine_id' => $pressMachine->id,
        'child_qty' => 1,
        'qty_required' => 200,
        'uom_rm' => 'PCS',
        'qty_consumed' => 0,
    ]);

    $step2 = WorkOrderItem::create([
        'work_order_id' => $wo->id,
        'sequence' => 2,
        'parent_part_id' => $fg->id,
        'parent_uom' => 'PCS',
        'child_part_id' => $wip->id,
        'process_id' => $assyProc->id,
        'machine_id' => $assyMachine->id,
        'child_qty' => 1,
        'qty_required' => 200,
        'uom_rm' => 'PCS',
        'qty_consumed' => 0,
    ]);

    $rmStock = PartStock::create([
        'part_id' => $rm->id,
        'tag' => 'TAG-RM-'.uniqid(),
        'qty' => 500,
        'qty_unit' => 'PCS',
        'received_at' => now(),
    ]);

    $issue = MaterialIssue::create([
        'issue_no' => 'MI-WIP-'.uniqid(),
        'work_order_id' => $wo->id,
        'issue_date' => now()->toDateString(),
        'status' => 'posted',
        'created_by' => $user->id,
    ]);

    $issueItem = MaterialIssueItem::create([
        'material_issue_id' => $issue->id,
        'work_order_item_id' => $step1->id,
        'part_id' => $rm->id,
        'part_stock_id' => $rmStock->id,
        'tag' => $rmStock->tag,
        'qty' => 500,
        'uom' => 'PCS',
    ]);

    ProductionMaterialReceipt::create([
        'material_issue_item_id' => $issueItem->id,
        'tag' => $rmStock->tag,
        'part_id' => $rm->id,
        'machine_id' => $pressMachine->id,
        'location_code' => $pressMachine->machine_code,
        'work_order_id' => $wo->id,
        'work_order_item_id' => $step1->id,
        'part_stock_id' => $rmStock->id,
        'qty' => 500,
        'qty_consumed' => 0,
        'uom' => 'PCS',
        'transfer_status' => 'transferred',
        'received_by' => $user->id,
        'received_at' => now(),
    ]);

    return compact('user', 'fg', 'wip', 'rm', 'pressMachine', 'assyMachine', 'otherMachine', 'pressProc', 'assyProc', 'wo', 'step1', 'step2');
}

test('production session exposes rollover eligibility for rollover machine pairs only', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    try {
        $ctx = wipReceiptSeed();

        $plan = ProductionPlan::create([
            'plan_date' => '2026-12-10',
            'created_by' => $ctx['user']->id,
        ]);
        ProductionPlanItem::create([
            'production_plan_id' => $plan->id,
            'work_order_id' => $ctx['wo']->id,
            'machine_id' => $ctx['pressMachine']->id,
            'process_id' => $ctx['pressProc']->id,
            'wip_part_id' => $ctx['wip']->id,
            'sequence' => 1,
            'sequence_d' => 1,
            'target_d' => 200,
        ]);

        $res = $this->getJson("/api/machines/{$ctx['pressMachine']->id}/production-session?shift=1")
            ->assertOk();

        $part = $res->json('data.parts.0');
        expect($part['has_next_step'])->toBeTrue();
        expect($part['can_rollover'])->toBeTrue();
        expect($part['rollover_target_machine_id'])->toBe($ctx['assyMachine']->id);
        expect($part['requires_wip_label'])->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

test('rollover checked auto-receives WIP on target machine and allows immediate next step report', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    try {
        $ctx = wipReceiptSeed();

        $res1 = $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['wip']->id,
            'machine_id' => $ctx['pressMachine']->id,
            'qty_good' => 100,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'is_rollover' => true,
            'operator_name' => 'Budi',
        ])->assertOk();

        expect($res1->json('data.is_rollover'))->toBeTrue();
        expect($res1->json('data.label_status'))->toBe(ProductionResult::LABEL_ROLLOVER);

        $wipReceipt = ProductionWipReceipt::where('work_order_id', $ctx['wo']->id)
            ->where('part_id', $ctx['wip']->id)
            ->where('target_machine_id', $ctx['assyMachine']->id)
            ->first();
        expect($wipReceipt)->not->toBeNull();
        expect($wipReceipt->is_rollover)->toBeTrue();
        expect((float) $wipReceipt->qty)->toBe(100.0);

        // Next machine can report immediately without scanning QR
        $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['fg']->id,
            'machine_id' => $ctx['assyMachine']->id,
            'qty_good' => 80,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
        ])->assertOk();

        expect((float) $wipReceipt->fresh()->qty_consumed)->toBe(80.0);
    } finally {
        Carbon::setTestNow();
    }
});

test('non-rollover WIP hard-blocks next machine until printed QR is scanned and supports partial qty receive', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    try {
        $ctx = wipReceiptSeed();

        // Step 1 reported WITHOUT rollover
        $res1 = $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['wip']->id,
            'machine_id' => $ctx['pressMachine']->id,
            'qty_good' => 100,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'is_rollover' => false,
        ])->assertOk();

        $resultId = (int) $res1->json('data.id');
        expect($res1->json('data.is_rollover'))->toBeFalse();
        expect($res1->json('data.label_status'))->toBe(ProductionResult::LABEL_PENDING);

        // Next machine is HARD-BLOCKED before scanning WIP
        $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['fg']->id,
            'machine_id' => $ctx['assyMachine']->id,
            'qty_good' => 50,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['qty_good']);

        // Pending WIP list shows the item for assyMachine
        $pending = $this->getJson("/api/receipts/wip-pending?machine_id={$ctx['assyMachine']->id}")
            ->assertOk();
        expect(collect($pending->json('data'))->pluck('production_result_id'))->toContain($resultId);

        $qrPayload = json_encode([
            'type' => 'wip',
            'wo_id' => $ctx['wo']->id,
            'part_id' => $ctx['wip']->id,
            'result_id' => $resultId,
            'kind' => 'good',
        ]);

        // Scanning BEFORE label is printed -> rejected (422)
        $this->postJson('/api/receipts/wip-resolve', [
            'qr_payload' => $qrPayload,
            'machine_id' => $ctx['assyMachine']->id,
        ])->assertStatus(422);

        // Mark label as printed (as ProductionLabelController does on print)
        ProductionResult::whereKey($resultId)->update(['label_status' => ProductionResult::LABEL_PRINTED]);

        // Scanning at WRONG machine -> rejected (422)
        $this->postJson('/api/receipts/wip-resolve', [
            'qr_payload' => $qrPayload,
            'machine_id' => $ctx['otherMachine']->id,
        ])->assertStatus(422);

        // Scanning at CORRECT target machine -> ok with full qty 100
        $resolved = $this->postJson('/api/receipts/wip-resolve', [
            'qr_payload' => $qrPayload,
            'machine_id' => $ctx['assyMachine']->id,
        ])->assertOk();
        expect((float) $resolved->json('data.qty_remaining'))->toBe(100.0);

        // Partial receive: 60 PCS first
        $this->postJson('/api/receipts/wip-confirm', [
            'machine_id' => $ctx['assyMachine']->id,
            'result_ids' => [$resultId],
            'qty' => 60,
            'operator_name' => 'Andi',
        ])->assertOk();

        // Label still 'printed' because 40 PCS remain
        expect(ProductionResult::find($resultId)->label_status)->toBe(ProductionResult::LABEL_PRINTED);

        // Next machine can report 50 PCS now (60 received >= 50)
        $fgRes = $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['fg']->id,
            'machine_id' => $ctx['assyMachine']->id,
            'qty_good' => 50,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
        ])->assertOk();

        // Receive remaining 40 PCS -> label status becomes 'delivered'
        $this->postJson('/api/receipts/wip-confirm', [
            'machine_id' => $ctx['assyMachine']->id,
            'result_ids' => [$resultId],
            'qty' => 40,
            'operator_name' => 'Andi',
        ])->assertOk();

        expect(ProductionResult::find($resultId)->label_status)->toBe(ProductionResult::LABEL_DELIVERED);

        // Receipts index includes WIP receipts with receipt_type = 'wip'
        $history = $this->getJson("/api/receipts?machine_id={$ctx['assyMachine']->id}")->assertOk();
        expect(collect($history->json('data'))->where('receipt_type', 'wip')->count())->toBe(2);

        // Reverse downstream result restores WIP receipt qty_consumed
        $fgResultModel = ProductionResult::findOrFail((int) $fgRes->json('data.id'));
        app(ProductionResultService::class)->reverse($ctx['wo'], $fgResultModel, $ctx['user']->id);

        $firstReceipt = ProductionWipReceipt::where('production_result_id', $resultId)->orderBy('id')->first();
        expect((float) $firstReceipt->qty_consumed)->toBe(0.0);
    } finally {
        Carbon::setTestNow();
    }
});

test('scanning split packing WIP label QR (250 of 537) resolves exact label qty 250 instead of 537', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    try {
        $ctx = wipReceiptSeed();
        $ctx['wo']->update(['qty' => 600]);
        $ctx['step1']->update(['qty_required' => 600]);
        $ctx['step2']->update(['qty_required' => 600]);
        ProductionMaterialReceipt::where('work_order_id', $ctx['wo']->id)->update(['qty' => 600]);

        $res1 = $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['wip']->id,
            'machine_id' => $ctx['pressMachine']->id,
            'qty_good' => 537,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'is_rollover' => false,
        ])->assertOk();

        $resultId = (int) $res1->json('data.id');
        ProductionResult::whereKey($resultId)->update(['label_status' => ProductionResult::LABEL_PRINTED]);

        $box1Qr = json_encode([
            'type' => 'wip',
            'wo_id' => $ctx['wo']->id,
            'part_id' => $ctx['wip']->id,
            'result_id' => $resultId,
            'kind' => 'good',
            'qty' => 250,
            'label_no' => 1,
            'total_labels' => 2,
        ]);

        $resolved = $this->postJson('/api/receipts/wip-resolve', [
            'qr_payload' => $box1Qr,
            'machine_id' => $ctx['assyMachine']->id,
        ])->assertOk();

        expect((float) $resolved->json('data.qty_remaining'))->toBe(250.0);
        expect((float) $resolved->json('data.qty_total'))->toBe(250.0);
        expect((float) $resolved->json('data.result_qty_remaining'))->toBe(537.0);
    } finally {
        Carbon::setTestNow();
    }
});

test('rollover is disabled and rejected when WO next step runs on a different machine than rollover target', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 9, 0, 0, 'Asia/Jakarta'));
    try {
        $ctx = wipReceiptSeed();
        // Ubah mesin proses berikutnya menjadi unrelated machine (bukan ASSY. TPL KUKIL 1)
        $ctx['step2']->update(['machine_id' => $ctx['otherMachine']->id]);

        $plan = ProductionPlan::create([
            'plan_date' => '2026-12-10',
            'created_by' => $ctx['user']->id,
        ]);
        ProductionPlanItem::create([
            'production_plan_id' => $plan->id,
            'work_order_id' => $ctx['wo']->id,
            'machine_id' => $ctx['pressMachine']->id,
            'process_id' => $ctx['pressProc']->id,
            'wip_part_id' => $ctx['wip']->id,
            'sequence' => 1,
            'sequence_d' => 1,
            'target_d' => 200,
        ]);

        $sessionRes = $this->getJson("/api/machines/{$ctx['pressMachine']->id}/production-session?shift=1")
            ->assertOk();
        expect($sessionRes->json('data.parts.0.can_rollover'))->toBeFalse();

        // Paksa kirim is_rollover = true -> harus ditolak 422
        $this->postJson("/api/work-orders/{$ctx['wo']->id}/results", [
            'parent_part_id' => $ctx['wip']->id,
            'machine_id' => $ctx['pressMachine']->id,
            'qty_good' => 50,
            'qty_reject' => 0,
            'shift' => '1',
            'period_start' => '07:30',
            'period_end' => '08:30',
            'is_rollover' => true,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['is_rollover']);
    } finally {
        Carbon::setTestNow();
    }
});
