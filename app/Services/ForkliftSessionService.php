<?php

namespace App\Services;

use App\Exceptions\ForkliftRuleException;
use App\Models\ConfigMaster;
use App\Models\Forklift;
use App\Models\ForkliftChecklistItem;
use App\Models\ForkliftInspection;
use App\Models\ForkliftInspectionResult;
use App\Models\ForkliftMaintenanceLog;
use App\Models\ForkliftOperator;
use App\Models\ForkliftUsageLog;
use App\Models\User;
use App\Support\DocumentNumber;
use App\Support\ProductionPeriods;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ForkliftSessionService
{
    public function plantZone(): string
    {
        return (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
    }

    public function plantNow(?Carbon $now = null): Carbon
    {
        return ($now ?? now())->copy()->setTimezone($this->plantZone());
    }

    /**
     * @return array{
     *     timezone: string,
     *     shift: string,
     *     work_date: string,
     *     shift_start_at: Carbon,
     *     shift_end_at: Carbon
     * }
     */
    public function currentShiftContext(?Carbon $now = null): array
    {
        $zone = $this->plantZone();
        $plantNow = $this->plantNow($now);
        $shift = ProductionPeriods::currentShift($plantNow, $zone);
        $workDay = ProductionPeriods::sessionDate($shift, $plantNow, $zone) ?? $plantNow->copy()->startOfDay();
        $window = ProductionPeriods::sessionWindow($shift, $workDay);

        $shiftStart = $window !== null
            ? $window['start']->copy()
            : $plantNow->copy();
        $shiftEnd = $window !== null
            ? $window['end']->copy()
            : $plantNow->copy()->addHours(8);

        return [
            'timezone' => $zone,
            'shift' => $shift,
            'work_date' => $workDay->toDateString(),
            'shift_start_at' => $shiftStart,
            'shift_end_at' => $shiftEnd,
        ];
    }

    /**
     * @return array{forklift_id: int|null, code: string|null}
     */
    public function parseQrCode(string $rawCode): array
    {
        $trimmed = trim($rawCode);
        if ($trimmed === '') {
            throw new ForkliftRuleException(
                'FORKLIFT_INVALID_QR',
                __('Kode QR atau kode unit forklift wajib diisi.'),
                422,
            );
        }

        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (! is_array($decoded)) {
                throw new ForkliftRuleException(
                    'FORKLIFT_INVALID_QR',
                    __('Format QR unit forklift tidak dikenali.'),
                    422,
                );
            }

            if (isset($decoded['type']) && $decoded['type'] !== 'forklift') {
                throw new ForkliftRuleException(
                    'FORKLIFT_INVALID_QR',
                    __('QR code bukan stiker unit forklift.'),
                    422,
                    ['qr_type' => $decoded['type']],
                );
            }

            $code = isset($decoded['code']) && is_string($decoded['code']) ? trim($decoded['code']) : null;
            $forkliftId = isset($decoded['forklift_id']) && is_numeric($decoded['forklift_id'])
                ? (int) $decoded['forklift_id']
                : null;

            if (($code === null || $code === '') && $forkliftId === null) {
                throw new ForkliftRuleException(
                    'FORKLIFT_INVALID_QR',
                    __('Payload QR unit forklift tidak lengkap.'),
                    422,
                );
            }

            return [
                'forklift_id' => $forkliftId,
                'code' => $code !== '' ? $code : null,
            ];
        }

        return [
            'forklift_id' => null,
            'code' => $trimmed,
        ];
    }

    /**
     * Validasi K3 berurutan: status operator -> SIO -> kapasitas tonase -> eksklusivitas operator -> status unit -> P2H items.
     *
     * @return array{
     *     forklift: Forklift,
     *     operator: ForkliftOperator,
     *     checklist_items: \Illuminate\Database\Eloquent\Collection<int, ForkliftChecklistItem>,
     *     activities: list<string>,
     *     fuel_levels: list<string>,
     *     current_shift: array<string, mixed>
     * }
     */
    public function resolveForOperator(User $user, string $rawCode): array
    {
        $plantNow = $this->plantNow();
        $operator = $this->requireValidOperator($user, $plantNow);

        $parsed = $this->parseQrCode($rawCode);
        $forklift = $this->findForklift($parsed['code'], $parsed['forklift_id']);

        if ($forklift === null) {
            throw new ForkliftRuleException(
                'FORKLIFT_NOT_FOUND',
                __('Unit forklift tidak ditemukan.'),
                404,
            );
        }

        $this->assertForkliftEligibleForOperator($forklift, $operator);

        $shiftContext = $this->currentShiftContext($plantNow);

        return [
            'forklift' => $forklift,
            'operator' => $operator,
            'checklist_items' => ForkliftChecklistItem::query()
                ->forPowerType($forklift->power_type)
                ->get(),
            'activities' => ForkliftUsageLog::ACTIVITY_TYPES,
            'fuel_levels' => ForkliftUsageLog::FUEL_LEVELS,
            'current_shift' => [
                'shift' => $shiftContext['shift'],
                'work_date' => $shiftContext['work_date'],
                'shift_start_at' => $shiftContext['shift_start_at']->toIso8601String(),
                'shift_end_at' => $shiftContext['shift_end_at']->toIso8601String(),
                'timezone' => $shiftContext['timezone'],
            ],
        ];
    }

    /**
     * Atomik: simpan P2H + evaluasi Critical/Minor NG + Check-in (bila lolos) atau kunci Maintenance (bila Critical NG).
     *
     * @param  array{
     *     forklift_id: int,
     *     idempotency_key: string,
     *     hour_meter_start?: float|int|string|null,
     *     battery_pct_start?: int|string|null,
     *     fuel_level_start?: string|null,
     *     activity_type?: string|null,
     *     start_notes?: string|null,
     *     start_photo?: UploadedFile|null,
     *     checklist: array<int, array{item_id: int|string, status: string, notes?: string|null, photo?: UploadedFile|null}>
     * }  $payload
     * @return array<string, mixed>
     */
    public function inspectAndCheckIn(User $user, array $payload): array
    {
        $idempotencyKey = trim((string) $payload['idempotency_key']);
        $forkliftId = (int) $payload['forklift_id'];

        $existingInspection = ForkliftInspection::with(['forklift', 'operator.user', 'usageLog.forklift', 'maintenanceLogs'])
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingInspection !== null) {
            return $this->formatReplayedCheckIn($existingInspection);
        }

        try {
            return DB::transaction(function () use ($user, $payload, $idempotencyKey, $forkliftId): array {
                $existing = ForkliftInspection::with(['forklift', 'operator.user', 'usageLog.forklift', 'maintenanceLogs'])
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $this->formatReplayedCheckIn($existing);
                }

                $plantNow = $this->plantNow();
                $shiftContext = $this->currentShiftContext($plantNow);

                /** @var Forklift|null $forklift */
                $forklift = Forklift::query()->whereKey($forkliftId)->lockForUpdate()->first();
                if ($forklift === null) {
                    throw new ForkliftRuleException('FORKLIFT_NOT_FOUND', __('Unit forklift tidak ditemukan.'), 404);
                }

                /** @var ForkliftOperator|null $operator */
                $operator = ForkliftOperator::query()->where('user_id', $user->id)->lockForUpdate()->first();
                $operator = $this->validateLockedOperator($user, $operator, $plantNow);

                $this->assertForkliftEligibleForOperator($forklift, $operator);

                $submittedChecklist = $payload['checklist'] ?? [];
                if ($submittedChecklist !== []) {
                    $requiredItems = ForkliftChecklistItem::query()
                        ->forPowerType($forklift->power_type)
                        ->get()
                        ->keyBy('id');

                    [$evaluatedResults, $criticalNgItems, $minorNgItems] = $this->evaluateChecklist(
                        $submittedChecklist,
                        $requiredItems,
                    );
                } else {
                    $evaluatedResults = [];
                    $criticalNgItems = [];
                    $minorNgItems = [];
                }

                $criticalNgCount = count($criticalNgItems);
                $minorNgCount = count($minorNgItems);

                if ($criticalNgCount === 0) {
                    $this->validateCheckInSessionInputs($forklift, $payload);
                }

                $storedNgResults = $this->storeChecklistPhotos($evaluatedResults);
                $startPhotoPath = ($payload['start_photo'] ?? null) instanceof UploadedFile
                    ? $this->storePrivatePhoto($payload['start_photo'], 'forklift/usage')
                    : null;

                $overallResult = $criticalNgCount > 0
                    ? ForkliftInspection::RESULT_FAILED
                    : ($minorNgCount > 0
                        ? ForkliftInspection::RESULT_PASSED_WITH_WARNING
                        : ForkliftInspection::RESULT_PASSED);

                $inspection = ForkliftInspection::create([
                    'forklift_id' => $forklift->id,
                    'operator_id' => $operator->id,
                    'shift' => $shiftContext['shift'],
                    'work_date' => $shiftContext['work_date'],
                    'overall_result' => $overallResult,
                    'critical_ng_count' => $criticalNgCount,
                    'minor_ng_count' => $minorNgCount,
                    'idempotency_key' => $idempotencyKey,
                    'inspected_at' => now(),
                ]);

                foreach ($storedNgResults as $row) {
                    ForkliftInspectionResult::create([
                        'inspection_id' => $inspection->id,
                        'checklist_item_id' => $row['item']->id,
                        'severity_snapshot' => $row['item']->severity,
                        'status' => $row['status'],
                        'notes' => $row['notes'],
                        'photo_path' => $row['photo_path'],
                    ]);
                }

                if ($criticalNgCount > 0) {
                    $ngPhotoPaths = array_values(array_filter(array_map(
                        fn (array $row): ?string => $row['status'] === ForkliftInspectionResult::STATUS_NG ? $row['photo_path'] : null,
                        $storedNgResults,
                    )));

                    $hmAtReport = isset($payload['hour_meter_start']) && is_numeric($payload['hour_meter_start'])
                        ? (float) $payload['hour_meter_start']
                        : (float) $forklift->current_hour_meter;

                    $ticket = DocumentNumber::retry(fn () => ForkliftMaintenanceLog::create([
                        'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
                        'forklift_id' => $forklift->id,
                        'reported_by_operator_id' => $operator->id,
                        'reported_by_user_id' => $user->id,
                        'inspection_id' => $inspection->id,
                        'source' => ForkliftMaintenanceLog::SOURCE_P2H,
                        'severity' => ForkliftMaintenanceLog::SEVERITY_CRITICAL,
                        'status' => ForkliftMaintenanceLog::STATUS_OPEN,
                        'description' => $this->formatChecklistTicketDescription([...$criticalNgItems, ...$minorNgItems]),
                        'photo_paths' => $ngPhotoPaths,
                        'hour_meter_at_report' => $hmAtReport,
                        'reported_at' => now(),
                        'idempotency_key' => 'p2h:'.$idempotencyKey,
                    ]), 'ticket_no');

                    $forklift->update([
                        'status' => Forklift::STATUS_MAINTENANCE,
                        'updated_by' => $user->id,
                    ]);

                    return [
                        'outcome' => 'blocked_critical_ng',
                        'replayed' => false,
                        'forklift' => $forklift->fresh(),
                        'inspection' => $inspection->load('results.checklistItem'),
                        'ticket' => $ticket,
                        'usage_log' => null,
                        'minor_ticket' => null,
                        'warnings' => $this->minorWarningsList($minorNgItems),
                    ];
                }

                $minorTicket = null;
                if ($minorNgCount > 0) {
                    $minorPhotoPaths = array_values(array_filter(array_map(
                        fn (array $row): ?string => $row['status'] === ForkliftInspectionResult::STATUS_NG ? $row['photo_path'] : null,
                        $storedNgResults,
                    )));

                    $minorTicket = DocumentNumber::retry(fn () => ForkliftMaintenanceLog::create([
                        'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
                        'forklift_id' => $forklift->id,
                        'reported_by_operator_id' => $operator->id,
                        'reported_by_user_id' => $user->id,
                        'inspection_id' => $inspection->id,
                        'source' => ForkliftMaintenanceLog::SOURCE_P2H,
                        'severity' => ForkliftMaintenanceLog::SEVERITY_MINOR,
                        'status' => ForkliftMaintenanceLog::STATUS_OPEN,
                        'description' => $this->formatChecklistTicketDescription($minorNgItems),
                        'photo_paths' => $minorPhotoPaths,
                        'hour_meter_at_report' => (float) $payload['hour_meter_start'],
                        'reported_at' => now(),
                        'idempotency_key' => 'p2h-minor:'.$idempotencyKey,
                    ]), 'ticket_no');
                }

                $hourMeterStart = isset($payload['hour_meter_start']) && is_numeric($payload['hour_meter_start'])
                    ? round((float) $payload['hour_meter_start'], 1)
                    : round((float) $forklift->current_hour_meter, 1);
                $activityType = isset($payload['activity_type']) && in_array((string) $payload['activity_type'], ForkliftUsageLog::ACTIVITY_TYPES, true)
                    ? (string) $payload['activity_type']
                    : 'other';
                $isElectric = $forklift->power_type === Forklift::POWER_ELECTRIC;

                $usageLog = DocumentNumber::retry(fn () => ForkliftUsageLog::create([
                    'usage_no' => ForkliftUsageLog::generateUsageNo(),
                    'forklift_id' => $forklift->id,
                    'operator_id' => $operator->id,
                    'inspection_id' => $inspection->id,
                    'work_date' => $shiftContext['work_date'],
                    'shift' => $shiftContext['shift'],
                    'shift_end_at' => $shiftContext['shift_end_at']->copy()->utc(),
                    'activity_type' => $activityType,
                    'status' => ForkliftUsageLog::STATUS_ACTIVE,
                    'checked_in_at' => now(),
                    'hour_meter_start' => $hourMeterStart,
                    'hm_unverified' => false,
                    'battery_pct_start' => $isElectric ? (int) $payload['battery_pct_start'] : null,
                    'fuel_level_start' => ! $isElectric ? (string) $payload['fuel_level_start'] : null,
                    'start_photo_path' => $startPhotoPath,
                    'start_notes' => isset($payload['start_notes']) ? trim((string) $payload['start_notes']) ?: null : null,
                    'checkin_idempotency_key' => $idempotencyKey,
                ]), 'usage_no');

                $forklift->update([
                    'status' => Forklift::STATUS_IN_USE,
                    'current_hour_meter' => $hourMeterStart,
                    'updated_by' => $user->id,
                ]);

                return [
                    'outcome' => 'checked_in',
                    'replayed' => false,
                    'forklift' => $forklift->fresh(),
                    'inspection' => $inspection->load('results.checklistItem'),
                    'usage_log' => $usageLog->load(['forklift', 'operator.user', 'inspection']),
                    'minor_ticket' => $minorTicket,
                    'ticket' => null,
                    'warnings' => $this->minorWarningsList($minorNgItems),
                ];
            });
        } catch (UniqueConstraintViolationException $e) {
            $replayed = ForkliftInspection::with(['forklift', 'operator.user', 'usageLog.forklift', 'maintenanceLogs'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($replayed !== null) {
                return $this->formatReplayedCheckIn($replayed);
            }

            $message = $e->getMessage();
            if (str_contains($message, 'uq_forklift_active_session')) {
                throw new ForkliftRuleException('FORKLIFT_IN_USE', __('Unit sedang dipakai operator lain.'), 422);
            }
            if (str_contains($message, 'uq_operator_active_session')) {
                throw new ForkliftRuleException('OPERATOR_HAS_ACTIVE_SESSION', __('Anda masih memiliki sesi aktif.'), 422);
            }

            throw $e;
        }
    }

    /**
     * @param  array{
     *     idempotency_key: string,
     *     hour_meter_end: float|int|string,
     *     battery_pct_end?: int|string|null,
     *     fuel_level_end?: string|null,
     *     end_notes?: string|null,
     *     end_photo?: UploadedFile|null
     * }  $payload
     */
    public function checkOut(User $user, ForkliftUsageLog $usageLog, array $payload): ForkliftUsageLog
    {
        $idempotencyKey = trim((string) $payload['idempotency_key']);

        return DB::transaction(function () use ($user, $usageLog, $payload, $idempotencyKey): ForkliftUsageLog {
            /** @var ForkliftUsageLog $lockedLog */
            $lockedLog = ForkliftUsageLog::query()->with('operator.user')->whereKey($usageLog->id)->lockForUpdate()->firstOrFail();

            if ($lockedLog->checkout_idempotency_key === $idempotencyKey) {
                return $lockedLog->load(['forklift', 'operator.user', 'inspection']);
            }

            if ($lockedLog->operator?->user_id !== $user->id) {
                throw new ForkliftRuleException('SESSION_OWNER_MISMATCH', __('Anda tidak berhak menutup sesi operator lain.'), 403);
            }

            if ($lockedLog->status !== ForkliftUsageLog::STATUS_ACTIVE) {
                throw new ForkliftRuleException('SESSION_NOT_ACTIVE', __('Sesi pemakaian ini sudah ditutup.'), 422);
            }

            /** @var Forklift $forklift */
            $forklift = Forklift::query()->whereKey($lockedLog->forklift_id)->lockForUpdate()->firstOrFail();

            $rawScanCode = trim((string) ($payload['qr_code'] ?? $payload['forklift_code'] ?? ''));
            if ($rawScanCode === '') {
                throw new ForkliftRuleException(
                    'CHECKOUT_QR_REQUIRED',
                    __('Scan ulang QR unit forklift terlebih dahulu sebelum Check-out.'),
                    422,
                    ['expected_forklift_code' => $forklift->code],
                );
            }

            $parsedScan = $this->parseQrCode($rawScanCode);
            $scannedForklift = $this->findForklift($parsedScan['code'], $parsedScan['forklift_id']);
            if ($scannedForklift === null || $scannedForklift->id !== $forklift->id) {
                throw new ForkliftRuleException(
                    'CHECKOUT_QR_MISMATCH',
                    __('QR forklift tidak cocok dengan unit sesi aktif (:code). Scan ulang QR pada unit yang Anda gunakan.', ['code' => $forklift->code]),
                    422,
                    ['expected_forklift_code' => $forklift->code],
                );
            }

            $hmEnd = isset($payload['hour_meter_end']) && is_numeric($payload['hour_meter_end'])
                ? round((float) $payload['hour_meter_end'], 1)
                : round((float) $lockedLog->hour_meter_start, 1);
            if ($hmEnd < (float) $lockedLog->hour_meter_start) {
                throw new ForkliftRuleException(
                    'INVALID_HOUR_METER',
                    __('Hour Meter akhir tidak boleh lebih kecil dari Hour Meter awal.'),
                    422,
                    ['hour_meter_start' => (float) $lockedLog->hour_meter_start],
                    ['hour_meter_end' => [__('Hour Meter akhir minimal :min.', ['min' => $lockedLog->hour_meter_start])]],
                );
            }

            $isElectric = $forklift->power_type === Forklift::POWER_ELECTRIC;
            $this->validateCheckOutEnergy($forklift, $payload);

            $endPhotoPath = ($payload['end_photo'] ?? null) instanceof UploadedFile
                ? $this->storePrivatePhoto($payload['end_photo'], 'forklift/usage')
                : null;

            $checkedOutAt = now();
            $durationMinutes = (int) max(0, $lockedLog->checked_in_at->diffInMinutes($checkedOutAt));
            $hmDelta = round($hmEnd - (float) $lockedLog->hour_meter_start, 1);

            $lockedLog->update([
                'status' => ForkliftUsageLog::STATUS_COMPLETED,
                'checked_out_at' => $checkedOutAt,
                'duration_minutes' => $durationMinutes,
                'hour_meter_end' => $hmEnd,
                'hm_delta' => $hmDelta,
                'hm_unverified' => false,
                'battery_pct_end' => $isElectric ? (int) $payload['battery_pct_end'] : null,
                'fuel_level_end' => ! $isElectric ? (string) $payload['fuel_level_end'] : null,
                'end_photo_path' => $endPhotoPath,
                'end_notes' => isset($payload['end_notes']) ? trim((string) $payload['end_notes']) ?: null : null,
                'closed_by' => $user->id,
                'checkout_idempotency_key' => $idempotencyKey,
            ]);

            $hasCriticalOpen = $forklift->openMaintenanceLogs()
                ->where('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL)
                ->exists();

            $forklift->update([
                'current_hour_meter' => $hmEnd,
                'status' => $hasCriticalOpen ? Forklift::STATUS_MAINTENANCE : Forklift::STATUS_AVAILABLE,
                'updated_by' => $user->id,
            ]);

            return $lockedLog->fresh(['forklift', 'operator.user', 'inspection']);
        });
    }

    /**
     * @param  array{
     *     idempotency_key: string,
     *     severity: string,
     *     description: string,
     *     hour_meter?: float|int|string|null,
     *     photos: list<UploadedFile>
     * }  $payload
     * @return array{ticket: ForkliftMaintenanceLog, usage_log: ForkliftUsageLog, forklift: Forklift}
     */
    public function reportBreakdown(User $user, ForkliftUsageLog $usageLog, array $payload): array
    {
        $idempotencyKey = trim((string) $payload['idempotency_key']);

        $existing = ForkliftMaintenanceLog::with(['forklift', 'usageLog.operator.user'])
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return [
                'ticket' => $existing,
                'usage_log' => $existing->usageLog ?? $usageLog->fresh(['forklift', 'operator.user']),
                'forklift' => $existing->forklift,
            ];
        }

        return DB::transaction(function () use ($user, $usageLog, $payload, $idempotencyKey): array {
            $existing = ForkliftMaintenanceLog::with(['forklift', 'usageLog.operator.user'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return [
                    'ticket' => $existing,
                    'usage_log' => $existing->usageLog ?? $usageLog->fresh(['forklift', 'operator.user']),
                    'forklift' => $existing->forklift,
                ];
            }

            /** @var ForkliftUsageLog $lockedLog */
            $lockedLog = ForkliftUsageLog::query()->with('operator.user')->whereKey($usageLog->id)->lockForUpdate()->firstOrFail();

            if ($lockedLog->operator?->user_id !== $user->id) {
                throw new ForkliftRuleException('SESSION_OWNER_MISMATCH', __('Anda tidak berhak melapor untuk sesi operator lain.'), 403);
            }

            if ($lockedLog->status !== ForkliftUsageLog::STATUS_ACTIVE) {
                throw new ForkliftRuleException('SESSION_NOT_ACTIVE', __('Sesi pemakaian sudah berakhir.'), 422);
            }

            /** @var Forklift $forklift */
            $forklift = Forklift::query()->whereKey($lockedLog->forklift_id)->lockForUpdate()->firstOrFail();

            $hmReport = isset($payload['hour_meter']) && is_numeric($payload['hour_meter'])
                ? round((float) $payload['hour_meter'], 1)
                : null;

            if ($hmReport !== null && $hmReport < (float) $lockedLog->hour_meter_start) {
                throw new ForkliftRuleException(
                    'INVALID_HOUR_METER',
                    __('Hour Meter saat kejadian tidak boleh lebih kecil dari Hour Meter awal sesi.'),
                    422,
                    ['hour_meter_start' => (float) $lockedLog->hour_meter_start],
                    ['hour_meter' => [__('Hour Meter minimal :min.', ['min' => $lockedLog->hour_meter_start])]],
                );
            }

            $photos = $payload['photos'] ?? [];
            $photoPaths = [];
            foreach ($photos as $photo) {
                if ($photo instanceof UploadedFile) {
                    $photoPaths[] = $this->storePrivatePhoto($photo, 'forklift/maintenance');
                }
            }

            if ($photoPaths === []) {
                throw ValidationException::withMessages([
                    'photos' => [__('Minimal 1 foto bukti kerusakan wajib diunggah.')],
                ]);
            }

            $severity = (string) $payload['severity'];
            $description = trim((string) $payload['description']);

            $ticket = DocumentNumber::retry(fn () => ForkliftMaintenanceLog::create([
                'ticket_no' => ForkliftMaintenanceLog::generateTicketNo(),
                'forklift_id' => $forklift->id,
                'reported_by_operator_id' => $lockedLog->operator_id,
                'reported_by_user_id' => $user->id,
                'usage_log_id' => $lockedLog->id,
                'source' => ForkliftMaintenanceLog::SOURCE_BREAKDOWN,
                'severity' => $severity,
                'status' => ForkliftMaintenanceLog::STATUS_OPEN,
                'description' => $description,
                'photo_paths' => $photoPaths,
                'hour_meter_at_report' => $hmReport ?? (float) $forklift->current_hour_meter,
                'reported_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]), 'ticket_no');

            if ($severity === ForkliftMaintenanceLog::SEVERITY_CRITICAL) {
                $now = now();
                $durationMinutes = (int) max(0, $lockedLog->checked_in_at->diffInMinutes($now));
                $hmDelta = $hmReport !== null ? round($hmReport - (float) $lockedLog->hour_meter_start, 1) : null;

                $lockedLog->update([
                    'status' => ForkliftUsageLog::STATUS_ABORTED_BREAKDOWN,
                    'checked_out_at' => $now,
                    'duration_minutes' => $durationMinutes,
                    'hour_meter_end' => $hmReport,
                    'hm_delta' => $hmDelta,
                    'hm_unverified' => $hmReport === null,
                    'closed_by' => $user->id,
                    'close_reason' => $description,
                ]);

                $forklift->update([
                    'status' => Forklift::STATUS_MAINTENANCE,
                    'current_hour_meter' => $hmReport !== null ? max((float) $forklift->current_hour_meter, $hmReport) : (float) $forklift->current_hour_meter,
                    'updated_by' => $user->id,
                ]);
            } elseif ($hmReport !== null && $hmReport > (float) $forklift->current_hour_meter) {
                $forklift->update([
                    'current_hour_meter' => $hmReport,
                    'updated_by' => $user->id,
                ]);
            }

            return [
                'ticket' => $ticket->fresh(),
                'usage_log' => $lockedLog->fresh(['forklift', 'operator.user']),
                'forklift' => $forklift->fresh(),
            ];
        });
    }

    /**
     * Force Check-out oleh supervisor/admin gudang ketika operator lupa Check-out.
     *
     * @param  array{close_reason: string, hour_meter_end?: float|int|string|null}  $payload
     */
    public function forceCheckOut(User $supervisor, ForkliftUsageLog $usageLog, array $payload): ForkliftUsageLog
    {
        return DB::transaction(function () use ($supervisor, $usageLog, $payload): ForkliftUsageLog {
            /** @var ForkliftUsageLog $lockedLog */
            $lockedLog = ForkliftUsageLog::query()->whereKey($usageLog->id)->lockForUpdate()->firstOrFail();

            if ($lockedLog->status !== ForkliftUsageLog::STATUS_ACTIVE) {
                throw new ForkliftRuleException('SESSION_NOT_ACTIVE', __('Sesi pemakaian sudah ditutup.'), 422);
            }

            /** @var Forklift $forklift */
            $forklift = Forklift::query()->whereKey($lockedLog->forklift_id)->lockForUpdate()->firstOrFail();

            $hmEnd = isset($payload['hour_meter_end']) && $payload['hour_meter_end'] !== '' && is_numeric($payload['hour_meter_end'])
                ? round((float) $payload['hour_meter_end'], 1)
                : null;

            if ($hmEnd !== null && $hmEnd < (float) $lockedLog->hour_meter_start) {
                throw ValidationException::withMessages([
                    'hour_meter_end' => [__('Hour Meter akhir minimal :min.', ['min' => $lockedLog->hour_meter_start])],
                ]);
            }

            $now = now();
            $durationMinutes = (int) max(0, $lockedLog->checked_in_at->diffInMinutes($now));
            $hmDelta = $hmEnd !== null ? round($hmEnd - (float) $lockedLog->hour_meter_start, 1) : null;

            $lockedLog->update([
                'status' => ForkliftUsageLog::STATUS_FORCE_CLOSED,
                'checked_out_at' => $now,
                'duration_minutes' => $durationMinutes,
                'hour_meter_end' => $hmEnd,
                'hm_delta' => $hmDelta,
                'hm_unverified' => $hmEnd === null,
                'closed_by' => $supervisor->id,
                'close_reason' => trim((string) $payload['close_reason']),
            ]);

            $hasCriticalOpen = $forklift->openMaintenanceLogs()
                ->where('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL)
                ->exists();

            $forklift->update([
                'current_hour_meter' => $hmEnd ?? (float) $forklift->current_hour_meter,
                'status' => $hasCriticalOpen ? Forklift::STATUS_MAINTENANCE : Forklift::STATUS_AVAILABLE,
                'updated_by' => $supervisor->id,
            ]);

            return $lockedLog->fresh(['forklift', 'operator.user', 'closedBy']);
        });
    }

    public function storePrivatePhoto(UploadedFile $file, string $directory): string
    {
        $datedFolder = trim($directory, '/').'/'.now()->format('Y-m');
        $path = Storage::disk('local')->putFile($datedFolder, $file);

        if (! is_string($path) || $path === '') {
            throw new ForkliftRuleException('MEDIA_UPLOAD_FAILED', __('Gagal menyimpan foto bukti.'), 500);
        }

        return $path;
    }

    public function requireValidOperator(User $user, ?Carbon $plantNow = null): ForkliftOperator
    {
        $operator = ForkliftOperator::query()->where('user_id', $user->id)->first();

        if ($operator === null && $user->is_active && $user->hasPermission('forklift.operate')) {
            $operator = ForkliftOperator::create([
                'user_id' => $user->id,
                'is_active' => true,
            ]);
        }

        return $this->validateLockedOperator($user, $operator, $plantNow ?? $this->plantNow());
    }

    public function validateLockedOperator(User $user, ?ForkliftOperator $operator, Carbon $plantNow): ForkliftOperator
    {
        if ($operator === null) {
            throw new ForkliftRuleException(
                'OPERATOR_NOT_REGISTERED',
                __('Akun ini belum terdaftar sebagai operator forklift.'),
                422,
            );
        }

        if (! $user->is_active || ! $operator->is_active) {
            throw new ForkliftRuleException(
                'OPERATOR_INACTIVE',
                __('Status operator forklift sedang nonaktif. Hubungi admin atau supervisor.'),
                422,
            );
        }

        return $operator;
    }

    public function findForklift(?string $code, ?int $forkliftId): ?Forklift
    {
        if ($code !== null && $code !== '') {
            $byCode = Forklift::query()
                ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
                ->first();
            if ($byCode !== null) {
                return $byCode;
            }
        }

        if ($forkliftId !== null) {
            return Forklift::query()->find($forkliftId);
        }

        return null;
    }

    private function assertForkliftEligibleForOperator(Forklift $forklift, ForkliftOperator $operator): void
    {
        if ($forklift->status === Forklift::STATUS_INACTIVE) {
            throw new ForkliftRuleException(
                'FORKLIFT_INACTIVE',
                __('Unit :code sedang dinonaktifkan.', ['code' => $forklift->code]),
                422,
                ['forklift_code' => $forklift->code],
            );
        }

        $operatorActive = ForkliftUsageLog::query()
            ->with('forklift:id,code,name')
            ->where('operator_id', $operator->id)
            ->where('status', ForkliftUsageLog::STATUS_ACTIVE)
            ->first();

        if ($operatorActive !== null) {
            throw new ForkliftRuleException(
                'OPERATOR_HAS_ACTIVE_SESSION',
                __('Anda masih memiliki sesi aktif di unit :code. Lakukan Check-out terlebih dahulu.', [
                    'code' => $operatorActive->forklift?->code ?? '-',
                ]),
                422,
                [
                    'active_usage_log_id' => $operatorActive->id,
                    'active_usage_no' => $operatorActive->usage_no,
                    'active_forklift_code' => $operatorActive->forklift?->code,
                ],
            );
        }

        if ($forklift->status === Forklift::STATUS_IN_USE) {
            $activeLog = $forklift->activeUsageLog()->with('operator.user:id,name')->first();
            $currentOperatorName = $activeLog?->operator?->user?->name ?? '-';

            throw new ForkliftRuleException(
                'FORKLIFT_IN_USE',
                __('Unit :code sedang dipakai oleh :operator.', [
                    'code' => $forklift->code,
                    'operator' => $currentOperatorName,
                ]),
                422,
                [
                    'forklift_code' => $forklift->code,
                    'current_operator_name' => $currentOperatorName,
                    'usage_no' => $activeLog?->usage_no,
                    'checked_in_at' => $activeLog?->checked_in_at?->toIso8601String(),
                ],
            );
        }

        if ($forklift->status === Forklift::STATUS_CHARGING) {
            $activeCharging = $forklift->activeChargingLog()
                ->with(['startedByOperator.user:id,name', 'startedByUser:id,name'])
                ->first();
            $picName = $activeCharging?->startedByUser?->name
                ?? $activeCharging?->startedByOperator?->user?->name
                ?? '-';

            throw new ForkliftRuleException(
                'FORKLIFT_CHARGING',
                __('Unit :code sedang dalam proses charging.', [
                    'code' => $forklift->code,
                ]),
                422,
                [
                    'forklift_id' => $forklift->id,
                    'forklift_code' => $forklift->code,
                    'forklift_name' => $forklift->name,
                    'active_charging' => $activeCharging ? [
                        'id' => $activeCharging->id,
                        'charging_no' => $activeCharging->charging_no,
                        'forklift_id' => $forklift->id,
                        'forklift_code' => $forklift->code,
                        'forklift_name' => $forklift->name,
                        'charging_area' => $activeCharging->charging_area,
                        'shift' => $activeCharging->shift,
                        'work_date' => $activeCharging->work_date?->toDateString(),
                        'started_at' => $activeCharging->started_at?->toIso8601String(),
                        'initial_battery_pct' => $activeCharging->initial_battery_pct,
                        'started_by_name' => $picName,
                        'battery_water_status' => $activeCharging->battery_water_status,
                        'area_cleanliness_status' => $activeCharging->area_cleanliness_status,
                        'has_she_warning' => (bool) $activeCharging->has_she_warning,
                    ] : null,
                ],
            );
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
                    'severity' => $openTicket?->severity,
                    'description' => $openTicket?->description,
                    'reported_at' => $openTicket?->reported_at?->toIso8601String(),
                ],
            );
        }

        if ($forklift->status !== Forklift::STATUS_AVAILABLE) {
            throw new ForkliftRuleException(
                'FORKLIFT_UNAVAILABLE',
                __('Unit :code belum siap digunakan.', ['code' => $forklift->code]),
                422,
                ['forklift_code' => $forklift->code, 'status' => $forklift->status],
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $submittedRows
     * @param  Collection<int, ForkliftChecklistItem>  $requiredItems
     * @return array{
     *     0: list<array{item: ForkliftChecklistItem, status: string, notes: string|null, photo: UploadedFile|null}>,
     *     1: list<array{item: ForkliftChecklistItem, notes: string}>,
     *     2: list<array{item: ForkliftChecklistItem, notes: string}>
     * }
     */
    private function evaluateChecklist(array $submittedRows, $requiredItems): array
    {
        if ($requiredItems->isEmpty()) {
            throw new ForkliftRuleException('CHECKLIST_EMPTY', __('Daftar P2H unit belum dikonfigurasi.'), 422);
        }

        $indexed = [];
        $errors = [];

        foreach ($submittedRows as $idx => $row) {
            $itemId = isset($row['item_id']) ? (int) $row['item_id'] : 0;
            if (! $requiredItems->has($itemId)) {
                $errors["checklist.{$idx}.item_id"] = [__('Butir checklist tidak sesuai unit ini.')];

                continue;
            }

            if (isset($indexed[$itemId])) {
                $errors["checklist.{$idx}.item_id"] = [__('Butir checklist duplikat.')];

                continue;
            }

            $status = (string) ($row['status'] ?? '');
            if (! in_array($status, [ForkliftInspectionResult::STATUS_OK, ForkliftInspectionResult::STATUS_NG], true)) {
                $errors["checklist.{$idx}.status"] = [__('Status checklist harus OK atau NG.')];

                continue;
            }

            $notes = isset($row['notes']) ? trim((string) $row['notes']) : '';
            $photo = ($row['photo'] ?? null) instanceof UploadedFile ? $row['photo'] : null;

            if ($status === ForkliftInspectionResult::STATUS_NG) {
                if ($notes === '') {
                    $errors["checklist.{$idx}.notes"] = [__('Catatan wajib diisi saat status NG.')];
                }
                if ($photo === null) {
                    $errors["checklist.{$idx}.photo"] = [__('Foto bukti wajib diunggah saat status NG.')];
                }
            }

            $indexed[$itemId] = [
                'item' => $requiredItems->get($itemId),
                'status' => $status,
                'notes' => $notes !== '' ? $notes : null,
                'photo' => $photo,
            ];
        }

        foreach ($requiredItems as $id => $item) {
            if (! array_key_exists($id, $indexed)) {
                $errors['checklist'] = [__('Seluruh butir checklist P2H wajib diperiksa sebelum melanjutkan.')];
                break;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $orderedResults = [];
        $criticalNgItems = [];
        $minorNgItems = [];

        foreach ($requiredItems as $id => $item) {
            $entry = $indexed[$id];
            $orderedResults[] = $entry;

            if ($entry['status'] === ForkliftInspectionResult::STATUS_NG) {
                $summary = ['item' => $item, 'notes' => (string) $entry['notes']];
                if ($item->severity === ForkliftChecklistItem::SEVERITY_CRITICAL) {
                    $criticalNgItems[] = $summary;
                } else {
                    $minorNgItems[] = $summary;
                }
            }
        }

        return [$orderedResults, $criticalNgItems, $minorNgItems];
    }

    /**
     * @param  list<array{item: ForkliftChecklistItem, status: string, notes: string|null, photo: UploadedFile|null}>  $entries
     * @return list<array{item: ForkliftChecklistItem, status: string, notes: string|null, photo_path: string|null}>
     */
    private function storeChecklistPhotos(array $entries): array
    {
        return array_map(function (array $entry): array {
            $path = $entry['photo'] instanceof UploadedFile
                ? $this->storePrivatePhoto($entry['photo'], 'forklift/inspections')
                : null;

            return [
                'item' => $entry['item'],
                'status' => $entry['status'],
                'notes' => $entry['notes'],
                'photo_path' => $path,
            ];
        }, $entries);
    }

    /** @param array<string, mixed> $payload */
    private function validateCheckInSessionInputs(Forklift $forklift, array $payload): void
    {
        $errors = [];

        if (isset($payload['hour_meter_start']) && $payload['hour_meter_start'] !== '' && is_numeric($payload['hour_meter_start'])) {
            if ((float) $payload['hour_meter_start'] < (float) $forklift->current_hour_meter) {
                throw new ForkliftRuleException(
                    'INVALID_HOUR_METER',
                    __('Hour Meter awal tidak boleh lebih kecil dari HM terakhir unit.'),
                    422,
                    ['current_hour_meter' => (float) $forklift->current_hour_meter],
                    ['hour_meter_start' => [__('Hour Meter awal minimal :min.', ['min' => $forklift->current_hour_meter])]],
                );
            }
        }

        if (isset($payload['activity_type']) && (string) $payload['activity_type'] !== '') {
            $activity = (string) $payload['activity_type'];
            if (! in_array($activity, ForkliftUsageLog::ACTIVITY_TYPES, true)) {
                $errors['activity_type'] = [__('Aktivitas pemakaian tidak valid.')];
            }
        }

        if ($forklift->power_type === Forklift::POWER_ELECTRIC) {
            if (! isset($payload['battery_pct_start']) || ! is_numeric($payload['battery_pct_start'])) {
                $errors['battery_pct_start'] = [__('Persentase baterai awal wajib diisi.')];
            } else {
                $battery = (int) $payload['battery_pct_start'];
                if ($battery < 0 || $battery > 100) {
                    $errors['battery_pct_start'] = [__('Persentase baterai harus antara 0 hingga 100%.')];
                }
            }
        } else {
            $fuel = (string) ($payload['fuel_level_start'] ?? '');
            if (! in_array($fuel, ForkliftUsageLog::FUEL_LEVELS, true)) {
                $errors['fuel_level_start'] = [__('Level bahan bakar awal wajib dipilih.')];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array<string, mixed> $payload */
    private function validateCheckOutEnergy(Forklift $forklift, array $payload): void
    {
        if ($forklift->power_type === Forklift::POWER_ELECTRIC) {
            if (! isset($payload['battery_pct_end']) || ! is_numeric($payload['battery_pct_end'])) {
                throw ValidationException::withMessages([
                    'battery_pct_end' => [__('Persentase baterai akhir wajib diisi.')],
                ]);
            }

            $battery = (int) $payload['battery_pct_end'];
            if ($battery < 0 || $battery > 100) {
                throw ValidationException::withMessages([
                    'battery_pct_end' => [__('Persentase baterai harus antara 0 hingga 100%.')],
                ]);
            }

            return;
        }

        $fuel = (string) ($payload['fuel_level_end'] ?? '');
        if (! in_array($fuel, ForkliftUsageLog::FUEL_LEVELS, true)) {
            throw ValidationException::withMessages([
                'fuel_level_end' => [__('Level bahan bakar akhir wajib dipilih.')],
            ]);
        }
    }

    /** @param list<array{item: ForkliftChecklistItem, notes: string}> $ngItems */
    private function formatChecklistTicketDescription(array $ngItems): string
    {
        $parts = array_map(
            fn (array $row): string => sprintf('[%s] %s: %s', $row['item']->code, $row['item']->label_id, $row['notes']),
            $ngItems,
        );

        return implode("\n", $parts);
    }

    /**
     * @param  list<array{item: ForkliftChecklistItem, notes: string}>  $minorNgItems
     * @return list<array{code: string, label_id: string, label_en: string, label_ko: string, notes: string}>
     */
    private function minorWarningsList(array $minorNgItems): array
    {
        return array_map(fn (array $row): array => [
            'code' => $row['item']->code,
            'label_id' => $row['item']->label_id,
            'label_en' => $row['item']->label_en,
            'label_ko' => $row['item']->label_ko,
            'notes' => $row['notes'],
        ], $minorNgItems);
    }

    /** @return array<string, mixed> */
    private function formatReplayedCheckIn(ForkliftInspection $inspection): array
    {
        if ($inspection->critical_ng_count > 0) {
            $ticket = $inspection->maintenanceLogs
                ->firstWhere('severity', ForkliftMaintenanceLog::SEVERITY_CRITICAL)
                ?? $inspection->maintenanceLogs->first();

            return [
                'outcome' => 'blocked_critical_ng',
                'replayed' => true,
                'forklift' => $inspection->forklift,
                'inspection' => $inspection->load('results.checklistItem'),
                'ticket' => $ticket,
                'usage_log' => null,
                'minor_ticket' => null,
                'warnings' => [],
            ];
        }

        $minorTicket = $inspection->maintenanceLogs
            ->firstWhere('severity', ForkliftMaintenanceLog::SEVERITY_MINOR);

        return [
            'outcome' => 'checked_in',
            'replayed' => true,
            'forklift' => $inspection->forklift,
            'inspection' => $inspection->load('results.checklistItem'),
            'usage_log' => $inspection->usageLog?->load(['forklift', 'operator.user', 'inspection']),
            'minor_ticket' => $minorTicket,
            'ticket' => null,
            'warnings' => [],
        ];
    }
}
