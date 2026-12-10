<?php

use App\Models\Machine;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueItem;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\ProductionMaterialReceipt;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Services\MaterialIssueBundleService;
use App\Services\ReceiveMaterialService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function seedIssuedWorkOrderFixture(): array
{
    $admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
    $fgPart = Part::where('part_number', 'AAN30056405')->first() ?? Part::firstOrFail();
    $rmPart = Part::where('part_number', '!=', $fgPart->part_number)->firstOrFail();

    $wo = WorkOrder::create([
        'wo_no' => 'WO-RTN-'.uniqid(),
        'part_id' => $fgPart->id,
        'qty' => 100,
        'status' => 'in_progress',
        'planned_date' => now()->toDateString(),
        'created_by' => $admin->id,
        'updated_by' => $admin->id,
    ]);

    $woItem = WorkOrderItem::create([
        'work_order_id' => $wo->id,
        'parent_part_id' => $fgPart->id,
        'child_part_id' => $rmPart->id,
        'selected_part_id' => $rmPart->id,
        'child_part_name' => $rmPart->part_name,
        'qty_required' => 1000,
        'qty_consumed' => 0,
        'uom_rm' => 'KGM',
        'sequence' => 1,
    ]);

    $originalReceivedAt = now()->subDays(10);
    $tag = 'TAG-RTN-'.strtoupper(substr(uniqid(), -6));

    $stock = PartStock::create([
        'part_id' => $rmPart->id,
        'tag' => $tag,
        'qty' => 0,
        'received_at' => $originalReceivedAt,
        'qty_unit' => 'KGM',
        'stock_category' => PartStock::CATEGORY_OK,
        'location_code' => 'RACK-A1',
        'price' => 12.5,
    ]);

    $issue = MaterialIssue::create([
        'issue_no' => MaterialIssue::generateIssueNo(),
        'work_order_id' => $wo->id,
        'issue_date' => now()->toDateString(),
        'issued_by' => $admin->id,
        'status' => 'posted',
        'created_by' => $admin->id,
        'updated_by' => $admin->id,
    ]);

    $issueItem = MaterialIssueItem::create([
        'material_issue_id' => $issue->id,
        'work_order_item_id' => $woItem->id,
        'part_id' => $rmPart->id,
        'part_stock_id' => $stock->id,
        'tag' => $tag,
        'qty' => 1000,
        'uom' => 'KGM',
        'price' => 12.5,
    ]);

    $machine = Machine::firstOrFail();

    $receipt = ProductionMaterialReceipt::create([
        'material_issue_item_id' => $issueItem->id,
        'machine_id' => $machine->id,
        'part_id' => $rmPart->id,
        'tag' => $tag,
        'location_code' => 'LINE-1',
        'received_by' => $admin->id,
        'received_at' => now(),
    ]);

    return compact('admin', 'wo', 'woItem', 'rmPart', 'stock', 'issue', 'issueItem', 'receipt', 'tag', 'originalReceivedAt');
}

test('partial OK return creates derived -R1 tag inheriting received_at FIFO priority', function () {
    $fx = seedIssuedWorkOrderFixture();

    $this->actingAs($fx['admin'], 'sanctum')
        ->postJson('/api/material-returns/resolve-tag', ['tag' => json_encode(['tag' => $fx['tag']])])
        ->assertOk()
        ->assertJsonPath('data.0.max_returnable_qty', 1000)
        ->assertJsonPath('data.0.part.part_number', $fx['rmPart']->part_number);

    $createRes = $this->actingAs($fx['admin'], 'sanctum')
        ->postJson('/api/material-returns', [
            'material_issue_item_id' => $fx['issueItem']->id,
            'qty' => 300,
            'condition' => 'ok',
            'notes' => 'Sisa coil setelah produksi',
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_warehouse')
        ->assertJsonPath('data.return_type', 'partial');

    $returnId = $createRes->json('data.id');

    // Guard: tidak boleh return melebihi sisa 700
    $this->actingAs($fx['admin'], 'sanctum')
        ->postJson('/api/material-returns', [
            'material_issue_item_id' => $fx['issueItem']->id,
            'qty' => 750,
            'condition' => 'ok',
        ])
        ->assertUnprocessable();

    $receiveRes = $this->actingAs($fx['admin'], 'sanctum')
        ->postJson("/api/material-returns/{$returnId}/receive", [
            'received_qty' => 300,
            'location_code' => 'RACK-B2',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'received_ok')
        ->assertJsonPath('data.result_tag', $fx['tag'].'-R1')
        ->assertJsonPath('data.needs_new_label', true);

    $newStock = PartStock::where('tag', $fx['tag'].'-R1')->firstOrFail();
    expect((float) $newStock->qty)->toBe(300.0);
    expect($newStock->stock_category)->toBe(PartStock::CATEGORY_OK);
    expect($newStock->location_code)->toBe('RACK-B2');
    expect($newStock->received_at->format('Y-m-d H:i'))->toBe($fx['originalReceivedAt']->format('Y-m-d H:i'));
});

test('NG return requires photo, triggers WO replacement adjustment, isolates Stock NG from FIFO, and allows Special Using', function () {
    Storage::fake('local');
    $fx = seedIssuedWorkOrderFixture();

    // Tanpa foto harus gagal validasi
    $this->actingAs($fx['admin'], 'sanctum')
        ->postJson('/api/material-returns', [
            'material_issue_item_id' => $fx['issueItem']->id,
            'qty' => 250,
            'condition' => 'ng',
            'ng_reason' => 'rust',
        ])
        ->assertUnprocessable();

    $photo = UploadedFile::fake()->createWithContent(
        'rust.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
    );
    $createRes = $this->actingAs($fx['admin'], 'sanctum')
        ->post('/api/material-returns', [
            'material_issue_item_id' => $fx['issueItem']->id,
            'qty' => 250,
            'condition' => 'ng',
            'ng_reason' => 'rust',
            'replacement_requested' => true,
            'photos' => [$photo],
        ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending_iqc')
        ->assertJsonPath('data.replacement_requested', true);

    $returnId = $createRes->json('data.id');

    // WO issuedQty otomatis berkurang 250 sehingga terbuka kebutuhan replacement
    $bundleService = app(MaterialIssueBundleService::class);
    expect($bundleService->issuedQty($fx['woItem']))->toBe(750.0);

    // IQC putuskan masuk Stock NG
    $iqcRes = $this->actingAs($fx['admin'], 'sanctum')
        ->postJson("/api/material-returns/{$returnId}/iqc-verify", [
            'decision' => 'stock_ng',
            'location_code' => 'QUARANTINE-NG-1',
            'iqc_notes' => 'Karat berat, isolasi NG',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'received_ng')
        ->assertJsonPath('data.result_tag', $fx['tag'].'-NG1');

    $ngTag = $fx['tag'].'-NG1';
    $ngStock = PartStock::where('tag', $ngTag)->firstOrFail();
    expect($ngStock->stock_category)->toBe(PartStock::CATEGORY_NG);

    // Stock NG TIDAK masuk FIFO normal dan ditolak resolve-tag issue normal
    $stockService = app(ReceiveMaterialService::class);
    expect($stockService->bookFromTag($ngTag, $fx['rmPart']->id, 100, $fx['wo']->id, $fx['woItem']->id, $fx['admin']->id, 'KGM'))
        ->toBeNull();

    $this->actingAs($fx['admin'], 'sanctum')
        ->postJson('/api/stock-tags/resolve', ['tag' => $ngTag])
        ->assertNotFound();

    // Hanya bisa dikeluarkan lewat Special Using
    $this->actingAs($fx['admin'], 'sanctum')
        ->postJson('/api/stock-ng/special-using', [
            'tag' => $ngTag,
            'usage_type' => 'special_using',
            'work_order_id' => $fx['wo']->id,
            'qty' => 100,
            'reason' => 'Dipakai untuk trial setup mesin atas izin QC & PPIC',
        ])
        ->assertCreated()
        ->assertJsonPath('data.usage_type', 'special_using')
        ->assertJsonPath('data.qty', 100);

    expect((float) $ngStock->fresh()->qty)->toBe(150.0);
});

test('web monitoring pages for material returns and stock ng render successfully', function () {
    $admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();

    $this->actingAs($admin)
        ->get(route('material-returns.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('stock-ng.index'))
        ->assertOk();
});
