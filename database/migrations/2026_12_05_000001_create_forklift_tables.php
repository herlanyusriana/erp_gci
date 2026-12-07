<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forklifts', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50);
            $table->string('name', 120);
            $table->string('serial_number', 100)->nullable();
            $table->string('power_type', 20);
            $table->decimal('capacity_ton', 6, 2);
            $table->string('ownership', 20)->default('owned');
            $table->string('vendor_name', 150)->nullable();
            $table->date('rental_end_date')->nullable();
            $table->decimal('current_hour_meter', 10, 1)->default(0);
            $table->string('status', 20)->default('available');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status', 'idx_forklifts_status');
            $table->index('power_type', 'idx_forklifts_power_type');
        });

        Schema::create('forklift_operators', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('sio_number', 100);
            $table->string('sio_class', 50);
            $table->decimal('max_capacity_ton', 6, 2);
            $table->date('sio_issued_date')->nullable();
            $table->date('sio_expired_date');
            $table->string('phone', 30)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'sio_expired_date'], 'idx_forklift_operators_sio_exp');
        });

        Schema::create('forklift_checklist_items', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('label_id', 200);
            $table->string('label_en', 200);
            $table->string('label_ko', 200);
            $table->string('power_type', 20)->default('all');
            $table->string('severity', 20)->default('critical');
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'power_type', 'sort_order'], 'idx_forklift_checklist_power_active');
        });

        Schema::create('forklift_inspections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('forklift_id')->constrained('forklifts');
            $table->foreignId('operator_id')->constrained('forklift_operators');
            $table->string('shift', 5);
            $table->date('work_date');
            $table->string('overall_result', 30);
            $table->integer('critical_ng_count')->default(0);
            $table->integer('minor_ng_count')->default(0);
            $table->string('idempotency_key', 64)->unique();
            $table->timestamp('inspected_at');
            $table->timestamps();

            $table->index(['work_date', 'shift'], 'idx_forklift_inspections_date');
            $table->index(['forklift_id', 'inspected_at'], 'idx_forklift_inspections_forklift');
        });

        Schema::create('forklift_inspection_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inspection_id')->constrained('forklift_inspections')->cascadeOnDelete();
            $table->foreignId('checklist_item_id')->constrained('forklift_checklist_items');
            $table->string('severity_snapshot', 20);
            $table->string('status', 10);
            $table->text('notes')->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('forklift_usage_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('usage_no', 30)->unique();
            $table->foreignId('forklift_id')->constrained('forklifts');
            $table->foreignId('operator_id')->constrained('forklift_operators');
            $table->foreignId('inspection_id')->constrained('forklift_inspections');
            $table->date('work_date');
            $table->string('shift', 5);
            $table->timestamp('shift_end_at');
            $table->string('activity_type', 40);
            $table->string('status', 30)->default('active');
            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();
            $table->integer('duration_minutes')->nullable();
            $table->decimal('hour_meter_start', 10, 1);
            $table->decimal('hour_meter_end', 10, 1)->nullable();
            $table->decimal('hm_delta', 10, 1)->nullable();
            $table->boolean('hm_unverified')->default(false);
            $table->smallInteger('battery_pct_start')->nullable();
            $table->smallInteger('battery_pct_end')->nullable();
            $table->string('fuel_level_start', 10)->nullable();
            $table->string('fuel_level_end', 10)->nullable();
            $table->string('start_photo_path', 255)->nullable();
            $table->string('end_photo_path', 255)->nullable();
            $table->text('start_notes')->nullable();
            $table->text('end_notes')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('close_reason')->nullable();
            $table->string('checkin_idempotency_key', 64)->unique();
            $table->string('checkout_idempotency_key', 64)->unique()->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['work_date', 'shift', 'status'], 'idx_forklift_usage_work_date');
            $table->index(['operator_id', 'checked_in_at'], 'idx_forklift_usage_operator');
        });

        Schema::create('forklift_maintenance_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('ticket_no', 30)->unique();
            $table->foreignId('forklift_id')->constrained('forklifts');
            $table->foreignId('reported_by_operator_id')->nullable()->constrained('forklift_operators')->nullOnDelete();
            $table->foreignId('reported_by_user_id')->constrained('users');
            $table->foreignId('inspection_id')->nullable()->constrained('forklift_inspections')->nullOnDelete();
            $table->foreignId('usage_log_id')->nullable()->constrained('forklift_usage_logs')->nullOnDelete();
            $table->string('source', 20);
            $table->string('severity', 20);
            $table->string('status', 20)->default('open');
            $table->text('description');
            $table->jsonb('photo_paths')->nullable();
            $table->decimal('hour_meter_at_report', 10, 1)->nullable();
            $table->timestamp('reported_at');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->string('resolution_photo_path', 255)->nullable();
            $table->string('idempotency_key', 64)->unique()->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['forklift_id', 'status', 'severity'], 'idx_fm_forklift_status');
        });

        // Partial unique indexes enforce session exclusivity and soft-delete uniqueness atomically at the DB layer.
        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX uq_forklifts_code_active ON forklifts (code) WHERE deleted_at IS NULL');
            DB::statement('CREATE UNIQUE INDEX uq_forklift_operators_user_active ON forklift_operators (user_id) WHERE deleted_at IS NULL');
            DB::statement('CREATE UNIQUE INDEX uq_forklift_operators_sio_active ON forklift_operators (sio_number) WHERE deleted_at IS NULL');
            DB::statement("CREATE UNIQUE INDEX uq_forklift_active_session ON forklift_usage_logs (forklift_id) WHERE status = 'active' AND deleted_at IS NULL");
            DB::statement("CREATE UNIQUE INDEX uq_operator_active_session ON forklift_usage_logs (operator_id) WHERE status = 'active' AND deleted_at IS NULL");
        }
    }

    public function down(): void
    {
        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS uq_operator_active_session');
            DB::statement('DROP INDEX IF EXISTS uq_forklift_active_session');
            DB::statement('DROP INDEX IF EXISTS uq_forklift_operators_sio_active');
            DB::statement('DROP INDEX IF EXISTS uq_forklift_operators_user_active');
            DB::statement('DROP INDEX IF EXISTS uq_forklifts_code_active');
        }

        Schema::dropIfExists('forklift_maintenance_logs');
        Schema::dropIfExists('forklift_usage_logs');
        Schema::dropIfExists('forklift_inspection_results');
        Schema::dropIfExists('forklift_inspections');
        Schema::dropIfExists('forklift_checklist_items');
        Schema::dropIfExists('forklift_operators');
        Schema::dropIfExists('forklifts');
    }
};
