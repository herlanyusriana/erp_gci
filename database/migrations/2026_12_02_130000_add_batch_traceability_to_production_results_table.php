<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_results', function (Blueprint $table): void {
            $table->decimal('label_carry_over_qty_in', 12, 4)->default(0)->after('label_carry_over_source_id');
            $table->json('label_source_result_ids')->nullable()->after('label_carry_over_qty_in');
        });
    }

    public function down(): void
    {
        Schema::table('production_results', function (Blueprint $table): void {
            $table->dropColumn(['label_carry_over_qty_in', 'label_source_result_ids']);
        });
    }
};
