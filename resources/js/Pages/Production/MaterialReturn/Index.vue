<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import Pagination from '@/Components/Pagination.vue';
import type { Paginated } from '@/types';

interface ReturnRow {
    id: number;
    return_no: string;
    source_tag: string;
    result_tag: string | null;
    return_type: 'full' | 'partial';
    condition: 'ok' | 'ng';
    final_condition: 'ok' | 'ng' | null;
    qty: number;
    received_qty: number | null;
    uom: string;
    status: string;
    ng_reason: string | null;
    replacement_requested: boolean;
    replacement_fulfilled_qty: number;
    destination_location_code: string | null;
    requested_at: string | null;
    work_order?: { id: number; wo_no: string; status: string } | null;
    part?: { id: number; part_number: string; part_name: string; model: string | null } | null;
    requester?: { id: number; name: string } | null;
}

const props = defineProps<{
    returns: Paginated<ReturnRow>;
    summary: {
        pending_iqc: number;
        pending_warehouse: number;
        received_ok: number;
        received_ng: number;
        replacement_pending: number;
    };
    filters: {
        search: string;
        status: string;
        condition: string;
    };
    statuses: string[];
}>();

const { t } = useI18n();

const search = ref(props.filters.search);
const status = ref(props.filters.status);
const condition = ref(props.filters.condition);

let timer: ReturnType<typeof setTimeout> | null = null;
watch([search, status, condition], () => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => {
        router.get(
            route('material-returns.index'),
            {
                search: search.value || undefined,
                status: status.value || undefined,
                condition: condition.value || undefined,
            },
            { preserveState: true, replace: true },
        );
    }, 300);
});

function statusLabel(st: string): string {
    switch (st) {
        case 'pending_iqc':
            return t('materialReturn.statusPendingIqc');
        case 'pending_warehouse':
            return t('materialReturn.statusPendingWarehouse');
        case 'received_ok':
            return t('materialReturn.statusReceivedOk');
        case 'received_ng':
            return t('materialReturn.statusReceivedNg');
        case 'cancelled':
            return t('materialReturn.statusCancelled');
        default:
            return st;
    }
}

function statusBadgeClass(st: string): string {
    switch (st) {
        case 'pending_iqc':
            return 'bg-danger/10 text-danger';
        case 'pending_warehouse':
            return 'bg-warning/15 text-warning';
        case 'received_ok':
            return 'bg-success/15 text-success';
        case 'received_ng':
            return 'bg-danger/15 text-danger';
        default:
            return 'bg-borderline/40 text-ink-secondary';
    }
}
</script>

<template>
    <AppLayout>
        <Head :title="t('materialReturn.title')" />
        <BackButton :href="route('production-data')" class="mb-4" />

        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('materialReturn.title') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('materialReturn.subtitle') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Link
                    :href="route('stock-ng.index')"
                    class="inline-flex items-center rounded-lg border border-danger/40 bg-danger/5 px-3.5 py-2 text-sm font-medium text-danger hover:bg-danger/10"
                >
                    {{ t('materialReturn.stockNgTitle') }}
                </Link>
                <a
                    :href="route('material-returns.export', { search: search || undefined, status: status || undefined, condition: condition || undefined })"
                    class="inline-flex items-center rounded-lg bg-primary px-3.5 py-2 text-sm font-semibold text-white hover:bg-primary-hover"
                >
                    {{ t('materialReturn.exportExcel') }}
                </a>
            </div>
        </div>

        <div class="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div class="rounded-xl border border-borderline bg-surface p-4 shadow-sm">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('materialReturn.kpiPendingIqc') }}</div>
                <div class="mt-1 text-2xl font-bold tabular-nums text-danger">{{ summary.pending_iqc }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4 shadow-sm">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('materialReturn.kpiPendingWarehouse') }}</div>
                <div class="mt-1 text-2xl font-bold tabular-nums text-warning">{{ summary.pending_warehouse }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4 shadow-sm">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('materialReturn.kpiReceivedOk') }}</div>
                <div class="mt-1 text-2xl font-bold tabular-nums text-success">{{ summary.received_ok }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4 shadow-sm">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('materialReturn.kpiReceivedNg') }}</div>
                <div class="mt-1 text-2xl font-bold tabular-nums text-danger">{{ summary.received_ng }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4 shadow-sm">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('materialReturn.kpiReplacementPending') }}</div>
                <div class="mt-1 text-2xl font-bold tabular-nums text-info">{{ summary.replacement_pending }}</div>
            </div>
        </div>

        <div class="mb-4 flex flex-wrap gap-3 rounded-xl border border-borderline bg-surface p-3 shadow-sm">
            <input
                v-model="search"
                type="text"
                :placeholder="t('materialReturn.searchPlaceholder')"
                class="min-w-[240px] flex-1 rounded-lg border border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
            />
            <select
                v-model="status"
                class="rounded-lg border border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
            >
                <option value="">{{ t('materialReturn.allStatuses') }}</option>
                <option v-for="st in statuses" :key="st" :value="st">{{ statusLabel(st) }}</option>
            </select>
            <select
                v-model="condition"
                class="rounded-lg border border-borderline bg-background px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
            >
                <option value="">{{ t('materialReturn.allConditions') }}</option>
                <option value="ok">{{ t('materialReturn.conditionOk') }}</option>
                <option value="ng">{{ t('materialReturn.conditionNg') }}</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border border-borderline bg-surface shadow-sm">
            <table class="min-w-full divide-y divide-borderline text-sm">
                <thead class="bg-background/70 text-left text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                    <tr>
                        <th class="px-4 py-3">{{ t('materialReturn.colReturnNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colWoNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colPartNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colPartName') }}</th>
                        <th class="px-4 py-3">{{ t('master.model') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colTag') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('materialReturn.colQty') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colCondition') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colStatus') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colActions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-borderline bg-surface">
                    <tr v-if="returns.data.length === 0">
                        <td colspan="10" class="px-4 py-8 text-center text-ink-secondary">{{ t('materialReturn.emptyReturns') }}</td>
                    </tr>
                    <tr v-for="row in returns.data" :key="row.id" class="hover:bg-background/50">
                        <td class="whitespace-nowrap px-4 py-3 font-semibold text-ink-primary">
                            <div>{{ row.return_no }}</div>
                            <div class="text-xs font-normal text-ink-secondary">{{ row.requester?.name ?? '—' }}</div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-ink-primary">
                            <div>{{ row.work_order?.wo_no ?? '—' }}</div>
                            <span
                                v-if="row.replacement_requested"
                                class="mt-0.5 inline-block rounded bg-info/15 px-1.5 py-0.5 text-[11px] font-medium text-info"
                            >
                                {{ t('materialReturn.replacementBadge') }}: {{ row.replacement_fulfilled_qty }}/{{ row.qty }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 font-medium text-ink-primary">{{ row.part?.part_number ?? '—' }}</td>
                        <td class="px-4 py-3 text-ink-primary">{{ row.part?.part_name ?? '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-ink-secondary">{{ row.part?.model || '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-xs">
                            <div class="font-medium text-ink-primary">{{ row.source_tag }}</div>
                            <div v-if="row.result_tag && row.result_tag !== row.source_tag" class="font-semibold text-primary">
                                → {{ row.result_tag }}
                            </div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-ink-primary">
                            <div class="font-semibold">{{ row.received_qty ?? row.qty }} {{ row.uom }}</div>
                            <div class="text-xs text-ink-secondary">
                                {{ row.return_type === 'full' ? t('materialReturn.typeFull') : t('materialReturn.typePartial') }}
                            </div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold uppercase"
                                :class="row.condition === 'ng' ? 'bg-danger/15 text-danger' : 'bg-success/15 text-success'"
                            >
                                {{ row.condition }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="statusBadgeClass(row.status)">
                                {{ statusLabel(row.status) }}
                            </span>
                            <div v-if="row.destination_location_code" class="mt-0.5 text-xs text-ink-secondary">
                                {{ row.destination_location_code }}
                            </div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <div class="flex items-center gap-2 text-xs font-medium">
                                <Link :href="route('material-returns.show', row.id)" class="text-primary hover:underline">
                                    {{ t('materialReturn.viewDetail') }}
                                </Link>
                                <a :href="route('material-returns.print', row.id)" target="_blank" class="text-ink-secondary hover:text-ink-primary hover:underline">
                                    {{ t('materialReturn.printSlip') }}
                                </a>
                                <a
                                    v-if="row.status === 'received_ok' || row.status === 'received_ng'"
                                    :href="route('material-returns.label', row.id)"
                                    target="_blank"
                                    class="text-info hover:underline"
                                >
                                    {{ t('materialReturn.printLabel') }}
                                </a>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="returns.links" class="mt-4" />
    </AppLayout>
</template>
