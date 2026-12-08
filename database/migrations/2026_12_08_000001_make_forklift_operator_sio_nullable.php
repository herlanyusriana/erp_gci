<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forklift_operators', function (Blueprint $table): void {
            $table->string('sio_number', 100)->nullable()->change();
            $table->string('sio_class', 50)->nullable()->change();
            $table->decimal('max_capacity_ton', 8, 2)->nullable()->change();
            $table->date('sio_issued_date')->nullable()->change();
            $table->date('sio_expired_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('forklift_operators', function (Blueprint $table): void {
            $table->string('sio_number', 100)->nullable(false)->change();
            $table->string('sio_class', 50)->nullable(false)->change();
            $table->decimal('max_capacity_ton', 8, 2)->nullable(false)->change();
            $table->date('sio_expired_date')->nullable(false)->change();
        });
    }
};
