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
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

function forkliftTestRoleUser(string $roleName, array $overrides = []): User
{
    $user = User::create(array_merge([
        'name' => ucwords(str_replace('-', ' ', $roleName)).' Test '.uniqid(),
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

function makeTestForklift(array $overrides = []): Forklift
{
    return Forklift::create(array_merge([
        'code' => 'FL-'.strtoupper(substr(uniqid(), -5)),
        'name' => 'Toyota 8FBE20',
        'serial_number' => 'SN-'.rand(10000, 99999),
        'power_type' => Forklift::POWER_ELECTRIC,
        'capacity_ton' => 2.50,
        'ownership' => Forklift::OWNERSHIP_OWNED,
        'current_hour_meter' => 100.0,
        'status' => Forklift::STATUS_AVAILABLE,
    ], $overrides));
}

function makeTestForkliftOperator(User $user, array $overrides = []): ForkliftOperator
{
    return ForkliftOperator::create(array_merge([
        'user_id' => $user->id,
        'sio_number' => 'SIO-'.strtoupper(uniqid()),
        'sio_class' => 'Kelas II (<= 15 Ton)',
        'max_capacity_ton' => 5.00,
        'sio_issued_date' => now()->subYear()->toDateString(),
        'sio_expired_date' => now()->addMonths(6)->toDateString(),
        'phone' => '08123456789',
        'is_active' => true,
    ], $overrides));
}

it('creates forklift_operators table without a nik column', function (): void {
    expect(Schema::hasColumn('forklift_operators', 'nik'))->toBeFalse()
        ->and(Schema::hasColumn('forklift_operators', 'sio_number'))->toBeTrue()
        ->and(Schema::hasColumn('forklift_operators', 'max_capacity_ton'))->toBeTrue();
});

it('enforces forklift role permissions across web routes and blocks forklift-operator from web login', function (): void {
    $forklift = makeTestForklift();
    $operatorUser = forkliftTestRoleUser('forklift-operator');
    $operator = makeTestForkliftOperator($operatorUser);

    // Operator APK tidak bisa login web (apk_only = true)
    $this->post('/login', [
        'email' => $operatorUser->email,
        'password' => 'password',
    ])->assertSessionHasErrors('email');

    // forklift-operator ditolak seluruh endpoint web ERP
    $this->actingAs($operatorUser)->get('/forklifts')->assertForbidden();
    $this->actingAs($operatorUser)->get('/forklift-operators')->assertForbidden();
    $this->actingAs($operatorUser)->get('/forklift-operations')->assertForbidden();
    $this->actingAs($operatorUser)->get('/forklift-maintenance')->assertForbidden();

    // management hanya read-only
    $management = forkliftTestRoleUser('management');
    $this->actingAs($management)->get('/forklifts')->assertOk();
    $this->actingAs($management)->get('/forklift-operators')->assertOk();
    $this->actingAs($management)->get('/forklift-checklists')->assertOk();
    $this->actingAs($management)->get('/forklift-operations')->assertOk();
    $this->actingAs($management)->get('/forklift-history')->assertOk();
    $this->actingAs($management)->get('/forklift-inspections')->assertOk();
    $this->actingAs($management)->get('/forklift-maintenance')->assertOk();
    $this->actingAs($management)->get(route('forklifts.label', $forklift))->assertOk();
    $this->actingAs($management)->post('/forklifts', [
        'code' => 'FL-MGMT',
        'name' => 'No Write',
        'power_type' => 'electric',
        'capacity_ton' => 2.5,
        'ownership' => 'owned',
    ])->assertForbidden();
    $this->actingAs($management)->post('/forklift-maintenance', [
        'forklift_id' => $forklift->id,
        'severity' => 'minor',
        'description' => 'Should be forbidden',
    ])->assertForbidden();

    // engineering boleh CRUD forklift, checklist & maintenance; dilarang manage operator & force-checkout
    $engineering = forkliftTestRoleUser('engineering');
    $this->actingAs($engineering)->post('/forklifts', [
        'code' => 'FL-ENG-01',
        'name' => 'Komatsu FD30',
        'power_type' => 'diesel',
        'capacity_ton' => 3.0,
        'ownership' => 'rented',
        'vendor_name' => 'PT Rental Jaya',
        'current_hour_meter' => 50,
    ])->assertRedirect();
    $this->assertDatabaseHas('forklifts', ['code' => 'FL-ENG-01', 'ownership' => 'rented', 'vendor_name' => 'PT Rental Jaya']);

    $this->actingAs($engineering)->post('/forklift-maintenance', [
        'forklift_id' => $forklift->id,
        'severity' => 'critical',
        'description' => 'Kebocoran silinder utama mast',
    ])->assertRedirect();
    expect($forklift->fresh()->status)->toBe(Forklift::STATUS_MAINTENANCE);

    $otherUser = User::create([
        'name' => 'Plain User',
        'email' => 'plain+'.uniqid().'@geumcheon.local',
        'password' => Hash::make('password'),
        'is_active' => true,
        'apk_only' => true,
    ]);

    $this->actingAs($engineering)->post('/forklift-operators', [
        'user_id' => $otherUser->id,
        'sio_number' => 'SIO-ENG-FAIL',
        'sio_class' => 'Kelas II',
        'max_capacity_ton' => 3.0,
        'sio_expired_date' => now()->addYear()->toDateString(),
    ])->assertForbidden();

    // warehouse boleh manage operator (link user) & force checkout; tidak boleh hapus forklift
    $warehouse = forkliftTestRoleUser('warehouse');
    $this->actingAs($warehouse)->post('/forklift-operators', [
        'account_mode' => 'existing',
        'user_id' => $otherUser->id,
        'sio_number' => 'SIO-WH-01',
        'sio_class' => 'Kelas II',
        'max_capacity_ton' => 4.0,
        'sio_expired_date' => now()->addYear()->toDateString(),
        'is_active' => true,
    ])->assertRedirect();
    $this->assertDatabaseHas('forklift_operators', ['sio_number' => 'SIO-WH-01', 'user_id' => $otherUser->id]);
    expect($otherUser->fresh()->hasPermission('forklift.operate'))->toBeTrue();

    // warehouse tidak boleh membuat user baru secara langsung via operator endpoint
    $this->actingAs($warehouse)->post('/forklift-operators', [
        'account_mode' => 'new',
        'name' => 'Illegal User',
        'email' => 'illegal+'.uniqid().'@geumcheon.local',
        'password' => 'Secret123!',
        'password_confirmation' => 'Secret123!',
        'sio_number' => 'SIO-WH-NEW',
        'sio_class' => 'Kelas II',
        'max_capacity_ton' => 4.0,
        'sio_expired_date' => now()->addYear()->toDateString(),
    ])->assertForbidden();

    $this->actingAs($warehouse)->delete(route('forklifts.destroy', $forklift))->assertForbidden();

    // it-admin boleh membuat akun baru apk_only + SIO sekaligus
    $itAdmin = forkliftTestRoleUser('it-admin');
    $newEmail = 'op.baru+'.uniqid().'@geumcheon.local';
    $this->actingAs($itAdmin)->post('/forklift-operators', [
        'account_mode' => 'new',
        'name' => 'Andi Pratama',
        'email' => $newEmail,
        'password' => 'OperatorPass123!',
        'password_confirmation' => 'OperatorPass123!',
        'sio_number' => 'SIO-IT-01',
        'sio_class' => 'Kelas I',
        'max_capacity_ton' => 15.0,
        'sio_expired_date' => now()->addYears(2)->toDateString(),
        'is_active' => true,
    ])->assertRedirect();

    $createdUser = User::query()->where('email', $newEmail)->firstOrFail();
    expect($createdUser->apk_only)->toBeTrue()
        ->and($createdUser->hasPermission('forklift.operate'))->toBeTrue();

    expect($operator->fresh())->not->toBeNull();
});

it('prints QR label and validates rented vendor plus soft-delete code reuse on forklifts', function (): void {
    $engineering = forkliftTestRoleUser('engineering');

    $this->actingAs($engineering)->post('/forklifts', [
        'code' => 'FL-RENT-ERR',
        'name' => 'Rented No Vendor',
        'power_type' => 'lpg',
        'capacity_ton' => 2.5,
        'ownership' => 'rented',
    ])->assertSessionHasErrors('vendor_name');

    $forklift = makeTestForklift([
        'code' => 'FL-QR-77',
        'name' => 'Nichiyu FB25',
        'power_type' => 'electric',
        'capacity_ton' => 2.50,
    ]);

    $response = $this->actingAs($engineering)->get(route('forklifts.label', $forklift));
    $response->assertOk()
        ->assertSee('FL-QR-77')
        ->assertSee('2.50 Ton')
        ->assertSee('<svg', false);

    // Soft-delete unit, lalu buat ulang dengan kode sama (partial unique index)
    $this->actingAs($engineering)->delete(route('forklifts.destroy', $forklift))->assertRedirect();
    expect(Forklift::query()->where('code', 'FL-QR-77')->exists())->toBeFalse();

    $this->actingAs($engineering)->post('/forklifts', [
        'code' => 'FL-QR-77',
        'name' => 'Nichiyu FB25 Gen2',
        'power_type' => 'electric',
        'capacity_ton' => 3.00,
        'ownership' => 'owned',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('forklifts', ['code' => 'FL-QR-77', 'name' => 'Nichiyu FB25 Gen2', 'deleted_at' => null]);
});

it('revokes Sanctum tokens when a forklift operator is deactivated or deleted', function (): void {
    $warehouse = forkliftTestRoleUser('warehouse');
    $operatorUser = forkliftTestRoleUser('forklift-operator');
    $operator = makeTestForkliftOperator($operatorUser);

    $token = $operatorUser->createToken('samsung-a15')->plainTextToken;
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/forklift/me')
        ->assertOk();

    $this->actingAs($warehouse)->put(route('forklift-operators.update', $operator), [
        'sio_number' => $operator->sio_number,
        'sio_class' => $operator->sio_class,
        'max_capacity_ton' => $operator->max_capacity_ton,
        'sio_issued_date' => $operator->sio_issued_date?->toDateString(),
        'sio_expired_date' => $operator->sio_expired_date?->toDateString(),
        'phone' => $operator->phone,
        'is_active' => false,
    ])->assertRedirect();

    expect($operatorUser->tokens()->count())->toBe(0);

    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/api/forklift/me')
        ->assertUnauthorized();
});

it('manages P2H checklist items and protects items with inspection history from hard deletion', function (): void {
    $engineering = forkliftTestRoleUser('engineering');
    $operatorUser = forkliftTestRoleUser('forklift-operator');
    $operator = makeTestForkliftOperator($operatorUser);
    $forklift = makeTestForklift();

    $this->actingAs($engineering)->post('/forklift-checklists', [
        'code' => 'CHK-CUSTOM-01',
        'label_id' => 'Cek baut mast',
        'label_en' => 'Check mast bolts',
        'label_ko' => '마스트 볼트 점검',
        'power_type' => 'all',
        'severity' => 'minor',
        'sort_order' => 150,
        'is_active' => true,
    ])->assertRedirect();

    $item = ForkliftChecklistItem::query()->where('code', 'CHK-CUSTOM-01')->firstOrFail();

    $inspection = ForkliftInspection::create([
        'forklift_id' => $forklift->id,
        'operator_id' => $operator->id,
        'shift' => '1',
        'work_date' => now()->toDateString(),
        'overall_result' => ForkliftInspection::RESULT_PASSED,
        'critical_ng_count' => 0,
        'minor_ng_count' => 0,
        'idempotency_key' => 'insp-'.uniqid(),
        'inspected_at' => now(),
    ]);

    ForkliftInspectionResult::create([
        'inspection_id' => $inspection->id,
        'checklist_item_id' => $item->id,
        'severity_snapshot' => 'minor',
        'status' => 'ok',
    ]);

    $this->actingAs($engineering)
        ->delete(route('forklift-checklists.destroy', $item))
        ->assertSessionHas('error');

    expect(ForkliftChecklistItem::query()->whereKey($item->id)->exists())->toBeTrue();

    // Item baru tanpa histori bisa dihapus
    $unused = ForkliftChecklistItem::create([
        'code' => 'CHK-UNUSED-01',
        'label_id' => 'Unused',
        'label_en' => 'Unused',
        'label_ko' => '미사용',
        'power_type' => 'diesel',
        'severity' => 'minor',
        'sort_order' => 200,
        'is_active' => true,
    ]);

    $this->actingAs($engineering)
        ->delete(route('forklift-checklists.destroy', $unused))
        ->assertSessionHas('success');
    expect(ForkliftChecklistItem::query()->whereKey($unused->id)->exists())->toBeFalse();
});

it('exports filtered usage history to Excel', function (): void {
    Storage::fake('local');
    $management = forkliftTestRoleUser('management');
    $operatorUser = forkliftTestRoleUser('forklift-operator');
    $operator = makeTestForkliftOperator($operatorUser);
    $forklift = makeTestForklift(['code' => 'FL-EXP-01']);

    $inspection = ForkliftInspection::create([
        'forklift_id' => $forklift->id,
        'operator_id' => $operator->id,
        'shift' => '1',
        'work_date' => now()->toDateString(),
        'overall_result' => ForkliftInspection::RESULT_PASSED,
        'idempotency_key' => 'exp-insp-'.uniqid(),
        'inspected_at' => now(),
    ]);

    ForkliftUsageLog::create([
        'usage_no' => ForkliftUsageLog::generateUsageNo(),
        'forklift_id' => $forklift->id,
        'operator_id' => $operator->id,
        'inspection_id' => $inspection->id,
        'work_date' => now()->toDateString(),
        'shift' => '1',
        'shift_end_at' => now()->addHours(4),
        'activity_type' => ForkliftUsageLog::ACTIVITY_PRODUCTION_SUPPLY,
        'status' => ForkliftUsageLog::STATUS_COMPLETED,
        'checked_in_at' => now()->subHour(),
        'checked_out_at' => now(),
        'duration_minutes' => 60,
        'hour_meter_start' => 100.0,
        'hour_meter_end' => 101.2,
        'hm_delta' => 1.2,
        'battery_pct_start' => 80,
        'battery_pct_end' => 65,
        'checkin_idempotency_key' => 'exp-in-'.uniqid(),
    ]);

    $response = $this->actingAs($management)
        ->get(route('forklift-history.export', ['shift' => '1']));

    $response->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('.xlsx');
});

it('clears forklift transactions in erp:reset-data while preserving forklift masters and resetting active unit statuses', function (): void {
    $operatorUser = forkliftTestRoleUser('forklift-operator');
    $operator = makeTestForkliftOperator($operatorUser);
    $busyUnit = makeTestForklift(['code' => 'FL-RST-BUSY', 'status' => Forklift::STATUS_IN_USE]);
    $brokenUnit = makeTestForklift(['code' => 'FL-RST-BRK', 'status' => Forklift::STATUS_MAINTENANCE]);
    $inactiveUnit = makeTestForklift(['code' => 'FL-RST-OFF', 'status' => Forklift::STATUS_INACTIVE]);

    $inspection = ForkliftInspection::create([
        'forklift_id' => $busyUnit->id,
        'operator_id' => $operator->id,
        'shift' => '1',
        'work_date' => now()->toDateString(),
        'overall_result' => ForkliftInspection::RESULT_PASSED,
        'idempotency_key' => 'rst-insp-'.uniqid(),
        'inspected_at' => now(),
    ]);

    ForkliftUsageLog::create([
        'usage_no' => ForkliftUsageLog::generateUsageNo(),
        'forklift_id' => $busyUnit->id,
        'operator_id' => $operator->id,
        'inspection_id' => $inspection->id,
        'work_date' => now()->toDateString(),
        'shift' => '1',
        'shift_end_at' => now()->addHours(8),
        'activity_type' => ForkliftUsageLog::ACTIVITY_WAREHOUSE_TRANSFER,
        'status' => ForkliftUsageLog::STATUS_ACTIVE,
        'checked_in_at' => now(),
        'hour_meter_start' => 100.0,
        'battery_pct_start' => 90,
        'checkin_idempotency_key' => 'rst-in-'.uniqid(),
    ]);

    ForkliftMaintenanceLog::create([
        'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
        'forklift_id' => $brokenUnit->id,
        'reported_by_operator_id' => $operator->id,
        'reported_by_user_id' => $operatorUser->id,
        'source' => ForkliftMaintenanceLog::SOURCE_BREAKDOWN,
        'severity' => ForkliftMaintenanceLog::SEVERITY_CRITICAL,
        'status' => ForkliftMaintenanceLog::STATUS_OPEN,
        'description' => 'Reset test',
        'reported_at' => now(),
    ]);

    $this->artisan('erp:reset-data', ['--force' => true, '--keep-sessions' => true])
        ->assertSuccessful();

    expect(ForkliftInspection::count())->toBe(0)
        ->and(ForkliftUsageLog::count())->toBe(0)
        ->and(ForkliftMaintenanceLog::count())->toBe(0)
        ->and(Forklift::query()->whereKey($busyUnit->id)->value('status'))->toBe(Forklift::STATUS_AVAILABLE)
        ->and(Forklift::query()->whereKey($brokenUnit->id)->value('status'))->toBe(Forklift::STATUS_AVAILABLE)
        ->and(Forklift::query()->whereKey($inactiveUnit->id)->value('status'))->toBe(Forklift::STATUS_INACTIVE)
        ->and(ForkliftOperator::query()->whereKey($operator->id)->exists())->toBeTrue()
        ->and(ForkliftChecklistItem::count())->toBeGreaterThan(0);
});
