<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { ref, computed, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import Modal from '@/Components/Modal.vue';
import { formatDate, formatPeriod } from '@/utils/date';

const { t, locale } = useI18n();

interface LabelRow {
    id: number;
    work_order_id: number;
    wo_no: string | null;
    part_id: number;
    part_number: string | null;
    part_name: string | null;
    model: string | null;
    is_fg: boolean;
    machine_name: string | null;
    result_date?: string | null;
    shift: string | null;
    period_label: string;
    is_backfilled: boolean;
    qty_good: number;
    qty_reject: number;
    label_carried_over_qty?: number;
    carry_over_in?: number;
    carry_over_source_id?: number | null;
    carry_over_source_ids?: number[];
    uom: string | null;
    label_status: string;
    reporter_id?: number | null;
    reporter_name?: string | null;
}

const props = defineProps<{
    rows: LabelRow[];
    filters: {
        date?: string;
        from?: string;
        to?: string;
        status?: string;
        part_type?: string;
        search?: string;
    };
    statuses: string[];
    operators?: Array<{ id: number; name: string }>;
    timezone?: string;
}>();

const from = ref(props.filters.from ?? props.filters.date ?? '');
const to = ref(props.filters.to ?? props.filters.date ?? '');
const status = ref(props.filters.status ?? '');
const partType = ref(props.filters.part_type ?? '');
const search = ref(props.filters.search ?? '');

let timer: ReturnType<typeof setTimeout> | undefined;
watch([from, to, status, partType, search], () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        router.get(route('production-labels.index'), {
            from: from.value || undefined,
            to: to.value || undefined,
            status: status.value || undefined,
            part_type: partType.value || undefined,
            search: search.value.trim() || undefined,
        }, { preserveState: true, replace: true });
    }, 300);
});

const fmt = (n: number | null | undefined) =>
    n == null ? '—' : Number(n).toLocaleString(locale.value, { maximumFractionDigits: 4 });

const canPrint = (row: LabelRow) => row.label_status === 'pending' || row.label_status === 'printed';
const canDeliver = (row: LabelRow) => row.label_status === 'printed';
const canSelectRow = (row: LabelRow) => canPrint(row) && row.qty_good > 0;

// Multi-periode selection (harus berasal dari WO & Part yang sama)
const selectedIds = ref<number[]>([]);

watch(() => props.rows, (newRows) => {
    const validIds = new Set(newRows.filter(canSelectRow).map((r) => r.id));
    selectedIds.value = selectedIds.value.filter((id) => validIds.has(id));
});

const selectedRows = computed(() => {
    const idSet = new Set(selectedIds.value);
    return props.rows.filter((r) => idSet.has(r.id));
});

const activeGroupKey = computed(() => {
    const first = selectedRows.value[0];
    if (!first) return null;
    return `${first.work_order_id}|${first.part_id}`;
});

function rowGroupKey(row: LabelRow): string {
    return `${row.work_order_id}|${row.part_id}`;
}

function isRowSelectableWithCurrent(row: LabelRow): boolean {
    if (!canSelectRow(row)) return false;
    if (activeGroupKey.value === null) return true;
    return rowGroupKey(row) === activeGroupKey.value;
}

function toggleRowSelection(row: LabelRow): void {
    if (!isRowSelectableWithCurrent(row)) return;
    if (selectedIds.value.includes(row.id)) {
        selectedIds.value = selectedIds.value.filter((id) => id !== row.id);
    } else {
        selectedIds.value = [...selectedIds.value, row.id];
    }
}

function clearSelection(): void {
    selectedIds.value = [];
}

const sameGroupEligibleRows = computed(() => {
    const eligible = props.rows.filter(canSelectRow);
    if (eligible.length === 0) return [];
    const targetKey = activeGroupKey.value ?? rowGroupKey(eligible[0]);
    const uniqueGroups = new Set(eligible.map(rowGroupKey));
    if (activeGroupKey.value === null && uniqueGroups.size > 1) return [];
    return eligible.filter((r) => rowGroupKey(r) === targetKey);
});

const allSameGroupSelected = computed(() =>
    sameGroupEligibleRows.value.length > 0
    && sameGroupEligibleRows.value.every((r) => selectedIds.value.includes(r.id)),
);

function toggleSelectGroup(): void {
    if (sameGroupEligibleRows.value.length === 0) return;
    if (allSameGroupSelected.value) {
        selectedIds.value = [];
    } else {
        selectedIds.value = sameGroupEligibleRows.value.map((r) => r.id);
    }
}

function computeCombinedQty(targetRows: LabelRow[]): number {
    if (targetRows.length === 0) return 0;
    if (targetRows.length === 1) {
        const row = targetRows[0];
        return Math.round(((row.qty_good ?? 0) + (row.carry_over_in ?? 0)) * 10000) / 10000;
    }

    const idSet = new Set(targetRows.map((r) => r.id));
    let total = 0;

    for (const row of targetRows) {
        if (row.label_status === 'printed' && (row.label_carried_over_qty ?? 0) > 0) {
            total += row.label_carried_over_qty ?? 0;
            continue;
        }

        total += row.qty_good ?? 0;

        const sourceOverlap = (row.carry_over_source_id != null && idSet.has(row.carry_over_source_id))
            || (row.carry_over_source_ids ?? []).some((sid) => sid !== row.id && idSet.has(sid));

        if (!sourceOverlap) {
            total += row.carry_over_in ?? 0;
        }
    }

    return Math.round(total * 10000) / 10000;
}

const selectedBatchTotal = computed(() => computeCombinedQty(selectedRows.value));
const selectedBatchUom = computed(() => selectedRows.value[0]?.uom ?? 'PCS');

// Modal Packaging
const showPackagingModal = ref(false);
const modalRows = ref<LabelRow[]>([]);
const packingType = ref<'BOX' | 'TROLI' | 'PALLET'>('BOX');
const packingQty = ref<number | ''>(100);
const includeRemainder = ref(true);
const deferring = ref(false);

const selectedOperatorName = ref('');
const operatorSearch = ref('');
const showOperatorList = ref(false);

const filteredOperators = computed(() => {
    const q = operatorSearch.value.trim().toLowerCase();
    const list = props.operators ?? [];
    if (!q) return list;
    return list.filter((op) => op.name.toLowerCase().includes(q));
});

function selectOperator(name: string) {
    selectedOperatorName.value = name;
    operatorSearch.value = '';
    showOperatorList.value = false;
}

function openPackagingModalForRows(targetRows: LabelRow[]) {
    if (targetRows.length === 0) return;
    const sorted = [...targetRows].sort((a, b) => a.id - b.id);
    modalRows.value = sorted;
    packingType.value = 'BOX';
    packingQty.value = 100;
    includeRemainder.value = true;
    const anchor = sorted[sorted.length - 1];
    selectedOperatorName.value = anchor.reporter_name ?? (props.operators?.[0]?.name ?? '');
    operatorSearch.value = '';
    showOperatorList.value = false;
    showPackagingModal.value = true;
}

function openPackagingModal(row: LabelRow) {
    if (selectedIds.value.length > 1 && selectedIds.value.includes(row.id)) {
        openBatchPackagingModal();
        return;
    }

    openPackagingModalForRows([row]);
}

function openBatchPackagingModal() {
    if (selectedRows.value.length === 0) return;
    openPackagingModalForRows(selectedRows.value);
}

const primaryModalRow = computed(() => modalRows.value[modalRows.value.length - 1] ?? null);
const selectedUom = computed(() => primaryModalRow.value?.uom ?? 'PCS');

const totalQtyToPack = computed(() => computeCombinedQty(modalRows.value));

const packCalculations = computed(() => {
    const total = totalQtyToPack.value;
    const capacity = Number(packingQty.value) > 0 ? Number(packingQty.value) : 1;
    const fullPacks = Math.floor(total / capacity);
    const remainder = Math.round((total % capacity) * 10000) / 10000;
    const deferOnly = !includeRemainder.value && fullPacks === 0 && remainder > 0;
    const totalLabels = deferOnly ? 0 : Math.max(1, fullPacks + (remainder > 0 && includeRemainder.value ? 1 : 0));

    return {
        fullPacks,
        capacity,
        remainder,
        deferOnly,
        totalLabels,
    };
});

function confirmPrintGood() {
    if (modalRows.value.length === 0) return;

    const capacity = Number(packingQty.value) > 0 ? Number(packingQty.value) : totalQtyToPack.value;
    const defer = !includeRemainder.value && packCalculations.value.remainder > 0;

    if (packCalculations.value.deferOnly) {
        deferring.value = true;
        router.post(route('production-labels.defer'), {
            result_ids: modalRows.value.map((r) => r.id),
            packing_type: packingType.value,
            packing_qty: capacity,
        }, {
            preserveScroll: true,
            onFinish: () => {
                deferring.value = false;
            },
            onSuccess: () => {
                showPackagingModal.value = false;
                selectedIds.value = [];
            },
        });
        return;
    }

    const commonParams = {
        packing_type: packingType.value,
        packing_qty: capacity,
        defer_remainder: defer,
        remainder_qty: packCalculations.value.remainder,
        operator_name: selectedOperatorName.value || undefined,
    };

    const url = modalRows.value.length === 1
        ? route('production-labels.print', {
            result: modalRows.value[0].id,
            kind: 'good',
            ...commonParams,
        })
        : route('production-labels.print-batch', {
            result_ids: modalRows.value.map((r) => r.id).join(','),
            ...commonParams,
        });

    window.open(url, '_blank', 'noopener');
    showPackagingModal.value = false;
    selectedIds.value = [];
    setTimeout(() => router.reload({ only: ['rows'] }), 800);
}

function printNgDirect(row: LabelRow) {
    window.open(route('production-labels.print', [row.id, 'ng']), '_blank', 'noopener');
    setTimeout(() => router.reload({ only: ['rows'] }), 800);
}

const hasNgRows = computed(() => props.rows.some((r) => r.qty_reject > 0));

function printAccumulatedNg() {
    const url = route('production-labels.print-accumulated-ng', {
        from: from.value || undefined,
        to: to.value || undefined,
    });
    window.open(url, '_blank', 'noopener');
}

function deliver(row: LabelRow) {
    router.post(route('production-labels.deliver', row.id), {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('production.labelQueue')" />
    <AppLayout>
        <BackButton :href="route('production-data')" class="mb-4" />

        <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('production.labelQueue') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('production.labelQueueDescription') }}</p>
            </div>
            <div class="flex items-center gap-2">
                <button
                    v-if="hasNgRows"
                    type="button"
                    class="rounded-md border border-danger px-3 py-1.5 text-xs font-semibold text-danger transition hover:bg-danger/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-danger"
                    @click="printAccumulatedNg"
                >
                    {{ t('production.printAccumulatedNg') }}
                </button>
            </div>
        </div>

        <div class="mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-borderline bg-surface p-3">
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('production.periodFrom') }}</label>
                <input v-model="from" type="date" :aria-label="t('production.periodFrom')" class="rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary" />
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('production.periodTo') }}</label>
                <input v-model="to" type="date" :aria-label="t('production.periodTo')" class="rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary" />
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('production.partTypeFilter') }}</label>
                <select v-model="partType" :aria-label="t('production.partTypeFilter')" class="rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary sm:w-44">
                    <option value="">{{ t('production.allPartTypes') }}</option>
                    <option value="FG">{{ t('production.finishedGood') }}</option>
                    <option value="WIP">{{ t('production.wipPart') }}</option>
                </select>
            </div>
            <div>
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('production.labelStatus') }}</label>
                <select v-model="status" :aria-label="t('production.labelStatus')" class="rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary sm:w-44">
                    <option value="">{{ t('production.allStatuses') }}</option>
                    <option v-for="s in statuses" :key="s" :value="s">{{ t(`production.label_${s}`) }}</option>
                </select>
            </div>
            <div class="min-w-[200px] flex-1">
                <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('production.search') }}</label>
                <input
                    v-model="search"
                    type="search"
                    :placeholder="t('production.searchWoOrPart')"
                    :aria-label="t('production.searchWoOrPart')"
                    class="w-full rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary"
                />
            </div>
            <span class="ml-auto text-sm text-ink-secondary">
                <span class="font-semibold text-ink-primary">{{ rows.length }}</span> {{ t('production.wipRows') }}
            </span>
        </div>

        <!-- Bar aksi gabungan multi-periode -->
        <div
            v-if="selectedRows.length > 0"
            class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-primary/40 bg-primary-light px-4 py-3"
        >
            <div class="flex flex-wrap items-center gap-2 text-sm text-ink-primary">
                <span class="rounded-full bg-primary px-2.5 py-0.5 text-xs font-bold text-white">
                    {{ t('production.selectedPeriodsSummary', { count: selectedRows.length }) }}
                </span>
                <span class="font-semibold">{{ selectedRows[0].wo_no }}</span>
                <span>· {{ selectedRows[0].part_number }}</span>
                <span v-if="selectedRows[0].model" class="text-ink-secondary">({{ selectedRows[0].model }})</span>
                <span class="text-xs text-ink-secondary">— {{ t('production.mixedBatchWarning') }}</span>
            </div>
            <div class="flex items-center gap-2">
                <button
                    type="button"
                    class="rounded-md border border-borderline bg-surface px-3 py-1.5 text-xs font-medium text-ink-secondary transition hover:bg-background"
                    @click="clearSelection"
                >
                    {{ t('production.clearSelection') }}
                </button>
                <button
                    type="button"
                    class="rounded-md bg-primary px-3.5 py-1.5 text-xs font-semibold text-white transition hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    @click="openBatchPackagingModal"
                >
                    {{ t('production.mergeAndPrintGood', { count: selectedRows.length, qty: fmt(selectedBatchTotal), uom: selectedBatchUom }) }}
                </button>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border border-borderline bg-surface">
            <table class="min-w-full divide-y divide-borderline text-sm">
                <thead class="bg-background">
                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                        <th scope="col" class="w-10 px-3 py-3 text-center">
                            <input
                                v-if="sameGroupEligibleRows.length > 1"
                                type="checkbox"
                                :checked="allSameGroupSelected"
                                :aria-label="t('production.selectedPeriodsSummary', { count: sameGroupEligibleRows.length })"
                                class="h-4 w-4 rounded border-borderline text-primary focus:ring-primary"
                                @change="toggleSelectGroup"
                            />
                        </th>
                        <th scope="col" class="px-4 py-3">{{ t('production.shift') }}</th>
                        <th scope="col" class="px-4 py-3">{{ t('production.period') }}</th>
                        <th scope="col" class="px-4 py-3">{{ t('production.machine') }}</th>
                        <th scope="col" class="px-4 py-3">{{ t('production.woNo') }}</th>
                        <th scope="col" class="px-4 py-3">{{ t('production.part') }}</th>
                        <th scope="col" class="px-4 py-3">{{ t('master.model') }}</th>
                        <th scope="col" class="px-4 py-3 text-right">{{ t('production.good') }}</th>
                        <th scope="col" class="px-4 py-3 text-right">{{ t('production.reject') }}</th>
                        <th scope="col" class="px-4 py-3">{{ t('production.labelStatus') }}</th>
                        <th scope="col" class="px-4 py-3 text-right">{{ t('production.actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-borderline">
                    <tr
                        v-for="row in rows"
                        :key="row.id"
                        class="hover:bg-primary-light/40"
                        :class="selectedIds.includes(row.id) ? 'bg-primary-light/30' : ''"
                    >
                        <td class="px-3 py-3 text-center">
                            <input
                                type="checkbox"
                                :checked="selectedIds.includes(row.id)"
                                :disabled="!isRowSelectableWithCurrent(row)"
                                :aria-label="`${row.wo_no ?? ''} ${row.part_number ?? ''} ${row.period_label}`"
                                class="h-4 w-4 rounded border-borderline text-primary focus:ring-primary disabled:cursor-not-allowed disabled:opacity-35"
                                @change="toggleRowSelection(row)"
                            />
                        </td>
                        <td class="px-4 py-3 text-ink-primary">{{ row.shift ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="tabular-nums font-medium text-ink-primary">{{ formatPeriod(row.period_label) }}</div>
                            <div v-if="row.result_date" class="text-[11px] tabular-nums text-ink-secondary">
                                {{ formatDate(row.result_date) }}
                            </div>
                            <span v-if="row.is_backfilled" class="mt-1 inline-flex rounded bg-warning/15 px-1.5 py-0.5 text-[11px] font-semibold text-warning-ink">
                                {{ t('production.backfilled') }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-ink-secondary">{{ row.machine_name ?? '—' }}</td>
                        <td class="px-4 py-3 font-medium text-ink-primary">{{ row.wo_no ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-1.5 text-ink-primary">
                                <span>{{ row.part_number ?? '—' }}</span>
                                <span
                                    class="rounded px-1.5 py-0.5 text-[10px] font-bold uppercase"
                                    :class="row.is_fg ? 'bg-success/15 text-success-ink' : 'bg-primary/10 text-primary'"
                                >
                                    {{ row.is_fg ? t('production.finishedGood') : t('production.wipPart') }}
                                </span>
                            </div>
                            <div class="text-xs text-ink-secondary">{{ row.part_name ?? '' }}</div>
                        </td>
                        <td class="px-4 py-3 text-ink-secondary">{{ row.model || '—' }}</td>
                        <td class="px-4 py-3 text-right tabular-nums text-success">
                            {{ fmt(row.qty_good) }}
                            <div v-if="(row.carry_over_in ?? 0) > 0" class="text-[11px] font-normal text-ink-secondary">
                                {{ t('production.carryOverAdded', { qty: fmt(row.carry_over_in) }) }}
                            </div>
                            <div v-if="(row.label_carried_over_qty ?? 0) > 0" class="text-[11px] font-medium text-warning">
                                ({{ t('production.deferredBadge', { qty: fmt(row.label_carried_over_qty) }) }})
                            </div>
                        </td>
                        <td class="px-4 py-3 text-right tabular-nums text-danger">{{ fmt(row.qty_reject) }}</td>
                        <td class="px-4 py-3">
                            <StatusBadge :status="row.label_status">{{ t(`production.label_${row.label_status}`) }}</StatusBadge>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap justify-end gap-1.5">
                                <button
                                    type="button"
                                    :disabled="!canPrint(row) || row.qty_good <= 0 || (selectedIds.length > 1 && !selectedIds.includes(row.id))"
                                    class="rounded-md border border-primary px-2.5 py-1 text-xs font-semibold text-primary transition hover:bg-primary-light disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                    @click="openPackagingModal(row)"
                                >
                                    {{ selectedIds.length > 1 && selectedIds.includes(row.id)
                                        ? `${t('production.printGood')} (${selectedIds.length})`
                                        : t('production.printGood')
                                    }}
                                </button>
                                <button
                                    type="button"
                                    :disabled="!canPrint(row) || row.qty_reject <= 0"
                                    class="rounded-md border border-danger px-2.5 py-1 text-xs font-semibold text-danger transition hover:bg-danger/10 disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-danger"
                                    @click="printNgDirect(row)"
                                >
                                    {{ t('production.printNg') }}
                                </button>
                                <button
                                    type="button"
                                    :disabled="!canDeliver(row)"
                                    class="rounded-md border border-borderline px-2.5 py-1 text-xs font-semibold text-ink-secondary transition hover:bg-background disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                    @click="deliver(row)"
                                >
                                    {{ t('production.markDelivered') }}
                                </button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="rows.length === 0">
                        <td colspan="11" class="px-4 py-12 text-center text-sm text-ink-secondary">{{ t('production.labelQueueEmpty') }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Modal Pengaturan Kemasan & Cetak Label Multi-Container -->
        <Modal :show="showPackagingModal" @close="showPackagingModal = false" max-width="md">
            <div class="p-5" v-if="primaryModalRow">
                <h2 class="text-base font-bold text-ink-primary">{{ t('production.packagingModalTitle') }}</h2>
                <p class="mt-1 text-xs text-ink-secondary">
                    {{ primaryModalRow.wo_no }} · {{ primaryModalRow.part_number }}<span v-if="primaryModalRow.model"> · {{ primaryModalRow.model }}</span>
                    <span v-if="modalRows.length > 1"> · {{ t('production.selectedPeriodsSummary', { count: modalRows.length }) }}</span>
                    <span v-else-if="(primaryModalRow.carry_over_in ?? 0) > 0"> ({{ t('production.carryOverAdded', { qty: fmt(primaryModalRow.carry_over_in) }) }})</span>
                </p>

                <div class="mt-4 space-y-4">
                    <!-- Pilihan Operator (Searchable dari daftar User) -->
                    <div>
                        <div class="flex items-center justify-between">
                            <label class="block text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                                {{ t('production.operator') }}
                            </label>
                            <span v-if="selectedOperatorName" class="text-xs font-bold text-primary">
                                {{ selectedOperatorName }}
                            </span>
                        </div>
                        <div class="relative mt-1">
                            <input
                                v-model="operatorSearch"
                                type="text"
                                :placeholder="selectedOperatorName || t('production.searchOperator')"
                                :aria-label="t('production.operator')"
                                @focus="showOperatorList = true"
                                class="w-full rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary"
                            />
                            <div
                                v-if="showOperatorList"
                                class="absolute left-0 right-0 z-20 mt-1 max-h-48 overflow-y-auto rounded-lg border border-borderline bg-surface shadow-lg"
                            >
                                <button
                                    v-for="op in filteredOperators"
                                    :key="op.id"
                                    type="button"
                                    class="flex w-full items-center justify-between px-3 py-2 text-left text-xs font-medium text-ink-primary transition hover:bg-primary-light"
                                    @click="selectOperator(op.name)"
                                >
                                    <span>{{ op.name }}</span>
                                    <span v-if="selectedOperatorName === op.name" class="font-bold text-primary">✓</span>
                                </button>
                                <div v-if="filteredOperators.length === 0" class="px-3 py-3 text-center text-xs text-ink-secondary">
                                    {{ t('production.labelQueueEmpty') }}
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Dropdown Tipe Kemasan -->
                    <div>
                        <label class="block text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                            {{ t('production.packingType') }}
                        </label>
                        <select
                            v-model="packingType"
                            :aria-label="t('production.packingType')"
                            class="mt-1 w-full rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary"
                        >
                            <option value="BOX">{{ t('production.box') }}</option>
                            <option value="TROLI">{{ t('production.troli') }}</option>
                            <option value="PALLET">{{ t('production.pallet') }}</option>
                        </select>
                    </div>

                    <!-- Input Kapasitas Kemasan -->
                    <div>
                        <label class="block text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                            {{ t('production.packingQty', { uom: selectedUom }) }}
                        </label>
                        <input
                            v-model.number="packingQty"
                            type="number"
                            min="1"
                            :aria-label="t('production.packingQty', { uom: selectedUom })"
                            class="mt-1 w-full rounded-lg border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary"
                            placeholder="100"
                        />
                    </div>

                    <!-- Ringkasan Kalkulasi -->
                    <div class="space-y-1.5 rounded-lg border border-borderline bg-background p-3 text-xs">
                        <div class="flex justify-between font-semibold text-ink-primary">
                            <span>{{ t('production.packingTotalLabel') }}:</span>
                            <span>{{ fmt(totalQtyToPack) }} {{ selectedUom }}</span>
                        </div>
                        <div class="flex justify-between text-ink-secondary">
                            <span>{{ t('production.packingFullLabel') }}:</span>
                            <span>{{ packCalculations.fullPacks }} {{ packingType.toLowerCase() }} (@ {{ packCalculations.capacity }} {{ selectedUom }})</span>
                        </div>
                        <div v-if="packCalculations.remainder > 0" class="flex justify-between font-medium text-warning">
                            <span>{{ t('production.packingRemainderLabel') }}:</span>
                            <span>{{ fmt(packCalculations.remainder) }} {{ selectedUom }}</span>
                        </div>
                    </div>

                    <!-- Checkbox Sisa Ganjil -->
                    <div v-if="packCalculations.remainder > 0" class="rounded-lg border border-warning/30 bg-warning/5 p-3">
                        <label class="flex cursor-pointer items-start gap-2 text-xs text-ink-primary">
                            <input
                                type="checkbox"
                                v-model="includeRemainder"
                                class="mt-0.5 rounded border-borderline text-primary focus:ring-primary"
                            />
                            <span>
                                <span class="font-semibold" v-if="includeRemainder">
                                    {{ t('production.printRemainderNow', { qty: fmt(packCalculations.remainder), uom: selectedUom }) }}
                                </span>
                                <span class="font-semibold text-warning" v-else>
                                    {{ t('production.deferRemainder', { qty: fmt(packCalculations.remainder), uom: selectedUom }) }}
                                </span>
                            </span>
                        </label>
                    </div>

                    <!-- Notifikasi Jumlah Label / Defer Only -->
                    <div
                        class="rounded-lg px-3 py-2 text-center text-xs font-medium"
                        :class="packCalculations.deferOnly ? 'bg-warning/10 text-warning-ink' : 'bg-primary-light text-primary'"
                    >
                        {{ packCalculations.deferOnly
                            ? t('production.deferOnlyNotice', { qty: fmt(totalQtyToPack), uom: selectedUom })
                            : t('production.printSummaryNotice', { count: packCalculations.totalLabels })
                        }}
                    </div>
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded-md border border-borderline px-4 py-2 text-xs font-medium text-ink-secondary transition hover:bg-background"
                        @click="showPackagingModal = false"
                    >
                        {{ t('common.back') }}
                    </button>
                    <button
                        type="button"
                        :disabled="deferring"
                        class="rounded-md bg-primary px-4 py-2 text-xs font-semibold text-white transition hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-50"
                        @click="confirmPrintGood"
                    >
                        {{ packCalculations.deferOnly
                            ? t('production.saveDeferButton', { qty: fmt(totalQtyToPack), uom: selectedUom })
                            : t('production.printLabelsButton', { count: packCalculations.totalLabels })
                        }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
