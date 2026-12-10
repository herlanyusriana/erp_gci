<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('part_stocks', function (Blueprint $table) {
            $table->string('stock_category', 16)->default('ok')->after('qty_unit')->index();
            $table->foreignId('parent_part_stock_id')->nullable()->after('receive_id')->constrained('part_stocks')->nullOnDelete();
            $table->unsignedBigInteger('material_return_id')->nullable()->after('parent_part_stock_id')->index();
        });

        Schema::create('material_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_no', 32)->unique();
            $table->foreignId('work_order_id')->constrained('work_orders');
            $table->foreignId('work_order_item_id')->constrained('work_order_items');
            $table->foreignId('material_issue_id')->constrained('material_issues');
            $table->foreignId('material_issue_item_id')->constrained('material_issue_items');
            $table->foreignId('production_material_receipt_id')->nullable()->constrained('production_material_receipts')->nullOnDelete();
            $table->foreignId('part_id')->constrained('parts');
            $table->foreignId('source_part_stock_id')->nullable()->constrained('part_stocks')->nullOnDelete();
            $table->string('source_tag', 120)->index();
            $table->string('return_type', 16); // full | partial
            $table->string('condition', 16); // ok | ng
            $table->string('final_condition', 16)->nullable(); // ok | ng
            $table->decimal('qty', 14, 4);
            $table->decimal('received_qty', 14, 4)->nullable();
            $table->string('uom', 20);
            $table->string('status', 24)->index(); // pending_iqc | pending_warehouse | received_ok | received_ng | cancelled
            $table->string('ng_reason', 120)->nullable();
            $table->text('notes')->nullable();
            $table->json('photo_paths')->nullable();
            $table->boolean('replacement_requested')->default(false)->index();
            $table->decimal('replacement_fulfilled_qty', 14, 4)->default(0);
            $table->foreignId('requested_by')->constrained('users');
            $table->timestamp('requested_at');
            $table->foreignId('iqc_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('iqc_verified_at')->nullable();
            $table->text('iqc_notes')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->string('destination_location_code', 64)->nullable();
            $table->foreignId('result_part_stock_id')->nullable()->constrained('part_stocks')->nullOnDelete();
            $table->string('result_tag', 120)->nullable()->index();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('part_stocks', function (Blueprint $table) {
            $table->foreign('material_return_id')->references('id')->on('material_returns')->nullOnDelete();
        });

        Schema::create('stock_ng_usages', function (Blueprint $table) {
            $table->id();
            $table->string('usage_no', 32)->unique();
            $table->foreignId('part_stock_id')->constrained('part_stocks');
            $table->foreignId('part_id')->constrained('parts');
            $table->string('tag', 120)->index();
            $table->string('usage_type', 24)->index(); // special_using | scrap | return_supplier
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->decimal('qty', 14, 4);
            $table->string('uom', 20);
            $table->text('reason');
            $table->foreignId('authorized_by')->constrained('users');
            $table->foreignId('executed_by')->constrained('users');
            $table->timestamp('executed_at');
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('material_issues', function (Blueprint $table) {
            $table->foreignId('replacement_for_return_id')->nullable()->after('work_order_id')->constrained('material_returns')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('material_issues', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replacement_for_return_id');
        });

        Schema::dropIfExists('stock_ng_usages');

        Schema::table('part_stocks', function (Blueprint $table) {
            $table->dropForeign(['material_return_id']);
            $table->dropConstrainedForeignId('parent_part_stock_id');
            $table->dropColumn(['stock_category', 'material_return_id']);
        });

        Schema::dropIfExists('material_returns');
    }
};
