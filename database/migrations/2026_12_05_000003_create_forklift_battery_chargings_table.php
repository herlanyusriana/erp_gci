<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forklift_battery_chargings', function (Blueprint $table): void {
            $table->id();
            $table->string('charging_no', 30)->unique();
            $table->foreignId('forklift_id')->constrained('forklifts');
            $table->foreignId('started_by_operator_id')->nullable()->constrained('forklift_operators')->nullOnDelete();
            $table->foreignId('started_by_user_id')->constrained('users');
            $table->foreignId('finished_by_operator_id')->nullable()->constrained('forklift_operators')->nullOnDelete();
            $table->foreignId('finished_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('work_date');
            $table->string('shift', 5);
            $table->string('charging_area', 100);
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->integer('duration_minutes')->nullable();
            $table->smallInteger('initial_battery_pct');
            $table->smallInteger('final_battery_pct')->nullable();
            $table->string('final_status', 20)->nullable();
            $table->string('socket_cable_status', 10);
            $table->string('battery_water_status', 20);
            $table->string('area_cleanliness_status', 10);
            $table->string('status', 30)->default('charging');
            $table->boolean('has_she_warning')->default(false);
            $table->string('socket_photo_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->text('end_notes')->nullable();
            $table->text('close_reason')->nullable();
            $table->foreignId('maintenance_log_id')->nullable()->constrained('forklift_maintenance_logs')->nullOnDelete();
            $table->string('start_idempotency_key', 64)->unique();
            $table->string('finish_idempotency_key', 64)->unique()->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['forklift_id', 'work_date'], 'idx_fbc_forklift_work_date');
            $table->index(['work_date', 'status'], 'idx_fbc_work_date_status');
        });

        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement("CREATE UNIQUE INDEX uq_forklift_active_charging ON forklift_battery_chargings (forklift_id) WHERE status = 'charging' AND deleted_at IS NULL");
        }
    }

    public function down(): void
    {
        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS uq_forklift_active_charging');
        }

        Schema::dropIfExists('forklift_battery_chargings');
    }
};
