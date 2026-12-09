<?php

use App\Models\Forklift;
use App\Models\ForkliftBatteryCharging;
use App\Models\ForkliftMaintenanceLog;
use App\Models\ForkliftOperator;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

function chargingRoleUser(string $roleName, array $overrides = []): User
{
    $user = User::create(array_merge([
        'name' => 'Charge User '.uniqid(),
        'email' => $roleName.'+'.uniqid().'@geumcheon.local',
        'password' => Hash::make('password'),
        'is_active' => true,
        'apk_only' => $roleName === 'forklift-operator',
        'email_verified_at' => now(),
    ], $overrides));

    $role = Role::query()->where('name', $roleName)->firstOrFail();
    $user->roles()->sync([$role->id]);

    return $user;
}

function chargingOperator(User $user, array $overrides = []): ForkliftOperator
{
    return ForkliftOperator::create(array_merge([
        'user_id' => $user->id,
        'sio_number' => 'SIO-CHG-'.strtoupper(uniqid()),
        'sio_class' => 'Kelas II (<= 15 Ton)',
        'max_capacity_ton' => 5.00,
        'sio_issued_date' => now()->subYear()->toDateString(),
        'sio_expired_date' => now()->addMonths(4)->toDateString(),
        'is_active' => true,
    ], $overrides));
}

function chargingForklift(array $overrides = []): Forklift
{
    return Forklift::create(array_merge([
        'code' => 'FL-E'.rand(100, 999),
        'name' => 'Toyota 8FBE20 Electric',
        'power_type' => Forklift::POWER_ELECTRIC,
        'capacity_ton' => 2.50,
        'ownership' => Forklift::OWNERSHIP_OWNED,
        'current_hour_meter' => 200.0,
        'status' => Forklift::STATUS_AVAILABLE,
    ], $overrides));
}

function chargingPngUpload(string $filename = 'socket-ng.png'): UploadedFile
{
    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        true,
    );

    return UploadedFile::fake()->createWithContent($filename, (string) $png);
}

it('rejects non-electric forklifts on battery charging resolve and start', function (): void {
    $user = chargingRoleUser('forklift-operator');
    chargingOperator($user);
    $diesel = chargingForklift(['power_type' => Forklift::POWER_DIESEL, 'code' => 'FL-DSL-91']);

    Sanctum::actingAs($user);

    $this->postJson('/api/forklift/charging/resolve', [
        'code' => json_encode($diesel->qrPayload(), JSON_THROW_ON_ERROR),
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'FORKLIFT_NOT_ELECTRIC');

    $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $diesel->id,
        'idempotency_key' => 'chg-diesel-'.uniqid(),
        'charging_area' => 'Charging Bay A',
        'initial_battery_pct' => 25,
        'socket_cable_status' => 'ok',
        'battery_water_status' => 'ok',
        'area_cleanliness_status' => 'ok',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'FORKLIFT_NOT_ELECTRIC');
});

it('runs full two-stage electric charging across shifts, blocks operational resolve, and deduplicates retries', function (): void {
    $user1 = chargingRoleUser('forklift-operator');
    $op1 = chargingOperator($user1);

    $user2 = chargingRoleUser('forklift-operator');
    $op2 = chargingOperator($user2);

    $electric = chargingForklift(['code' => 'FL-EL-11']);

    Sanctum::actingAs($user1);

    $this->postJson('/api/forklift/charging/resolve', [
        'code' => $electric->code,
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'start')
        ->assertJsonPath('data.forklift.code', 'FL-EL-11');

    $startKey = 'chg-start-'.uniqid();
    $startResp = $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $electric->id,
        'idempotency_key' => $startKey,
        'charging_area' => 'Charging Bay A',
        'shift' => '1',
        'initial_battery_pct' => 22,
        'socket_cable_status' => 'ok',
        'battery_water_status' => 'tambah',
        'area_cleanliness_status' => 'ng',
        'notes' => 'Perlu tambah air aki dan sapu area.',
    ])
        ->assertOk()
        ->assertJsonPath('outcome', 'charging_started')
        ->assertJsonPath('replayed', false)
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_CHARGING)
        ->assertJsonPath('data.charging.has_she_warning', true)
        ->assertJsonCount(2, 'data.warnings');

    $chargingId = (int) $startResp->json('data.charging.id');
    expect($electric->fresh()->status)->toBe(Forklift::STATUS_CHARGING);

    // Retry with same start idempotency_key returns existing record cleanly
    $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $electric->id,
        'idempotency_key' => $startKey,
        'charging_area' => 'Charging Bay A',
        'shift' => '1',
        'initial_battery_pct' => 22,
        'socket_cable_status' => 'ok',
        'battery_water_status' => 'tambah',
        'area_cleanliness_status' => 'ng',
    ])
        ->assertOk()
        ->assertJsonPath('replayed', true)
        ->assertJsonPath('data.charging.id', $chargingId);

    // Operational resolve blocks charging unit with active_charging context
    Sanctum::actingAs($user2);
    $this->postJson('/api/forklift/resolve', [
        'code' => $electric->code,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'FORKLIFT_CHARGING')
        ->assertJsonPath('context.active_charging.id', $chargingId)
        ->assertJsonPath('context.active_charging.charging_area', 'Charging Bay A');

    // /me includes active_chargings for next-shift operator awareness
    $this->getJson('/api/forklift/me')
        ->assertOk()
        ->assertJsonPath('data.active_chargings.0.id', $chargingId);

    // Charging resolve by different next-shift operator returns mode = finish
    $this->postJson('/api/forklift/charging/resolve', [
        'code' => $electric->code,
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'finish')
        ->assertJsonPath('data.active_charging.id', $chargingId);

    // Finish charging by operator 2 on next shift (requires matching QR code)
    $finishKey = 'chg-finish-'.uniqid();
    $this->postJson("/api/forklift/charging/{$chargingId}/finish", [
        'idempotency_key' => $finishKey,
        'qr_code' => $electric->code,
        'final_status' => ForkliftBatteryCharging::FINAL_STATUS_FULL,
        'final_battery_pct' => 98,
        'end_notes' => 'Baterai penuh shift 2.',
    ])
        ->assertOk()
        ->assertJsonPath('data.charging.status', ForkliftBatteryCharging::STATUS_COMPLETED)
        ->assertJsonPath('data.charging.final_status', ForkliftBatteryCharging::FINAL_STATUS_FULL)
        ->assertJsonPath('data.charging.final_battery_pct', 98)
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_AVAILABLE);

    // Replay finish returns idempotently without error
    $this->postJson("/api/forklift/charging/{$chargingId}/finish", [
        'idempotency_key' => $finishKey,
        'qr_code' => $electric->code,
        'final_status' => ForkliftBatteryCharging::FINAL_STATUS_FULL,
        'final_battery_pct' => 98,
    ])
        ->assertOk()
        ->assertJsonPath('data.charging.id', $chargingId);

    $record = ForkliftBatteryCharging::query()->findOrFail($chargingId);
    expect($record->started_by_operator_id)->toBe($op1->id)
        ->and($record->finished_by_operator_id)->toBe($op2->id)
        ->and($electric->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE);
});

it('blocks charging and opens critical maintenance ticket when socket and cable is NG, and protects socket photo media', function (): void {
    Storage::fake('local');

    $opUser = chargingRoleUser('forklift-operator');
    chargingOperator($opUser);
    $otherOpUser = chargingRoleUser('forklift-operator');
    chargingOperator($otherOpUser);
    $management = chargingRoleUser('management');

    $electric = chargingForklift(['code' => 'FL-EL-22']);

    Sanctum::actingAs($opUser);

    // Missing photo and notes rejected
    $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $electric->id,
        'idempotency_key' => 'chg-ng-missing-'.uniqid(),
        'charging_area' => 'Charging Bay B',
        'initial_battery_pct' => 15,
        'socket_cable_status' => 'ng',
        'battery_water_status' => 'ok',
        'area_cleanliness_status' => 'ok',
    ])->assertStatus(422)->assertJsonValidationErrors(['notes', 'socket_photo']);

    $ngResp = $this->post('/api/forklift/charging/start', [
        'forklift_id' => $electric->id,
        'idempotency_key' => 'chg-ng-valid-'.uniqid(),
        'charging_area' => 'Charging Bay B',
        'initial_battery_pct' => 15,
        'socket_cable_status' => 'ng',
        'battery_water_status' => 'ok',
        'area_cleanliness_status' => 'ok',
        'notes' => 'Soket charger gosong dan pin longgar',
        'socket_photo' => chargingPngUpload('socket-burn.png'),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('outcome', 'blocked_socket_ng')
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_MAINTENANCE)
        ->assertJsonPath('data.ticket.severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL);

    $chargingId = (int) $ngResp->json('data.charging.id');
    $charging = ForkliftBatteryCharging::query()->findOrFail($chargingId);

    expect($charging->status)->toBe(ForkliftBatteryCharging::STATUS_BLOCKED_SOCKET_NG)
        ->and($charging->socket_photo_path)->not->toBeNull()
        ->and($electric->fresh()->status)->toBe(Forklift::STATUS_MAINTENANCE);

    Storage::disk('local')->assertExists($charging->socket_photo_path);

    $ticket = ForkliftMaintenanceLog::query()->findOrFail($charging->maintenance_log_id);
    expect($ticket->source)->toBe(ForkliftMaintenanceLog::SOURCE_CHARGING)
        ->and($ticket->severity)->toBe(ForkliftMaintenanceLog::SEVERITY_CRITICAL);

    // Unrelated operator cannot access private photo; starter operator & management can
    Sanctum::actingAs($otherOpUser);
    $this->get("/api/forklift/media/charging-socket/{$charging->id}")->assertForbidden();

    Sanctum::actingAs($opUser);
    $this->get("/api/forklift/media/charging-socket/{$charging->id}")->assertOk();

    $this->actingAs($management)->get(route('forklift-media.show', ['type' => 'charging-socket', 'id' => $charging->id]))->assertOk();
});

it('serves FM-SHE-FL-01 web report, printable sheet, excel export, master guards, force finish permissions, and reset behavior', function (): void {
    $operatorUser = chargingRoleUser('forklift-operator');
    chargingOperator($operatorUser);

    $management = chargingRoleUser('management');
    $warehouse = chargingRoleUser('warehouse');
    $engineering = chargingRoleUser('engineering');

    $electric = chargingForklift(['code' => 'FL-EL-33']);

    Sanctum::actingAs($operatorUser);
    $startResp = $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $electric->id,
        'idempotency_key' => 'chg-web-'.uniqid(),
        'charging_area' => 'Warehouse East',
        'initial_battery_pct' => 18,
        'socket_cable_status' => 'ok',
        'battery_water_status' => 'ok',
        'area_cleanliness_status' => 'ok',
    ])->assertOk();
    $chargingId = (int) $startResp->json('data.charging.id');

    // Web authorization checks
    $this->actingAs($operatorUser)->get('/forklift-charging')->assertForbidden();
    $this->actingAs($management)->get('/forklift-charging')->assertOk();
    $this->actingAs($management)->get('/forklift-charging/print?forklift_id='.$electric->id)
        ->assertOk()
        ->assertSee('FM-SHE-FL-01')
        ->assertSee('FL-EL-33')
        ->assertSee('18%')
        ->assertDontSee('Area Charging');
    $this->actingAs($management)->get('/forklift-charging/export')->assertOk();

    // Master update/delete blocked while unit is charging
    $this->actingAs($engineering)->put(route('forklifts.update', $electric), [
        'code' => $electric->code,
        'name' => $electric->name,
        'power_type' => Forklift::POWER_ELECTRIC,
        'capacity_ton' => 2.5,
        'ownership' => Forklift::OWNERSHIP_OWNED,
        'current_hour_meter' => 200,
        'status' => Forklift::STATUS_AVAILABLE,
    ])->assertSessionHas('error');
    $this->actingAs($engineering)->delete(route('forklifts.destroy', $electric))->assertSessionHas('error');
    expect($electric->fresh()->deleted_at)->toBeNull();

    // Management & operator forbidden on force finish; warehouse allowed
    $this->actingAs($management)->post(route('forklift-charging.force-finish', $chargingId), [
        'final_status' => 'full',
        'close_reason' => 'Not permitted',
    ])->assertForbidden();

    $this->actingAs($warehouse)->post(route('forklift-charging.force-finish', $chargingId), [
        'final_status' => 'cukup',
        'final_battery_pct' => 84,
        'close_reason' => 'Shift ended, cable unplugged by warehouse lead',
    ])->assertRedirect();

    $finished = ForkliftBatteryCharging::query()->findOrFail($chargingId);
    expect($finished->status)->toBe(ForkliftBatteryCharging::STATUS_FORCE_FINISHED)
        ->and($finished->final_status)->toBe('cukup')
        ->and($electric->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE);
});

it('truncates forklift_battery_chargings and resets charging unit status on erp:reset-data --force', function (): void {
    $operatorUser = chargingRoleUser('forklift-operator');
    chargingOperator($operatorUser);
    $electric = chargingForklift(['code' => 'FL-RST-44']);

    Sanctum::actingAs($operatorUser);
    $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $electric->id,
        'idempotency_key' => 'chg-reset-'.uniqid(),
        'charging_area' => 'Production Charger Area',
        'initial_battery_pct' => 20,
        'socket_cable_status' => 'ok',
        'battery_water_status' => 'ok',
        'area_cleanliness_status' => 'ok',
    ])->assertOk();

    expect($electric->fresh()->status)->toBe(Forklift::STATUS_CHARGING)
        ->and(ForkliftBatteryCharging::query()->count())->toBeGreaterThan(0);

    $admin = User::query()->where('email', 'admin@geumcheon.local')->firstOrFail();
    $this->actingAs($admin)
        ->artisan('erp:reset-data', ['--force' => true])
        ->assertSuccessful();

    expect(ForkliftBatteryCharging::query()->count())->toBe(0)
        ->and($electric->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE);
});

it('supports simplified battery-only start and enforces QR re-scan + final battery on finish', function (): void {
    $opUser = chargingRoleUser('forklift-operator');
    chargingOperator($opUser);
    $unit = chargingForklift(['code' => 'FL-EL-55']);
    $otherUnit = chargingForklift(['code' => 'FL-EL-56']);

    Sanctum::actingAs($opUser);

    $startResp = $this->postJson('/api/forklift/charging/start', [
        'forklift_id' => $unit->id,
        'idempotency_key' => 'chg-simple-start-'.uniqid(),
        'initial_battery_pct' => 25,
    ])
        ->assertOk()
        ->assertJsonPath('outcome', 'charging_started')
        ->assertJsonPath('data.charging.initial_battery_pct', 25)
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_CHARGING);

    $chargingId = (int) $startResp->json('data.charging.id');

    // Missing final_battery_pct rejected
    $this->postJson("/api/forklift/charging/{$chargingId}/finish", [
        'idempotency_key' => 'chg-simple-no-pct-'.uniqid(),
        'qr_code' => $unit->code,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['final_battery_pct']);

    // Missing QR code rejected
    $this->postJson("/api/forklift/charging/{$chargingId}/finish", [
        'idempotency_key' => 'chg-simple-no-qr-'.uniqid(),
        'final_battery_pct' => 88,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'CHARGING_FINISH_QR_REQUIRED');

    // Wrong unit QR rejected
    $this->postJson("/api/forklift/charging/{$chargingId}/finish", [
        'idempotency_key' => 'chg-simple-wrong-qr-'.uniqid(),
        'qr_code' => $otherUnit->code,
        'final_battery_pct' => 88,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'CHARGING_FINISH_QR_MISMATCH');

    // Matching QR + final_battery_pct succeeds and derives final_status automatically
    $this->postJson("/api/forklift/charging/{$chargingId}/finish", [
        'idempotency_key' => 'chg-simple-ok-'.uniqid(),
        'qr_code' => json_encode($unit->qrPayload(), JSON_THROW_ON_ERROR),
        'final_battery_pct' => 88,
    ])
        ->assertOk()
        ->assertJsonPath('data.charging.status', ForkliftBatteryCharging::STATUS_COMPLETED)
        ->assertJsonPath('data.charging.initial_battery_pct', 25)
        ->assertJsonPath('data.charging.final_battery_pct', 88)
        ->assertJsonPath('data.charging.final_status', ForkliftBatteryCharging::FINAL_STATUS_CUKUP)
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_AVAILABLE);
});
