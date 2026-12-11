<?php

namespace App\Http\Controllers;

use App\Models\ConfigMaster;
use App\Models\ProductionResult;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderConsumption;
use App\Models\WorkOrderItem;
use App\Services\ReleaseContextService;
use App\Support\QrSvg;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Antrean cetak label WIP & Finish Good.
 *
 * APK hanya menyimpan laporan periode; label dicetak di sini oleh petugas
 * gudang, lalu diantar ke mesin atau area pengiriman. Label Good dan NG
 * dicetak terpisah supaya barang cacat tidak tercampur dengan barang lolos.
 */
class ProductionLabelController extends Controller
{
    public const KINDS = ['good', 'ng'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', WorkOrder::class);

        $timezone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
        $today = now($timezone)->toDateString();

        // Kompatibel mundur dengan parameter ?date=, sekaligus dukung rentang tanggal from–to.
        $legacyDate = $request->input('date');
        $from = (string) ($request->input('from') ?: ($legacyDate ?: $today));
        $to = (string) ($request->input('to') ?: ($legacyDate ?: $from));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        // Default menampilkan seluruh status pada rentang tanggal agar baris
        // yang sudah dibuka/dicetak tidak mendadak hilang dari tabel.
        $status = (string) $request->input('status', '');
        $partType = strtoupper(trim((string) $request->input('part_type', '')));
        if (! in_array($partType, ['FG', 'WIP'], true)) {
            $partType = '';
        }
        $search = trim((string) $request->input('search', ''));

        $results = ProductionResult::query()
            ->with([
                'workOrder:id,wo_no',
                'parentPart:id,part_number,part_name,model,part_type_id',
                'parentPart.partType:id,code',
                'machine:id,machine_code,machine_name',
                'reporter:id,name',
            ])
            ->whereDate('result_date', '>=', $from)
            ->whereDate('result_date', '<=', $to)
            ->when($status !== '', fn ($q) => $q->where('label_status', $status))
            ->when($status === '', fn ($q) => $q->where('label_status', '!=', ProductionResult::LABEL_ROLLOVER))
            ->when($partType !== '', fn ($q) => $q->whereHas('parentPart.partType', fn ($pt) => $pt->whereRaw('UPPER(code) = ?', [$partType])))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->whereHas('workOrder', fn ($wo) => $wo->where('wo_no', 'ilike', "%{$search}%"))
                        ->orWhereHas('parentPart', fn ($p) => $p
                            ->where('part_number', 'ilike', "%{$search}%")
                            ->orWhere('part_name', 'ilike', "%{$search}%")
                            ->orWhere('model', 'ilike', "%{$search}%"));
                });
            })
            ->where(function ($q): void {
                // Baris tanpa periode adalah data pra-production; tidak masuk antrean.
                $q->whereNotNull('period_start')->whereNotNull('period_end');
            })
            ->orderBy('result_date')
            ->orderBy('period_start')
            ->orderBy('id')
            ->get();

        $pendingCarryAssignment = $this->resolvePendingCarryOverReceivers($results);

        $rows = $results
            ->map(function (ProductionResult $row) use ($pendingCarryAssignment): array {
                $pendingIn = $pendingCarryAssignment[$row->id] ?? null;
                $absorbedIn = (float) ($row->label_carry_over_qty_in ?? 0.0);

                $carryOverIn = $pendingIn !== null
                    ? $pendingIn['qty']
                    : ($row->label_status === ProductionResult::LABEL_PENDING ? 0.0 : $absorbedIn);

                $carryOverSourceId = $pendingIn !== null
                    ? $pendingIn['source_id']
                    : ($row->label_carry_over_source_id ? (int) $row->label_carry_over_source_id : null);

                return [
                    'id' => (int) $row->id,
                    'work_order_id' => (int) $row->work_order_id,
                    'wo_no' => $row->workOrder?->wo_no,
                    'part_id' => (int) $row->parent_part_id,
                    'part_number' => $row->parentPart?->part_number,
                    'part_name' => $row->parentPart?->part_name,
                    'model' => $row->parentPart?->model,
                    'is_fg' => strtoupper((string) $row->parentPart?->partType?->code) === 'FG',
                    'machine_name' => $row->machine?->machine_name,
                    'result_date' => $row->result_date?->toDateString(),
                    'shift' => $row->shift,
                    'period_label' => substr((string) $row->period_start, 0, 5).' - '.substr((string) $row->period_end, 0, 5),
                    'is_backfilled' => (bool) $row->is_backfilled,
                    'qty_good' => round((float) $row->qty_good, 4),
                    'qty_reject' => round((float) $row->qty_reject, 4),
                    'label_carried_over_qty' => round((float) ($row->label_carried_over_qty ?? 0), 4),
                    'carry_over_in' => round($carryOverIn, 4),
                    'carry_over_source_id' => $carryOverSourceId,
                    'carry_over_source_ids' => array_values(array_map('intval', $row->label_source_result_ids ?? [])),
                    'uom' => $row->uom,
                    'label_status' => (string) $row->label_status,
                    'reporter_id' => $row->reported_by ? (int) $row->reported_by : null,
                    'reporter_name' => $row->reporter?->name,
                ];
            })
            ->values()
            ->all();

        // Daftar operator produksi dari tabel users (role production atau akun APK)
        // untuk dipilih pada modal cetak label WIP/FG.
        $operators = User::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->where('apk_only', true)
                    ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['production', 'foreman']));
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        return Inertia::render('Production/Label/Index', [
            'rows' => $rows,
            'filters' => [
                'date' => $from,
                'from' => $from,
                'to' => $to,
                'status' => $status,
                'part_type' => $partType,
                'search' => $search,
            ],
            'statuses' => [
                ProductionResult::LABEL_PENDING,
                ProductionResult::LABEL_PRINTED,
                ProductionResult::LABEL_DELIVERED,
            ],
            'operators' => $operators,
            'timezone' => $timezone,
        ]);
    }

    public function printLabel(Request $request, ProductionResult $result, string $kind)
    {
        $result->loadMissing('workOrder');
        Gate::authorize('issue', $result->workOrder);

        abort_unless(in_array($kind, self::KINDS, true), 404);

        [$packingType, $packingQtyInput, $deferRemainder] = $this->resolvePackagingParams($request);

        if ($kind === 'ng') {
            $locked = DB::transaction(function () use ($result): ProductionResult {
                $locked = ProductionResult::query()->lockForUpdate()->findOrFail($result->id);
                $qty = (float) $locked->qty_reject;
                abort_if($qty <= 0, 404, __('Tidak ada kuantitas untuk jenis label ini.'));

                if ($locked->label_status === ProductionResult::LABEL_PENDING) {
                    $locked->update(['label_status' => ProductionResult::LABEL_PRINTED]);
                }

                return $locked->fresh();
            });

            $labelSheets = [[
                'label_number' => 1,
                'total_labels' => 1,
                'qty' => (float) $locked->qty_reject,
                'packing_type' => $packingType,
                'is_remainder' => false,
            ]];

            return $this->renderLabelView(
                EloquentCollection::make([$locked]),
                [$locked->id],
                'ng',
                (float) $locked->qty_reject,
                $labelSheets,
                $packingType,
                trim((string) $request->input('operator_name', '')),
            );
        }

        $outcome = $this->executeGoodLabelPackaging(
            [$result->id],
            $packingType,
            $packingQtyInput,
            $deferRemainder,
        );

        if ($outcome['deferred_only']) {
            return redirect()
                ->route('production-labels.index')
                ->with('success', __('Sisa :qty :uom disimpan untuk digabungkan ke periode berikutnya.', [
                    'qty' => rtrim(rtrim(number_format($outcome['effective_qty'], 4, '.', ''), '0'), '.'),
                    'uom' => $outcome['anchor']->uom ?: 'PCS',
                ]));
        }

        return $this->renderLabelView(
            $outcome['results'],
            $outcome['source_ids'],
            'good',
            $outcome['effective_qty'],
            $outcome['label_sheets'],
            $packingType,
            trim((string) $request->input('operator_name', '')),
        );
    }

    public function printBatch(Request $request)
    {
        $resultIds = $this->parseResultIds($request->input('result_ids'));
        abort_if($resultIds === [], 422, __('Pilih minimal satu periode untuk dicetak.'));

        [$packingType, $packingQtyInput, $deferRemainder] = $this->resolvePackagingParams($request);

        $outcome = $this->executeGoodLabelPackaging(
            $resultIds,
            $packingType,
            $packingQtyInput,
            $deferRemainder,
        );

        if ($outcome['deferred_only']) {
            return redirect()
                ->route('production-labels.index')
                ->with('success', __('Sisa :qty :uom disimpan untuk digabungkan ke periode berikutnya.', [
                    'qty' => rtrim(rtrim(number_format($outcome['effective_qty'], 4, '.', ''), '0'), '.'),
                    'uom' => $outcome['anchor']->uom ?: 'PCS',
                ]));
        }

        return $this->renderLabelView(
            $outcome['results'],
            $outcome['source_ids'],
            'good',
            $outcome['effective_qty'],
            $outcome['label_sheets'],
            $packingType,
            trim((string) $request->input('operator_name', '')),
        );
    }

    public function defer(Request $request): RedirectResponse
    {
        $resultIds = $this->parseResultIds($request->input('result_ids', $request->input('result_id')));
        abort_if($resultIds === [], 422, __('Pilih minimal satu periode untuk ditunda.'));

        [$packingType, $packingQtyInput] = $this->resolvePackagingParams($request);

        $outcome = $this->executeGoodLabelPackaging(
            $resultIds,
            $packingType,
            $packingQtyInput,
            true,
            forceDeferAllWhenZeroFullPacks: true,
        );

        return back()->with('success', __('Sisa :qty :uom disimpan untuk digabungkan ke periode berikutnya.', [
            'qty' => rtrim(rtrim(number_format($outcome['effective_qty'], 4, '.', ''), '0'), '.'),
            'uom' => $outcome['anchor']->uom ?: 'PCS',
        ]));
    }

    /**
     * Cetak label NG akumulatif (akhir shift atau akhir Work Order).
     */
    public function printAccumulatedNg(Request $request)
    {
        Gate::authorize('viewAny', WorkOrder::class);

        $timezone = (string) ConfigMaster::getValue('SYSTEM', 'timezone', 'Asia/Jakarta');
        $today = now($timezone)->toDateString();
        $legacyDate = $request->input('date');
        $from = (string) ($request->input('from') ?: ($legacyDate ?: $today));
        $to = (string) ($request->input('to') ?: ($legacyDate ?: $from));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $workOrderId = $request->input('work_order_id');
        $shift = $request->input('shift');
        $partId = $request->input('part_id');

        $query = ProductionResult::query()
            ->with(['workOrder.part', 'parentPart.partType:id,code', 'process', 'machine', 'reporter'])
            ->whereDate('result_date', '>=', $from)
            ->whereDate('result_date', '<=', $to)
            ->where('qty_reject', '>', 0)
            ->when($workOrderId, fn ($q) => $q->where('work_order_id', (int) $workOrderId))
            ->when($shift, fn ($q) => $q->where('shift', (string) $shift))
            ->when($partId, fn ($q) => $q->where('parent_part_id', (int) $partId));

        $results = $query->orderBy('result_date')->orderBy('period_start')->orderBy('id')->get();
        abort_if($results->isEmpty(), 404, __('Tidak ada laporan reject (NG) yang dapat diakumulasikan.'));

        $totalNg = round((float) $results->sum('qty_reject'), 4);
        abort_if($totalNg <= 0, 404, __('Kuantitas reject total 0.'));

        $first = $results->first();
        $woNo = $first->workOrder?->wo_no;
        $isFinishedGood = strtoupper((string) $first->parentPart?->partType?->code) === 'FG'
            || (int) $first->parent_part_id === (int) $first->workOrder?->part_id;

        $monthBox = str_pad((string) (($first->result_date ?? now())->format('m')), 2, '0', STR_PAD_LEFT);
        $dateDisplay = $from === $to ? $from : ($from.' ~ '.$to);

        $labelSheets = [
            [
                'label_number' => 1,
                'total_labels' => 1,
                'qty' => $totalNg,
                'packing_type' => 'REJECT',
                'is_remainder' => false,
            ],
        ];

        $view = $isFinishedGood ? 'production.labels.fg' : 'production.labels.wip';

        return view($view, [
            'kind' => 'ng',
            'isFinishedGood' => $isFinishedGood,
            'qty' => $totalNg,
            'labelSheets' => $labelSheets,
            'packingType' => 'REJECT',
            'uom' => $first->uom ?: 'EA',
            'woNo' => $woNo,
            'fgPartName' => $first->workOrder?->part?->part_name ?? $first->parentPart?->part_name,
            'partNumber' => $first->parentPart?->part_number,
            'partName' => $first->parentPart?->part_name,
            'model' => $first->parentPart?->model,
            'size' => $first->parentPart?->size,
            'processName' => $first->process?->process_name ?? $first->parentPart?->part_name,
            'stepFraction' => null,
            'invoiceNo' => 'AKUMULASI NG',
            'supplierName' => null,
            'invoiceCount' => 1,
            'tagNo' => '1',
            'operatorName' => $first->reporter?->name ?? '-',
            'foremanName' => '-',
            'monthBox' => $monthBox,
            'machineName' => $first->machine?->machine_name,
            'shift' => $shift ?? $first->shift,
            'periodStart' => $results->min('period_start') ?? '',
            'periodEnd' => $results->max('period_end') ?? '',
            'periodCount' => $results->count(),
            'resultDate' => $dateDisplay,
            'isBackfilled' => false,
            'qr' => QrSvg::make((string) json_encode([
                'type' => $isFinishedGood ? 'fg' : 'wip',
                'wo_id' => (int) $first->work_order_id,
                'part_id' => (int) $first->parent_part_id,
                'result_id' => (int) $first->id,
                'kind' => 'ng',
                'accumulated' => true,
                'total_ng' => $totalNg,
            ]), 340, 0),
        ]);
    }

    public function deliver(ProductionResult $result): RedirectResponse
    {
        $result->loadMissing('workOrder');
        Gate::authorize('update', $result->workOrder);

        if ($result->label_status !== ProductionResult::LABEL_PRINTED) {
            throw ValidationException::withMessages([
                'label_status' => __('Label harus dicetak sebelum ditandai diantar.'),
            ]);
        }

        $result->update(['label_status' => ProductionResult::LABEL_DELIVERED]);

        return back()->with('success', __('Label ditandai sudah diantar.'));
    }

    /**
     * Tentukan baris pending pertama berikutnya untuk menerima pratinjau carry-over
     * agar tidak semua baris di bawahnya ikut menampilkan +carry-over yang sama.
     *
     * @param  Collection<int, ProductionResult>  $visibleResults
     * @return array<int, array{source_id: int, qty: float}>
     */
    private function resolvePendingCarryOverReceivers(Collection $visibleResults): array
    {
        if ($visibleResults->isEmpty()) {
            return [];
        }

        $woIds = $visibleResults->pluck('work_order_id')->unique()->values()->all();
        $partIds = $visibleResults->pluck('parent_part_id')->unique()->values()->all();

        $carryOverSources = ProductionResult::query()
            ->whereIn('work_order_id', $woIds)
            ->whereIn('parent_part_id', $partIds)
            ->where('label_carried_over_qty', '>', 0)
            ->orderBy('id')
            ->get(['id', 'work_order_id', 'parent_part_id', 'label_carried_over_qty']);

        if ($carryOverSources->isEmpty()) {
            return [];
        }

        $pendingCandidates = ProductionResult::query()
            ->whereIn('work_order_id', $woIds)
            ->whereIn('parent_part_id', $partIds)
            ->where('label_status', ProductionResult::LABEL_PENDING)
            ->where('qty_good', '>', 0)
            ->whereNotNull('period_start')
            ->whereNotNull('period_end')
            ->orderBy('id')
            ->get(['id', 'work_order_id', 'parent_part_id'])
            ->groupBy(fn (ProductionResult $r): string => $r->work_order_id.'|'.$r->parent_part_id);

        $assignments = [];
        foreach ($carryOverSources as $source) {
            $key = $source->work_order_id.'|'.$source->parent_part_id;
            $nextPending = ($pendingCandidates->get($key) ?? collect())
                ->first(fn (ProductionResult $candidate): bool => $candidate->id > $source->id);

            if ($nextPending === null) {
                continue;
            }

            if (! isset($assignments[$nextPending->id])) {
                $assignments[$nextPending->id] = [
                    'source_id' => (int) $source->id,
                    'qty' => 0.0,
                ];
            }

            $assignments[$nextPending->id]['qty'] += (float) $source->label_carried_over_qty;
        }

        return $assignments;
    }

    /**
     * @return array{0: string, 1: float, 2: bool}
     */
    private function resolvePackagingParams(Request $request): array
    {
        $packingType = strtoupper(trim((string) $request->input('packing_type', 'BOX')));
        if (! in_array($packingType, ['TROLI', 'BOX', 'PALLET'], true)) {
            $packingType = 'BOX';
        }

        $packingQtyInput = (float) $request->input('packing_qty', 0);
        $deferRemainder = filter_var($request->input('defer_remainder', false), FILTER_VALIDATE_BOOLEAN);

        return [$packingType, $packingQtyInput, $deferRemainder];
    }

    /**
     * @return list<int>
     */
    private function parseResultIds(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) ($raw ?? ''));

        return collect($items)
            ->map(fn ($id): int => (int) trim((string) $id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Jalankan transaksi cetak atau tunda sisa untuk satu ataupun banyak periode Good.
     *
     * @param  list<int>  $selectedIds
     * @return array{
     *   results: Collection<int, ProductionResult>,
     *   anchor: ProductionResult,
     *   source_ids: list<int>,
     *   effective_qty: float,
     *   label_sheets: list<array<string, mixed>>,
     *   deferred_only: bool
     * }
     */
    private function executeGoodLabelPackaging(
        array $selectedIds,
        string $packingType,
        float $packingQtyInput,
        bool $deferRemainder,
        bool $forceDeferAllWhenZeroFullPacks = false,
    ): array {
        return DB::transaction(function () use ($selectedIds, $packingType, $packingQtyInput, $deferRemainder, $forceDeferAllWhenZeroFullPacks): array {
            $results = ProductionResult::query()
                ->with('workOrder')
                ->whereIn('id', $selectedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            abort_if($results->count() !== count($selectedIds) || $results->isEmpty(), 404, __('Laporan produksi tidak ditemukan.'));

            $first = $results->first();
            $anchor = $results->last();

            Gate::authorize('issue', $first->workOrder);

            $isMultiSelect = $results->count() > 1;
            $baseQty = 0.0;
            $sourceIds = [];

            foreach ($results as $row) {
                if ((int) $row->work_order_id !== (int) $first->work_order_id
                    || (int) $row->parent_part_id !== (int) $first->parent_part_id) {
                    throw ValidationException::withMessages([
                        'result_ids' => __('Semua periode yang digabung harus berasal dari WO dan Part yang sama.'),
                    ]);
                }

                if ((float) $row->qty_good <= 0) {
                    abort(404, __('Tidak ada kuantitas untuk jenis label ini.'));
                }

                if ($row->label_status === ProductionResult::LABEL_DELIVERED) {
                    throw ValidationException::withMessages([
                        'result_ids' => __('Label yang sudah diantar tidak dapat digabung ulang.'),
                    ]);
                }

                $rowSourceIds = collect($row->label_source_result_ids ?? [])
                    ->map(fn ($id): int => (int) $id)
                    ->filter(fn (int $id): bool => $id > 0);
                if ($row->label_carry_over_source_id) {
                    $rowSourceIds->push((int) $row->label_carry_over_source_id);
                }

                // Saat periode sudah dicetak sebagian dengan sisa tunda, penggabungan
                // dengan periode lain hanya mengambil sisa yang belum tercetak agar
                // kotak penuh yang sudah berlabel tidak tercetak ulang.
                if ($isMultiSelect
                    && $row->label_status === ProductionResult::LABEL_PRINTED
                    && (float) ($row->label_carried_over_qty ?? 0) > 0) {
                    $baseQty += (float) $row->label_carried_over_qty;
                } else {
                    $baseQty += (float) $row->qty_good;

                    $absorbedAlreadySelected = $rowSourceIds
                        ->reject(fn (int $id): bool => $id === (int) $row->id)
                        ->intersect($selectedIds)
                        ->isNotEmpty();

                    if (! $absorbedAlreadySelected) {
                        $baseQty += (float) ($row->label_carry_over_qty_in ?? 0.0);
                    }
                }

                foreach ($rowSourceIds as $sid) {
                    $sourceIds[] = $sid;
                }
                $sourceIds[] = (int) $row->id;
            }

            // Serap sisa carry-over yang tertunda dari periode sebelum baris terawal yang dipilih.
            $minSelectedId = (int) $first->id;
            $priorCarryOvers = ProductionResult::query()
                ->where('work_order_id', $first->work_order_id)
                ->where('parent_part_id', $first->parent_part_id)
                ->where('id', '<', $minSelectedId)
                ->whereNotIn('id', $selectedIds)
                ->where('label_carried_over_qty', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $carryOverInFromPrior = 0.0;
            $latestPriorSourceId = null;

            foreach ($priorCarryOvers as $prior) {
                $carryOverInFromPrior += (float) $prior->label_carried_over_qty;
                $latestPriorSourceId = (int) $prior->id;

                foreach ($prior->label_source_result_ids ?? [] as $sid) {
                    $sourceIds[] = (int) $sid;
                }
                $sourceIds[] = (int) $prior->id;
            }

            $sourceIds = array_values(array_unique(array_filter($sourceIds)));
            sort($sourceIds);

            $effectiveQty = round($baseQty + $carryOverInFromPrior, 4);
            $packingQty = $packingQtyInput > 0 ? $packingQtyInput : $effectiveQty;

            $fullPacks = $packingQty > 0 ? (int) floor($effectiveQty / $packingQty) : 0;
            $remainder = $packingQty > 0 ? round(fmod($effectiveQty, $packingQty), 4) : 0.0;

            // Saat seluruh kuantitas ditunda karena belum memenuhi 1 kemasan penuh,
            // simpan akumulasinya sebagai carry-over tanpa mencetak label pecahan.
            if ($deferRemainder && $fullPacks === 0 && $remainder > 0 && ($forceDeferAllWhenZeroFullPacks || $packingQty > $effectiveQty)) {
                $absorbedToAnchor = round(
                    $carryOverInFromPrior
                    + ($isMultiSelect ? ($effectiveQty - $carryOverInFromPrior - (float) $anchor->qty_good) : (float) ($anchor->label_carry_over_qty_in ?? 0.0)),
                    4,
                );

                foreach ($priorCarryOvers as $prior) {
                    $prior->update([
                        'label_carried_over_qty' => 0,
                        'label_status' => $prior->label_status === ProductionResult::LABEL_PENDING
                            ? ProductionResult::LABEL_PRINTED
                            : $prior->label_status,
                    ]);
                }

                foreach ($results as $row) {
                    if ((int) $row->id !== (int) $anchor->id) {
                        $row->update([
                            'label_carried_over_qty' => 0,
                            'label_status' => $row->label_status === ProductionResult::LABEL_PENDING
                                ? ProductionResult::LABEL_PRINTED
                                : $row->label_status,
                        ]);
                    }
                }

                $anchor->update([
                    'label_carried_over_qty' => $effectiveQty,
                    'label_carry_over_source_id' => $latestPriorSourceId
                        ?? ($isMultiSelect ? (int) $results->slice(-2, 1)->first()?->id : $anchor->label_carry_over_source_id),
                    'label_carry_over_qty_in' => max(0.0, $absorbedToAnchor),
                    'label_source_result_ids' => $sourceIds,
                ]);

                return [
                    'results' => $results,
                    'anchor' => $anchor->fresh(),
                    'source_ids' => $sourceIds,
                    'effective_qty' => $effectiveQty,
                    'label_sheets' => [],
                    'deferred_only' => true,
                ];
            }

            $labelSheets = $this->buildLabelSheets($effectiveQty, $packingQty, $packingType, $deferRemainder);

            foreach ($priorCarryOvers as $prior) {
                $prior->update([
                    'label_carried_over_qty' => 0,
                    'label_status' => $prior->label_status === ProductionResult::LABEL_PENDING
                        ? ProductionResult::LABEL_PRINTED
                        : $prior->label_status,
                ]);
            }

            foreach ($results as $row) {
                if ((int) $row->id === (int) $anchor->id) {
                    continue;
                }

                $row->update([
                    'label_carried_over_qty' => 0,
                    'label_status' => $row->label_status === ProductionResult::LABEL_PENDING
                        ? ProductionResult::LABEL_PRINTED
                        : $row->label_status,
                ]);
            }

            $existingIn = (float) ($anchor->label_carry_over_qty_in ?? 0.0);
            $anchorAbsorbedIn = $isMultiSelect
                ? max(0.0, round($effectiveQty - (float) $anchor->qty_good, 4))
                : round($existingIn + $carryOverInFromPrior, 4);

            $anchor->update([
                'label_carried_over_qty' => ($deferRemainder && $remainder > 0) ? $remainder : 0,
                'label_carry_over_source_id' => $latestPriorSourceId
                    ?? ($isMultiSelect ? (int) $results->slice(-2, 1)->first()?->id : $anchor->label_carry_over_source_id),
                'label_carry_over_qty_in' => $anchorAbsorbedIn,
                'label_source_result_ids' => $sourceIds,
                'label_status' => $anchor->label_status === ProductionResult::LABEL_PENDING
                    ? ProductionResult::LABEL_PRINTED
                    : $anchor->label_status,
            ]);

            return [
                'results' => $results->map->fresh(),
                'anchor' => $anchor->fresh(),
                'source_ids' => $sourceIds,
                'effective_qty' => $effectiveQty,
                'label_sheets' => $labelSheets,
                'deferred_only' => false,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildLabelSheets(float $effectiveQty, float $packingQty, string $packingType, bool $deferRemainder): array
    {
        $labelSheets = [];
        if ($packingQty > 0) {
            $fullPacks = (int) floor($effectiveQty / $packingQty);
            $remainder = round(fmod($effectiveQty, $packingQty), 4);
            $totalLabels = ($deferRemainder && $remainder > 0)
                ? max(1, $fullPacks)
                : ($fullPacks + ($remainder > 0 ? 1 : 0));

            for ($i = 1; $i <= $fullPacks; $i++) {
                $labelSheets[] = [
                    'label_number' => $i,
                    'total_labels' => $totalLabels,
                    'qty' => $packingQty,
                    'packing_type' => $packingType,
                    'is_remainder' => false,
                ];
            }

            if (! $deferRemainder && $remainder > 0) {
                $labelSheets[] = [
                    'label_number' => count($labelSheets) + 1,
                    'total_labels' => $totalLabels,
                    'qty' => $remainder,
                    'packing_type' => $packingType,
                    'is_remainder' => true,
                ];
            }

            if ($labelSheets === []) {
                $labelSheets[] = [
                    'label_number' => 1,
                    'total_labels' => 1,
                    'qty' => $effectiveQty,
                    'packing_type' => $packingType,
                    'is_remainder' => false,
                ];
            }
        } else {
            $labelSheets[] = [
                'label_number' => 1,
                'total_labels' => 1,
                'qty' => $effectiveQty,
                'packing_type' => $packingType,
                'is_remainder' => false,
            ];
        }

        return $labelSheets;
    }

    /**
     * @param  Collection<int, ProductionResult>  $results
     * @param  list<int>  $sourceIds
     * @param  list<array<string, mixed>>  $labelSheets
     */
    private function renderLabelView(
        Collection $results,
        array $sourceIds,
        string $kind,
        float $effectiveQty,
        array $labelSheets,
        string $packingType,
        string $selectedOperatorName,
    ) {
        $results = EloquentCollection::make($results->filter()->all());
        $results->load([
            'workOrder.part:id,part_number,part_name',
            'workOrder.items:id,work_order_id,parent_part_id,process_id,sequence,child_part_id',
            'parentPart:id,part_number,part_name,model,size,part_type_id',
            'parentPart.partType:id,code',
            'process:id,process_name',
            'machine:id,machine_code,machine_name',
            'reporter:id,name',
        ]);

        $anchor = $results->last();
        $first = $results->first();

        // Proses terakhir menghasilkan barang jadi, jadi labelnya label FG —
        // bukan label WIP.
        $isFinishedGood = strtoupper((string) $anchor->parentPart?->partType?->code) === 'FG'
            || (int) $anchor->parent_part_id === (int) $anchor->workOrder?->part_id;

        $uniqueStepParentIds = collect($anchor->workOrder?->items ?? [])
            ->whereNotNull('parent_part_id')
            ->sortBy('sequence')
            ->pluck('parent_part_id')
            ->unique()
            ->values();
        $stepIndex = $uniqueStepParentIds->search((int) $anchor->parent_part_id);
        $stepFraction = ($stepIndex !== false && $uniqueStepParentIds->count() > 0)
            ? ($stepIndex + 1).'/'.$uniqueStepParentIds->count()
            : null;

        $provenanceIds = $sourceIds !== [] ? $sourceIds : $results->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Asal bahan: label hanya mencantumkan jejak material UTAMA, bukan
        // semua material penunjang (mis. OPP tape).
        $consumptions = WorkOrderConsumption::query()
            ->whereIn('production_result_id', $provenanceIds)
            ->with(['workOrderItem.childPart:id,part_number,part_name'])
            ->get();

        $mainItem = $consumptions
            ->pluck('workOrderItem')
            ->filter()
            ->unique('id')
            ->reject(fn (WorkOrderItem $item): bool => ReleaseContextService::isAuxiliaryItem($item))
            ->sortBy([['sequence', 'asc'], ['id', 'asc']])
            ->first();

        $mainConsumptions = $mainItem !== null
            ? $consumptions->filter(fn (WorkOrderConsumption $c): bool => (int) $c->work_order_item_id === (int) $mainItem->id
                || ($mainItem->child_part_id !== null && (int) $c->workOrderItem?->child_part_id === (int) $mainItem->child_part_id))
            : $consumptions;

        $consumedInvoices = $mainConsumptions->pluck('invoice_no')->filter()->unique()->values();
        $consumedTags = $mainConsumptions->pluck('source_tag')->filter()->unique()->values();

        $invoiceLabel = match (true) {
            $consumedInvoices->isEmpty() => '-',
            $consumedInvoices->count() === 1 => (string) $consumedInvoices->first(),
            default => $consumedInvoices->implode(', '),
        };

        $supplierLabel = $mainConsumptions->pluck('supplier_name')->filter()->unique()->implode(', ');

        $tagSeq = ProductionResult::query()
            ->where('work_order_id', $anchor->work_order_id)
            ->where('parent_part_id', $anchor->parent_part_id)
            ->where('id', '<=', $anchor->id)
            ->count() ?: 1;

        $tagNo = $consumedTags->isNotEmpty()
            ? $consumedTags->implode(', ')
            : (string) $tagSeq;

        $monthBox = str_pad((string) (($anchor->result_date ?? now())->format('m')), 2, '0', STR_PAD_LEFT);

        $operatorName = $selectedOperatorName !== ''
            ? $selectedOperatorName
            : ($anchor->reporter?->name ?? '-');

        $dates = $results->pluck('result_date')->filter()->map(fn ($d) => $d->toDateString())->unique()->sort()->values();
        $dateDisplay = match (true) {
            $dates->isEmpty() => null,
            $dates->count() === 1 => $dates->first(),
            default => $dates->first().' ~ '.$dates->last(),
        };

        $shifts = $results->pluck('shift')->filter()->unique()->values();
        $shiftDisplay = $shifts->isNotEmpty() ? $shifts->implode(', ') : null;

        $periodCount = max(count($provenanceIds), $results->count());

        $qrPayload = [
            'type' => $isFinishedGood ? 'fg' : 'wip',
            'wo_id' => (int) $anchor->work_order_id,
            'part_id' => (int) $anchor->parent_part_id,
            'result_id' => (int) $anchor->id,
            'kind' => $kind,
        ];
        if (count($provenanceIds) > 1) {
            $qrPayload['result_ids'] = $provenanceIds;
        }

        $labelSheets = array_map(function (array $sheet) use ($qrPayload): array {
            $sheetPayload = $qrPayload + [
                'qty' => round((float) ($sheet['qty'] ?? 0), 4),
                'label_no' => (int) ($sheet['label_number'] ?? 1),
                'total_labels' => (int) ($sheet['total_labels'] ?? 1),
            ];
            $sheet['qr'] = QrSvg::make((string) json_encode($sheetPayload), 340, 0);

            return $sheet;
        }, $labelSheets);

        $view = $isFinishedGood ? 'production.labels.fg' : 'production.labels.wip';

        return view($view, [
            'kind' => $kind,
            'isFinishedGood' => $isFinishedGood,
            'qty' => $effectiveQty,
            'labelSheets' => $labelSheets,
            'packingType' => $packingType,
            'uom' => $anchor->uom ?: 'EA',
            'woNo' => $anchor->workOrder?->wo_no,
            'fgPartName' => $anchor->workOrder?->part?->part_name ?? $anchor->parentPart?->part_name,
            'partNumber' => $anchor->parentPart?->part_number,
            'partName' => $anchor->parentPart?->part_name,
            'model' => $anchor->parentPart?->model,
            'size' => $anchor->parentPart?->size,
            'processName' => $anchor->process?->process_name ?? $anchor->parentPart?->part_name,
            'stepFraction' => $stepFraction,
            'invoiceNo' => $invoiceLabel,
            'supplierName' => $supplierLabel !== '' ? $supplierLabel : null,
            'invoiceCount' => $consumedInvoices->count(),
            'tagNo' => $tagNo,
            'operatorName' => $operatorName,
            'foremanName' => '-',
            'monthBox' => $monthBox,
            'machineName' => $anchor->machine?->machine_name,
            'shift' => $shiftDisplay,
            'periodStart' => (string) ($first->period_start ?? ''),
            'periodEnd' => (string) ($anchor->period_end ?? ''),
            'periodCount' => $periodCount,
            'resultDate' => $dateDisplay,
            'isBackfilled' => $results->contains(fn (ProductionResult $r): bool => (bool) $r->is_backfilled),
            'qr' => QrSvg::make((string) json_encode($qrPayload), 340, 0),
        ]);
    }
}
