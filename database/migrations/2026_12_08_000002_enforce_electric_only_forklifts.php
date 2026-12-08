<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('forklifts')
            ->where('power_type', '!=', 'electric')
            ->update(['power_type' => 'electric']);

        DB::table('forklift_checklist_items')
            ->whereIn('power_type', ['diesel', 'lpg'])
            ->update(['is_active' => false]);
    }

    public function down(): void
    {
        DB::table('forklift_checklist_items')
            ->whereIn('code', ['CHK-DSL-ENG', 'CHK-LPG-TANK'])
            ->update(['is_active' => true]);
    }
};
