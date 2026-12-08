<?php

namespace App\Http\Controllers;

use App\Models\BomItem;
use App\Models\Machine;
use App\Models\Part;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanHistory;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachineDay;
use App\Models\WorkOrder;
use App\Services\ProductionPlanScheduleService;
use App\Services\WoService;
use App\Support\ReinforceSharedBlankSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProductionPlanController extends Controller
{
    public function __construct(
        protected WoService $woService,
        protected ProductionPlanScheduleService $scheduleService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ProductionPlan::class);

        $date = $request->input('date') ?: now()->toDateString();
        $dayDates = [
            'd' => Carbon::parse($date)->toDateString(),
            'd1' => Carbon::parse($date)->addDay()->toDateString(),
            'd2' => Carbon::parse($date)->addDays(2)->toDateString(),
        ];

        $subconMachineIds = $this->scheduleService->subconMachineIds();

        $machines = Machine::query()
            ->where('is_active', true)
            ->whereNotIn('id', $subconMachineIds)
            ->orderByRaw('sequence ASC NULLS LAST')
            ->orderBy('machine_name')
            ->get(['id', 'machine_code', 'machine_name', 'sequence']);

        $machinesById = $machines->keyBy('id');

        // Ambil rencana 3 hari kalender (D, D+1, D+2) saja — hari baru mulai kosong sampai di-Add Plan.
        $plansByDate = ProductionPlan::query()
            ->whereIn(DB::raw('CAST(plan_date AS DATE)'), array_values($dayDates))
            ->get()
            ->keyBy(fn (ProductionPlan $p): string => $p->plan_date->toDateString());

        $planIds = $plansByDate->pluck('id')->all();

        $machineDays = $planIds !== []
            ? ProductionPlanMachineDay::query()
                ->whereIn('production_plan_id', $planIds)
                ->get()
                ->keyBy(fn (ProductionPlanMachineDay $md): string => $md->production_plan_id.'|'.$md->machine_id)
            : collect();

        $planItems = $planIds !== []
            ? ProductionPlanItem::query()
                ->whereIn('production_plan_id', $planIds)
                ->whereNotNull('machine_id')
                ->whereNotNull('work_order_id')
                ->where('target_d', '>', 0)
                ->whereNotIn('machine_id', $subconMachineIds)
                ->whereHas('workOrder')
                ->with([
                    'plan:id,plan_date',
                    'machine:id,machine_code,machine_name',
                    'originMachine:id,machine_code,machine_name',
                    'process:id,process_name',
                    'workOrder:id,wo_no,part_id,qty,status,planned_date',
                    'workOrder.part:id,part_number,part_name,model',
                    'fgPart:id,part_number,part_name,model',
                    'inputPart:id,part_number,part_name,model',
                    'wipPart:id,part_number,part_name,model',
                ])
                ->orderBy('sequence')
                ->orderBy('id')
                ->get()
            : collect();

        $plannedWoIds = $planItems->pluck('work_order_id')->filter()->unique()->all();

        $activeWorkOrders = WorkOrder::query()
            ->where(function ($query) use ($plannedWoIds): void {
                $query->whereIn('status', ['planned', 'in_progress']);
                if ($plannedWoIds !== []) {
                    $query->orWhereIn('id', $plannedWoIds);
                }
            })
            ->with([
                'part:id,part_number,part_name,model',
                'items.machine:id,machine_code,machine_name',
                'items.process:id,process_name',
                'items.parentPart:id,part_number,part_name,model',
                'items.childPart:id,part_number,part_name,model',
            ])
            ->orderByDesc('id')
            ->get();

        $existingWoIds = $activeWorkOrders->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $missingParentIds = $activeWorkOrders->pluck('parent_work_order_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->reject(fn (int $id): bool => in_array($id, $existingWoIds, true))
            ->unique()
            ->values()
            ->all();

        if ($missingParentIds !== []) {
            $parentWos = WorkOrder::query()
                ->whereIn('id', $missingParentIds)
                ->with([
                    'part:id,part_number,part_name,model',
                    'items.machine:id,machine_code,machine_name',
                    'items.process:id,process_name',
                    'items.parentPart:id,part_number,part_name,model',
                    'items.childPart:id,part_number,part_name,model',
                ])
                ->get();
            $activeWorkOrders = $activeWorkOrders->concat($parentWos);
        }

        $allSlots = $this->scheduleService->workOrderMachineSlots($activeWorkOrders, $dayDates['d'], $subconMachineIds);

        $planKeyByDate = array_flip($dayDates);
        $plannedByOriginWo = [];
        $plannedByExecMachine = [];
        foreach ($planItems as $pi) {
            $planDateStr = $pi->plan?->plan_date?->toDateString();
            $dayKey = $planDateStr !== null ? ($planKeyByDate[$planDateStr] ?? null) : null;
            if ($dayKey === null) {
                continue;
            }
            $execMachineId = (int) $pi->machine_id;
            $originMachineId = $pi->slotOriginMachineId();
            if ($originMachineId === null) {
                continue;
            }
            $woId = (int) $pi->work_order_id;
            $plannedByOriginWo[$originMachineId][$woId][$dayKey] = $pi;
            $plannedByExecMachine[$execMachineId][] = $pi;
        }

        $wipStockByPartId = $this->scheduleService->availableWipStockMap($allSlots);
        $supplyCaps = $this->scheduleService->computeSlotSupplyCaps($allSlots, $plannedByOriginWo, $wipStockByPartId);

        // Kumpulkan semua wip_part_id untuk lookup Tact Time & QDC (1 query saja).
        $wipPartIds = $allSlots->pluck('wip_part_id')
            ->merge($planItems->pluck('wip_part_id'))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $cycleTimeMaps = $this->scheduleService->cycleTimeMaps($wipPartIds);

        // Pemetaan FG per mesin dari BOM aktif untuk pilihan "Buat WO Baru" di pop-up mesin.
        $fgIdsByMachine = BomItem::query()
            ->whereNotNull('machine_id')
            ->whereNotIn('machine_id', $subconMachineIds)
            ->whereHas('bom', fn ($q) => $q->where('is_active', true))
            ->join('boms', 'boms.id', '=', 'bom_items.bom_id')
            ->select('bom_items.machine_id', 'boms.part_id')
            ->distinct()
            ->get()
            ->groupBy('machine_id')
            ->map(fn ($rows) => $rows->pluck('part_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());

        $slotsByWoOrigin = $allSlots->keyBy(fn (array $slot): string => ((int) $slot['work_order_id']).'|'.((int) $slot['machine_id']));
        $slotsByMachine = $allSlots->groupBy('machine_id');
        $boardMachines = [];
        $availMapByWoMachine = [];

        foreach ($machines as $machine) {
            $mId = (int) $machine->id;
            $rolloverChain = $this->scheduleService->rolloverChainFor($machine, $machines);
            $rolloverTarget = $rolloverChain->first();
            $rolloverTargetDisplay = $rolloverChain->isNotEmpty()
                ? $rolloverChain->pluck('machine_name')->implode(' → ')
                : null;
            $rolloverSources = $this->scheduleService->rolloverSourcesFor($machine, $machines);
            $initialQdc = [];
            $shiftCounts = [];
            $syncDownstream = [];
            foreach ($dayDates as $dayKey => $planDateStr) {
                $p = $plansByDate->get($planDateStr);
                $md = $p !== null ? $machineDays->get($p->id.'|'.$mId) : null;
                $initialQdc[$dayKey] = (bool) ($md?->initial_qdc ?? false);
                $shiftCounts[$dayKey] = max(1, min(3, (int) ($md?->shift_count ?? 3)));
                $syncDownstream[$dayKey] = $rolloverTarget !== null
                    ? ($md !== null ? (bool) $md->sync_downstream : true)
                    : false;
            }

            $candidatePairs = [];
            foreach ($slotsByMachine->get($mId) ?? collect() as $slot) {
                $wId = (int) $slot['work_order_id'];
                $candidatePairs[$wId.'|'.$mId] = ['wo_id' => $wId, 'origin_machine_id' => $mId];
            }
            foreach (array_keys($plannedByOriginWo[$mId] ?? []) as $wId) {
                $wId = (int) $wId;
                $candidatePairs[$wId.'|'.$mId] = ['wo_id' => $wId, 'origin_machine_id' => $mId];
            }
            foreach ($plannedByExecMachine[$mId] ?? [] as $pi) {
                $wId = (int) $pi->work_order_id;
                $originId = $pi->slotOriginMachineId();
                if ($originId === null) {
                    continue;
                }
                $candidatePairs[$wId.'|'.$originId] = ['wo_id' => $wId, 'origin_machine_id' => $originId];
            }

            // Siapkan entri per hari untuk menghitung Start–Finish Time berurutan sesuai Sequence.
            $dayEntries = ['d' => [], 'd1' => [], 'd2' => []];
            $rowMetaByPair = [];

            foreach ($candidatePairs as $pairKey => $pair) {
                $woId = $pair['wo_id'];
                $originId = $pair['origin_machine_id'];
                $slot = $slotsByWoOrigin->get($pairKey);
                $dayItems = $plannedByOriginWo[$originId][$woId] ?? [];

                $firstPi = reset($dayItems) ?: null;
                $wipPartId = $slot['wip_part_id'] ?? ($firstPi?->wip_part_id !== null ? (int) $firstPi->wip_part_id : null);
                $remainingQty = $slot !== null ? (float) $slot['remaining_qty'] : (float) ($firstPi?->workOrder?->qty ?? 0);

                $capInfo = $supplyCaps[$pairKey] ?? [
                    'has_upstream' => false,
                    'day_caps' => [
                        'd' => $remainingQty,
                        'd1' => $remainingQty,
                        'd2' => $remainingQty,
                    ],
                    'eligible_qty' => $remainingQty,
                ];

                $plannedD = isset($dayItems['d']) ? (float) $dayItems['d']->target_d : 0.0;
                $plannedD1 = isset($dayItems['d1']) ? (float) $dayItems['d1']->target_d : 0.0;
                $plannedD2 = isset($dayItems['d2']) ? (float) $dayItems['d2']->target_d : 0.0;
                $plannedTotal = round($plannedD + $plannedD1 + $plannedD2, 4);
                $availQty = round(max(0.0, (float) $capInfo['eligible_qty'] - $plannedTotal), 4);

                if ($originId === $mId) {
                    $availMapByWoMachine[$woId][$mId] = [
                        'remaining_qty' => $remainingQty,
                        'planned_qty' => $plannedTotal,
                        'avail_qty' => $availQty,
                    ];
                }

                $originMachine = $machinesById->get($originId) ?? $firstPi?->originMachine;
                $originMachineName = $originMachine?->machine_name ?? $slot['machine']['machine_name'] ?? null;
                $ct = $this->scheduleService->resolveCycleTime(
                    $machine,
                    $mId,
                    $wipPartId,
                    $cycleTimeMaps,
                    $originMachine,
                    $originId,
                );

                if (($ct['qdc_minutes'] === null || $ct['qdc_minutes'] <= 0) && $rolloverSources->isNotEmpty()) {
                    foreach ($rolloverSources as $rolloverSource) {
                        $sourceMachineId = (int) $rolloverSource->id;
                        $sourceSlot = $slotsByWoOrigin->get($woId.'|'.$sourceMachineId);
                        $sourceDayItems = $plannedByOriginWo[$sourceMachineId][$woId] ?? [];
                        if ($sourceSlot === null && $sourceDayItems === []) {
                            continue;
                        }
                        $sourceWipPartId = $sourceSlot['wip_part_id'] ?? null;
                        if ($sourceWipPartId === null) {
                            $sourceFirstPi = reset($sourceDayItems) ?: null;
                            $sourceWipPartId = $sourceFirstPi?->wip_part_id !== null ? (int) $sourceFirstPi->wip_part_id : null;
                        }
                        if ($sourceWipPartId !== null) {
                            $sourceCt = $this->scheduleService->resolveCycleTime(
                                $rolloverSource,
                                $sourceMachineId,
                                (int) $sourceWipPartId,
                                $cycleTimeMaps,
                            );
                            if ($sourceCt['qdc_minutes'] !== null && $sourceCt['qdc_minutes'] > 0) {
                                $ct['qdc_minutes'] = $sourceCt['qdc_minutes'];
                                break;
                            }
                        }
                    }
                }

                $rowMetaByPair[$pairKey] = [
                    'work_order_id' => $woId,
                    'origin_machine_id' => $originId,
                    'origin_machine_name' => $originMachineName,
                    'is_reassigned' => $originId !== $mId,
                    'wo_no' => $slot['wo_no'] ?? $firstPi?->workOrder?->wo_no ?? '',
                    'wo_status' => $slot['wo_status'] ?? $firstPi?->workOrder?->status ?? 'planned',
                    'wo_qty' => $slot['wo_qty'] ?? (float) ($firstPi?->workOrder?->qty ?? 0),
                    'remaining_qty' => $remainingQty,
                    'planned_total' => $plannedTotal,
                    'avail_qty' => $availQty,
                    'has_upstream' => (bool) $capInfo['has_upstream'],
                    'eligible_qty' => (float) $capInfo['eligible_qty'],
                    'day_caps' => $capInfo['day_caps'],
                    'fg_part' => $slot['fg_part'] ?? ($firstPi?->fgPart ? [
                        'id' => (int) $firstPi->fgPart->id,
                        'part_number' => $firstPi->fgPart->part_number,
                        'part_name' => $firstPi->fgPart->part_name,
                        'model' => $firstPi->fgPart->model,
                    ] : null),
                    'input_part' => $slot['input_part'] ?? ($firstPi?->inputPart ? [
                        'id' => (int) $firstPi->inputPart->id,
                        'part_number' => $firstPi->inputPart->part_number,
                        'part_name' => $firstPi->inputPart->part_name,
                        'model' => $firstPi->inputPart->model,
                    ] : null),
                    'wip_part' => $slot['wip_part'] ?? ($firstPi?->wipPart ? [
                        'id' => (int) $firstPi->wipPart->id,
                        'part_number' => $firstPi->wipPart->part_number,
                        'part_name' => $firstPi->wipPart->part_name,
                        'model' => $firstPi->wipPart->model,
                    ] : null),
                    'process_name' => $slot['process_name'] ?? $firstPi?->process?->process_name,
                    'cycle_time_seconds' => $ct['cycle_time_seconds'],
                    'qdc_minutes' => $ct['qdc_minutes'],
                    'day_items' => $dayItems,
                ];

                foreach (['d', 'd1', 'd2'] as $dayKey) {
                    if (! isset($dayItems[$dayKey])) {
                        continue;
                    }
                    /** @var ProductionPlanItem $pi */
                    $pi = $dayItems[$dayKey];
                    if ((int) $pi->machine_id !== $mId) {
                        continue;
                    }
                    $dayEntries[$dayKey][] = [
                        'key' => $pairKey,
                        'sequence' => (int) ($pi->sequence_d > 0 ? $pi->sequence_d : ($pi->sequence > 0 ? $pi->sequence : 1)),
                        'id' => (int) $pi->id,
                        'qty' => (float) $pi->target_d,
                        'wip_part_id' => $wipPartId,
                        'cycle_time_seconds' => $ct['cycle_time_seconds'],
                        'qdc_minutes' => $ct['qdc_minutes'],
                        'apply_qdc' => (bool) $pi->apply_qdc,
                    ];
                }
            }

            $daySchedules = [];
            foreach (['d', 'd1', 'd2'] as $dayKey) {
                $daySchedules[$dayKey] = $this->scheduleService->calculateDaySchedule(
                    $dayDates[$dayKey],
                    $dayEntries[$dayKey],
                    $initialQdc[$dayKey],
                    $shiftCounts[$dayKey],
                );
            }

            $plannedRows = [];
            $modalRows = [];
            $availWoCount = 0;

            foreach ($rowMetaByPair as $pairKey => $meta) {
                $plannedDaysPayload = [];
                $modalDaysPayload = [];
                $hasAnyExecOnThisMachine = false;
                $hasAnyPlanAnywhere = false;

                foreach (['d', 'd1', 'd2'] as $dayKey) {
                    /** @var ProductionPlanItem|null $pi */
                    $pi = $meta['day_items'][$dayKey] ?? null;
                    if ($pi === null) {
                        $plannedDaysPayload[$dayKey] = null;
                        $modalDaysPayload[$dayKey] = null;

                        continue;
                    }

                    $hasAnyPlanAnywhere = true;
                    $execMachineId = (int) $pi->machine_id;
                    $execMachineName = $pi->machine?->machine_name ?? $machinesById->get($execMachineId)?->machine_name;
                    $isExecHere = $execMachineId === $mId;
                    $sched = $isExecHere ? ($daySchedules[$dayKey][$pairKey] ?? null) : null;

                    $dayObj = [
                        'id' => (int) $pi->id,
                        'machine_id' => $execMachineId,
                        'machine_name' => $execMachineName,
                        'sequence' => (int) ($pi->sequence_d > 0 ? $pi->sequence_d : ($pi->sequence > 0 ? $pi->sequence : 1)),
                        'qty' => (float) $pi->target_d,
                        'apply_qdc' => (bool) $pi->apply_qdc,
                        'start_time' => $sched['start_time'] ?? null,
                        'end_time' => $sched['end_time'] ?? null,
                        'qdc_applied_minutes' => $sched['qdc_applied_minutes'] ?? 0.0,
                        'duration_seconds' => $sched['duration_seconds'] ?? null,
                        'is_overload' => (bool) ($sched['is_overload'] ?? false),
                    ];

                    $modalDaysPayload[$dayKey] = $dayObj;
                    if ($isExecHere) {
                        $hasAnyExecOnThisMachine = true;
                        $plannedDaysPayload[$dayKey] = $dayObj;
                    } else {
                        $plannedDaysPayload[$dayKey] = null;
                    }
                }

                $baseRowPayload = [
                    'work_order_id' => $meta['work_order_id'],
                    'origin_machine_id' => $meta['origin_machine_id'],
                    'origin_machine_name' => $meta['origin_machine_name'],
                    'is_reassigned' => $meta['is_reassigned'],
                    'wo_no' => $meta['wo_no'],
                    'wo_status' => $meta['wo_status'],
                    'wo_qty' => $meta['wo_qty'],
                    'remaining_qty' => $meta['remaining_qty'],
                    'planned_total' => $meta['planned_total'],
                    'avail_qty' => $meta['avail_qty'],
                    'has_upstream' => $meta['has_upstream'],
                    'eligible_qty' => $meta['eligible_qty'],
                    'day_caps' => $meta['day_caps'],
                    'fg_part' => $meta['fg_part'],
                    'input_part' => $meta['input_part'],
                    'wip_part' => $meta['wip_part'],
                    'process_name' => $meta['process_name'],
                    'cycle_time_seconds' => $meta['cycle_time_seconds'],
                    'qdc_minutes' => $meta['qdc_minutes'],
                ];

                $isNative = $meta['origin_machine_id'] === $mId;
                $isActiveWo = in_array($meta['wo_status'], ['planned', 'in_progress'], true);
                if ($isNative && $isActiveWo && $meta['avail_qty'] > 0) {
                    $availWoCount++;
                }

                if ($hasAnyExecOnThisMachine) {
                    $plannedRows[] = [
                        ...$baseRowPayload,
                        'days' => $plannedDaysPayload,
                    ];
                }

                $includeInModal = $isNative
                    ? ($hasAnyPlanAnywhere || ($isActiveWo && $meta['avail_qty'] > 0))
                    : $hasAnyExecOnThisMachine;

                if ($includeInModal) {
                    $modalRows[] = [
                        ...$baseRowPayload,
                        'days' => $modalDaysPayload,
                    ];
                }
            }

            usort($plannedRows, function (array $a, array $b): int {
                $orderOf = function (array $r): array {
                    foreach (['d', 'd1', 'd2'] as $idx => $key) {
                        if ($r['days'][$key] !== null) {
                            return [$idx, (int) $r['days'][$key]['sequence'], $r['work_order_id'], $r['origin_machine_id']];
                        }
                    }

                    return [9, 999999, $r['work_order_id'], $r['origin_machine_id']];
                };

                return $orderOf($a) <=> $orderOf($b);
            });

            usort($modalRows, function (array $a, array $b): int {
                $aPlanned = $a['planned_total'] > 0 ? 0 : 1;
                $bPlanned = $b['planned_total'] > 0 ? 0 : 1;

                return [$aPlanned, $a['fg_part']['part_number'] ?? '', $a['wo_no'], $a['origin_machine_id']]
                    <=> [$bPlanned, $b['fg_part']['part_number'] ?? '', $b['wo_no'], $b['origin_machine_id']];
            });

            $boardMachines[] = [
                'id' => $mId,
                'machine_code' => $machine->machine_code,
                'machine_name' => $machine->machine_name,
                'sequence' => $machine->sequence,
                'avail_wo_count' => $availWoCount,
                'initial_qdc' => $initialQdc,
                'shift_counts' => $shiftCounts,
                'rollover_target' => $rolloverTarget ? [
                    'id' => (int) $rolloverTarget->id,
                    'machine_code' => $rolloverTarget->machine_code,
                    'machine_name' => $rolloverTargetDisplay ?? $rolloverTarget->machine_name,
                ] : null,
                'sync_downstream' => $syncDownstream,
                'planned_rows' => $plannedRows,
                'modal_rows' => $modalRows,
                'fg_part_ids' => $fgIdsByMachine->get($mId, []),
            ];
        }

        // Panel Avail WO di atas papan: semua WO aktif (planned/in_progress) yang masih punya sisa produksi.
        $slotsByWo = $allSlots->groupBy('work_order_id');
        $availWorkOrders = $activeWorkOrders
            ->filter(fn (WorkOrder $wo): bool => in_array($wo->status, ['planned', 'in_progress'], true))
            ->map(function (WorkOrder $wo) use ($slotsByWo, $availMapByWoMachine, $machinesById, $supplyCaps): ?array {
                $woSlots = $slotsByWo->get($wo->id) ?? collect();
                $machineSummaries = [];
                $hasRemaining = false;
                $hasUnplanned = false;
                $plannedMachineCount = 0;

                foreach ($woSlots as $slot) {
                    $mId = (int) $slot['machine_id'];
                    if (! $machinesById->has($mId)) {
                        continue;
                    }
                    $capInfo = $supplyCaps[$wo->id.'|'.$mId] ?? null;
                    $fallbackAvail = $capInfo !== null ? (float) $capInfo['eligible_qty'] : (float) $slot['remaining_qty'];
                    $stats = $availMapByWoMachine[$wo->id][$mId] ?? [
                        'remaining_qty' => (float) $slot['remaining_qty'],
                        'planned_qty' => 0.0,
                        'avail_qty' => $fallbackAvail,
                    ];

                    if ($stats['remaining_qty'] > 0) {
                        $hasRemaining = true;
                    }
                    if ($stats['planned_qty'] > 0) {
                        $plannedMachineCount++;
                    }
                    if ($stats['avail_qty'] > 0) {
                        $hasUnplanned = true;
                    }

                    if ($stats['avail_qty'] <= 0 && $stats['planned_qty'] <= 0) {
                        continue;
                    }

                    $machineSummaries[] = [
                        'machine_id' => $mId,
                        'machine_name' => $slot['machine']['machine_name'] ?? $machinesById->get($mId)?->machine_name ?? '',
                        'remaining_qty' => $stats['remaining_qty'],
                        'planned_qty' => $stats['planned_qty'],
                        'avail_qty' => $stats['avail_qty'],
                    ];
                }

                if (! $hasRemaining || ! $hasUnplanned) {
                    return null;
                }

                return [
                    'id' => (int) $wo->id,
                    'wo_no' => $wo->wo_no,
                    'status' => $wo->status,
                    'qty' => (float) $wo->qty,
                    'planned_date' => $wo->planned_date?->toDateString(),
                    'part' => $wo->part ? [
                        'id' => (int) $wo->part->id,
                        'part_number' => $wo->part->part_number,
                        'part_name' => $wo->part->part_name,
                        'model' => $wo->part->model,
                    ] : null,
                    'machines' => $machineSummaries,
                    'planned_machines_count' => $plannedMachineCount,
                    'total_machines_count' => count($machineSummaries),
                ];
            })
            ->filter()
            ->values();

        $fgParts = Part::query()
            ->where('is_active', true)
            ->whereHas('bom', fn ($b) => $b->where('is_active', true))
            ->whereHas('partType', fn ($t): mixed => $t->whereRaw('LOWER(code) IN (?, ?)', ['fg', 'wip']))
            ->orderBy('part_number')
            ->get(['id', 'part_number', 'part_name', 'model', 'part_type_id']);

        $histories = $planIds !== []
            ? ProductionPlanHistory::query()
                ->whereIn('production_plan_id', $planIds)
                ->with('user:id,name')
                ->latest('id')
                ->limit(100)
                ->get()
            : collect();

        $plan = $plansByDate->get($dayDates['d']);

        $dayShiftCapacities = [
            'd' => $this->scheduleService->shiftCapacitiesForDate($dayDates['d']),
            'd1' => $this->scheduleService->shiftCapacitiesForDate($dayDates['d1']),
            'd2' => $this->scheduleService->shiftCapacitiesForDate($dayDates['d2']),
        ];

        return Inertia::render('Production/Plan/Index', [
            'date' => $dayDates['d'],
            'dates' => $dayDates,
            'dayShiftCapacities' => $dayShiftCapacities,
            'plan' => $plan ? $plan->only(['id', 'plan_date', 'notes']) : null,
            'machines' => $boardMachines,
            'availWorkOrders' => $availWorkOrders,
            'fgParts' => $fgParts,
            'reinforceMetadata' => ReinforceSharedBlankSetup::activePairMetadataByPartId(),
            'histories' => $histories,
            'canManage' => Gate::allows('manage', ProductionPlan::class),
            'canCreateWo' => Gate::allows('create', ProductionPlan::class),
            'canDeletePlan' => Gate::allows('deleteAny', ProductionPlan::class),
        ]);
    }

    /**
     * Buat WO baru dari Production Plan (mis. dari pop-up Add/Edit Plan).
     * Tidak otomatis menempel ke papan mesin — langsung tersedia sebagai Avail WO.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ProductionPlan::class);

        $data = $request->validate([
            'plan_date' => ['required', 'date'],
            'fg_part_id' => ['required', 'integer', 'exists:parts,id'],
            'qty' => ['required', 'numeric', 'min:0.0001'],
            'single_side' => ['sometimes', 'boolean'],
        ]);

        $canProduce = Part::query()
            ->whereKey($data['fg_part_id'])
            ->where(function ($q): void {
                $q->whereHas('partType', fn ($t) => $t->whereRaw('LOWER(code) = ?', ['fg']))
                    ->orWhereHas('bom', fn ($b) => $b->where('is_active', true));
            })
            ->exists();

        if (! $canProduce) {
            throw ValidationException::withMessages(['fg_part_id' => __('Work Order hanya untuk part FG atau WIP yang memiliki BOM aktif.')]);
        }

        if ($this->woService->activeBomFor((int) $data['fg_part_id']) === null) {
            throw ValidationException::withMessages(['fg_part_id' => __('Belum ada BOM aktif untuk FG ini.')]);
        }

        $actorId = (int) auth()->id();

        $result = DB::transaction(fn (): array => $this->woService->createReinforcePackageOrSingle(
            (int) $data['fg_part_id'],
            (float) $data['qty'],
            $data['plan_date'],
            null,
            $actorId,
            (bool) ($data['single_side'] ?? false),
        ));

        $workOrder = WorkOrder::query()->findOrFail($result['primary_id']);
        $warnings = $result['warnings'];
        $packageNos = collect($result['work_orders'])->pluck('wo_no')->implode(', ');

        $redirect = redirect()->route('production-plans.index', ['date' => $data['plan_date']]);

        if (count($warnings) > 0) {
            return $redirect->with('error', __($result['is_package']
                ? 'Paket WO Reinforce (:nos) dibuat, tapi ada kekurangan stok: :details'
                : 'WO :number dibuat (tersedia di Avail WO), tapi ada kekurangan stok: :details', [
                    'nos' => $packageNos,
                    'number' => $workOrder->wo_no,
                    'details' => implode(' · ', array_slice($warnings, 0, 5)).(count($warnings) > 5 ? ' …' : ''),
                ]));
        }

        return $redirect->with('success', $result['is_package']
            ? __('Paket 3 WO Reinforce dibuat (:nos). Mulai jadwalkan dari TPL KUKIL lalu Spot Welding.', ['nos' => $packageNos])
            : __('WO :number dibuat dan tersedia di Avail WO.', ['number' => $workOrder->wo_no]));
    }

    /**
     * Simpan rencana 3 hari (D, D+1, D+2) + checkbox QDC Awal untuk satu mesin.
     */
    public function saveMachinePlan(Request $request, Machine $machine): RedirectResponse
    {
        Gate::authorize('manage', ProductionPlan::class);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'initial_qdc' => ['sometimes', 'array'],
            'initial_qdc.d' => ['sometimes', 'boolean'],
            'initial_qdc.d1' => ['sometimes', 'boolean'],
            'initial_qdc.d2' => ['sometimes', 'boolean'],
            'shift_counts' => ['sometimes', 'array'],
            'shift_counts.d' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'shift_counts.d1' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'shift_counts.d2' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'sync_downstream' => ['sometimes', 'array'],
            'sync_downstream.d' => ['sometimes', 'boolean'],
            'sync_downstream.d1' => ['sometimes', 'boolean'],
            'sync_downstream.d2' => ['sometimes', 'boolean'],
            'rows' => ['present', 'array'],
            'rows.*.work_order_id' => ['required', 'integer', 'exists:work_orders,id'],
            'rows.*.origin_machine_id' => ['sometimes', 'nullable', 'integer', 'exists:machines,id'],
            'rows.*.d_seq' => ['nullable', 'integer', 'min:0'],
            'rows.*.d_qty' => ['nullable', 'numeric', 'min:0'],
            'rows.*.d_qdc' => ['sometimes', 'nullable', 'boolean'],
            'rows.*.d_machine_id' => ['sometimes', 'nullable', 'integer', 'exists:machines,id'],
            'rows.*.d1_seq' => ['nullable', 'integer', 'min:0'],
            'rows.*.d1_qty' => ['nullable', 'numeric', 'min:0'],
            'rows.*.d1_qdc' => ['sometimes', 'nullable', 'boolean'],
            'rows.*.d1_machine_id' => ['sometimes', 'nullable', 'integer', 'exists:machines,id'],
            'rows.*.d2_seq' => ['nullable', 'integer', 'min:0'],
            'rows.*.d2_qty' => ['nullable', 'numeric', 'min:0'],
            'rows.*.d2_qdc' => ['sometimes', 'nullable', 'boolean'],
            'rows.*.d2_machine_id' => ['sometimes', 'nullable', 'integer', 'exists:machines,id'],
        ]);

        $initialQdc = [
            'd' => (bool) ($data['initial_qdc']['d'] ?? false),
            'd1' => (bool) ($data['initial_qdc']['d1'] ?? false),
            'd2' => (bool) ($data['initial_qdc']['d2'] ?? false),
        ];

        $shiftCounts = [
            'd' => (int) ($data['shift_counts']['d'] ?? 3),
            'd1' => (int) ($data['shift_counts']['d1'] ?? 3),
            'd2' => (int) ($data['shift_counts']['d2'] ?? 3),
        ];

        $syncDownstream = $request->has('sync_downstream')
            ? [
                'd' => (bool) ($data['sync_downstream']['d'] ?? false),
                'd1' => (bool) ($data['sync_downstream']['d1'] ?? false),
                'd2' => (bool) ($data['sync_downstream']['d2'] ?? false),
            ]
            : null;

        $this->scheduleService->saveMachinePlan(
            $machine,
            $data['date'],
            $initialQdc,
            $data['rows'],
            (int) auth()->id(),
            $shiftCounts,
            $syncDownstream,
        );

        return redirect()
            ->route('production-plans.index', ['date' => $data['date']])
            ->with('success', __('Rencana mesin :machine disimpan.', ['machine' => $machine->machine_name]));
    }

    public function clearMachineWorkOrder(Request $request, Machine $machine, WorkOrder $workOrder): RedirectResponse
    {
        Gate::authorize('deleteAny', ProductionPlan::class);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'origin_machine_id' => ['sometimes', 'nullable', 'integer', 'exists:machines,id'],
        ]);

        try {
            $deletedCount = $this->scheduleService->clearWorkOrderMachinePlan(
                $machine,
                $workOrder,
                $data['date'],
                (int) auth()->id(),
                isset($data['origin_machine_id']) ? (int) $data['origin_machine_id'] : null,
            );
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first()
                ?? __('Rencana mesin tidak dapat dihapus karena masih terkait proses berikutnya.');

            return redirect()
                ->route('production-plans.index', ['date' => $data['date']])
                ->with('error', $firstMessage);
        }

        $redirect = redirect()->route('production-plans.index', ['date' => $data['date']]);

        if ($deletedCount === 0) {
            return $redirect->with('error', __('Tidak ada rencana :number pada mesin :machine di rentang tanggal ini.', [
                'number' => $workOrder->wo_no,
                'machine' => $machine->machine_name,
            ]));
        }

        return $redirect->with('success', __('Rencana :number pada mesin :machine dihapus (WO tetap ada).', [
            'number' => $workOrder->wo_no,
            'machine' => $machine->machine_name,
        ]));
    }

    /**
     * Tempel WO yang sudah dibuat (planned) ke Production Plan (kompatibilitas endpoint).
     */
    public function attachWorkOrder(Request $request): RedirectResponse
    {
        Gate::authorize('create', ProductionPlan::class);

        $data = $request->validate([
            'work_order_id' => ['required', 'integer', 'exists:work_orders,id'],
            'plan_date' => ['required', 'date'],
        ]);

        $workOrder = WorkOrder::query()->findOrFail((int) $data['work_order_id']);

        if (! in_array($workOrder->status, ['planned', 'in_progress'], true)) {
            throw ValidationException::withMessages(['work_order_id' => __('Hanya WO berstatus planned atau in_progress yang bisa dimasukkan ke plan.')]);
        }
        if ($workOrder->planItems()->exists()) {
            throw ValidationException::withMessages(['work_order_id' => __('WO ini sudah ada di Production Plan.')]);
        }

        $this->woService->populatePlanItems($workOrder, $data['plan_date'], (int) auth()->id());

        if (! $workOrder->planItems()->exists()) {
            return redirect()
                ->route('production-plans.index', ['date' => $data['plan_date']])
                ->with('error', __('WO :number tidak punya step routing yang bisa masuk papan (cek BOM/mesin, termasuk step Subcon).', ['number' => $workOrder->wo_no]));
        }

        return redirect()
            ->route('production-plans.index', ['date' => $data['plan_date']])
            ->with('success', __('WO :number masuk ke Production Plan.', ['number' => $workOrder->wo_no]));
    }

    public function update(Request $request, ProductionPlanItem $item): RedirectResponse
    {
        Gate::authorize('update', $item->plan);

        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
            'wip_part_id' => ['nullable', 'integer', 'exists:parts,id'],
            'target_d' => ['nullable', 'numeric', 'min:0'],
            'target_d1' => ['nullable', 'numeric', 'min:0'],
            'target_d2' => ['nullable', 'numeric', 'min:0'],
        ]);

        $before = $this->itemSnapshot($item);
        $item->update([
            'machine_id' => $data['machine_id'],
            'wip_part_id' => $data['wip_part_id'] ?? null,
            'target_d' => $data['target_d'] ?? null,
            'target_d1' => $data['target_d1'] ?? null,
            'target_d2' => $data['target_d2'] ?? null,
            'updated_by' => auth()->id(),
        ]);
        $this->recordHistory($item, 'item_updated', $before, $this->itemSnapshot($item));

        return redirect()
            ->route('production-plans.index', ['date' => $item->plan?->plan_date?->toDateString()])
            ->with('success', __('Baris Production Plan diperbarui.'));
    }

    /** Simpan target dan sequence D / D+1 / D+2 banyak baris sekaligus (kompatibilitas endpoint). */
    public function updateTargets(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'exists:production_plan_items,id'],
            'items.*.target_d' => ['nullable', 'numeric', 'min:0'],
            'items.*.target_d1' => ['nullable', 'numeric', 'min:0'],
            'items.*.target_d2' => ['nullable', 'numeric', 'min:0'],
            'items.*.sequence_d' => ['sometimes', 'integer', 'min:0'],
            'items.*.sequence_d1' => ['sometimes', 'integer', 'min:0'],
            'items.*.sequence_d2' => ['sometimes', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($data, $request) {
            $itemIds = collect($data['items'])->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $planItems = ProductionPlanItem::query()
                ->whereIn('id', $itemIds)
                ->with('plan')
                ->get()
                ->keyBy('id');

            foreach ($data['items'] as $row) {
                $item = $planItems->get((int) $row['id']);
                if ($item === null) {
                    continue;
                }

                Gate::authorize('update', $item->plan);

                $before = $this->targetSnapshot($item);
                $item->update([
                    'target_d' => $row['target_d'] ?? null,
                    'target_d1' => $row['target_d1'] ?? null,
                    'target_d2' => $row['target_d2'] ?? null,
                    'sequence_d' => $row['sequence_d'] ?? $item->sequence_d,
                    'sequence_d1' => $row['sequence_d1'] ?? $item->sequence_d1,
                    'sequence_d2' => $row['sequence_d2'] ?? $item->sequence_d2,
                    'updated_by' => $request->user()?->id,
                ]);
                $this->recordHistory($item, 'targets_updated', $before, $this->targetSnapshot($item), $request->user()?->id);
            }
        });

        return back()->with('success', __('Target Production Plan disimpan.'));
    }

    public function reorder(Request $request): RedirectResponse
    {
        Gate::authorize('reorder', ProductionPlan::class);

        $data = $request->validate([
            'items' => ['required', 'array'],
            'items.*.id' => ['required', 'integer', 'exists:production_plan_items,id'],
            'items.*.sequence' => ['required', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($data) {
            $itemIds = collect($data['items'])->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $planItems = ProductionPlanItem::query()
                ->whereIn('id', $itemIds)
                ->with('plan')
                ->get()
                ->keyBy('id');

            foreach ($data['items'] as $row) {
                $item = $planItems->get((int) $row['id']);
                if ($item === null) {
                    continue;
                }

                Gate::authorize('update', $item->plan);
                $before = ['sequence' => $item->sequence];
                $item->update([
                    'sequence' => $row['sequence'],
                    'updated_by' => auth()->id(),
                ]);
                $this->recordHistory($item, 'sequence_updated', $before, ['sequence' => $item->sequence]);
            }
        });

        return back()->with('success', __('Urutan diperbarui.'));
    }

    public function detach(ProductionPlanItem $item): RedirectResponse
    {
        Gate::authorize('delete', $item->plan);

        $planDate = $item->plan?->plan_date?->toDateString();
        $woNo = $item->workOrder?->wo_no;

        $this->recordHistory($item, 'item_detached', $this->itemSnapshot($item), null);

        $item->delete();

        $message = $woNo
            ? __('WO :number dilepas dari Production Plan (WO tetap ada).', ['number' => $woNo])
            : __('Baris dilepas dari Production Plan.');

        return redirect()
            ->route('production-plans.index', ['date' => $planDate])
            ->with('success', $message);
    }

    /** @return array{machine_id:int|null,wip_part_id:int|null,target_d:float|null,target_d1:float|null,target_d2:float|null,sequence_d:int,sequence_d1:int,sequence_d2:int} */
    private function itemSnapshot(ProductionPlanItem $item): array
    {
        return [
            'machine_id' => $item->machine_id,
            'wip_part_id' => $item->wip_part_id,
            ...$this->targetSnapshot($item),
        ];
    }

    /** @return array{target_d:float|null,target_d1:float|null,target_d2:float|null,sequence_d:int,sequence_d1:int,sequence_d2:int} */
    private function targetSnapshot(ProductionPlanItem $item): array
    {
        return [
            'target_d' => $item->target_d,
            'target_d1' => $item->target_d1,
            'target_d2' => $item->target_d2,
            'sequence_d' => $item->sequence_d,
            'sequence_d1' => $item->sequence_d1,
            'sequence_d2' => $item->sequence_d2,
        ];
    }

    /** @param array<string, mixed>|null $before @param array<string, mixed>|null $after */
    private function recordHistory(ProductionPlanItem $item, string $event, ?array $before, ?array $after, ?int $userId = null): void
    {
        if ($item->production_plan_id === null) {
            return;
        }

        ProductionPlanHistory::create([
            'production_plan_id' => $item->production_plan_id,
            'production_plan_item_id' => $item->id,
            'event' => $event,
            'before' => $before,
            'after' => $after,
            'user_id' => $userId ?? auth()->id(),
        ]);
    }
}
