<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor PO hanya perlu unik di antara baris aktif (`deleted_at IS NULL`).
 *
 * Sebelumnya constraint `purchase_orders_po_no_unique` berlaku untuk seluruh
 * baris termasuk yang sudah di-soft-delete, sehingga PO yang pernah dihapus
 * memblokir pembuatan ulang nomor PO yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE purchase_orders DROP CONSTRAINT IF EXISTS purchase_orders_po_no_unique');
            DB::statement('DROP INDEX IF EXISTS purchase_orders_po_no_unique');
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS purchase_orders_po_no_unique'
                .' ON purchase_orders (po_no) WHERE deleted_at IS NULL'
            );

            return;
        }

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropUnique('purchase_orders_po_no_unique');
            $table->unique(['po_no', 'deleted_at'], 'purchase_orders_po_no_unique');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS purchase_orders_po_no_unique');
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->unique('po_no', 'purchase_orders_po_no_unique');
            });

            return;
        }

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropUnique('purchase_orders_po_no_unique');
            $table->unique('po_no', 'purchase_orders_po_no_unique');
        });
    }
};
