<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trolleys', function (Blueprint $table) {
            if (! Schema::hasColumn('trolleys', 'weight')) {
                $table->decimal('weight', 10, 3)->default(50)->after('capacity');
            }
        });

        Schema::table('delivery_scans', function (Blueprint $table) {
            if (! Schema::hasColumn('delivery_scans', 'part_id')) {
                $table->foreignId('part_id')->nullable()->after('part_stock_id')->constrained('parts')->nullOnDelete();
                $table->index(['delivery_id', 'scan_type', 'part_id'], 'delivery_scans_delivery_type_part_idx');
            }
        });

        Schema::table('deliveries', function (Blueprint $table) {
            if (! Schema::hasColumn('deliveries', 'packing_list_no')) {
                $table->string('packing_list_no')->nullable()->after('invoice_no');
            }
            if (! Schema::hasColumn('deliveries', 'lc_no')) {
                $table->string('lc_no')->nullable()->after('aju_no');
            }
            if (! Schema::hasColumn('deliveries', 'lc_bank')) {
                $table->string('lc_bank')->nullable()->after('lc_no');
            }
            if (! Schema::hasColumn('deliveries', 'port_of_loading')) {
                $table->string('port_of_loading')->nullable()->after('lc_bank');
            }
            if (! Schema::hasColumn('deliveries', 'carrier')) {
                $table->string('carrier')->nullable()->after('port_of_loading');
            }
            if (! Schema::hasColumn('deliveries', 'sailing_date')) {
                $table->date('sailing_date')->nullable()->after('carrier');
            }
            if (! Schema::hasColumn('deliveries', 'document_remarks')) {
                $table->text('document_remarks')->nullable()->after('sailing_date');
            }
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'packing_list_no',
                'lc_no',
                'lc_bank',
                'port_of_loading',
                'carrier',
                'sailing_date',
                'document_remarks',
            ], fn (string $c): bool => Schema::hasColumn('deliveries', $c)));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('delivery_scans', function (Blueprint $table) {
            if (Schema::hasColumn('delivery_scans', 'part_id')) {
                $table->dropIndex('delivery_scans_delivery_type_part_idx');
                $table->dropConstrainedForeignId('part_id');
            }
        });

        Schema::table('trolleys', function (Blueprint $table) {
            if (Schema::hasColumn('trolleys', 'weight')) {
                $table->dropColumn('weight');
            }
        });
    }
};
