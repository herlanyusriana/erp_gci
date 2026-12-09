<?php

use App\Models\Forklift;
use App\Models\ForkliftChecklistItem;
use App\Models\ForkliftInspection;
use App\Models\ForkliftInspectionResult;
use App\Models\ForkliftMaintenanceLog;
use App\Models\ForkliftOperator;
use App\Models\ForkliftUsageLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

function apiRoleUser(string $roleName, array $overrides = []): User
{
    $user = User::create(array_merge([
        'name' => 'Op '.uniqid(),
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

function apiOperator(User $user, array $overrides = []): ForkliftOperator
{
    return ForkliftOperator::create(array_merge([
        'user_id' => $user->id,
        'sio_number' => 'SIO-API-'.strtoupper(uniqid()),
        'sio_class' => 'Kelas II (<= 15 Ton)',
        'max_capacity_ton' => 5.00,
        'sio_issued_date' => now()->subYear()->toDateString(),
        'sio_expired_date' => now()->addMonths(4)->toDateString(),
        'is_active' => true,
    ], $overrides));
}

function apiForklift(array $overrides = []): Forklift
{
    return Forklift::create(array_merge([
        'code' => 'FL-A'.rand(100, 999),
        'name' => 'Toyota 8FBE20',
        'power_type' => Forklift::POWER_ELECTRIC,
        'capacity_ton' => 2.50,
        'ownership' => Forklift::OWNERSHIP_OWNED,
        'current_hour_meter' => 250.0,
        'status' => Forklift::STATUS_AVAILABLE,
    ], $overrides));
}

function fakePngUpload(string $filename = 'evidence.png'): UploadedFile
{
    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        true,
    );

    return UploadedFile::fake()->createWithContent($filename, (string) $png);
}

function buildPassingChecklistPayload(string $powerType, array $overrides = []): array
{
    $items = ForkliftChecklistItem::query()->forPowerType($powerType)->get();

    return $items->values()->map(function (ForkliftChecklistItem $item) use ($overrides): array {
        if (isset($overrides[$item->code])) {
            return array_merge([
                'item_id' => $item->id,
                'status' => 'ok',
            ], $overrides[$item->code]);
        }

        return [
            'item_id' => $item->id,
            'status' => 'ok',
        ];
    })->all();
}

it('authenticates forklift operator via mobile login and returns SIO status on /api/forklift/me', function (): void {
    $user = apiRoleUser('forklift-operator', ['name' => 'Budi Santoso '.uniqid()]);
    apiOperator($user, [
        'sio_expired_date' => now()->addDays(5)->toDateString(),
    ]);

    $loginResponse = $this->postJson('/api/auth/login', [
        'email' => $user->name,
        'password' => 'password',
    ], ['X-Device-Name' => 'poco-x6']);

    $loginResponse->assertOk();
    $token = $loginResponse->json('token');

    $meResponse = $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/forklift/me')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.operator.sio_status', ForkliftOperator::SIO_STATUS_EXPIRING_H7)
        ->assertJsonPath('data.active_session', null);

    expect($meResponse->json('data.current_shift.shift'))->toBeIn(['1', '2', '3']);

    // Non-operator tidak boleh akses endpoint operasional APK
    $engineering = apiRoleUser('engineering');
    Sanctum::actingAs($engineering);
    $this->getJson('/api/forklift/me')->assertForbidden();
});

it('resolves QR JSON and plain code, allows operation without SIO restrictions, and enforces active exclusivity and unit status', function (): void {
    $user = apiRoleUser('forklift-operator');
    apiOperator($user, [
        'max_capacity_ton' => 3.00,
        'sio_expired_date' => now()->subDay()->toDateString(),
    ]);
    $forklift = apiForklift(['code' => 'FL-RES-01', 'power_type' => Forklift::POWER_ELECTRIC, 'capacity_ton' => 2.50]);

    Sanctum::actingAs($user);

    // 1. SIO tidak lagi memblokir operasional (expired maupun kapasitas lebih besar tetap lolos)
    $this->postJson('/api/forklift/resolve', ['code' => 'FL-RES-01'])
        ->assertOk()
        ->assertJsonPath('ok', true);

    // 2. QR asing (bukan forklift) ditolak
    $this->postJson('/api/forklift/resolve', [
        'code' => json_encode(['type' => 'machine', 'machine_code' => 'MC-01']),
    ])->assertStatus(422)->assertJsonPath('error_code', 'FORKLIFT_INVALID_QR');

    // 3. Unit berkapasitas besar juga tetap lolos tanpa batas kelas SIO
    $heavyUnit = apiForklift(['code' => 'FL-HVY-01', 'capacity_ton' => 5.00]);
    $this->postJson('/api/forklift/resolve', ['code' => 'FL-HVY-01'])
        ->assertOk()
        ->assertJsonPath('data.forklift.code', 'FL-HVY-01');

    // 4. Unit inactive
    $inactiveUnit = apiForklift(['code' => 'FL-OFF-01', 'status' => Forklift::STATUS_INACTIVE]);
    $this->postJson('/api/forklift/resolve', ['code' => 'FL-OFF-01'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'FORKLIFT_INACTIVE');

    // 5. Unit maintenance
    $maintUnit = apiForklift(['code' => 'FL-MNT-01', 'status' => Forklift::STATUS_MAINTENANCE]);
    ForkliftMaintenanceLog::create([
        'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
        'forklift_id' => $maintUnit->id,
        'reported_by_user_id' => $user->id,
        'source' => ForkliftMaintenanceLog::SOURCE_P2H,
        'severity' => ForkliftMaintenanceLog::SEVERITY_CRITICAL,
        'status' => ForkliftMaintenanceLog::STATUS_OPEN,
        'description' => 'Rem bocor',
        'reported_at' => now(),
    ]);
    $this->postJson('/api/forklift/resolve', ['code' => 'FL-MNT-01'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'FORKLIFT_MAINTENANCE')
        ->assertJsonPath('context.description', 'Rem bocor');

    // 6. Sukses resolve via JSON QR + daftar checklist sesuai diesel
    $qrJson = json_encode($forklift->qrPayload(), JSON_THROW_ON_ERROR);
    $res = $this->postJson('/api/forklift/resolve', ['code' => $qrJson])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.forklift.code', 'FL-RES-01');

    $codes = collect($res->json('data.checklist_items'))->pluck('code');
    expect($codes)->toContain('CHK-BRAKE', 'CHK-ELEC-BATT')
        ->not->toContain('CHK-DSL-ENG');
});

it('requires photo and notes on NG and blocks unit into maintenance on Critical NG without requiring HM or energy inputs', function (): void {
    Storage::fake('local');

    $user = apiRoleUser('forklift-operator');
    apiOperator($user);
    $forklift = apiForklift(['code' => 'FL-P2H-CRIT', 'power_type' => Forklift::POWER_ELECTRIC]);

    Sanctum::actingAs($user);

    // NG tanpa foto & catatan ditolak 422
    $missingPhotoPayload = buildPassingChecklistPayload(Forklift::POWER_ELECTRIC, [
        'CHK-BRAKE' => ['status' => 'ng', 'notes' => 'Rem blong'],
    ]);

    $this->post('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => 'crit-missing-'.uniqid(),
        'checklist' => $missingPhotoPayload,
    ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['checklist.0.photo']);

    // Critical NG + foto mengunci unit ke maintenance tanpa membuat usage_log
    $critKey = 'crit-ok-'.uniqid();
    $photo = fakePngUpload('brake_leak.png');
    $critPayload = buildPassingChecklistPayload(Forklift::POWER_ELECTRIC, [
        'CHK-BRAKE' => [
            'status' => 'ng',
            'notes' => 'Minyak rem menetes di roda kanan',
            'photo' => $photo,
        ],
    ]);

    $response = $this->post('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => $critKey,
        'checklist' => $critPayload,
    ], ['Accept' => 'application/json']);

    $response->assertOk()
        ->assertJsonPath('outcome', 'blocked_critical_ng')
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_MAINTENANCE)
        ->assertJsonPath('data.ticket.severity', 'critical');

    expect($forklift->fresh()->status)->toBe(Forklift::STATUS_MAINTENANCE)
        ->and(ForkliftUsageLog::query()->where('forklift_id', $forklift->id)->exists())->toBeFalse()
        ->and(ForkliftInspection::query()->where('idempotency_key', $critKey)->value('overall_result'))->toBe(ForkliftInspection::RESULT_FAILED);

    $ticket = ForkliftMaintenanceLog::query()->where('forklift_id', $forklift->id)->firstOrFail();
    expect($ticket->photo_paths)->toHaveCount(1);
    Storage::disk('local')->assertExists($ticket->photo_paths[0]);

    // Replay dengan idempotency_key yang sama tidak membuat tiket ganda
    $this->post('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => $critKey,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC, [
            'CHK-BRAKE' => [
                'status' => 'ng',
                'notes' => 'Minyak rem menetes',
                'photo' => fakePngUpload('replay.png'),
            ],
        ]),
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('replayed', true);

    expect(ForkliftMaintenanceLog::query()->where('forklift_id', $forklift->id)->count())->toBe(1);
});

it('handles full Check-in (Minor NG warning + Electric/Diesel energy), Check-out, concurrency blocking, and media authorization', function (): void {
    Storage::fake('local');

    $op1User = apiRoleUser('forklift-operator', ['name' => 'Operator Satu']);
    $op2User = apiRoleUser('forklift-operator', ['name' => 'Operator Dua']);
    apiOperator($op1User);
    apiOperator($op2User);
    $electricForklift = apiForklift([
        'code' => 'FL-EL-01',
        'power_type' => Forklift::POWER_ELECTRIC,
        'current_hour_meter' => 300.0,
    ]);
    $dieselForklift = apiForklift([
        'code' => 'FL-DS-01',
        'power_type' => Forklift::POWER_DIESEL,
        'current_hour_meter' => 450.0,
    ]);

    Sanctum::actingAs($op1User);

    // HM awal < current_hour_meter ditolak
    $this->post('/api/forklift/check-in', [
        'forklift_id' => $electricForklift->id,
        'idempotency_key' => 'hm-low-'.uniqid(),
        'hour_meter_start' => 299.5,
        'battery_pct_start' => 85,
        'activity_type' => ForkliftUsageLog::ACTIVITY_INCOMING_UNLOADING,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC),
    ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('error_code', 'INVALID_HOUR_METER');

    // Check-in Electric dengan Minor NG (klakson pelan) -> lolos dengan warning & tiket minor
    $checkinKey = 'el-in-'.uniqid();
    $res = $this->post('/api/forklift/check-in', [
        'forklift_id' => $electricForklift->id,
        'idempotency_key' => $checkinKey,
        'hour_meter_start' => 302.5,
        'battery_pct_start' => 88,
        'activity_type' => ForkliftUsageLog::ACTIVITY_PRODUCTION_SUPPLY,
        'start_notes' => 'Baterai siap',
        'start_photo' => fakePngUpload('hm_start.png'),
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC, [
            'CHK-HORN' => [
                'status' => 'ng',
                'notes' => 'Suara klakson agak redup',
                'photo' => fakePngUpload('horn.png'),
            ],
        ]),
    ], ['Accept' => 'application/json']);

    $res->assertStatus(201)
        ->assertJsonPath('outcome', 'checked_in')
        ->assertJsonPath('data.minor_ticket.severity', 'minor')
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_IN_USE);

    $usageId = $res->json('data.usage_log.id');
    $usageLog = ForkliftUsageLog::query()->findOrFail($usageId);
    $ngResult = ForkliftInspectionResult::query()
        ->where('inspection_id', $usageLog->inspection_id)
        ->where('status', 'ng')
        ->firstOrFail();

    expect($electricForklift->fresh()->current_hour_meter)->toBe(302.5)
        ->and($usageLog->usage_no)->toStartWith('FU-');

    // Replay check-in dengan idempotency_key sama -> tidak duplikat
    $this->post('/api/forklift/check-in', [
        'forklift_id' => $electricForklift->id,
        'idempotency_key' => $checkinKey,
        'hour_meter_start' => 302.5,
        'battery_pct_start' => 88,
        'activity_type' => ForkliftUsageLog::ACTIVITY_PRODUCTION_SUPPLY,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('replayed', true);

    expect(ForkliftUsageLog::query()->where('forklift_id', $electricForklift->id)->count())->toBe(1);

    // Operator 1 tidak bisa check-in ke forklift kedua selama sesi masih aktif
    $this->postJson('/api/forklift/resolve', ['code' => 'FL-DS-01'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'OPERATOR_HAS_ACTIVE_SESSION');

    // Operator 2 tidak bisa resolve forklift yg sedang dipakai Operator 1
    Sanctum::actingAs($op2User);
    $this->postJson('/api/forklift/resolve', ['code' => 'FL-EL-01'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'FORKLIFT_IN_USE')
        ->assertJsonPath('context.current_operator_name', 'Operator Satu');

    // Media security: Operator 2 dilarang akses foto P2H/HM milik Operator 1; Operator 1 & management boleh
    $this->get("/api/forklift/media/inspection-result/{$ngResult->id}")->assertForbidden();
    Sanctum::actingAs($op1User);
    $this->get("/api/forklift/media/inspection-result/{$ngResult->id}")->assertOk();
    $this->get("/api/forklift/media/usage-start/{$usageLog->id}")->assertOk();

    // Check-out tanpa scan QR unit ditolak
    $this->postJson("/api/forklift/sessions/{$usageId}/check-out", [
        'idempotency_key' => 'out-noqr-'.uniqid(),
        'hour_meter_end' => 306.0,
        'battery_pct_end' => 45,
    ])->assertStatus(422)->assertJsonPath('error_code', 'CHECKOUT_QR_REQUIRED');

    // Check-out dengan QR unit lain ditolak
    $this->postJson("/api/forklift/sessions/{$usageId}/check-out", [
        'idempotency_key' => 'out-wrongqr-'.uniqid(),
        'qr_code' => $dieselForklift->code,
        'hour_meter_end' => 306.0,
        'battery_pct_end' => 45,
    ])->assertStatus(422)->assertJsonPath('error_code', 'CHECKOUT_QR_MISMATCH');

    // Check-out dengan HM < start ditolak
    $this->postJson("/api/forklift/sessions/{$usageId}/check-out", [
        'idempotency_key' => 'out-low-'.uniqid(),
        'qr_code' => $electricForklift->code,
        'hour_meter_end' => 301.0,
        'battery_pct_end' => 45,
    ])->assertStatus(422)->assertJsonPath('error_code', 'INVALID_HOUR_METER');

    // Check-out sukses -> status available walau masih ada tiket minor terbuka
    $this->postJson("/api/forklift/sessions/{$usageId}/check-out", [
        'idempotency_key' => 'out-ok-'.uniqid(),
        'qr_code' => $electricForklift->code,
        'hour_meter_end' => 306.0,
        'battery_pct_end' => 42,
        'end_notes' => 'Selesai pengisian baterai disiapkan',
    ])->assertOk()
        ->assertJsonPath('data.usage_log.status', ForkliftUsageLog::STATUS_COMPLETED)
        ->assertJsonPath('data.usage_log.hm_delta', 3.5)
        ->assertJsonPath('data.usage_log.battery_pct_end', 42);

    expect($electricForklift->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE)
        ->and($electricForklift->fresh()->current_hour_meter)->toBe(306.0);

    // Operator 2 check-in & check-out Diesel dengan fuel level
    Sanctum::actingAs($op2User);
    $dieselCheckIn = $this->post('/api/forklift/check-in', [
        'forklift_id' => $dieselForklift->id,
        'idempotency_key' => 'ds-in-'.uniqid(),
        'hour_meter_start' => 450.5,
        'fuel_level_start' => '3/4',
        'activity_type' => ForkliftUsageLog::ACTIVITY_DELIVERY_LOADING,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_DIESEL),
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $dsUsageId = $dieselCheckIn->json('data.usage_log.id');
    $this->postJson("/api/forklift/sessions/{$dsUsageId}/check-out", [
        'idempotency_key' => 'ds-out-'.uniqid(),
        'qr_code' => $dieselForklift->code,
        'hour_meter_end' => 453.0,
        'fuel_level_end' => '1/2',
    ])->assertOk()->assertJsonPath('data.usage_log.fuel_level_end', '1/2');

    $this->getJson('/api/forklift/my-history')
        ->assertOk()
        ->assertJsonPath('data.pagination.total', 1);
});

it('handles breakdown reporting, supervisor force check-out, maintenance lifecycle, and critical release guard', function (): void {
    Storage::fake('local');

    $opUser = apiRoleUser('forklift-operator');
    $supervisor = apiRoleUser('warehouse');
    $engineer = apiRoleUser('engineering');
    apiOperator($opUser);
    $forklift = apiForklift(['code' => 'FL-BRK-01', 'current_hour_meter' => 500.0]);

    Sanctum::actingAs($opUser);
    $inRes = $this->post('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => 'brk-in-'.uniqid(),
        'hour_meter_start' => 500.0,
        'battery_pct_start' => 95,
        'activity_type' => ForkliftUsageLog::ACTIVITY_WAREHOUSE_TRANSFER,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC),
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $usageId = $inRes->json('data.usage_log.id');

    // Breakdown minor tidak menghentikan sesi
    $this->post("/api/forklift/sessions/{$usageId}/breakdown", [
        'idempotency_key' => 'brk-min-'.uniqid(),
        'severity' => 'minor',
        'description' => 'Lampu sein kiri redup',
        'hour_meter' => 501.0,
        'photos' => [fakePngUpload('minor.png')],
    ], ['Accept' => 'application/json'])->assertStatus(201);

    expect($forklift->fresh()->status)->toBe(Forklift::STATUS_IN_USE);

    // Breakdown critical menghentikan sesi & mengunci unit
    $critBrk = $this->post("/api/forklift/sessions/{$usageId}/breakdown", [
        'idempotency_key' => 'brk-crit-'.uniqid(),
        'severity' => 'critical',
        'description' => 'Selang hidrolik pecah saat angkat coil',
        'hour_meter' => 502.4,
        'photos' => [fakePngUpload('hose.png')],
    ], ['Accept' => 'application/json']);

    $critBrk->assertStatus(201)
        ->assertJsonPath('data.usage_log.status', ForkliftUsageLog::STATUS_ABORTED_BREAKDOWN)
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_MAINTENANCE);

    $critTicketId = $critBrk->json('data.ticket.id');

    // Engineer tidak boleh release selama tiket critical belum resolved
    $this->actingAs($engineer)
        ->post(route('forklifts.release-maintenance', $forklift))
        ->assertSessionHas('error');
    expect($forklift->fresh()->status)->toBe(Forklift::STATUS_MAINTENANCE);

    // Engineer startRepair -> resolve tiket critical -> release unit ke available
    $this->actingAs($engineer)
        ->post(route('forklift-maintenance.start-repair', $critTicketId))
        ->assertSessionHas('success');
    expect(ForkliftMaintenanceLog::findOrFail($critTicketId)->status)->toBe(ForkliftMaintenanceLog::STATUS_IN_PROGRESS);

    $this->actingAs($engineer)
        ->post(route('forklift-maintenance.resolve', $critTicketId), [
            'resolution_notes' => 'Ganti selang hidrolik tekanan tinggi & isi ulang oli',
            'resolution_photo' => fakePngUpload('fixed.png'),
            'release_forklift' => true,
        ])
        ->assertSessionHas('success');

    expect($forklift->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE);

    // Check-in lagi lalu uji Force Check-out oleh Warehouse tanpa HM aktual (hm_unverified = true)
    Sanctum::actingAs($opUser);
    $in2 = $this->post('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => 'frc-in-'.uniqid(),
        'hour_meter_start' => 503.0,
        'battery_pct_start' => 90,
        'activity_type' => ForkliftUsageLog::ACTIVITY_OTHER,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC),
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $usage2Id = $in2->json('data.usage_log.id');
    app('auth')->forgetGuards();

    $this->actingAs($supervisor)
        ->post(route('forklift-operations.force-checkout', $usage2Id), [
            'close_reason' => 'Operator pulang sebelum check-out akhir shift',
        ])
        ->assertSessionHas('success');

    $forced = ForkliftUsageLog::findOrFail($usage2Id);
    expect($forced->status)->toBe(ForkliftUsageLog::STATUS_FORCE_CLOSED)
        ->and($forced->hm_unverified)->toBeTrue()
        ->and($forced->closed_by)->toBe($supervisor->id)
        ->and($forklift->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE);
});

it('tracks overdue sessions across Friday Shift 3 midnight boundary using ProductionPeriods', function (): void {
    // Sabtu dini hari 2026-12-05 01:15 WIB: masuk Shift 3 hari kerja Jumat 2026-12-04 (selesai 07:30 WIB)
    Carbon::setTestNow(Carbon::create(2026, 12, 5, 1, 15, 0, 'Asia/Jakarta')->utc());

    $user = apiRoleUser('forklift-operator');
    apiOperator($user);
    $forklift = apiForklift(['code' => 'FL-SH3-01']);

    Sanctum::actingAs($user);
    $res = $this->post('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => 'sh3-'.uniqid(),
        'hour_meter_start' => 255.0,
        'battery_pct_start' => 92,
        'activity_type' => ForkliftUsageLog::ACTIVITY_PRODUCTION_SUPPLY,
        'checklist' => buildPassingChecklistPayload(Forklift::POWER_ELECTRIC),
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $usage = ForkliftUsageLog::findOrFail($res->json('data.usage_log.id'));
    expect($usage->shift)->toBe('3')
        ->and($usage->work_date->toDateString())->toBe('2026-12-04')
        ->and($usage->isOverdue(now()))->toBeFalse();

    // Lewati Sabtu 07:45 WIB -> sesi menjadi overdue
    Carbon::setTestNow(Carbon::create(2026, 12, 5, 7, 45, 0, 'Asia/Jakarta')->utc());
    expect($usage->fresh()->isOverdue(now()))->toBeTrue();

    Carbon::setTestNow();
});

it('supports direct battery-only check-in without P2H and QR check-out with remaining battery only', function (): void {
    $opUser = apiRoleUser('forklift-operator');
    apiOperator($opUser);
    $forklift = apiForklift(['code' => 'FL-SIMPLE-01', 'current_hour_meter' => 120.0]);

    Sanctum::actingAs($opUser);

    $checkIn = $this->postJson('/api/forklift/check-in', [
        'forklift_id' => $forklift->id,
        'idempotency_key' => 'simple-in-'.uniqid(),
        'battery_pct_start' => 83,
    ])
        ->assertStatus(201)
        ->assertJsonPath('outcome', 'checked_in')
        ->assertJsonPath('data.usage_log.battery_pct_start', 83)
        ->assertJsonPath('data.forklift.status', Forklift::STATUS_IN_USE);

    $usageId = (int) $checkIn->json('data.usage_log.id');

    $this->postJson("/api/forklift/sessions/{$usageId}/check-out", [
        'idempotency_key' => 'simple-out-'.uniqid(),
        'qr_code' => $forklift->code,
        'battery_pct_end' => 47,
    ])
        ->assertOk()
        ->assertJsonPath('data.usage_log.battery_pct_start', 83)
        ->assertJsonPath('data.usage_log.battery_pct_end', 47);

    expect($forklift->fresh()->status)->toBe(Forklift::STATUS_AVAILABLE);
});
