<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $assy1 = DB::table('machines')
                ->whereNull('deleted_at')
                ->where(function ($q): void {
                    $q->whereIn(DB::raw('UPPER(TRIM(machine_name))'), ['ASSY. TPL KUKIL 1', 'ASSY TPL KUKIL 1'])
                        ->orWhere(DB::raw('UPPER(TRIM(machine_code))'), 'ASSY_TPL_KUKIL_1');
                })
                ->orderBy('id')
                ->first();

            $assy2 = DB::table('machines')
                ->whereNull('deleted_at')
                ->where(function ($q): void {
                    $q->whereIn(DB::raw('UPPER(TRIM(machine_name))'), ['ASSY. TPL KUKIL 2', 'ASSY TPL KUKIL 2'])
                        ->orWhere(DB::raw('UPPER(TRIM(machine_code))'), 'ASSY_TPL_KUKIL_2');
                })
                ->orderBy('id')
                ->first();

            if ($assy1 === null || $assy2 === null) {
                return;
            }

            $partIds = DB::table('parts')
                ->whereNull('deleted_at')
                ->where(function ($q): void {
                    $q->whereIn(DB::raw('UPPER(TRIM(part_number))'), ['INO1S', '5040JA3071C'])
                        ->orWhereRaw('UPPER(TRIM(COALESCE(model, \'\'))) = ?', ['5040JA3071C']);
                })
                ->pluck('id')
                ->all();

            if ($partIds === []) {
                return;
            }

            $locationCode2 = DB::table('locations')
                ->whereNull('deleted_at')
                ->where('type', 'machine')
                ->whereRaw('LOWER(code) = ?', [mb_strtolower((string) $assy2->machine_code)])
                ->orderBy('id')
                ->value('code');

            $locationCode2 = ($locationCode2 !== null && $locationCode2 !== '')
                ? (string) $locationCode2
                : ($assy2->machine_code ?: null);

            DB::table('production_material_receipts')
                ->where('machine_id', $assy1->id)
                ->whereIn('part_id', $partIds)
                ->where('transfer_status', 'transferred')
                ->update([
                    'machine_id' => $assy2->id,
                    'location_code' => $locationCode2,
                    'updated_at' => now(),
                ]);
        });
    }

    public function down(): void {}
};
