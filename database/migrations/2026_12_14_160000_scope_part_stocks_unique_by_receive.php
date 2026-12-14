<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nomor tag penerimaan bersifat per-invoice (mis. setiap invoice baru mulai
 * dari TAG #1), bukan unik global per part lintas invoice.
 *
 * Karena itu:
 * - Stok hasil penerimaan (receive_id IS NOT NULL) dikunci unik per
 *   (part_id, tag, receive_id) agar invoice berbeda dengan tag sama tidak
 *   saling menimpa/menjumlahkan ke satu baris part_stocks, sekaligus tetap
 *   mengizinkan tag return (RTN-...) merujuk receive_id sumbernya.
 * - Stok non-penerimaan (WIP/FG, receive_id IS NULL) tetap unik per (part_id, tag).
 */
return new class extends Migration
{
    private const OLD_INDEX = 'part_stocks_part_id_tag_unique';

    private const RECEIVE_INDEX = 'part_stocks_part_id_tag_receive_unique';

    private const NON_RECEIVE_INDEX = 'part_stocks_non_receive_part_tag_unique';

    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::OLD_INDEX);

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS '.self::RECEIVE_INDEX
            .' ON part_stocks (part_id, tag, receive_id) WHERE deleted_at IS NULL AND tag IS NOT NULL AND receive_id IS NOT NULL'
        );

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS '.self::NON_RECEIVE_INDEX
            .' ON part_stocks (part_id, tag) WHERE deleted_at IS NULL AND receive_id IS NULL AND tag IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::RECEIVE_INDEX);
        DB::statement('DROP INDEX IF EXISTS '.self::NON_RECEIVE_INDEX);

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS '.self::OLD_INDEX
            .' ON part_stocks (part_id, tag) WHERE deleted_at IS NULL AND tag IS NOT NULL'
        );
    }
};
