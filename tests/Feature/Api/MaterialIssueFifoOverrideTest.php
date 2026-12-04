<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\MaterialIssueFifoOverrideUpdated;
use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\MaterialIssue;
use App\Models\MaterialIssueFifoOverride;
use App\Models\Part;
use App\Models\PartStock;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MaterialIssueFifoOverrideTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->admin = User::where('email', 'admin@geumcheon.local')->firstOrFail();
        $this->actingAs($this->admin);
    }

    private function createWorkOrder(): WorkOrder
    {
        $fg = Part::where('part_number', 'AAN30056405')->firstOrFail();

        $this->post(route('work-orders.store'), [
            'part_id' => $fg->id,
            'qty' => 10,
            'planned_date' => now()->toDateString(),
        ])->assertRedirect();

        return WorkOrder::latest('id')->firstOrFail();
    }

    private function seedInvoiceStock(
        int $partId,
        string $tag,
        float $qty,
        string $uom,
        string $invoiceNo,
        Carbon $receivedAt,
    ): PartStock {
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARR-'.uniqid(),
            'invoice_no' => $invoiceNo,
            'invoice_date' => $receivedAt->toDateString(),
            'status' => 'pending',
            'is_local' => false,
        ]);

        $arrivalItem = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $partId,
            'qty_goods' => $qty,
            'unit_goods' => $uom,
        ]);

        $receive = IncomingReceive::create([
            'arrival_item_id' => $arrivalItem->id,
            'part_id' => $partId,
            'tag' => $tag,
            'qty' => $qty,
            'qty_unit' => $uom,
            'invoice_no' => $invoiceNo,
        ]);

        return PartStock::create([
            'part_id' => $partId,
            'tag' => $tag,
            'qty' => $qty,
            'qty_unit' => $uom,
            'receive_id' => $receive->id,
            'received_at' => $receivedAt,
        ]);
    }

    public function test_release_context_suggests_oldest_invoice_and_blocks_newer_invoice_until_approved(): void
    {
        Event::fake([MaterialIssueFifoOverrideUpdated::class]);

        $wo = $this->createWorkOrder();
        $warehouse = User::where('email', 'warehouse@geumcheon.local')->firstOrFail();
        $this->actingAs($warehouse, 'sanctum');

        $item = $this->getJson("/api/work-orders/{$wo->id}/release-context")
            ->assertOk()
            ->json('data.items.0');

        $mainId = (int) collect($item['allowed_parts'])->firstWhere('kind', 'main')['id'];
        $req = (float) $item['required'];
        $uom = (string) $item['uom'];

        $this->seedInvoiceStock($mainId, 'TAG-OLD-1', $req, $uom, 'INV-FIRST', now()->subDays(2));
        $this->seedInvoiceStock($mainId, 'TAG-NEW-1', $req, $uom, 'INV-SECOND', now()->subDay());
        $this->seedInvoiceStock($mainId, 'TAG-NEW-2', $req, $uom, 'INV-SECOND', now()->subDay());

        $ctx = $this->getJson("/api/work-orders/{$wo->id}/release-context")
            ->assertOk()
            ->json('data.items.0');

        $this->assertSame('INV-FIRST', $ctx['suggested_invoice']);
        $this->assertSame([], $ctx['approved_invoices']);

        // Scan dari invoice kedua ditolak server saat INV-FIRST masih tersedia.
        $this->postJson("/api/work-orders/{$wo->id}/release", [
            'idempotency_key' => 'blocked-non-fifo-1',
            'items' => [[
                'work_order_item_id' => $item['work_order_item_id'],
                'scans' => [['tag' => 'TAG-NEW-1', 'qty' => $req, 'part_id' => $mainId]],
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame(0, MaterialIssue::where('work_order_id', $wo->id)->count());

        // Propose Pakai dari APK mengirim approval pending ke web & memicu broadcast Reverb.
        $this->postJson("/api/work-orders/{$wo->id}/fifo-overrides", [
            'work_order_item_id' => $item['work_order_item_id'],
            'tag' => 'TAG-NEW-1',
            'part_id' => $mainId,
            'reason' => 'Pallet INV-FIRST terhalang di rak atas',
            'operator_name' => 'Budi Gudang',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requested_invoice', 'INV-SECOND')
            ->assertJsonPath('data.suggested_invoice', 'INV-FIRST');

        Event::assertDispatchedTimes(MaterialIssueFifoOverrideUpdated::class, 1);

        // Propose Pakai ulang saat masih pending tidak menggandakan record.
        $this->postJson("/api/work-orders/{$wo->id}/fifo-overrides", [
            'work_order_item_id' => $item['work_order_item_id'],
            'tag' => 'TAG-NEW-2',
            'part_id' => $mainId,
        ])
            ->assertOk()
            ->assertJsonPath('already_pending', true);

        $this->assertSame(1, MaterialIssueFifoOverride::where('work_order_item_id', $item['work_order_item_id'])->count());

        // Selama masih pending, release dengan INV-SECOND tetap ditolak.
        $this->postJson("/api/work-orders/{$wo->id}/release", [
            'idempotency_key' => 'still-pending-1',
            'items' => [[
                'work_order_item_id' => $item['work_order_item_id'],
                'scans' => [['tag' => 'TAG-NEW-1', 'qty' => $req, 'part_id' => $mainId]],
            ]],
        ])->assertStatus(422);

        $override = MaterialIssueFifoOverride::query()
            ->where('work_order_item_id', $item['work_order_item_id'])
            ->firstOrFail();

        // Operator gudang tidak boleh menyetujui di web (403).
        $this->actingAs($warehouse)
            ->post(route('material-issues.fifo-overrides.approve', $override))
            ->assertForbidden();

        // PPIC berhak menyetujui di web (termasuk melihat halaman Monitoring Issue Out).
        $ppic = User::where('email', 'ppic@geumcheon.local')->firstOrFail();
        $this->actingAs($ppic)
            ->get(route('material-issues.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingOverrideCount', 1)
                ->where('canApproveOverrides', true));

        $this->actingAs($ppic)
            ->post(route('material-issues.fifo-overrides.approve', $override), [
                'decision_notes' => 'Boleh pakai INV-SECOND sementara',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Event::assertDispatchedTimes(MaterialIssueFifoOverrideUpdated::class, 2);

        $this->assertSame('approved', $override->fresh()->status);

        // Setelah approved untuk (work_order_item_id, INV-SECOND), tag lain dalam invoice yang sama (TAG-NEW-2) juga sah.
        $this->actingAs($warehouse, 'sanctum');
        $afterApproveCtx = $this->getJson("/api/work-orders/{$wo->id}/release-context")
            ->assertOk()
            ->json('data.items.0');

        $this->assertContains('INV-SECOND', $afterApproveCtx['approved_invoices']);

        $this->postJson("/api/work-orders/{$wo->id}/release", [
            'idempotency_key' => 'approved-non-fifo-release-1',
            'items' => [[
                'work_order_item_id' => $item['work_order_item_id'],
                'scans' => [['tag' => 'TAG-NEW-2', 'qty' => $req, 'part_id' => $mainId]],
            ]],
        ])->assertOk();

        $this->assertDatabaseHas('material_issue_items', [
            'work_order_item_id' => $item['work_order_item_id'],
            'tag' => 'TAG-NEW-2',
            'invoice' => 'INV-SECOND',
        ]);
    }

    public function test_auto_advances_to_next_invoice_when_oldest_invoice_is_exhausted(): void
    {
        $wo = $this->createWorkOrder();
        $this->actingAs($this->admin, 'sanctum');

        $item = $this->getJson("/api/work-orders/{$wo->id}/release-context")
            ->assertOk()
            ->json('data.items.0');

        $mainId = (int) collect($item['allowed_parts'])->firstWhere('kind', 'main')['id'];
        $req = (float) $item['required'];
        $uom = (string) $item['uom'];

        $half = round($req / 2, 4);
        $rest = round($req - $half, 4);

        $this->seedInvoiceStock($mainId, 'TAG-INV1-EXHAUST', $half, $uom, 'INV-OLDEST', now()->subDays(2));
        $this->seedInvoiceStock($mainId, 'TAG-INV2-NEXT', $rest, $uom, 'INV-NEXT', now()->subDay());

        // Satu batch menghabiskan INV-OLDEST seluruhnya lalu memakai INV-NEXT: sah tanpa approval.
        $this->postJson("/api/work-orders/{$wo->id}/release", [
            'idempotency_key' => 'exhaust-then-next-1',
            'items' => [[
                'work_order_item_id' => $item['work_order_item_id'],
                'scans' => [
                    ['tag' => 'TAG-INV2-NEXT', 'qty' => $rest, 'part_id' => $mainId],
                    ['tag' => 'TAG-INV1-EXHAUST', 'qty' => $half, 'part_id' => $mainId],
                ],
            ]],
        ])->assertOk();

        $this->assertDatabaseHas('material_issue_items', ['tag' => 'TAG-INV1-EXHAUST', 'invoice' => 'INV-OLDEST']);
        $this->assertDatabaseHas('material_issue_items', ['tag' => 'TAG-INV2-NEXT', 'invoice' => 'INV-NEXT']);
    }

    public function test_rejected_fifo_override_keeps_blocking_release_until_reapproved(): void
    {
        $wo = $this->createWorkOrder();
        $warehouse = User::where('email', 'warehouse@geumcheon.local')->firstOrFail();
        $ppic = User::where('email', 'ppic@geumcheon.local')->firstOrFail();

        $this->actingAs($warehouse, 'sanctum');
        $item = $this->getJson("/api/work-orders/{$wo->id}/release-context")->assertOk()->json('data.items.0');
        $mainId = (int) collect($item['allowed_parts'])->firstWhere('kind', 'main')['id'];
        $req = (float) $item['required'];
        $uom = (string) $item['uom'];

        $this->seedInvoiceStock($mainId, 'TAG-A1', $req, $uom, 'INV-A', now()->subDays(2));
        $this->seedInvoiceStock($mainId, 'TAG-B1', $req, $uom, 'INV-B', now()->subDay());

        $overrideId = $this->postJson("/api/work-orders/{$wo->id}/fifo-overrides", [
            'work_order_item_id' => $item['work_order_item_id'],
            'tag' => 'TAG-B1',
            'part_id' => $mainId,
        ])->assertCreated()->json('data.id');

        $this->actingAs($ppic)
            ->post(route('material-issues.fifo-overrides.reject', $overrideId), [
                'decision_notes' => 'Ambil INV-A dulu dari rak depan',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($warehouse, 'sanctum');
        $this->postJson("/api/work-orders/{$wo->id}/release", [
            'idempotency_key' => 'rejected-override-1',
            'items' => [[
                'work_order_item_id' => $item['work_order_item_id'],
                'scans' => [['tag' => 'TAG-B1', 'qty' => $req, 'part_id' => $mainId]],
            ]],
        ])->assertStatus(422);
    }

    public function test_ppic_can_subscribe_to_issue_monitoring_broadcast_channel_while_qc_and_warehouse_cannot_approve(): void
    {
        $wo = $this->createWorkOrder();
        $warehouse = User::where('email', 'warehouse@geumcheon.local')->firstOrFail();
        $ppic = User::where('email', 'ppic@geumcheon.local')->firstOrFail();

        $this->actingAs($warehouse, 'sanctum');
        $item = $this->getJson("/api/work-orders/{$wo->id}/release-context")->assertOk()->json('data.items.0');
        $mainId = (int) collect($item['allowed_parts'])->firstWhere('kind', 'main')['id'];
        $req = (float) $item['required'];
        $uom = (string) $item['uom'];

        $this->seedInvoiceStock($mainId, 'TAG-A1', $req, $uom, 'INV-A', now()->subDays(2));
        $this->seedInvoiceStock($mainId, 'TAG-B1', $req, $uom, 'INV-B', now()->subDay());

        $overrideId = $this->postJson("/api/work-orders/{$wo->id}/fifo-overrides", [
            'work_order_item_id' => $item['work_order_item_id'],
            'tag' => 'TAG-B1',
            'part_id' => $mainId,
        ])->assertCreated()->json('data.id');

        $this->actingAs($ppic)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '123.456',
                'channel_name' => 'private-issue-out-monitoring',
            ])
            ->assertOk();

        $qc = User::where('email', 'qc@geumcheon.local')->firstOrFail();
        $this->actingAs($qc)
            ->post(route('material-issues.fifo-overrides.approve', $overrideId))
            ->assertForbidden();

        $this->actingAs($warehouse)
            ->post(route('material-issues.fifo-overrides.approve', $overrideId))
            ->assertForbidden();
    }
}
