<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $fgTypeId = DB::table('part_types')
                ->whereRaw('UPPER(code) = ?', ['FG'])
                ->value('id');

            if ($fgTypeId === null) {
                return;
            }

            $hasMissing = DB::table('parts')
                ->where('part_type_id', $fgTypeId)
                ->whereNull('uom_id')
                ->exists();

            if (! $hasMissing) {
                return;
            }

            $pcsUomId = DB::table('uoms')
                ->whereRaw('UPPER(code) = ?', ['PCS'])
                ->value('id');

            if ($pcsUomId === null) {
                $pcsUomId = DB::table('uoms')->insertGetId([
                    'code' => 'PCS',
                    'name' => 'Pieces',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('parts')
                ->where('part_type_id', $fgTypeId)
                ->whereNull('uom_id')
                ->update([
                    'uom_id' => $pcsUomId,
                    'updated_at' => now(),
                ]);
        });
    }

    public function down(): void {}
};
