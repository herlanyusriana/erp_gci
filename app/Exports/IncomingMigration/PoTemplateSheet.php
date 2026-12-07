<?php

namespace App\Exports\IncomingMigration;

class PoTemplateSheet extends AbstractMigrationTemplateSheet
{
    public function title(): string
    {
        return '1_PO';
    }

    protected function columns(): array
    {
        return [
            ['key' => 'po_no', 'required' => true, 'width' => 22, 'format' => 'text', 'comment' => 'Nomor PO unik (contoh: PO-IMP-2026-001). Jika PO punya lebih dari 1 item, ulangi po_no di baris berikutnya. PO yang sudah ada di sistem akan ditolak.'],
            ['key' => 'supplier_code', 'required' => true, 'width' => 18, 'format' => 'text', 'comment' => 'Kode supplier aktif sesuai sheet 4_Referensi_Master (contoh: SUP-001). Harus sama pada seluruh baris dengan po_no yang sama.'],
            ['key' => 'po_date', 'required' => false, 'width' => 15, 'format' => 'date', 'comment' => 'Tanggal PO (YYYY-MM-DD). Kosong = tanggal hari ini.'],
            ['key' => 'expected_date', 'required' => false, 'width' => 15, 'format' => 'date', 'comment' => 'Estimasi tanggal tiba (YYYY-MM-DD), harus >= po_date.'],
            ['key' => 'currency', 'required' => false, 'width' => 12, 'format' => 'text', 'comment' => 'Mata uang (USD, IDR, KRW, JPY). Kosong = otomatis USD (supplier import) / IDR (supplier local).'],
            ['key' => 'status', 'required' => false, 'width' => 14, 'format' => 'text', 'comment' => 'confirmed atau draft. Kosong = confirmed. PO yang punya data di sheet 2_Arrival wajib berstatus confirmed.'],
            ['key' => 'po_notes', 'required' => false, 'width' => 24, 'format' => 'text', 'comment' => 'Catatan header PO.'],
            ['key' => 'part_number', 'required' => true, 'width' => 22, 'format' => 'text', 'comment' => 'Part No aktif non-FG yang terdaftar di part_substitutes supplier tersebut (lihat sheet 4_Referensi_Master). Tidak boleh duplikat dalam 1 po_no.'],
            ['key' => 'size', 'required' => false, 'width' => 18, 'format' => 'text', 'comment' => 'Ukuran material. Kosong = otomatis diambil dari mapping substitute supplier.'],
            ['key' => 'qty', 'required' => true, 'width' => 14, 'format' => 'number', 'comment' => 'Jumlah order (> 0).'],
            ['key' => 'unit', 'required' => false, 'width' => 12, 'format' => 'text', 'comment' => 'Satuan PO sesuai master UOM (KGM, COIL, SHEET, PCS, BAG, ROLL, dll). Kosong = UOM master part.'],
            ['key' => 'price', 'required' => false, 'width' => 15, 'format' => 'number', 'comment' => 'Harga per unit (>= 0).'],
            ['key' => 'item_notes', 'required' => false, 'width' => 24, 'format' => 'text', 'comment' => 'Catatan per item PO.'],
        ];
    }
}
