<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ActionButton from '@/Components/ActionButton.vue';
import BackButton from '@/Components/BackButton.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { ForkliftInspection, ForkliftInspectionResult, Paginated } from '@/types';

const { t, locale } = useI18n();

const props = defineProps<{
    inspections: Paginated<ForkliftInspection>;
    filters: {
        search: string;
        date_from: string;
        date_to: string;
        forklift_id: string;
        operator_id: string;
        shift: string;
        overall_result: string;
    };
    forklifts: Array<{ id: number; code: string; name: string }>;
    operators: Array<{ id: number; sio_number: string; user?: { id: number; name: string } | null }>;
    shifts: string[];
    results: string[];
}>();

const filterState = reactive({
    search: props.filters.search ?? '',
    date_from: props.filters.date_from ?? '',
    date_to: props.filters.date_to ?? '',
    forklift_id: props.filters.forklift_id ?? '',
    operator_id: props.filters.operator_id ?? '',
    shift: props.filters.shift ?? '',
    overall_result: props.filters.overall_result ?? '',
});

function applyFilters() {
    router.get(route('forklift-inspections.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.date_from = '';
    filterState.date_to = '';
    filterState.forklift_id = '';
    filterState.operator_id = '';
    filterState.shift = '';
    filterState.overall_result = '';
    applyFilters();
}

const activeInspection = ref<ForkliftInspection | null>(null);

function itemPrompt(res: ForkliftInspectionResult): string {
    const item = res.checklist_item;
    if (!item) return '-';
    if (locale.value === 'en') return item.label_en;
    if (locale.value === 'ko') return item.label_ko;
    return item.label_id;
}

function formatDateTime(iso: string): string {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString([], {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    });
}
</script>

<template>
    <Head :title="t('forklift.inspectionsTitle')" />
    <AppLayout>
        <div class="mb-4">
            <BackButton :href="route('forklift-data')" />
        </div>

        <div class="mb-6">
            <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.inspectionsTitle') }}</h1>
            <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.inspectionsSubtitle') }}</p>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="applyFilters">
            <input v-model="filterState.search" type="text" :placeholder="t('forklift.search')" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none" />
            <input v-model="filterState.date_from" type="date" :aria-label="t('forklift.dateFrom')" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none" />
            <input v-model="filterState.date_to" type="date" :aria-label="t('forklift.dateTo')" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none" />
            <select v-model="filterState.forklift_id" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allUnits') }}</option>
                <option v-for="fl in forklifts" :key="fl.id" :value="String(fl.id)">{{ fl.code }} — {{ fl.name }}</option>
            </select>
            <select v-model="filterState.operator_id" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allOperators') }}</option>
                <option v-for="op in operators" :key="op.id" :value="String(op.id)">{{ op.user?.name ?? op.sio_number }}</option>
            </select>
            <select v-model="filterState.shift" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allShifts') }}</option>
                <option v-for="sh in shifts" :key="sh" :value="sh">{{ t('forklift.shiftLabel', { shift: sh }) }}</option>
            </select>
            <select v-model="filterState.overall_result" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allStatuses') }}</option>
                <option v-for="rs in results" :key="rs" :value="rs">{{ t('forklift.p2h_' + rs) }}</option>
            </select>
            <div class="flex gap-2">
                <button type="submit" class="min-h-[44px] flex-1 rounded-lg bg-primary px-3 text-sm font-semibold text-white hover:bg-primary-hover">
                    {{ t('forklift.applyFilter') }}
                </button>
                <button type="button" class="min-h-[44px] rounded-lg border border-borderline px-3 text-sm font-medium text-ink-secondary hover:bg-background" @click="resetFilters">
                    {{ t('forklift.resetFilter') }}
                </button>
            </div>
        </form>

        <div class="overflow-hidden rounded-xl border border-borderline bg-surface shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-borderline text-sm">
                    <thead class="bg-background text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                        <tr>
                            <th class="px-4 py-3">{{ t('forklift.inspectedAt') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.code') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.operatorName') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.shift') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.p2hResult') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.criticalNgCount') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.minorNgCount') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="inspections.data.length === 0">
                            <td colspan="8" class="px-4 py-10 text-center text-ink-secondary">{{ t('forklift.emptyInspections') }}</td>
                        </tr>
                        <tr v-for="insp in inspections.data" :key="insp.id" class="hover:bg-background/60">
                            <td class="whitespace-nowrap px-4 py-3 text-ink-primary">{{ formatDateTime(insp.inspected_at) }}</td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-ink-primary">{{ insp.forklift?.code ?? '-' }}</div>
                                <div class="text-xs text-ink-secondary">{{ insp.forklift?.name ?? '' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-ink-primary">{{ insp.operator?.user?.name ?? '-' }}</div>
                                <div class="text-xs text-ink-secondary">{{ insp.operator?.sio_number ?? '' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs text-ink-secondary">
                                <div>{{ insp.work_date }}</div>
                                <div>{{ t('forklift.shiftLabel', { shift: insp.shift }) }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="insp.overall_result">{{ t('forklift.p2h_' + insp.overall_result) }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-semibold" :class="insp.critical_ng_count > 0 ? 'text-danger' : 'text-ink-secondary'">
                                {{ insp.critical_ng_count }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-semibold" :class="insp.minor_ng_count > 0 ? 'text-warning' : 'text-ink-secondary'">
                                {{ insp.minor_ng_count }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <ActionButton variant="view" :label="t('forklift.detail')" @click="activeInspection = insp" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="inspections.links" />

        <Modal :show="activeInspection !== null" max-width="4xl" @close="activeInspection = null">
            <div v-if="activeInspection" class="p-6">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-bold text-ink-primary">
                        {{ t('forklift.inspectionDetailTitle', { code: activeInspection.forklift?.code ?? '-' }) }}
                    </h2>
                    <StatusBadge :status="activeInspection.overall_result">
                        {{ t('forklift.p2h_' + activeInspection.overall_result) }}
                    </StatusBadge>
                </div>
                <p class="mt-1 text-xs text-ink-secondary">
                    {{ activeInspection.operator?.user?.name ?? '-' }} · {{ formatDateTime(activeInspection.inspected_at) }}
                </p>

                <div class="mt-4 max-h-[60vh] overflow-y-auto rounded-lg border border-borderline">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background text-left text-xs font-semibold uppercase text-ink-secondary">
                            <tr>
                                <th class="px-3 py-2">{{ t('forklift.checklistItem') }}</th>
                                <th class="px-3 py-2">{{ t('forklift.severity') }}</th>
                                <th class="px-3 py-2">{{ t('forklift.itemStatus') }}</th>
                                <th class="px-3 py-2">{{ t('forklift.notes') }}</th>
                                <th class="px-3 py-2">{{ t('forklift.evidencePhoto') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline">
                            <tr v-for="res in activeInspection.results ?? []" :key="res.id">
                                <td class="px-3 py-2">
                                    <div class="font-medium text-ink-primary">{{ itemPrompt(res) }}</div>
                                    <div class="text-xs text-ink-secondary">{{ res.checklist_item?.code ?? '' }}</div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2">
                                    <StatusBadge :status="res.severity_snapshot">{{ t('forklift.severity_' + res.severity_snapshot) }}</StatusBadge>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2">
                                    <StatusBadge :status="res.status" uppercase>{{ res.status }}</StatusBadge>
                                </td>
                                <td class="px-3 py-2 text-ink-primary">{{ res.notes ?? '—' }}</td>
                                <td class="px-3 py-2">
                                    <a
                                        v-if="res.photo_path"
                                        :href="route('forklift-media.show', { type: 'inspection-result', id: res.id })"
                                        target="_blank"
                                        rel="noopener"
                                        class="inline-block"
                                    >
                                        <img
                                            :src="route('forklift-media.show', { type: 'inspection-result', id: res.id })"
                                            :alt="t('forklift.evidencePhoto')"
                                            class="h-14 w-14 rounded border border-borderline object-cover"
                                        />
                                    </a>
                                    <span v-else class="text-xs text-ink-secondary">—</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="mt-6 flex justify-end">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="activeInspection = null">
                        {{ t('forklift.close') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
