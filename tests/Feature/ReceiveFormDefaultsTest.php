<?php

namespace Tests\Feature;

use App\Models\IncomingArrival;
use App\Models\IncomingArrivalItem;
use App\Models\IncomingReceive;
use App\Models\Part;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ReceiveMaterialService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ReceiveFormDefaultsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::where('email', 'admin@geumcheon.local')->firstOrFail());
    }

    public function test_receive_form_uses_remaining_arrival_qty_and_arrival_unit_as_defaults(): void
    {
        $part = Part::where('part_number', 'AAN30056405')->firstOrFail();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-RECEIVE-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
            'invoice_no' => 'INV-FORM-1',
            'pen_no' => 'PEN-FORM-1',
            'aju_no' => 'AJU-FORM-1',
        ]);
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 100,
            'unit_goods' => 'SHEET',
            'qty_bundle' => 4,
            'unit_bundle' => 'PALLET',
            'weight_nett' => null,
        ]);

        $this->get(route('receive.create', $item))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('arrivalItem.unit_goods', 'SHEET')
                ->where('remainingQty', 100)
                ->where('remainingGoodsQty', 100)
                ->where('remainingNetWeight', 0)
                ->where('arrivalItem.qty_bundle', 4)
                ->where('arrivalItem.unit_bundle', 'PALLET')
                ->where('arrivalItem.arrival.invoice_no', 'INV-FORM-1')
                ->where('arrivalItem.arrival.pen_no', 'PEN-FORM-1')
                ->where('arrivalItem.arrival.aju_no', 'AJU-FORM-1')
                ->where('packingTypes', fn ($types) => collect($types)->contains('COIL')));
    }

    /**
     * Item berbasis berat: qty memakai satuan barang (mis. COIL), sedangkan
     * net weight selalu KGM. Form harus menerima sisa keduanya secara terpisah
     * supaya auto-distribute tidak mengisi net weight dengan angka qty
     * (825 COIL berubah menjadi 825 KGM).
     */
    public function test_receive_form_exposes_remaining_goods_qty_and_net_weight_separately(): void
    {
        $part = Part::where('part_number', 'AAN30056405')->firstOrFail();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-RECEIVE-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 250,
            'unit_goods' => 'COIL',
            'weight_nett' => 825,
            'unit_weight' => 'KGM',
        ]);

        $this->get(route('receive.create', $item))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('weightBasis', true)
                ->where('remainingQty', 825)
                ->where('maxReceivable', 825)
                ->where('remainingGoodsQty', 250)
                ->where('remainingNetWeight', 825));
    }

    /**
     * Setelah sebagian diterima, sisa qty dan sisa net weight harus berkurang
     * sendiri-sendiri; qty 100 COIL tidak boleh mengurangi 100 KGM.
     */
    public function test_receive_form_remaining_tracks_partial_receives_in_both_units(): void
    {
        $part = Part::where('part_number', 'AAN30056405')->firstOrFail();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-RECEIVE-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 250,
            'unit_goods' => 'COIL',
            'weight_nett' => 825,
            'unit_weight' => 'KGM',
        ]);
        IncomingReceive::create([
            'arrival_item_id' => $item->id,
            'part_id' => $part->id,
            'tag' => 'TAG-PARTIAL',
            'qty' => 100,
            'qty_unit' => 'COIL',
            'weight' => 330,
            'net_weight' => 330,
            'qc_status' => 'pass',
        ]);

        $this->get(route('receive.create', $item))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('remainingQty', 495)
                ->where('maxReceivable', 495)
                ->where('remainingGoodsQty', 150)
                ->where('remainingNetWeight', 495));
    }

    /**
     * Form penerimaan selalu menyediakan beberapa baris bundle kosong (default
     * 4 bundle x 3 packing). Server menolak tag ber-qty 0, jadi baris kosong
     * harus disaring sebelum dikirim — kalau tidak, klik Simpan tidak
     * menghasilkan apa pun dan stok tidak pernah masuk.
     */
    public function test_receive_form_filters_empty_bundles_before_submitting(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString(
            'const filled = bundles.value.filter',
            $source,
            'Form harus menyaring bundle tanpa qty sebelum membentuk payload.',
        );
        $this->assertStringContainsString(
            'form.tags = filled.map',
            $source,
            'Payload tags harus dibentuk dari bundle yang terisi saja.',
        );
    }

    /**
     * No. Faktur harus terlihat di form penerimaan. Label cetak memakai
     * invoice dari dokumen arrival, sedangkan `incoming_receives.invoice_no`
     * hanyalah snapshot — operator perlu melihat nomor yang sebenarnya
     * dipakai label sebelum menyimpan.
     */
    public function test_receive_form_shows_arrival_invoice_as_read_only(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString("t('incoming.invoiceNo')", $source);
        $this->assertStringContainsString(":value=\"arrivalItem.arrival?.invoice_no || '—'\"", $source);
        $this->assertMatchesRegularExpression(
            '/:value="arrivalItem\.arrival\?\.invoice_no[^>]*\n\s*readonly/s',
            $source,
            'No. Faktur hanya informasi dari master arrival, bukan input.',
        );
    }

    /**
     * Error validasi per baris (`tags.<n>.<field>`) tidak dirender di dalam
     * tabel, jadi harus ada ringkasan — tanpa itu penolakan server tidak
     * terlihat sama sekali.
     */
    public function test_receive_form_surfaces_per_row_server_errors(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString('const rowErrors = computed', $source);
        $this->assertStringContainsString('v-if="rowErrors.length > 0"', $source);
        $this->assertStringContainsString('role="alert"', $source);
    }

    /**
     * Skenario nyata: item tanpa `qty_bundle` (form default 4 bundle) dan
     * pengguna hanya mengisi satu tag. Penerimaan harus tersimpan dan stok
     * terposting sebesar qty tag itu.
     */
    public function test_receiving_a_single_filled_bundle_saves_and_posts_stock(): void
    {
        $part = Part::where('part_number', 'AAN30056405')->firstOrFail();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-RECEIVE-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 100,
            'unit_goods' => 'PCS',
            'qty_bundle' => null,
            'unit_bundle' => null,
            'weight_nett' => null,
        ]);

        $this->post(route('receive.store', $item), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 1234 GCI',
            'location_code' => 'BULK-AREA',
            'tags' => [[
                'tag' => 'RECV-ONE-'.uniqid(),
                'qty' => 100,
                'qty_unit' => 'PCS',
                'bundle_count' => 1,
                'bundle_qty' => 1,
                'bundle_unit' => 'BUNDLE',
                'packing_count' => 1,
                'packing_type' => 'BOX',
                'packing_qty' => 100,
                'net_weight' => null,
                'gross_weight' => null,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, $item->receives()->count(), 'Penerimaan harus tersimpan.');
        $this->assertDatabaseHas('part_stocks', [
            'part_id' => $part->id,
            'qty' => 100,
        ]);
    }

    /**
     * No. PEN diisi saat penerimaan, tetapi input-nya sempat hilang dari form
     * (hanya No. AJU yang dirender) sehingga nilainya tidak pernah bisa diisi.
     */
    public function test_receive_form_renders_pen_no_input(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString('v-model="form.pen_no"', $source);
        $this->assertStringContainsString("t('incoming.penNo')", $source);
        $this->assertStringContainsString('v-model="form.pen_date"', $source);
        $this->assertStringContainsString("t('incoming.penDate')", $source);
        $this->assertStringContainsString('v-model="form.aju_date"', $source);
        $this->assertStringContainsString("t('incoming.ajuDate')", $source);
    }

    /**
     * Net weight receive dihitung dari ((Total Net Weight / Total Qty Barang) × Qty/packing)
     * baik saat mengetik Qty/packing maupun saat auto-distribusi, untuk semua tipe packing.
     */
    public function test_receive_form_calculates_net_weight_from_arrival_weight_per_unit_qty(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString('const netWeightPerUnit = computed', $source);
        $this->assertStringContainsString('totalNet / totalQty', $source);
        $this->assertStringContainsString('round4(netWeightPerUnit.value * qty)', $source);
    }

    public function test_receive_store_auto_calculates_packing_net_weight_from_qty_ratio(): void
    {
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-RATIO-'.uniqid(),
            'invoice_no' => 'INV-RATIO-01',
            'supplier_id' => Supplier::query()->value('id'),
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);

        // Total Net Weight = 2500 KG, Total Qty Barang = 1000 SHEET -> 2.5 KG / SHEET
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => Part::where('part_number', 'AAN30056405')->firstOrFail()->id,
            'qty_goods' => 1000,
            'unit_goods' => 'SHEET',
            'weight_nett' => 2500,
            'unit_weight' => 'KGM',
        ]);

        $this->post(route('receive.store', $item), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9123 GCI',
            'location_code' => 'BULK-AREA',
            'tags' => [[
                'tag' => 'TAG-RATIO-1',
                'qty' => 200,
                'qty_unit' => 'SHEET',
                'net_weight' => 500,
                'bundle_count' => 1,
                'bundle_qty' => 1,
                'bundle_unit' => 'PALLET',
                'packing_count' => 2,
                'packing_type' => 'SHEET',
                'packing_qty' => 100,
                'packings' => [
                    ['sequence' => 1, 'qty' => 120, 'uom' => 'SHEET'],
                    ['sequence' => 2, 'qty' => 80, 'uom' => 'SHEET'],
                ],
            ]],
        ])->assertRedirect();

        $receive = IncomingReceive::where('tag', 'TAG-RATIO-1')->firstOrFail();
        $packings = $receive->packings()->orderBy('sequence')->get();

        // 120 * (2500 / 1000) = 300 KG; 80 * (2500 / 1000) = 200 KG
        $this->assertEqualsWithDelta(300.0, (float) $packings[0]->net_weight, 1e-4);
        $this->assertEqualsWithDelta(200.0, (float) $packings[1]->net_weight, 1e-4);
    }

    /**
     * Semua penolakan (validasi klien maupun server) harus tampil di dekat
     * tombol Simpan. Sebelumnya pesan validasi klien dirender di atas tabel —
     * di luar layar saat pengguna menekan Simpan — sehingga klik Simpan
     * terlihat "tidak terjadi apa-apa".
     */
    public function test_receive_form_renders_blocking_errors_next_to_submit_button(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $alert = 'v-if="clientError || rowErrors.length > 0 || otherErrors.length > 0"';
        $this->assertStringContainsString($alert, $source, 'Alert harus merangkum error klien, error baris, dan error server.');
        $this->assertStringContainsString('otherErrors', $source, 'Error server non-tag harus ikut ditampilkan.');
        $this->assertStringNotContainsString('<p v-if="clientError"', $source, 'Pesan klien tidak boleh dirender jauh di atas tombol Simpan.');

        $alertPos = strpos($source, $alert);
        $submitPos = strpos($source, 'type="submit"');

        $this->assertNotFalse($alertPos);
        $this->assertNotFalse($submitPos);
        $this->assertLessThan($submitPos, $alertPos, 'Alert harus berada tepat sebelum tombol Simpan.');
    }

    /**
     * Atribut HTML `required` membuat browser memblokir submit sebelum handler
     * Vue berjalan. Tooltip validasi native muncul di input yang ada di atas
     * layar, sehingga tombol Simpan di bagian bawah terlihat "tidak terjadi
     * apa-apa". Validasi wajib tetap di JS supaya pesannya tampil di dekat
     * tombol Simpan.
     */
    public function test_receive_form_does_not_use_native_required_attribute(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertDoesNotMatchRegularExpression(
            '/^\s+required\s*$/m',
            $source,
            'Atribut `required` memblokir submit tanpa pesan yang terlihat; pakai validasi JS.'
        );
    }

    /**
     * Item kedatangan boleh dibuat tanpa part master. Dulu `postStock` hanya
     * `return` untuk kasus itu: penerimaan tersimpan tetapi stok tidak pernah
     * dibuat. Sekarang harus ditolak dengan pesan yang terlihat.
     */
    public function test_receive_without_master_part_is_rejected_instead_of_silently_skipped(): void
    {
        $tag = 'NO-PART-'.uniqid();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-NOPART-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => null,
            'material_group' => 'STEEL PLATE',
            'qty_goods' => 10,
            'unit_goods' => 'KGM',
            'weight_nett' => 10,
        ]);

        $this->post(route('receive.store', $item), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 1234 GCI',
            'location_code' => 'BULK-AREA',
            'tags' => [[
                'tag' => $tag,
                'qty' => 10,
                'qty_unit' => 'KGM',
                'net_weight' => 10,
            ]],
        ])->assertSessionHasErrors('tags');

        $this->assertSame(0, $item->receives()->count(), 'Penerimaan harus dibatalkan, bukan tersimpan tanpa stok.');
        $this->assertDatabaseMissing('part_stocks', ['tag' => $tag]);
    }

    public function test_receive_form_prefills_section_1_from_previous_receive_in_same_arrival_and_invoice(): void
    {
        $parts = Part::query()->where('is_active', true)->limit(2)->get();
        $this->assertCount(2, $parts);

        $invoiceNo = 'INV-PREFILL-'.uniqid();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-PREFILL-1-'.uniqid(),
            'invoice_no' => $invoiceNo,
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => false,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);

        $item1 = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $parts[0]->id,
            'qty_goods' => 100,
            'unit_goods' => 'SHEET',
            'weight_nett' => 500,
            'unit_weight' => 'KGM',
        ]);
        $item2 = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $parts[1]->id,
            'qty_goods' => 200,
            'unit_goods' => 'SHEET',
            'weight_nett' => 1000,
            'unit_weight' => 'KGM',
        ]);

        // Item pertama belum punya penerimaan sebelumnya → prefilled = false.
        $this->get(route('receive.create', $item1))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('section1Prefill.prefilled', false)
                ->where('section1Prefill.truck_no', '')
                ->where('section1Prefill.driver_name', ''));

        $this->post(route('receive.store', $item1), [
            'receive_date' => '2026-11-26',
            'truck_no' => 'b9374peh, B9390BEI, b9505teh, B9149BEI',
            'driver_name' => 'Slamet, Budi Santoso, Agus',
            'location_code' => 'BULK-AREA',
            'pen_no' => '041064',
            'pen_date' => '2026-09-18',
            'aju_no' => '00097',
            'aju_date' => '2026-09-18',
            'tags' => [[
                'tag' => 'TAG-PREF-1-'.uniqid(),
                'qty' => 100,
                'qty_unit' => 'SHEET',
                'bundle_count' => 1,
                'bundle_unit' => 'PALLET',
                'packing_count' => 1,
                'packing_type' => 'PALLET',
                'packing_qty' => 100,
                'net_weight' => 500,
            ]],
        ])->assertRedirect(route('receive.show', $arrival));

        // Item kedua di arrival yang sama otomatis terisi Bagian 1 dari item pertama.
        $this->get(route('receive.create', $item2))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('section1Prefill.prefilled', true)
                ->where('section1Prefill.receive_date', '2026-11-26')
                ->where('section1Prefill.truck_no', 'B9374PEH, B9390BEI, B9505TEH, B9149BEI')
                ->where('section1Prefill.driver_name', 'Slamet, Budi Santoso, Agus')
                ->where('section1Prefill.location_code', 'BULK-AREA')
                ->where('section1Prefill.pen_no', '041064')
                ->where('section1Prefill.pen_date', '2026-09-18')
                ->where('section1Prefill.aju_no', '00097')
                ->where('section1Prefill.aju_date', '2026-09-18'));

        // Kedatangan terpisah dengan nomor faktur yang sama juga ikut terisi otomatis.
        $sameInvoiceArrival = IncomingArrival::create([
            'arrival_no' => 'ARV-PREFILL-2-'.uniqid(),
            'invoice_no' => $invoiceNo,
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => false,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $item3 = IncomingArrivalItem::create([
            'arrival_id' => $sameInvoiceArrival->id,
            'part_id' => $parts[1]->id,
            'qty_goods' => 50,
            'unit_goods' => 'SHEET',
            'weight_nett' => 250,
            'unit_weight' => 'KGM',
        ]);

        $this->get(route('receive.create', $item3))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('section1Prefill.prefilled', true)
                ->where('section1Prefill.truck_no', 'B9374PEH, B9390BEI, B9505TEH, B9149BEI')
                ->where('section1Prefill.driver_name', 'Slamet, Budi Santoso, Agus')
                ->where('section1Prefill.pen_no', '041064')
                ->where('section1Prefill.aju_no', '00097'));
    }

    public function test_receive_supports_long_multiple_trucks_and_drivers_on_store_and_update(): void
    {
        $part = Part::where('part_number', 'AAN30056405')->firstOrFail();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-MULTI-TRUCK-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $item = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 100,
            'unit_goods' => 'PCS',
            'weight_nett' => null,
        ]);

        // Tolak truck_no yang hanya berisi koma / spasi.
        $this->post(route('receive.store', $item), [
            'receive_date' => '2026-11-26',
            'truck_no' => ' , , ',
            'location_code' => 'BULK-AREA',
            'tags' => [[
                'tag' => 'TAG-EMPTY-TRUCK',
                'qty' => 10,
                'qty_unit' => 'PCS',
            ]],
        ])->assertSessionHasErrors('truck_no');

        $manyTrucks = 'b9374peh, b9390bei, b9505teh, b9149bei, b9001gci, b9002gci, b9374peh';
        $manyDrivers = 'Slamet Riyadi, Budi Santoso, Agus Setiawan, Hendra Wijaya, Joko Susilo, Dedi Kurniawan';

        $tag = strtoupper('TAG-MULTI-'.uniqid());
        $this->post(route('receive.store', $item), [
            'receive_date' => '2026-11-26',
            'truck_no' => $manyTrucks,
            'driver_name' => $manyDrivers,
            'location_code' => 'BULK-AREA',
            'tags' => [[
                'tag' => $tag,
                'qty' => 50,
                'qty_unit' => 'PCS',
                'bundle_count' => 1,
                'bundle_unit' => 'PALLET',
                'packing_count' => 1,
                'packing_type' => 'BOX',
                'packing_qty' => 50,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $receive = IncomingReceive::where('tag', $tag)->firstOrFail();
        $this->assertSame('B9374PEH, B9390BEI, B9505TEH, B9149BEI, B9001GCI, B9002GCI', $receive->truck_no);
        $this->assertSame($manyDrivers, $receive->driver_name);

        $this->put(route('receive.update', $receive), [
            'receive_date' => '2026-11-26',
            'tag' => $tag,
            'truck_no' => 'b9374peh, b9999xyz',
            'driver_name' => 'Slamet, Roni',
            'location_code' => 'BULK-AREA',
            'qty' => 50,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $receive->refresh();
        $this->assertSame('B9374PEH, B9999XYZ', $receive->truck_no);
        $this->assertSame('Slamet, Roni', $receive->driver_name);
    }

    public function test_receive_form_supports_per_tag_total_qty_auto_distribution(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Incoming/Receive/Form.vue'));
        $this->assertNotFalse($source);

        $this->assertStringContainsString("t('incoming.qtyTotalPerTag')", $source);
        $this->assertStringContainsString('v-model="b.total_qty"', $source);
        $this->assertStringContainsString('function distributeBundleQty', $source);
        $this->assertStringContainsString('splitEvenly(round4(total), bundle.packings.length)', $source);
        $this->assertStringNotContainsString('minimumPackingCount', $source, 'Menurunkan Packing Qty tidak boleh terkunci saat auto-distribute.');
    }

    public function test_non_coil_item_with_net_weight_uses_original_uom_qty_for_receive_show_form_and_store(): void
    {
        $part = Part::where('part_number', 'AAN30056405')->firstOrFail();
        $arrival = IncomingArrival::create([
            'arrival_no' => 'ARV-NONCOIL-'.uniqid(),
            'supplier_id' => Supplier::query()->value('id'),
            'is_local' => true,
            'status' => 'pending',
            'iqc_status' => 'passed',
        ]);
        $rollItem = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 20,
            'unit_goods' => 'ROLL',
            'qty_bundle' => 2,
            'unit_bundle' => 'BOX',
            'weight_nett' => 3.3,
            'unit_weight' => 'KGM',
        ]);
        $pcsItem = IncomingArrivalItem::create([
            'arrival_id' => $arrival->id,
            'part_id' => $part->id,
            'qty_goods' => 500,
            'unit_goods' => 'PCS',
            'qty_bundle' => 1,
            'unit_bundle' => 'BOX',
            'weight_nett' => 3,
            'unit_weight' => 'KGM',
        ]);

        $this->get(route('receive.show', $arrival))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Show')
                ->where('pending', function ($rows) use ($rollItem, $pcsItem): bool {
                    $roll = collect($rows)->firstWhere('item.id', $rollItem->id);
                    $pcs = collect($rows)->firstWhere('item.id', $pcsItem->id);

                    return $roll !== null && $pcs !== null
                        && (float) $roll['planned'] === 20.0
                        && (float) $roll['remaining'] === 20.0
                        && (float) $pcs['planned'] === 500.0
                        && (float) $pcs['remaining'] === 500.0;
                }));

        $this->get(route('receive.create', $rollItem))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Incoming/Receive/Form')
                ->where('weightBasis', false)
                ->where('totalPlanned', 20)
                ->where('remainingQty', 20)
                ->where('maxReceivable', 20)
                ->where('remainingGoodsQty', 20)
                ->where('remainingNetWeight', 3.3));

        $tag = 'TAG-ROLL-'.strtoupper(uniqid());
        $this->post(route('receive.store', $rollItem), [
            'receive_date' => now()->toDateString(),
            'truck_no' => 'B 9001 GCI',
            'location_code' => 'BULK-AREA',
            'tags' => [[
                'tag' => $tag,
                'qty' => 20,
                'qty_unit' => 'ROLL',
                'bundle_count' => 2,
                'bundle_unit' => 'BOX',
                'packing_count' => 1,
                'packing_type' => 'ROLL',
                'packing_qty' => 20,
                'net_weight' => 3.3,
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('receive.show', $arrival));

        $this->assertEqualsWithDelta(0.0, app(ReceiveMaterialService::class)->remainingQty($rollItem->fresh('receives')), 0.001);
        $this->assertDatabaseHas('part_stocks', [
            'part_id' => $part->id,
            'tag' => $tag,
            'qty' => 20,
            'qty_unit' => 'ROLL',
        ]);
    }
}
