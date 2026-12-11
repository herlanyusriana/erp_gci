<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_results', function (Blueprint $table) {
            $table->boolean('is_rollover')->default(false)->after('label_status');
            $table->boolean('wip_handover_required')->default(false)->after('is_rollover');
        });

        Schema::create('production_wip_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_result_id')->constrained('production_results')->cascadeOnDelete();
            $table->foreignId('part_stock_id')->nullable()->constrained('part_stocks')->nullOnDelete();
            $table->foreignId('work_order_id')->constrained('work_orders');
            $table->foreignId('part_id')->constrained('parts');
            $table->foreignId('source_machine_id')->nullable()->constrained('machines')->nullOnDelete();
            $table->foreignId('target_machine_id')->constrained('machines');
            $table->string('tag')->nullable();
            $table->decimal('qty', 18, 4);
            $table->decimal('qty_consumed', 18, 4)->default(0);
            $table->string('uom', 20)->default('PCS');
            $table->boolean('is_rollover')->default(false);
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('operator_name', 120)->nullable();
            $table->timestamp('received_at');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['work_order_id', 'part_id', 'target_machine_id'], 'pwr_wo_part_target_idx');
            $table->index(['production_result_id'], 'pwr_result_idx');
            $table->index(['target_machine_id', 'received_at'], 'pwr_target_received_idx');
        });

        Schema::table('work_order_consumptions', function (Blueprint $table) {
            $table->foreignId('production_wip_receipt_id')
                ->nullable()
                ->after('production_material_receipt_id')
                ->constrained('production_wip_receipts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('work_order_consumptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('production_wip_receipt_id');
        });

        Schema::dropIfExists('production_wip_receipts');

        Schema::table('production_results', function (Blueprint $table) {
            $table->dropColumn(['is_rollover', 'wip_handover_required']);
        });
    }
};
