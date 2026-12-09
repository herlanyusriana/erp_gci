<?php

namespace App\Services;

use App\Exceptions\ForkliftRuleException;
use App\Models\Forklift;
use App\Models\ForkliftBatteryCharging;
use App\Models\ForkliftMaintenanceLog;
use App\Models\ForkliftOperator;
use App\Models\User;
use App\Support\DocumentNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ForkliftBatteryChargingService
{
    public function __construct(
        private readonly ForkliftSessionService $sessionService,
    ) {}

    /**
     * Resolve electric forklift by QR/code for Start Charging or Finish Charging.
     *
     * @return array{
     *     mode: 'start'|'finish',
     *     forklift: Forklift,
     *     operator: ForkliftOperator,
     *     active_charging: ForkliftBatteryCharging|null,
     *     current_shift: array<string, mixed>,
     *     charging_areas: list<string>,
     *     final_statuses: list<string>
     * }
     */
    public function resolveForCharging(User $user, string $rawCode): array
    {
        $plantNow = $this->sessionService->plantNow();
        $operator = $this->sessionService->requireValidOperator($user, $plantNow);

        $parsed = $this->sessionService->parseQrCode($rawCode);
        $forklift = $this->sessionService->findForklift($parsed['code'], $parsed['forklift_id']);

        if ($forklift === null) {
            throw new ForkliftRuleException('FORKLIFT_NOT_FOUND', __('Unit forklift tidak ditemukan.'), 404);
        }

        $this->assertElectricEligibleForCharging($forklift);

        $activeCharging = $forklift->activeChargingLog()
            ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name'])
            ->first();

        $shiftContext = $this->sessionService->currentShiftContext($plantNow);

        return [
            'mode' => $activeCharging !== null ? 'finish' : 'start',
            'forklift' => $forklift,
            'operator' => $operator,
            'active_charging' => $activeCharging,
            'current_shift' => [
                'shift' => $shiftContext['shift'],
                'work_date' => $shiftContext['work_date'],
                'shift_start_at' => $shiftContext['shift_start_at']->toIso8601String(),
                'shift_end_at' => $shiftContext['shift_end_at']->toIso8601String(),
                'timezone' => $shiftContext['timezone'],
            ],
            'charging_areas' => ForkliftBatteryCharging::AREAS,
            'final_statuses' => ForkliftBatteryCharging::FINAL_STATUSES,
        ];
    }

    /**
     * @param  array{
     *     forklift_id: int,
     *     idempotency_key: string,
     *     charging_area: string,
     *     shift?: string|null,
     *     initial_battery_pct: int|string,
     *     socket_cable_status: string,
     *     battery_water_status: string,
     *     area_cleanliness_status: string,
     *     notes?: string|null,
     *     socket_photo?: UploadedFile|null
     * }  $payload
     * @return array<string, mixed>
     */
    public function startCharging(User $user, array $payload): array
    {
        $idempotencyKey = trim((string) $payload['idempotency_key']);
        $forkliftId = (int) $payload['forklift_id'];

        $existing = ForkliftBatteryCharging::query()
            ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name', 'maintenanceLog'])
            ->where('start_idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $this->formatReplayedStart($existing);
        }

        try {
            return DB::transaction(function () use ($user, $payload, $idempotencyKey, $forkliftId): array {
                $existing = ForkliftBatteryCharging::query()
                    ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name', 'maintenanceLog'])
                    ->where('start_idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $this->formatReplayedStart($existing);
                }

                $plantNow = $this->sessionService->plantNow();
                $shiftContext = $this->sessionService->currentShiftContext($plantNow);

                /** @var Forklift|null $forklift */
                $forklift = Forklift::query()->whereKey($forkliftId)->lockForUpdate()->first();
                if ($forklift === null) {
                    throw new ForkliftRuleException('FORKLIFT_NOT_FOUND', __('Unit forklift tidak ditemukan.'), 404);
                }

                /** @var ForkliftOperator|null $operator */
                $operator = ForkliftOperator::query()->where('user_id', $user->id)->lockForUpdate()->first();
                $operator = $this->sessionService->validateLockedOperator($user, $operator, $plantNow);

                $this->assertElectricEligibleForCharging($forklift, allowActiveCharging: false);

                $area = trim((string) ($payload['charging_area'] ?? ''));
                if ($area === '') {
                    $area = '-';
                }

                $shift = isset($payload['shift']) && in_array((string) $payload['shift'], ForkliftBatteryCharging::SHIFTS, true)
                    ? (string) $payload['shift']
                    : $shiftContext['shift'];

                $initialBattery = (int) $payload['initial_battery_pct'];
                $socketStatus = isset($payload['socket_cable_status']) && in_array((string) $payload['socket_cable_status'], ForkliftBatteryCharging::SOCKET_STATUSES, true)
                    ? (string) $payload['socket_cable_status']
                    : ForkliftBatteryCharging::CHECK_OK;
                $waterStatus = isset($payload['battery_water_status']) && in_array((string) $payload['battery_water_status'], ForkliftBatteryCharging::WATER_STATUSES, true)
                    ? (string) $payload['battery_water_status']
                    : ForkliftBatteryCharging::WATER_OK;
                $cleanlinessStatus = isset($payload['area_cleanliness_status']) && in_array((string) $payload['area_cleanliness_status'], ForkliftBatteryCharging::CLEANLINESS_STATUSES, true)
                    ? (string) $payload['area_cleanliness_status']
                    : ForkliftBatteryCharging::CHECK_OK;
                $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : '';
                $socketPhoto = ($payload['socket_photo'] ?? null) instanceof UploadedFile ? $payload['socket_photo'] : null;

                if ($socketStatus === ForkliftBatteryCharging::CHECK_NG) {
                    $errors = [];
                    if ($notes === '') {
                        $errors['notes'] = [__('Catatan wajib diisi ketika kondisi soket dan kabel NG.')];
                    }
                    if ($socketPhoto === null) {
                        $errors['socket_photo'] = [__('Foto bukti wajib diunggah ketika kondisi soket dan kabel NG.')];
                    }
                    if ($errors !== []) {
                        throw ValidationException::withMessages($errors);
                    }
                }

                $socketPhotoPath = $socketPhoto !== null
                    ? $this->sessionService->storePrivatePhoto($socketPhoto, 'forklift/charging')
                    : null;

                $hasSheWarning = $waterStatus === ForkliftBatteryCharging::WATER_TAMBAH
                    || $cleanlinessStatus === ForkliftBatteryCharging::CHECK_NG;
                $warnings = $this->sheWarningsList($waterStatus, $cleanlinessStatus);

                if ($socketStatus === ForkliftBatteryCharging::CHECK_NG) {
                    $ticket = DocumentNumber::retry(fn () => ForkliftMaintenanceLog::create([
                        'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
                        'forklift_id' => $forklift->id,
                        'reported_by_operator_id' => $operator->id,
                        'reported_by_user_id' => $user->id,
                        'source' => ForkliftMaintenanceLog::SOURCE_CHARGING,
                        'severity' => ForkliftMaintenanceLog::SEVERITY_CRITICAL,
                        'status' => ForkliftMaintenanceLog::STATUS_OPEN,
                        'description' => sprintf('[FM-SHE-FL-01 Soket & Kabel NG] (%s): %s', $area, $notes),
                        'photo_paths' => $socketPhotoPath !== null ? [$socketPhotoPath] : [],
                        'hour_meter_at_report' => (float) $forklift->current_hour_meter,
                        'reported_at' => now(),
                        'idempotency_key' => 'charging-socket:'.$idempotencyKey,
                    ]), 'ticket_no');

                    $now = now();
                    $charging = DocumentNumber::retry(fn () => ForkliftBatteryCharging::create([
                        'charging_no' => ForkliftBatteryCharging::generateChargingNo(),
                        'forklift_id' => $forklift->id,
                        'started_by_operator_id' => $operator->id,
                        'started_by_user_id' => $user->id,
                        'work_date' => $shiftContext['work_date'],
                        'shift' => $shift,
                        'charging_area' => $area,
                        'started_at' => $now,
                        'ended_at' => $now,
                        'duration_minutes' => 0,
                        'initial_battery_pct' => $initialBattery,
                        'socket_cable_status' => $socketStatus,
                        'battery_water_status' => $waterStatus,
                        'area_cleanliness_status' => $cleanlinessStatus,
                        'status' => ForkliftBatteryCharging::STATUS_BLOCKED_SOCKET_NG,
                        'has_she_warning' => $hasSheWarning,
                        'socket_photo_path' => $socketPhotoPath,
                        'notes' => $notes,
                        'maintenance_log_id' => $ticket->id,
                        'start_idempotency_key' => $idempotencyKey,
                    ]), 'charging_no');

                    $forklift->update([
                        'status' => Forklift::STATUS_MAINTENANCE,
                        'updated_by' => $user->id,
                    ]);

                    return [
                        'outcome' => 'blocked_socket_ng',
                        'replayed' => false,
                        'forklift' => $forklift->fresh(),
                        'charging' => $charging->fresh(['forklift', 'startedByOperator.user', 'startedByUser', 'maintenanceLog']),
                        'ticket' => $ticket->fresh(),
                        'warnings' => $warnings,
                    ];
                }

                $charging = DocumentNumber::retry(fn () => ForkliftBatteryCharging::create([
                    'charging_no' => ForkliftBatteryCharging::generateChargingNo(),
                    'forklift_id' => $forklift->id,
                    'started_by_operator_id' => $operator->id,
                    'started_by_user_id' => $user->id,
                    'work_date' => $shiftContext['work_date'],
                    'shift' => $shift,
                    'charging_area' => $area,
                    'started_at' => now(),
                    'initial_battery_pct' => $initialBattery,
                    'socket_cable_status' => $socketStatus,
                    'battery_water_status' => $waterStatus,
                    'area_cleanliness_status' => $cleanlinessStatus,
                    'status' => ForkliftBatteryCharging::STATUS_CHARGING,
                    'has_she_warning' => $hasSheWarning,
                    'socket_photo_path' => $socketPhotoPath,
                    'notes' => $notes !== '' ? $notes : null,
                    'start_idempotency_key' => $idempotencyKey,
                ]), 'charging_no');

                $forklift->update([
                    'status' => Forklift::STATUS_CHARGING,
                    'updated_by' => $user->id,
                ]);

                return [
                    'outcome' => 'charging_started',
                    'replayed' => false,
                    'forklift' => $forklift->fresh(),
                    'charging' => $charging->fresh(['forklift', 'startedByOperator.user', 'startedByUser']),
                    'ticket' => null,
                    'warnings' => $warnings,
                ];
            });
        } catch (UniqueConstraintViolationException $e) {
            $replayed = ForkliftBatteryCharging::query()
                ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name', 'maintenanceLog'])
                ->where('start_idempotency_key', $idempotencyKey)
                ->first();
            if ($replayed !== null) {
                return $this->formatReplayedStart($replayed);
            }

            if (str_contains($e->getMessage(), 'uq_forklift_active_charging')) {
                throw new ForkliftRuleException('FORKLIFT_CHARGING', __('Unit ini sedang dalam sesi pengisian daya aki.'), 422);
            }

            throw $e;
        }
    }

    /**
     * Complete an active charging session. Supports cross-shift completion by any active forklift operator.
     *
     * @param  array{
     *     idempotency_key: string,
     *     final_status: string,
     *     final_battery_pct?: int|string|null,
     *     end_notes?: string|null
     * }  $payload
     */
    public function finishCharging(User $user, ForkliftBatteryCharging $charging, array $payload): ForkliftBatteryCharging
    {
        $idempotencyKey = trim((string) $payload['idempotency_key']);

        $existing = ForkliftBatteryCharging::query()
            ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name', 'finishedByOperator.user:id,name', 'finishedByUser:id,name'])
            ->where('finish_idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($user, $charging, $payload, $idempotencyKey): ForkliftBatteryCharging {
            $existing = ForkliftBatteryCharging::query()
                ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name', 'finishedByOperator.user:id,name', 'finishedByUser:id,name'])
                ->where('finish_idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $plantNow = $this->sessionService->plantNow();

            /** @var ForkliftOperator|null $operator */
            $operator = ForkliftOperator::query()->where('user_id', $user->id)->lockForUpdate()->first();
            $operator = $this->sessionService->validateLockedOperator($user, $operator, $plantNow);

            /** @var ForkliftBatteryCharging $locked */
            $locked = ForkliftBatteryCharging::query()->whereKey($charging->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ForkliftBatteryCharging::STATUS_CHARGING) {
                throw new ForkliftRuleException('CHARGING_NOT_ACTIVE', __('Sesi pengisian daya aki sudah selesai.'), 422);
            }

            /** @var Forklift $forklift */
            $forklift = Forklift::query()->whereKey($locked->forklift_id)->lockForUpdate()->firstOrFail();

            $rawQr = trim((string) ($payload['qr_code'] ?? $payload['forklift_code'] ?? ''));
            if ($rawQr === '') {
                throw new ForkliftRuleException(
                    'CHARGING_FINISH_QR_REQUIRED',
                    __('Scan QR unit forklift :code terlebih dahulu untuk menyelesaikan charging.', ['code' => $forklift->code]),
                    422,
                    ['forklift_code' => $forklift->code],
                );
            }

            $parsedQr = $this->sessionService->parseQrCode($rawQr);
            $matchedCode = $parsedQr['code'] !== '' && strcasecmp($parsedQr['code'], $forklift->code) === 0;
            $matchedId = $parsedQr['forklift_id'] !== null && $parsedQr['forklift_id'] === $forklift->id;
            if (! $matchedCode && ! $matchedId) {
                throw new ForkliftRuleException(
                    'CHARGING_FINISH_QR_MISMATCH',
                    __('QR tidak sesuai. Harus scan unit :code yang sedang charging.', ['code' => $forklift->code]),
                    422,
                    ['expected_code' => $forklift->code, 'scanned_code' => $parsedQr['code']],
                );
            }

            $now = now();
            $durationMinutes = (int) max(0, $locked->started_at->diffInMinutes($now));
            $finalBattery = isset($payload['final_battery_pct']) && $payload['final_battery_pct'] !== '' && is_numeric($payload['final_battery_pct'])
                ? (int) $payload['final_battery_pct']
                : null;
            $finalStatus = isset($payload['final_status']) && in_array((string) $payload['final_status'], ForkliftBatteryCharging::FINAL_STATUSES, true)
                ? (string) $payload['final_status']
                : ($finalBattery !== null && $finalBattery < 95
                    ? ForkliftBatteryCharging::FINAL_STATUS_CUKUP
                    : ForkliftBatteryCharging::FINAL_STATUS_FULL);

            $locked->update([
                'status' => ForkliftBatteryCharging::STATUS_COMPLETED,
                'finished_by_operator_id' => $operator->id,
                'finished_by_user_id' => $user->id,
                'ended_at' => $now,
                'duration_minutes' => $durationMinutes,
                'final_status' => $finalStatus,
                'final_battery_pct' => $finalBattery,
                'end_notes' => isset($payload['end_notes']) ? trim((string) $payload['end_notes']) ?: null : null,
                'finish_idempotency_key' => $idempotencyKey,
            ]);

            $this->releaseForkliftAfterCharging($forklift, $user->id);

            return $locked->fresh([
                'forklift',
                'startedByOperator.user',
                'startedByUser',
                'finishedByOperator.user',
                'finishedByUser',
                'maintenanceLog',
            ]);
        });
    }

    /**
     * Supervisor / Maintenance Web ERP emergency close when charging session stays open too long.
     *
     * @param  array{
     *     final_status: string,
     *     final_battery_pct?: int|string|null,
     *     close_reason: string
     * }  $payload
     */
    public function forceFinishCharging(User $supervisor, ForkliftBatteryCharging $charging, array $payload): ForkliftBatteryCharging
    {
        return DB::transaction(function () use ($supervisor, $charging, $payload): ForkliftBatteryCharging {
            /** @var ForkliftBatteryCharging $locked */
            $locked = ForkliftBatteryCharging::query()->whereKey($charging->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ForkliftBatteryCharging::STATUS_CHARGING) {
                throw new ForkliftRuleException('CHARGING_NOT_ACTIVE', __('Sesi pengisian daya aki sudah ditutup.'), 422);
            }

            /** @var Forklift $forklift */
            $forklift = Forklift::query()->whereKey($locked->forklift_id)->lockForUpdate()->firstOrFail();

            $now = now();
            $durationMinutes = (int) max(0, $locked->started_at->diffInMinutes($now));
            $finalBattery = isset($payload['final_battery_pct']) && $payload['final_battery_pct'] !== '' && is_numeric($payload['final_battery_pct'])
                ? (int) $payload['final_battery_pct']
                : null;
            $finalStatus = isset($payload['final_status']) && in_array((string) $payload['final_status'], ForkliftBatteryCharging::FINAL_STATUSES, true)
                ? (string) $payload['final_status']
                : ($finalBattery !== null && $finalBattery < 95
                    ? ForkliftBatteryCharging::FINAL_STATUS_CUKUP
                    : ForkliftBatteryCharging::FINAL_STATUS_FULL);

            $locked->update([
                'status' => ForkliftBatteryCharging::STATUS_FORCE_FINISHED,
                'finished_by_user_id' => $supervisor->id,
                'ended_at' => $now,
                'duration_minutes' => $durationMinutes,
                'final_status' => $finalStatus,
                'final_battery_pct' => $finalBattery,
                'close_reason' => trim((string) $payload['close_reason']),
            ]);

            $this->releaseForkliftAfterCharging($forklift, $supervisor->id);

            return $locked->fresh([
                'forklift',
                'startedByOperator.user',
                'startedByUser',
                'finishedByOperator.user',
                'finishedByUser',
                'maintenanceLog',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function reportQuery(array $filters): Builder
    {
        $month = trim((string) ($filters['month'] ?? ''));
        $forkliftId = isset($filters['forklift_id']) && is_numeric($filters['forklift_id']) ? (int) $filters['forklift_id'] : null;
        $chargingArea = trim((string) ($filters['charging_area'] ?? ''));
        $shift = trim((string) ($filters['shift'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $onlyWarnings = filter_var($filters['only_warnings'] ?? false, FILTER_VALIDATE_BOOL);
        $search = trim((string) ($filters['search'] ?? ''));

        $monthStart = null;
        $monthEnd = null;
        if (preg_match('/^\d{4}-\d{2}$/', $month) === 1) {
            $parsedMonth = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
            $monthStart = $parsedMonth->toDateString();
            $monthEnd = $parsedMonth->copy()->endOfMonth()->toDateString();
        }

        return ForkliftBatteryCharging::query()
            ->with([
                'forklift:id,code,name,power_type,capacity_ton,status',
                'startedByOperator.user:id,name',
                'startedByUser:id,name',
                'finishedByOperator.user:id,name',
                'finishedByUser:id,name',
                'maintenanceLog:id,ticket_no,status,severity',
            ])
            ->when($monthStart !== null && $monthEnd !== null, fn (Builder $q) => $q->whereBetween('work_date', [$monthStart, $monthEnd]))
            ->when($forkliftId !== null && $forkliftId > 0, fn (Builder $q) => $q->where('forklift_id', $forkliftId))
            ->when($chargingArea !== '', fn (Builder $q) => $q->where('charging_area', $chargingArea))
            ->when(in_array($shift, ForkliftBatteryCharging::SHIFTS, true), fn (Builder $q) => $q->where('shift', $shift))
            ->when(in_array($status, ForkliftBatteryCharging::STATUSES, true), fn (Builder $q) => $q->where('status', $status))
            ->when($onlyWarnings, fn (Builder $q) => $q->where('has_she_warning', true))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $like = '%'.$search.'%';
                $q->where(function (Builder $sub) use ($like): void {
                    $sub->where('charging_no', 'ilike', $like)
                        ->orWhere('charging_area', 'ilike', $like)
                        ->orWhere('notes', 'ilike', $like)
                        ->orWhereHas('forklift', fn (Builder $fq) => $fq->where('code', 'ilike', $like)->orWhere('name', 'ilike', $like))
                        ->orWhereHas('startedByUser', fn (Builder $uq) => $uq->where('name', 'ilike', $like))
                        ->orWhereHas('finishedByUser', fn (Builder $uq) => $uq->where('name', 'ilike', $like));
                });
            })
            ->orderByDesc('work_date')
            ->orderByDesc('started_at')
            ->orderByDesc('id');
    }

    private function assertElectricEligibleForCharging(Forklift $forklift, bool $allowActiveCharging = true): void
    {
        if ($forklift->power_type !== Forklift::POWER_ELECTRIC) {
            throw new ForkliftRuleException(
                'FORKLIFT_NOT_ELECTRIC',
                __('Unit :code bertenaga :power. Pengisian daya aki (FM-SHE-FL-01) hanya untuk forklift elektrik.', [
                    'code' => $forklift->code,
                    'power' => strtoupper($forklift->power_type),
                ]),
                422,
                ['forklift_code' => $forklift->code, 'power_type' => $forklift->power_type],
            );
        }

        if ($forklift->status === Forklift::STATUS_INACTIVE) {
            throw new ForkliftRuleException('FORKLIFT_INACTIVE', __('Unit :code sedang dinonaktifkan.', ['code' => $forklift->code]), 422);
        }

        if ($forklift->status === Forklift::STATUS_MAINTENANCE) {
            $openTicket = $forklift->openMaintenanceLogs()->latest('reported_at')->first();
            throw new ForkliftRuleException(
                'FORKLIFT_MAINTENANCE',
                __('Unit :code sedang dikunci dalam status perbaikan (Maintenance).', ['code' => $forklift->code]),
                422,
                [
                    'forklift_code' => $forklift->code,
                    'ticket_no' => $openTicket?->ticket_no,
                    'description' => $openTicket?->description,
                ],
            );
        }

        if ($forklift->status === Forklift::STATUS_IN_USE || $forklift->activeUsageLog()->exists()) {
            $activeLog = $forklift->activeUsageLog()->with('operator.user:id,name')->first();
            throw new ForkliftRuleException(
                'FORKLIFT_IN_USE',
                __('Unit :code sedang dipakai oleh :operator. Lakukan Check-out operasional terlebih dahulu sebelum pengisian daya aki.', [
                    'code' => $forklift->code,
                    'operator' => $activeLog?->operator?->user?->name ?? '-',
                ]),
                422,
                ['forklift_code' => $forklift->code, 'usage_no' => $activeLog?->usage_no],
            );
        }

        if (! $allowActiveCharging && ($forklift->status === Forklift::STATUS_CHARGING || $forklift->activeChargingLog()->exists())) {
            $activeCharging = $forklift->activeChargingLog()->with('startedByUser:id,name')->first();
            throw new ForkliftRuleException(
                'FORKLIFT_CHARGING',
                __('Unit :code sedang dalam proses charging.', [
                    'code' => $forklift->code,
                ]),
                422,
                ['forklift_code' => $forklift->code, 'charging_no' => $activeCharging?->charging_no],
            );
        }
    }

    private function releaseForkliftAfterCharging(Forklift $forklift, int $userId): void
    {
        $hasCriticalOpen = $forklift->openMaintenanceLogs()
            ->where('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL)
            ->exists();

        $forklift->update([
            'status' => $hasCriticalOpen ? Forklift::STATUS_MAINTENANCE : Forklift::STATUS_AVAILABLE,
            'updated_by' => $userId,
        ]);
    }

    /**
     * @return list<array{code: string, label_id: string, label_en: string, label_ko: string}>
     */
    private function sheWarningsList(string $waterStatus, string $cleanlinessStatus): array
    {
        $warnings = [];

        if ($waterStatus === ForkliftBatteryCharging::WATER_TAMBAH) {
            $warnings[] = [
                'code' => 'battery_water_tambah',
                'label_id' => 'Level air aki kurang — segera tambah air destilasi sesuai standar K3 (APD sarung tangan & kacamata).',
                'label_en' => 'Battery water level low — top up distilled water per K3 safety standard (wear gloves & goggles).',
                'label_ko' => '배터리 증류수 부족 — 안전보호구(장갑 및 보안경)를 착용하고 증류수를 보충하세요.',
            ];
        }

        if ($cleanlinessStatus === ForkliftBatteryCharging::CHECK_NG) {
            $warnings[] = [
                'code' => 'area_cleanliness_ng',
                'label_id' => 'Kebersihan area & ventilasi charging NG — segera bersihkan area dan pastikan exhaust fan menyala.',
                'label_en' => 'Charging area & ventilation NG — clean the bay and verify exhaust ventilation immediately.',
                'label_ko' => '충전 구역 청결 및 환기 상태 NG — 구역을 청소하고 환기 상태를 즉시 점검하세요.',
            ];
        }

        return $warnings;
    }

    /** @return array<string, mixed> */
    private function formatReplayedStart(ForkliftBatteryCharging $charging): array
    {
        $warnings = $this->sheWarningsList($charging->battery_water_status, $charging->area_cleanliness_status);

        if ($charging->status === ForkliftBatteryCharging::STATUS_BLOCKED_SOCKET_NG) {
            return [
                'outcome' => 'blocked_socket_ng',
                'replayed' => true,
                'forklift' => $charging->forklift,
                'charging' => $charging,
                'ticket' => $charging->maintenanceLog,
                'warnings' => $warnings,
            ];
        }

        return [
            'outcome' => 'charging_started',
            'replayed' => true,
            'forklift' => $charging->forklift,
            'charging' => $charging,
            'ticket' => null,
            'warnings' => $warnings,
        ];
    }
}
