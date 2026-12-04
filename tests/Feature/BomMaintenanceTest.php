<?php

namespace Tests\Feature;

use App\Models\Bom;
use App\Models\BomItem;
use App\Models\Machine;
use App\Models\Part;
use App\Models\PartType;
use App\Models\Process;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Services\WoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BomMaintenanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());
    }

    private function makePart(string $typeCode, string $prefix = 'BOMTEST'): Part
    {
        $type = PartType::firstOrCreate(['code' => $typeCode], ['name' => $typeCode]);

        return Part::create([
            'part_number' => $prefix.'-'.uniqid(),
            'part_name' => 'Test '.$typeCode,
            'part_type_id' => $type->id,
            'is_active' => true,
        ]);
    }

    /**
     * FG yang belum punya BOM. Tabel boms.part_id unik, jadi tidak boleh memakai
     * part FG dari seeder yang sudah memiliki BOM.
     */
    private function makeFgWithoutBom(): Part
    {
        $fg = $this->makePart('FG');
        $this->assertFalse(Bom::withTrashed()->where('part_id', $fg->id)->exists());

        return $fg;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        $child = $overrides['child_part_id'] ?? $this->makePart('MATERIAL')->id;
        $parent = $overrides['parent_part_id'] ?? $this->makePart('WIP')->id;
        $process = Process::query()->orderBy('id')->firstOrFail();
        $machine = Machine::query()->orderBy('id')->firstOrFail();

        return $overrides + [
            'sequence' => 10,
            'process_id' => $process->id,
            'machine_id' => $machine->id,
            'parent_part_id' => $parent,
            'parent_part_name' => 'Parent WIP',
            'parent_qty' => 1,
            'parent_uom' => 'PCS',
            'child_part_id' => $child,
            'child_part_name' => 'Child Material',
            'size' => 'T1.2',
            'child_qty' => 2.5,
            'uom_rm' => 'PCS',
            'special_code' => 'SC-01',
            'source' => 'Prod',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Part $fg, array $items, array $overrides = []): array
    {
        return $overrides + [
            'part_id' => $fg->id,
            'version' => '1.0',
            'items' => $items,
        ];
    }

    public function test_create_page_is_available_for_users_with_bom_create_permission(): void
    {
        $this->get(route('boms.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Form')
                ->where('bom', null)
                ->has('fgParts')
                ->has('materials')
                ->has('processes')
                ->has('machines')
                ->has('uoms'));
    }

    public function test_create_page_offers_only_fg_parts_without_a_bom(): void
    {
        $withBom = Bom::query()->firstOrFail();
        $available = $this->makeFgWithoutBom();
        $material = $this->makePart('MATERIAL');

        $this->get(route('boms.create'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($available, $withBom, $material) {
                $fgIds = collect($page->toArray()['props']['fgParts'])->pluck('id')->all();

                $this->assertContains($available->id, $fgIds);
                $this->assertNotContains($withBom->part_id, $fgIds);
                $this->assertNotContains($material->id, $fgIds);
            });
    }

    public function test_store_creates_bom_with_items_and_generated_bom_no(): void
    {
        $fg = $this->makeFgWithoutBom();
        $expectedNo = (int) Bom::withTrashed()->max('bom_no') + 1;

        $this->post(route('boms.store'), $this->payload($fg, [$this->item(), $this->item(['sequence' => 20])]))
            ->assertSessionHasNoErrors();

        $bom = Bom::query()->where('part_id', $fg->id)->firstOrFail();

        $this->assertSame($expectedNo, (int) $bom->bom_no);
        $this->assertTrue($bom->is_active);
        $this->assertSame('1.0', $bom->version);
        $this->assertSame(auth()->id(), $bom->created_by);
        $this->assertSame(2, BomItem::where('bom_id', $bom->id)->count());

        $this->assertDatabaseHas('bom_items', [
            'bom_id' => $bom->id,
            'sequence' => 10,
            'child_qty' => 2.5,
            'uom_rm' => 'PCS',
            'size' => 'T1.2',
            'special_code' => 'SC-01',
            'source' => 'Prod',
        ]);

        $this->assertDatabaseHas('boms', ['id' => $bom->id, 'bom_no' => $expectedNo, 'is_active' => true]);
    }

    public function test_store_keeps_every_sent_item_field(): void
    {
        $fg = $this->makeFgWithoutBom();
        $child = $this->makePart('MATERIAL');
        $parent = $this->makePart('WIP');
        $process = Process::query()->orderBy('id')->firstOrFail();
        $machine = Machine::query()->orderBy('id')->firstOrFail();

        $this->post(route('boms.store'), $this->payload($fg, [[
            'sequence' => 30,
            'process_id' => $process->id,
            'machine_id' => $machine->id,
            'parent_part_id' => $parent->id,
            'child_part_id' => $child->id,
            'child_qty' => 4,
            'uom_rm' => 'PCS',
            'size' => 'T2.0',
            'special_code' => 'SC-02',
            'source' => 'Vendor',
        ]]))->assertSessionHasNoErrors();

        $bom = Bom::query()->where('part_id', $fg->id)->firstOrFail();
        $item = BomItem::where('bom_id', $bom->id)->firstOrFail();

        $this->assertSame(30, (int) $item->sequence);
        $this->assertSame($process->id, (int) $item->process_id);
        $this->assertSame($machine->id, (int) $item->machine_id);
        $this->assertSame($parent->id, (int) $item->parent_part_id);
        $this->assertSame($child->id, (int) $item->child_part_id);
        $this->assertSame(4.0, (float) $item->child_qty);
        $this->assertSame('PCS', $item->uom_rm);
        $this->assertSame('T2.0', $item->size);
        $this->assertSame('SC-02', $item->special_code);
        $this->assertSame('Vendor', $item->source);
        $this->assertTrue($item->is_active);
    }

    public function test_store_rejects_part_that_is_not_fg(): void
    {
        $material = $this->makePart('MATERIAL');

        $this->post(route('boms.store'), $this->payload($material, [$this->item()]))
            ->assertSessionHasErrors(['part_id']);

        $this->assertSame(0, Bom::withTrashed()->where('part_id', $material->id)->count());
    }

    public function test_store_rejects_unknown_part(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [$this->item()], ['part_id' => 999999]))
            ->assertSessionHasErrors(['part_id']);
    }

    public function test_store_rejects_fg_that_already_has_a_bom(): void
    {
        $existing = Bom::query()->firstOrFail();

        $this->post(route('boms.store'), $this->payload($existing->part, [$this->item()]))
            ->assertSessionHasErrors(['part_id']);

        $this->assertSame(1, Bom::withTrashed()->where('part_id', $existing->part_id)->count());
        $this->assertSame(0, BomItem::where('child_part_name', 'Child Material')->count());
    }

    public function test_store_requires_child_part_and_quantity(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [
            ['sequence' => 10, 'child_qty' => 1, 'uom_rm' => 'PCS'],
        ]))->assertSessionHasErrors(['items.0.child_part_id']);

        $this->post(route('boms.store'), $this->payload($fg, [
            ['sequence' => 10, 'child_part_id' => $this->makePart('MATERIAL')->id, 'uom_rm' => 'PCS'],
        ]))->assertSessionHasErrors(['items.0.child_qty']);

        $this->assertSame(0, Bom::withTrashed()->where('part_id', $fg->id)->count());
    }

    public function test_store_requires_at_least_one_item(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, []))
            ->assertSessionHasErrors(['items']);

        $this->assertSame(0, Bom::withTrashed()->where('part_id', $fg->id)->count());
    }

    public function test_store_writes_nothing_when_one_item_is_invalid(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [
            $this->item(),
            ['sequence' => 20, 'child_part_id' => 999999, 'child_qty' => 1, 'uom_rm' => 'PCS'],
        ]))->assertSessionHasErrors(['items.1.child_part_id']);

        $this->assertSame(0, Bom::withTrashed()->where('part_id', $fg->id)->count());
        $this->assertSame(0, BomItem::where('child_part_name', 'Child Material')->count());
    }

    public function test_new_bom_is_picked_up_by_the_active_bom_flow(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [$this->item()]))
            ->assertSessionHasNoErrors();

        $active = app(WoService::class)->activeBomFor($fg->id);

        $this->assertNotNull($active);
        $this->assertSame($fg->id, $active->part_id);
        $this->assertTrue($active->is_active);
        $this->assertCount(1, $active->items);
    }

    public function test_bom_no_is_not_reused_after_the_bom_is_soft_deleted(): void
    {
        $first = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($first, [$this->item()]))
            ->assertSessionHasNoErrors();

        $bom = Bom::query()->where('part_id', $first->id)->firstOrFail();
        $firstNo = (int) $bom->bom_no;
        $bom->delete();

        $second = $this->makeFgWithoutBom();
        $this->post(route('boms.store'), $this->payload($second, [$this->item()]))
            ->assertSessionHasNoErrors();

        $created = Bom::query()->where('part_id', $second->id)->firstOrFail();

        $this->assertGreaterThan($firstNo, (int) $created->bom_no);
        $this->assertSame(1, Bom::onlyTrashed()->where('bom_no', $firstNo)->count());
    }

    public function test_store_is_forbidden_without_bom_create_permission(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->actingAs(User::where('email', 'production@geumcheon.local')->firstOrFail());

        $this->post(route('boms.store'), $this->payload($fg, [$this->item()]))
            ->assertForbidden();

        $this->assertSame(0, Bom::withTrashed()->where('part_id', $fg->id)->count());
    }

    public function test_create_page_is_forbidden_without_bom_create_permission(): void
    {
        $this->actingAs(User::where('email', 'warehouse@geumcheon.local')->firstOrFail());

        $this->get(route('boms.create'))->assertForbidden();
    }

    public function test_ppic_user_can_create_a_bom(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->actingAs(User::where('email', 'ppic@geumcheon.local')->firstOrFail());

        $this->post(route('boms.store'), $this->payload($fg, [$this->item()]))
            ->assertSessionHasNoErrors();

        $this->assertTrue(Bom::query()->where('part_id', $fg->id)->exists());
    }

    private function existingBom(): Bom
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [$this->item()]))
            ->assertSessionHasNoErrors();

        return Bom::query()->where('part_id', $fg->id)->firstOrFail();
    }

    public function test_edit_page_shows_bom_items_ordered_by_sequence(): void
    {
        $bom = $this->existingBom();

        $this->get(route('boms.edit', $bom))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Form')
                ->where('bom.id', $bom->id)
                ->has('items', 1)
                ->where('items.0.sequence', 10));
    }

    public function test_update_replaces_items_on_the_same_bom_record(): void
    {
        $bom = $this->existingBom();
        $bomNo = $bom->bom_no;

        $this->put(route('boms.update', $bom), $this->payload($bom->part, [
            $this->item(['sequence' => 30, 'child_qty' => 9]),
            $this->item(['sequence' => 40, 'child_qty' => 4]),
        ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('boms.show', $bom));

        $bom->refresh();

        $this->assertSame(1, Bom::withTrashed()->where('part_id', $bom->part_id)->count(), 'Edit tidak boleh membuat BOM baru.');
        $this->assertSame($bomNo, $bom->bom_no, 'Nomor BOM tidak boleh berubah saat edit.');
        $this->assertSame(2, BomItem::where('bom_id', $bom->id)->count());
        $this->assertSame(
            [30, 40],
            BomItem::where('bom_id', $bom->id)->orderBy('sequence')->pluck('sequence')->map(fn ($v) => (int) $v)->all(),
        );
    }

    public function test_update_removes_items_that_are_no_longer_sent(): void
    {
        $bom = $this->existingBom();
        $this->assertSame(1, BomItem::where('bom_id', $bom->id)->count());

        $this->put(route('boms.update', $bom), $this->payload($bom->part, [
            $this->item(['sequence' => 10]),
            $this->item(['sequence' => 20]),
        ]))->assertSessionHasNoErrors();

        $kept = BomItem::where('bom_id', $bom->id)->orderBy('sequence')->firstOrFail();

        $this->put(route('boms.update', $bom), $this->payload($bom->part, [
            $this->item(['sequence' => 20]),
        ]))->assertSessionHasNoErrors();

        $this->assertSame(1, BomItem::where('bom_id', $bom->id)->count());
        $this->assertSame(20, (int) BomItem::where('bom_id', $bom->id)->value('sequence'));
        $this->assertNull(BomItem::find($kept->id), 'Item yang dihapus tidak boleh tertinggal.');
    }

    public function test_update_rejects_part_that_is_not_fg(): void
    {
        $bom = $this->existingBom();
        $material = $this->makePart('MATERIAL');

        $this->put(route('boms.update', $bom), $this->payload($material, [$this->item()]))
            ->assertSessionHasErrors('part_id');
    }

    public function test_update_rejects_part_that_already_owns_another_bom(): void
    {
        $bom = $this->existingBom();
        $other = $this->existingBom();

        $this->put(route('boms.update', $bom), $this->payload($other->part, [$this->item()]))
            ->assertSessionHasErrors('part_id');
    }

    public function test_update_writes_nothing_when_an_item_is_invalid(): void
    {
        $bom = $this->existingBom();
        $originalQty = (float) BomItem::where('bom_id', $bom->id)->value('child_qty');

        $invalid = $this->item(['sequence' => 99]);
        unset($invalid['child_part_id']);

        $this->put(route('boms.update', $bom), $this->payload($bom->part, [$invalid]))
            ->assertSessionHasErrors('items.0.child_part_id');

        $this->assertSame(1, BomItem::where('bom_id', $bom->id)->count());
        $this->assertSame($originalQty, (float) BomItem::where('bom_id', $bom->id)->value('child_qty'));
    }

    /**
     * Data BOM hasil impor memuat baris komponen berjumlah 0 (FOAM PU BLACK &
     * OPP TRANS pada BOM REINFORCE ASSEMBLY). Baris seperti itu harus tetap bisa
     * disimpan apa adanya saat operator mengubah bagian lain dari BOM — kalau
     * tidak, BOM tersebut sama sekali tidak bisa diedit.
     */
    public function test_update_keeps_legacy_zero_quantity_rows_editable(): void
    {
        $bom = $this->existingBom();
        $legacyChild = $this->makePart('MATERIAL');

        $bom->items()->create([
            'sequence' => 20,
            'child_part_id' => $legacyChild->id,
            'child_qty' => 0,
            'uom_rm' => 'PCS',
        ]);

        $this->put(route('boms.update', $bom), $this->payload($bom->part, [
            $this->item(['sequence' => 10, 'child_qty' => 7]),
            [
                'sequence' => 20,
                'child_part_id' => $legacyChild->id,
                'child_qty' => 0,
                'uom_rm' => 'PCS',
            ],
        ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('boms.show', $bom));

        $this->assertSame(7.0, (float) BomItem::where('bom_id', $bom->id)->where('sequence', 10)->value('child_qty'));
        $this->assertSame(0.0, (float) BomItem::where('bom_id', $bom->id)->where('sequence', 20)->value('child_qty'));
    }

    /**
     * Pelonggaran di atas hanya berlaku untuk update; BOM baru tetap tidak boleh
     * dibuat dengan komponen berjumlah 0.
     */
    public function test_store_still_rejects_zero_quantity(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [$this->item(['child_qty' => 0])]))
            ->assertSessionHasErrors('items.0.child_qty');

        $this->assertSame(0, Bom::withTrashed()->where('part_id', $fg->id)->count());
    }

    /**
     * Pesan validasi harus memakai nama kolom yang terbaca. Sebelum katalog
     * `validation.attributes` memuat key `items.*`, pesan tampil sebagai
     * `items.8.child_qty` sehingga operator tidak tahu kolom mana yang salah.
     */
    public function test_update_error_message_uses_a_readable_column_name(): void
    {
        $bom = $this->existingBom();

        $invalid = $this->item(['sequence' => 99]);
        unset($invalid['child_part_id']);

        $this->put(route('boms.update', $bom), $this->payload($bom->part, [$invalid]))
            ->assertSessionHasErrors('items.0.child_part_id');

        $message = (string) session('errors')->first('items.0.child_part_id');
        $label = trans('validation.attributes')['items.*.child_part_id'] ?? null;

        $this->assertNotNull($label, 'Nama kolom untuk items.*.child_part_id harus ada di katalog validasi.');
        $this->assertStringNotContainsString('items.0.child_part_id', $message, 'Pesan tidak boleh memakai key mentah.');
        $this->assertStringContainsString($label, $message);
    }

    /**
     * Baris kosong hasil "Tambah baris" harus disaring sebelum dikirim, dan
     * error per baris diringkas tepat di atas tombol Simpan. Tanpa itu klik
     * Simpan terlihat tidak melakukan apa pun karena pesannya muncul di luar
     * layar, di baris yang salah.
     */
    public function test_bom_form_filters_blank_rows_and_summarizes_errors_next_to_submit(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Master/Bom/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString('.filter(({ row }) => rowHasData(row))', $source, 'Baris kosong harus disaring.');
        $this->assertStringContainsString("t('master.bomItemsRequired')", $source);
        $this->assertStringContainsString(':id="`bom-row-${i + 1}`"', $source, 'Setiap baris butuh anchor untuk digulir.');

        $alert = 'v-if="clientError || errorList.length > 0"';
        $alertPos = strpos($source, $alert);
        $submitPos = strpos($source, 'type="submit"');

        $this->assertNotFalse($alertPos, 'Ringkasan error harus dirender.');
        $this->assertNotFalse($submitPos);
        $this->assertLessThan($submitPos, $alertPos, 'Ringkasan error harus berada tepat sebelum tombol Simpan.');
    }

    public function test_edit_and_update_are_forbidden_without_bom_update_permission(): void
    {
        $bom = $this->existingBom();

        $this->actingAs(User::where('email', 'warehouse@geumcheon.local')->firstOrFail());

        $this->get(route('boms.edit', $bom))->assertForbidden();
        $this->put(route('boms.update', $bom), $this->payload($bom->part, [$this->item()]))->assertForbidden();
    }

    public function test_form_page_receives_the_options_the_ui_needs(): void
    {
        $bom = $this->existingBom();

        $this->get(route('boms.edit', $bom))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Form')
                ->has('items', 1)
                ->has('materials')
                ->has('processes')
                ->has('machines')
                ->has('uoms')
                ->where('bom.part.id', $bom->part_id)
                ->where('fgParts.0.id', $bom->part_id));
    }

    public function test_create_form_offers_no_bom_items_to_seed(): void
    {
        $this->get(route('boms.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Form')
                ->where('bom', null)
                ->missing('items'));
    }

    public function test_bom_no_is_protected_by_a_unique_index(): void
    {
        $first = $this->makeFgWithoutBom();
        $second = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($first, [$this->item()]))
            ->assertSessionHasNoErrors();

        $no = Bom::where('part_id', $first->id)->value('bom_no');

        $this->expectException(QueryException::class);

        Bom::create([
            'part_id' => $second->id,
            'bom_no' => $no,
            'version' => '1.0',
            'is_active' => true,
        ]);
    }

    public function test_editing_a_bom_does_not_corrupt_existing_work_orders(): void
    {
        $bom = $this->existingBom();

        // WO menyalin item BOM saat dibuat; tidak ada FK ke bom_items.
        $wo = WorkOrder::create([
            'wo_no' => 'WO-SNAP-'.uniqid(),
            'part_id' => $bom->part_id,
            'qty' => 5,
            'status' => 'planned',
            'planned_date' => now()->toDateString(),
        ]);

        foreach ($bom->items()->get() as $item) {
            WorkOrderItem::create([
                'work_order_id' => $wo->id,
                'sequence' => $item->sequence,
                'child_part_id' => $item->child_part_id,
                'child_qty' => $item->child_qty,
                'uom_rm' => $item->uom_rm,
            ]);
        }

        $before = WorkOrderItem::where('work_order_id', $wo->id)->count();
        $this->assertGreaterThan(0, $before);

        // Ganti seluruh isi BOM dengan satu baris berbeda.
        $this->put(route('boms.update', $bom), $this->payload($bom->part, [
            $this->item(['sequence' => 90, 'child_qty' => 7]),
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            $before,
            WorkOrderItem::where('work_order_id', $wo->id)->count(),
            'Item Work Order adalah salinan saat dibuat dan tidak boleh ikut berubah saat BOM diedit.',
        );
    }

    public function test_store_accepts_minimal_ui_payload_for_fg_or_wip_and_renders_show(): void
    {
        $wip = $this->makePart('WIP', 'WIPBOM');
        $child = $this->makePart('MATERIAL');

        $response = $this->followingRedirects()->post(route('boms.store'), [
            'part_id' => $wip->id,
            'version' => '1.0',
            'items' => [[
                'sequence' => null,
                'process_id' => null,
                'machine_id' => null,
                'parent_part_id' => null,
                'parent_part_name' => '',
                'parent_qty' => null,
                'parent_uom' => '',
                'child_part_id' => $child->id,
                'child_part_name' => $child->part_name,
                'size' => '',
                'child_qty' => 1,
                'uom_rm' => 'PCS',
                'special_code' => '',
                'source' => '',
                'output_type' => BomItem::OUTPUT_NORMAL,
            ]],
        ]);

        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Show')
                ->where('bom.part_id', $wip->id)
                ->has('bom.items', 1));
    }

    public function test_store_rejects_soft_deleted_parts_without_crashing(): void
    {
        $fg = $this->makeFgWithoutBom();
        $deletedChild = $this->makePart('MATERIAL');
        $deletedChild->delete();

        $this->post(route('boms.store'), $this->payload($fg, [
            $this->item(['child_part_id' => $deletedChild->id]),
        ]))
            ->assertSessionHasErrors(['items.0.child_part_id']);

        $deletedFg = $this->makeFgWithoutBom();
        $deletedFg->delete();

        $this->post(route('boms.store'), $this->payload($deletedFg, [$this->item()]))
            ->assertSessionHasErrors(['part_id']);

        $this->assertSame(0, Bom::withTrashed()->whereIn('part_id', [$fg->id, $deletedFg->id])->count());
    }

    public function test_store_zero_quantity_error_uses_readable_column_name(): void
    {
        $fg = $this->makeFgWithoutBom();

        $this->post(route('boms.store'), $this->payload($fg, [$this->item(['child_qty' => 0])]))
            ->assertSessionHasErrors('items.0.child_qty');

        $message = (string) session('errors')->first('items.0.child_qty');
        $label = trans('validation.attributes')['items.*.child_qty'] ?? null;

        $this->assertNotNull($label);
        $this->assertStringNotContainsString('items.0.child_qty', $message);
        $this->assertStringContainsString($label, $message);
    }

    public function test_create_form_includes_model_for_fg_parts_picker(): void
    {
        $fg = $this->makePart('FG', 'BOMMODEL');
        $fg->update(['model' => 'OMEGA 9']);

        $this->get(route('boms.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Bom/Form')
                ->where('fgParts', function ($parts) use ($fg) {
                    $row = collect($parts)->firstWhere('id', $fg->id);

                    return $row !== null && ($row['model'] ?? null) === 'OMEGA 9';
                }));

        $source = file_get_contents(resource_path('js/Pages/Master/Bom/Form.vue'));
        $this->assertNotFalse($source);
        $this->assertStringContainsString('fgPartOptions', $source);
        $this->assertStringContainsString('part.model', $source);
    }
}
