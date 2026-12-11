<?php

namespace App\Exports\IncomingMigration;

class ReceiveTemplateSheet extends AbstractMigrationTemplateSheet
{
    public function title(): string
    {
        return '3_Receive';
    }

    protected function columns(): array
    {
        return [
            ['key' => 'arrival_ref', 'required' => true, 'width' => 18, 'format' => 'text', 'comment' => 'Harus cocok dengan arrival_ref di sheet 2_Arrival. Satu item arrival boleh dipecah menjadi beberapa baris coil/tag.'],
            ['key' => 'part_number', 'required' => true, 'width' => 22, 'format' => 'text', 'comment' => 'Harus ada pada arrival_ref tersebut di sheet 2_Arrival.'],
            ['key' => 'tag', 'required' => false, 'width' => 24, 'format' => 'text', 'comment' => 'Nomor TAG / QR fisik coil/bundle/lot. Kosong = sistem membuat tag otomatis (AUTO-...). Tidak boleh duplikat untuk part yang sama.'],
            ['key' => 'qty', 'required' => true, 'width' => 14, 'format' => 'number', 'comment' => 'Jumlah diterima (> 0). Total qty per (arrival_ref, part_number) tidak boleh melebihi qty_goods di sheet 2_Arrival.'],
            ['key' => 'qty_unit', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'Satuan receive (harus cocok dengan unit_goods di sheet 2_Arrival). Kosong = ikut unit_goods item arrival.'],
            ['key' => 'bundle_count', 'required' => false, 'width' => 14, 'format' => 'number', 'comment' => 'Jumlah pack/bundle untuk baris receive ini (>= 0).'],
            ['key' => 'bundle_qty', 'required' => false, 'width' => 14, 'format' => 'number', 'comment' => 'Isi/qty bundle (>= 0).'],
            ['key' => 'bundle_unit', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'Satuan packing/bundle (PALLET, BUNDLE, BAG, BOX, DRUM, COIL, SHEET, PCS).'],
            ['key' => 'net_weight', 'required' => false, 'width' => 15, 'format' => 'number', 'comment' => 'Berat bersih (KGM). Wajib > 0 untuk item berbasis berat/COIL (jika unit KGM dan net_weight kosong, otomatis disamakan dengan qty).'],
            ['key' => 'gross_weight', 'required' => false, 'width' => 15, 'format' => 'number', 'comment' => 'Berat kotor (KGM, >= 0).'],
            ['key' => 'location_code', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Kode lokasi penyimpanan aktif sesuai sheet 4_Referensi_Master (contoh: Rack-1, S1, BULK-AREA).'],
            ['key' => 'received_at', 'required' => false, 'width' => 18, 'format' => 'date', 'comment' => 'Tanggal/waktu penerimaan untuk urutan FIFO stok (YYYY-MM-DD). Kosong = eta_gci / eta / invoice_date arrival / hari ini.'],
            ['key' => 'truck_no', 'required' => false, 'width' => 16, 'format' => 'text', 'comment' => 'Nomor polisi truk pengirim.'],
            ['key' => 'driver_name', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Nama pengemudi / sopir.'],
            ['key' => 'jo_po_number', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Referensi JO / PO internal tambahan (opsional).'],
            ['key' => 'invoice_no', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Kosong = otomatis ikut invoice_no header arrival.'],
            ['key' => 'delivery_note_no', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Kosong = otomatis ikut delivery_note_no header arrival.'],
            ['key' => 'aju_no', 'required' => false, 'width' => 20, 'format' => 'text', 'comment' => 'Nomor AJU bea cukai (tersimpan ke dokumen arrival terkait).'],
            ['key' => 'aju_date', 'required' => false, 'width' => 14, 'format' => 'date', 'comment' => 'Tanggal AJU (YYYY-MM-DD).'],
            ['key' => 'qc_status', 'required' => false, 'width' => 12, 'format' => 'text', 'comment' => 'pass atau reject. Kosong = pass (langsung menambah stok FIFO jika qty > 0).'],
        ];
    }
}
