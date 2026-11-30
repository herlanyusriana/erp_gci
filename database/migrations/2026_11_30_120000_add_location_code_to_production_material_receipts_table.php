<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_material_receipts', function (Blueprint $table) {
            $table->string('location_code', 40)->nullable()->after('machine_id');
            $table->index('location_code');
        });

        DB::statement("
            UPDATE production_material_receipts
            SET location_code = COALESCE(
                (
                    SELECT l.code
                    FROM machines AS m
                    JOIN locations AS l
                        ON l.type = 'machine'
                        AND LOWER(l.code) = LOWER(m.machine_code)
                    WHERE m.id = production_material_receipts.machine_id
                    ORDER BY l.id
                    LIMIT 1
                ),
                (
                    SELECT m.machine_code
                    FROM machines AS m
                    WHERE m.id = production_material_receipts.machine_id
                )
            )
            WHERE location_code IS NULL
        ");
    }

    public function down(): void
    {
        Schema::table('production_material_receipts', function (Blueprint $table) {
            $table->dropIndex(['location_code']);
            $table->dropColumn('location_code');
        });
    }
};
