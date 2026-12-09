<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ForkliftRuleException;
use App\Http\Controllers\Controller;
use App\Models\Forklift;
use App\Models\ForkliftBatteryCharging;
use App\Models\ForkliftChecklistItem;
use App\Models\ForkliftOperator;
use App\Models\ForkliftUsageLog;
use App\Services\ForkliftBatteryChargingService;
use App\Services\ForkliftSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ForkliftApiController extends Controller
{
    public function __construct(
        private readonly ForkliftSessionService $sessionService,
        private readonly ForkliftBatteryChargingService $chargingService,
    ) {}

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $plantNow = $this->sessionService->plantNow();
        $shiftContext = $this->sessionService->currentShiftContext($plantNow);

        $operator = ForkliftOperator::query()
            ->where('user_id', $user->id)
            ->first();

        $activeSession = null;
        $activeCharging = null;
        if ($operator !== null) {
            $activeLog = ForkliftUsageLog::query()
                ->with(['forklift', 'inspection'])
                ->where('operator_id', $operator->id)
                ->where('status', ForkliftUsageLog::STATUS_ACTIVE)
                ->first();

            if ($activeLog !== null) {
                $activeSession = $this->serializeUsageLog($activeLog, $plantNow);
            }

            $ownCharging = ForkliftBatteryCharging::query()
                ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name'])
                ->where('started_by_operator_id', $operator->id)
                ->where('status', ForkliftBatteryCharging::STATUS_CHARGING)
                ->first();

            if ($ownCharging !== null) {
                $activeCharging = $this->serializeCharging($ownCharging, $plantNow);
            }
        }

        $activeChargings = ForkliftBatteryCharging::query()
            ->with(['forklift', 'startedByOperator.user:id,name', 'startedByUser:id,name'])
            ->where('status', ForkliftBatteryCharging::STATUS_CHARGING)
            ->orderBy('started_at')
            ->get()
            ->map(fn (ForkliftBatteryCharging $row): array => $this->serializeCharging($row, $plantNow))
            ->values();

        return response()->json([
            'ok' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'operator' => $operator ? [
                    'id' => $operator->id,
                    'sio_number' => $operator->sio_number,
                    'sio_class' => $operator->sio_class,
                    'max_capacity_ton' => (float) $operator->max_capacity_ton,
                    'sio_issued_date' => $operator->sio_issued_date?->toDateString(),
                    'sio_expired_date' => $operator->sio_expired_date?->toDateString(),
                    'sio_status' => $operator->sioStatus($plantNow),
                    'days_to_expiry' => $operator->daysToExpiry($plantNow),
                    'is_active' => $operator->is_active,
                    'phone' => $operator->phone,
                ] : null,
                'active_session' => $activeSession,
                'active_charging' => $activeCharging,
                'active_chargings' => $activeChargings,
                'current_shift' => [
                    'shift' => $shiftContext['shift'],
                    'work_date' => $shiftContext['work_date'],
                    'shift_start_at' => $shiftContext['shift_start_at']->toIso8601String(),
                    'shift_end_at' => $shiftContext['shift_end_at']->toIso8601String(),
                    'timezone' => $shiftContext['timezone'],
                ],
                'activities' => ForkliftUsageLog::ACTIVITY_TYPES,
                'fuel_levels' => ForkliftUsageLog::FUEL_LEVELS,
                'charging_areas' => ForkliftBatteryCharging::AREAS,
                'charging_final_statuses' => ForkliftBatteryCharging::FINAL_STATUSES,
            ],
        ]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->sessionService->resolveForOperator($user, $validated['code']);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        /** @var Forklift $forklift */
        $forklift = $result['forklift'];
        /** @var ForkliftOperator $operator */
        $operator = $result['operator'];
        $plantNow = $this->sessionService->plantNow();

        return response()->json([
            'ok' => true,
            'data' => [
                'forklift' => $this->serializeForklift($forklift),
                'operator' => [
                    'id' => $operator->id,
                    'sio_number' => $operator->sio_number,
                    'sio_class' => $operator->sio_class,
                    'max_capacity_ton' => (float) $operator->max_capacity_ton,
                    'sio_expired_date' => $operator->sio_expired_date?->toDateString(),
                    'sio_status' => $operator->sioStatus($plantNow),
                    'days_to_expiry' => $operator->daysToExpiry($plantNow),
                ],
                'checklist_items' => $result['checklist_items']->map(fn (ForkliftChecklistItem $item): array => [
                    'id' => $item->id,
                    'code' => $item->code,
                    'label_id' => $item->label_id,
                    'label_en' => $item->label_en,
                    'label_ko' => $item->label_ko,
                    'power_type' => $item->power_type,
                    'severity' => $item->severity,
                    'sort_order' => $item->sort_order,
                ])->values(),
                'activities' => $result['activities'],
                'fuel_levels' => $result['fuel_levels'],
                'current_shift' => $result['current_shift'],
            ],
        ]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $validated = $request->validate([
            'forklift_id' => ['required', 'integer', 'exists:forklifts,id'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            'hour_meter_start' => ['nullable', 'numeric', 'min:0'],
            'battery_pct_start' => ['nullable', 'integer', 'min:0', 'max:100'],
            'fuel_level_start' => ['nullable', 'string', Rule::in(ForkliftUsageLog::FUEL_LEVELS)],
            'activity_type' => ['nullable', 'string', Rule::in(ForkliftUsageLog::ACTIVITY_TYPES)],
            'start_notes' => ['nullable', 'string', 'max:1000'],
            'start_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'checklist' => ['nullable', 'array'],
            'checklist.*.item_id' => ['required', 'integer'],
            'checklist.*.status' => ['required', 'string', Rule::in(['ok', 'ng'])],
            'checklist.*.notes' => ['nullable', 'string', 'max:1000'],
            'checklist.*.photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $checklist = [];
        foreach ($request->input('checklist', []) as $idx => $row) {
            $checklist[$idx] = [
                'item_id' => $row['item_id'] ?? null,
                'status' => $row['status'] ?? null,
                'notes' => $row['notes'] ?? null,
                'photo' => $request->file("checklist.{$idx}.photo"),
            ];
        }

        try {
            $result = $this->sessionService->inspectAndCheckIn($user, [
                'forklift_id' => $validated['forklift_id'],
                'idempotency_key' => $validated['idempotency_key'],
                'hour_meter_start' => $validated['hour_meter_start'] ?? null,
                'battery_pct_start' => $validated['battery_pct_start'] ?? null,
                'fuel_level_start' => $validated['fuel_level_start'] ?? null,
                'activity_type' => $validated['activity_type'] ?? null,
                'start_notes' => $validated['start_notes'] ?? null,
                'start_photo' => $request->file('start_photo'),
                'checklist' => $checklist,
            ]);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        $plantNow = $this->sessionService->plantNow();

        if ($result['outcome'] === 'blocked_critical_ng') {
            $ticket = $result['ticket'];

            return response()->json([
                'ok' => true,
                'outcome' => 'blocked_critical_ng',
                'replayed' => $result['replayed'],
                'message' => __('Temuan kritis pada P2H. Unit dikunci ke status maintenance dan tiket dibuat.'),
                'data' => [
                    'outcome' => 'blocked_critical_ng',
                    'replayed' => $result['replayed'],
                    'forklift' => $this->serializeForklift($result['forklift']),
                    'inspection' => [
                        'id' => $result['inspection']->id,
                        'overall_result' => $result['inspection']->overall_result,
                        'critical_ng_count' => $result['inspection']->critical_ng_count,
                        'minor_ng_count' => $result['inspection']->minor_ng_count,
                    ],
                    'ticket' => $ticket ? [
                        'id' => $ticket->id,
                        'ticket_no' => $ticket->ticket_no,
                        'severity' => $ticket->severity,
                        'status' => $ticket->status,
                        'description' => $ticket->description,
                    ] : null,
                ],
            ], 200);
        }

        $usageLog = $result['usage_log'];
        $minorTicket = $result['minor_ticket'];
        $statusCode = $result['replayed'] ? 200 : 201;

        return response()->json([
            'ok' => true,
            'outcome' => 'checked_in',
            'replayed' => $result['replayed'],
            'message' => __('Check-in forklift berhasil.'),
            'data' => [
                'outcome' => 'checked_in',
                'replayed' => $result['replayed'],
                'forklift' => $this->serializeForklift($result['forklift']),
                'usage_log' => $usageLog ? $this->serializeUsageLog($usageLog, $plantNow) : null,
                'minor_ticket' => $minorTicket ? [
                    'id' => $minorTicket->id,
                    'ticket_no' => $minorTicket->ticket_no,
                    'severity' => $minorTicket->severity,
                    'status' => $minorTicket->status,
                    'description' => $minorTicket->description,
                ] : null,
                'warnings' => $result['warnings'],
            ],
        ], $statusCode);
    }

    public function checkOut(Request $request, ForkliftUsageLog $usageLog): JsonResponse
    {
        Gate::authorize('view', $usageLog);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:64'],
            'qr_code' => ['nullable', 'string', 'max:500'],
            'forklift_code' => ['nullable', 'string', 'max:100'],
            'hour_meter_end' => ['nullable', 'numeric', 'min:0'],
            'battery_pct_end' => ['nullable', 'integer', 'min:0', 'max:100'],
            'fuel_level_end' => ['nullable', 'string', Rule::in(ForkliftUsageLog::FUEL_LEVELS)],
            'end_notes' => ['nullable', 'string', 'max:1000'],
            'end_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        try {
            $closedLog = $this->sessionService->checkOut($request->user(), $usageLog, [
                'idempotency_key' => $validated['idempotency_key'],
                'qr_code' => $validated['qr_code'] ?? null,
                'forklift_code' => $validated['forklift_code'] ?? null,
                'hour_meter_end' => $validated['hour_meter_end'] ?? null,
                'battery_pct_end' => $validated['battery_pct_end'] ?? null,
                'fuel_level_end' => $validated['fuel_level_end'] ?? null,
                'end_notes' => $validated['end_notes'] ?? null,
                'end_photo' => $request->file('end_photo'),
            ]);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        return response()->json([
            'ok' => true,
            'message' => __('Check-out forklift berhasil.'),
            'data' => [
                'usage_log' => $this->serializeUsageLog($closedLog, $this->sessionService->plantNow()),
            ],
        ]);
    }

    public function breakdown(Request $request, ForkliftUsageLog $usageLog): JsonResponse
    {
        Gate::authorize('view', $usageLog);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:64'],
            'severity' => ['required', 'string', Rule::in(['critical', 'minor'])],
            'description' => ['required', 'string', 'min:5', 'max:2000'],
            'hour_meter' => ['nullable', 'numeric', 'min:0'],
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        try {
            $result = $this->sessionService->reportBreakdown($request->user(), $usageLog, [
                'idempotency_key' => $validated['idempotency_key'],
                'severity' => $validated['severity'],
                'description' => $validated['description'],
                'hour_meter' => $validated['hour_meter'] ?? null,
                'photos' => $request->file('photos', []),
            ]);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        $ticket = $result['ticket'];
        $plantNow = $this->sessionService->plantNow();

        return response()->json([
            'ok' => true,
            'message' => __('Laporan kerusakan berhasil dikirim.'),
            'data' => [
                'ticket' => [
                    'id' => $ticket->id,
                    'ticket_no' => $ticket->ticket_no,
                    'severity' => $ticket->severity,
                    'status' => $ticket->status,
                    'description' => $ticket->description,
                    'reported_at' => $ticket->reported_at?->toIso8601String(),
                ],
                'usage_log' => $this->serializeUsageLog($result['usage_log'], $plantNow),
                'forklift' => $this->serializeForklift($result['forklift']),
            ],
        ], 201);
    }

    public function myHistory(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $operator = ForkliftOperator::query()->where('user_id', $user->id)->first();
        $perPage = min(50, max(5, (int) $request->query('per_page', 20)));

        if ($operator === null) {
            return response()->json([
                'ok' => true,
                'data' => [
                    'items' => [],
                    'pagination' => [
                        'current_page' => 1,
                        'last_page' => 1,
                        'per_page' => $perPage,
                        'total' => 0,
                    ],
                ],
            ]);
        }

        $plantNow = $this->sessionService->plantNow();
        $paginator = ForkliftUsageLog::query()
            ->with(['forklift:id,code,name,power_type,capacity_ton', 'inspection:id,overall_result,critical_ng_count,minor_ng_count'])
            ->where('operator_id', $operator->id)
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'ok' => true,
            'data' => [
                'items' => $paginator->getCollection()
                    ->map(fn (ForkliftUsageLog $log): array => $this->serializeUsageLog($log, $plantNow))
                    ->values(),
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function resolveCharging(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->chargingService->resolveForCharging($user, $validated['code']);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        $plantNow = $this->sessionService->plantNow();
        /** @var ForkliftBatteryCharging|null $activeCharging */
        $activeCharging = $result['active_charging'];

        return response()->json([
            'ok' => true,
            'data' => [
                'mode' => $result['mode'],
                'forklift' => $this->serializeForklift($result['forklift']),
                'operator' => [
                    'id' => $result['operator']->id,
                    'sio_number' => $result['operator']->sio_number,
                    'sio_class' => $result['operator']->sio_class,
                    'max_capacity_ton' => (float) $result['operator']->max_capacity_ton,
                    'sio_expired_date' => $result['operator']->sio_expired_date?->toDateString(),
                    'sio_status' => $result['operator']->sioStatus($plantNow),
                    'days_to_expiry' => $result['operator']->daysToExpiry($plantNow),
                ],
                'active_charging' => $activeCharging ? $this->serializeCharging($activeCharging, $plantNow) : null,
                'current_shift' => $result['current_shift'],
                'charging_areas' => $result['charging_areas'],
                'final_statuses' => $result['final_statuses'],
            ],
        ]);
    }

    public function startCharging(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $validated = $request->validate([
            'forklift_id' => ['required', 'integer', 'exists:forklifts,id'],
            'idempotency_key' => ['required', 'string', 'max:64'],
            'charging_area' => ['nullable', 'string', 'max:100'],
            'shift' => ['nullable', 'string', Rule::in(ForkliftBatteryCharging::SHIFTS)],
            'initial_battery_pct' => ['required', 'integer', 'min:0', 'max:100'],
            'socket_cable_status' => ['nullable', 'string', Rule::in(ForkliftBatteryCharging::SOCKET_STATUSES)],
            'battery_water_status' => ['nullable', 'string', Rule::in(ForkliftBatteryCharging::WATER_STATUSES)],
            'area_cleanliness_status' => ['nullable', 'string', Rule::in(ForkliftBatteryCharging::CLEANLINESS_STATUSES)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'socket_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        try {
            $result = $this->chargingService->startCharging($user, [
                'forklift_id' => $validated['forklift_id'],
                'idempotency_key' => $validated['idempotency_key'],
                'charging_area' => $validated['charging_area'] ?? null,
                'shift' => $validated['shift'] ?? null,
                'initial_battery_pct' => $validated['initial_battery_pct'],
                'socket_cable_status' => $validated['socket_cable_status'] ?? null,
                'battery_water_status' => $validated['battery_water_status'] ?? null,
                'area_cleanliness_status' => $validated['area_cleanliness_status'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'socket_photo' => $request->file('socket_photo'),
            ]);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        $plantNow = $this->sessionService->plantNow();
        /** @var ForkliftBatteryCharging $charging */
        $charging = $result['charging'];

        if ($result['outcome'] === 'blocked_socket_ng') {
            $ticket = $result['ticket'];

            return response()->json([
                'ok' => true,
                'outcome' => 'blocked_socket_ng',
                'replayed' => $result['replayed'],
                'message' => __('Kondisi Soket & Kabel NG. Pengisian daya diblokir dan tiket Maintenance kritis dibuat.'),
                'data' => [
                    'outcome' => 'blocked_socket_ng',
                    'replayed' => $result['replayed'],
                    'forklift' => $this->serializeForklift($result['forklift']),
                    'charging' => $this->serializeCharging($charging, $plantNow),
                    'ticket' => $ticket ? [
                        'id' => $ticket->id,
                        'ticket_no' => $ticket->ticket_no,
                        'severity' => $ticket->severity,
                        'status' => $ticket->status,
                        'description' => $ticket->description,
                    ] : null,
                    'warnings' => $result['warnings'],
                ],
            ]);
        }

        return response()->json([
            'ok' => true,
            'outcome' => 'charging_started',
            'replayed' => $result['replayed'],
            'message' => __('Pengisian daya aki dimulai. Unit dikunci dalam status Charging.'),
            'data' => [
                'outcome' => 'charging_started',
                'replayed' => $result['replayed'],
                'forklift' => $this->serializeForklift($result['forklift']),
                'charging' => $this->serializeCharging($charging, $plantNow),
                'ticket' => null,
                'warnings' => $result['warnings'],
            ],
        ]);
    }

    public function finishCharging(Request $request, ForkliftBatteryCharging $charging): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('forklift.operate'), 403);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:64'],
            'qr_code' => ['nullable', 'string', 'max:255'],
            'forklift_code' => ['nullable', 'string', 'max:100'],
            'final_status' => ['nullable', 'string', Rule::in(ForkliftBatteryCharging::FINAL_STATUSES)],
            'final_battery_pct' => ['required', 'integer', 'min:0', 'max:100'],
            'end_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $finished = $this->chargingService->finishCharging($user, $charging, $validated);
        } catch (ForkliftRuleException $e) {
            return $this->ruleFailure($e);
        }

        $plantNow = $this->sessionService->plantNow();

        return response()->json([
            'ok' => true,
            'message' => __('Pengisian daya aki selesai. Unit siap digunakan kembali.'),
            'data' => [
                'charging' => $this->serializeCharging($finished, $plantNow),
                'forklift' => $this->serializeForklift($finished->forklift),
            ],
        ]);
    }

    private function ruleFailure(ForkliftRuleException $e): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error_code' => $e->errorCode,
            'message' => $e->getMessage(),
            'context' => $e->context,
            'errors' => $e->errors,
        ], $e->status);
    }

    /** @return array<string, mixed> */
    private function serializeForklift(Forklift $forklift): array
    {
        return [
            'id' => $forklift->id,
            'code' => $forklift->code,
            'name' => $forklift->name,
            'serial_number' => $forklift->serial_number,
            'power_type' => $forklift->power_type,
            'capacity_ton' => (float) $forklift->capacity_ton,
            'ownership' => $forklift->ownership,
            'current_hour_meter' => (float) $forklift->current_hour_meter,
            'status' => $forklift->status,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeUsageLog(ForkliftUsageLog $log, Carbon $plantNow): array
    {
        return [
            'id' => $log->id,
            'usage_no' => $log->usage_no,
            'forklift_id' => $log->forklift_id,
            'forklift' => $log->forklift ? $this->serializeForklift($log->forklift) : null,
            'work_date' => $log->work_date?->toDateString(),
            'shift' => $log->shift,
            'shift_end_at' => $log->shift_end_at?->toIso8601String(),
            'activity_type' => $log->activity_type,
            'status' => $log->status,
            'checked_in_at' => $log->checked_in_at?->toIso8601String(),
            'checked_out_at' => $log->checked_out_at?->toIso8601String(),
            'duration_minutes' => $log->duration_minutes,
            'hour_meter_start' => (float) $log->hour_meter_start,
            'hour_meter_end' => $log->hour_meter_end !== null ? (float) $log->hour_meter_end : null,
            'hm_delta' => $log->hm_delta !== null ? (float) $log->hm_delta : null,
            'hm_unverified' => (bool) $log->hm_unverified,
            'battery_pct_start' => $log->battery_pct_start,
            'battery_pct_end' => $log->battery_pct_end,
            'fuel_level_start' => $log->fuel_level_start,
            'fuel_level_end' => $log->fuel_level_end,
            'start_notes' => $log->start_notes,
            'end_notes' => $log->end_notes,
            'close_reason' => $log->close_reason,
            'is_overdue' => $log->isOverdue($plantNow),
            'inspection' => $log->inspection ? [
                'id' => $log->inspection->id,
                'overall_result' => $log->inspection->overall_result,
                'critical_ng_count' => $log->inspection->critical_ng_count,
                'minor_ng_count' => $log->inspection->minor_ng_count,
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeCharging(ForkliftBatteryCharging $charging, Carbon $plantNow): array
    {
        $timezone = $plantNow->getTimezone();

        return [
            'id' => $charging->id,
            'charging_no' => $charging->charging_no,
            'forklift_id' => $charging->forklift_id,
            'forklift' => $charging->forklift ? $this->serializeForklift($charging->forklift) : null,
            'work_date' => $charging->work_date?->toDateString(),
            'shift' => $charging->shift,
            'charging_area' => $charging->charging_area,
            'started_at' => $charging->started_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'ended_at' => $charging->ended_at?->copy()->setTimezone($timezone)->toIso8601String(),
            'duration_minutes' => $charging->duration_minutes,
            'initial_battery_pct' => $charging->initial_battery_pct,
            'final_battery_pct' => $charging->final_battery_pct,
            'final_status' => $charging->final_status,
            'socket_cable_status' => $charging->socket_cable_status,
            'battery_water_status' => $charging->battery_water_status,
            'area_cleanliness_status' => $charging->area_cleanliness_status,
            'status' => $charging->status,
            'has_she_warning' => (bool) $charging->has_she_warning,
            'notes' => $charging->notes,
            'end_notes' => $charging->end_notes,
            'close_reason' => $charging->close_reason,
            'started_by_name' => $charging->startedByUser?->name ?? $charging->startedByOperator?->user?->name ?? '-',
            'finished_by_name' => $charging->finishedByUser?->name ?? $charging->finishedByOperator?->user?->name,
        ];
    }
}
