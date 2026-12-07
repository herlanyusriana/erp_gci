<?php

namespace App\Exports\IncomingMigration;

class ArrivalTemplateSheet extends AbstractMigrationTemplateSheet
{
    public function title(): string
    {
        return '2_Arrival';
    }

    protected function columns(): array
    {
        return [
            ['key' => 'arrival_ref', 'required' => true, 'width' => 18, 'format' => 'text', 'comment' => 'Kode referensi pengelompokan arrival di Excel ini (contoh: ARV-01). Dipakai untuk menghubungkan sheet 3_Receive. Ulangi arrival_ref yang sama jika 1 shipment berisi banyak item.'],
            ['key' => 'po_no', 'required' => true, 'width' => 22, 'format' => 'text', 'comment' => 'Harus cocok dengan po_no di sheet 1_PO dan berstatus confirmed.'],
            ['key' => 'invoice_no', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Nomor Invoice supplier.'],
            ['key' => 'invoice_date', 'required' => false, 'width' => 15, 'format' => 'date', 'comment' => 'Tanggal Invoice (YYYY-MM-DD).'],
            ['key' => 'delivery_note_no', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Nomor Surat Jalan / DO (khususnya supplier local).'],
            ['key' => 'vessel', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Nama kapal / vessel (khusus import, kosongkan untuk local).'],
            ['key' => 'etd', 'required' => false, 'width' => 14, 'format' => 'date', 'comment' => 'Estimated Time of Departure (YYYY-MM-DD).'],
            ['key' => 'eta', 'required' => false, 'width' => 14, 'format' => 'date', 'comment' => 'Estimated Time of Arrival pelabuhan (YYYY-MM-DD).'],
            ['key' => 'eta_gci', 'required' => false, 'width' => 14, 'format' => 'date', 'comment' => 'Tanggal tiba di gudang GCI (YYYY-MM-DD).'],
            ['key' => 'bill_of_lading', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Nomor B/L (khusus import).'],
            ['key' => 'pen_no', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Nomor PEN / PIB.'],
            ['key' => 'pen_date', 'required' => false, 'width' => 14, 'format' => 'date', 'comment' => 'Tanggal PEN / PIB (YYYY-MM-DD).'],
            ['key' => 'aju_no', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Nomor AJU bea cukai.'],
            ['key' => 'aju_date', 'required' => false, 'width' => 14, 'format' => 'date', 'comment' => 'Tanggal AJU (YYYY-MM-DD).'],
            ['key' => 'trucking_code', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Kode perusahaan trucking aktif sesuai 4_Referensi_Master.'],
            ['key' => 'containers', 'required' => false, 'width' => 30, 'format' => 'text', 'comment' => 'Daftar container (khusus import), pisahkan dengan ";" atau ",". Format: NO_CONT atau NO_CONT|SEAL|SIZE. Contoh: MSCU1234567|SL01|40HC; MSCU7654321||20FT'],
            ['key' => 'price_term', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'Incoterms (CIF, FOB, EXW, CNF, dll).'],
            ['key' => 'hs_code', 'required' => false, 'width' => 16, 'format' => 'text', 'comment' => 'HS Code item/shipment.'],
            ['key' => 'port_of_loading', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Pelabuhan muat (contoh: BUSAN).'],
            ['key' => 'country', 'required' => false, 'width' => 16, 'format' => 'text', 'comment' => 'Negara asal barang.'],
            ['key' => 'arrival_notes', 'required' => false, 'width' => 24, 'format' => 'text', 'comment' => 'Catatan header arrival.'],
            ['key' => 'part_number', 'required' => true, 'width' => 22, 'format' => 'text', 'comment' => 'Part No yang ada pada po_no tersebut di sheet 1_PO. Tidak boleh duplikat dalam 1 arrival_ref.'],
            ['key' => 'material_group', 'required' => false, 'width' => 22, 'format' => 'text', 'comment' => 'Kelompok material. Kosong = otomatis dari mapping substitute supplier.'],
            ['key' => 'size', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Ukuran item arrival. Kosong = ikut size item PO / mapping substitute.'],
            ['key' => 'qty_goods', 'required' => true, 'width' => 14, 'format' => 'number', 'comment' => 'Jumlah barang yang datang (> 0). Akumulasi arrival per item PO tidak boleh melebihi qty PO.'],
            ['key' => 'unit_goods', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'Satuan barang datang (contoh: COIL, KGM, SHEET, PCS, BAG). Kosong = ikut unit item PO.'],
            ['key' => 'qty_bundle', 'required' => false, 'width' => 14, 'format' => 'number', 'comment' => 'Jumlah bundle / packing (opsional).'],
            ['key' => 'unit_bundle', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'Satuan packing (PALLET, BUNDLE, BAG, BOX, DRUM, COIL, SHEET, PCS).'],
            ['key' => 'weight_nett', 'required' => false, 'width' => 15, 'format' => 'number', 'comment' => 'Berat bersih (wajib > 0 jika satuan COIL/berat atau jika PO memakai satuan berat saat unit_goods non-berat).'],
            ['key' => 'unit_weight', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'Satuan berat (KGM, KG, GRAM, TON). Kosong = KGM bila weight_nett diisi.'],
            ['key' => 'weight_gross', 'required' => false, 'width' => 15, 'format' => 'number', 'comment' => 'Berat kotor (>= 0).'],
            ['key' => 'price', 'required' => false, 'width' => 15, 'format' => 'number', 'comment' => 'Harga satuan item arrival. Kosong = ikut harga item PO.'],
            ['key' => 'is_foc', 'required' => false, 'width' => 10, 'format' => 'text', 'comment' => 'YES / NO (atau 1 / 0). Kosong = NO.'],
            ['key' => 'item_notes', 'required' => false, 'width' => 24, 'format' => 'text', 'comment' => 'Catatan per item arrival.'],
        ];
    }
}
