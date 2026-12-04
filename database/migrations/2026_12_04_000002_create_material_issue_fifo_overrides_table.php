<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_issue_fifo_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('work_order_id')->constrained('work_orders')->cascadeOnDelete();
            $table->foreignId('work_order_item_id')->constrained('work_order_items')->cascadeOnDelete();
            $table->foreignId('part_id')->nullable()->constrained('parts')->nullOnDelete();
            $table->foreignId('part_stock_id')->nullable()->constrained('part_stocks')->nullOnDelete();
            $table->string('requested_tag', 255);
            $table->string('requested_invoice', 255)->nullable();
            $table->string('requested_invoice_key', 255);
            $table->string('suggested_invoice', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('reason')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requested_operator_name', 120)->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->timestamps();

            $table->index(['work_order_id', 'status'], 'mifo_wo_status_idx');
            $table->index(['work_order_item_id', 'requested_invoice_key', 'status'], 'mifo_item_inv_status_idx');
            $table->index(['status', 'created_at'], 'mifo_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_issue_fifo_overrides');
    }
};
