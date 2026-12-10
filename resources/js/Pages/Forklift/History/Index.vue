<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ActionButton from '@/Components/ActionButton.vue';
import BackButton from '@/Components/BackButton.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { ForkliftUsageLog, Paginated } from '@/types';

const { t } = useI18n();

const props = defineProps<{
    logs: Paginated<ForkliftUsageLog>;
    filters: {
        search: string;
        date_from: string;
        date_to: string;
        forklift_id: string;
        operator_id: string;
        shift: string;
        activity_type: string;
        status: string;
    };
    forklifts: Array<{ id: number; code: string; name: string; power_type: string }>;
    operators: Array<{ id: number; sio_number: string; user?: { id: number; name: string } | null }>;
    shifts: string[];
    activities: string[];
    statuses: string[];
}>();

const filterState = reactive({
    search: props.filters.search ?? '',
    date_from: props.filters.date_from ?? '',
    date_to: props.filters.date_to ?? '',
    forklift_id: props.filters.forklift_id ?? '',
    operator_id: props.filters.operator_id ?? '',
    shift: props.filters.shift ?? '',
    activity_type: props.filters.activity_type ?? '',
    status: props.filters.status ?? '',
});

const exportUrl = computed(() => route('forklift-history.export', filterState));

function applyFilters() {
    router.get(route('forklift-history.index'), filterState, {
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
    filterState.activity_type = '';
    filterState.status = '';
    applyFilters();
}

const detailLog = ref<ForkliftUsageLog | null>(null);

function formatDateTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString([], {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

function formatClock(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '—';
    return d.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

function formatUsageDuration(log: ForkliftUsageLog): string {
    if (log.checked_in_at && log.checked_out_at) {
        const startMs = new Date(log.checked_in_at).getTime();
        const endMs = new Date(log.checked_out_at).getTime();
        if (!Number.isNaN(startMs) && !Number.isNaN(endMs) && endMs >= startMs) {
            const totalSeconds = Math.floor((endMs - startMs) / 1000);
            const hours = Math.floor(totalSeconds / 3600);
            const minutes = Math.floor((totalSeconds % 3600) / 60);
            const seconds = totalSeconds % 60;
            const parts: string[] = [];
            if (hours > 0) parts.push(`${hours} jam`);
            if (minutes > 0 || hours > 0) parts.push(`${minutes} mnt`);
            parts.push(`${seconds} dtk`);
            return parts.join(' ');
        }
    }
    if (log.duration_minutes !== null) {
        return `${log.duration_minutes} mnt`;
    }
    return '—';
}

function formatBattery(pct: number | null | undefined): string {
    return pct !== null && pct !== undefined ? `${pct}%` : '—';
}
</script>

<template>
    <Head :title="t('forklift.historyTitle')" />
    <AppLayout>
        <div class="mb-4">
            <BackButton :href="route('forklift-data')" />
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.historyTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.historySubtitle') }}</p>
            </div>
            <a
                :href="exportUrl"
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
            >
                {{ t('forklift.exportExcel') }}
            </a>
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
            <select v-model="filterState.activity_type" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allActivities') }}</option>
                <option v-for="act in activities" :key="act" :value="act">{{ t('forklift.activity_' + act) }}</option>
            </select>
            <div class="flex gap-2">
                <select v-model="filterState.status" class="min-h-[44px] flex-1 rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                    <option value="">{{ t('forklift.allStatuses') }}</option>
                    <option v-for="st in statuses" :key="st" :value="st">{{ t('forklift.usage_' + st) }}</option>
                </select>
                <button type="submit" class="min-h-[44px] rounded-lg bg-primary px-3 text-sm font-semibold text-white hover:bg-primary-hover">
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
                            <th class="px-4 py-3">{{ t('forklift.usageNo') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.workDate') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.code') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.operatorName') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.usageDuration') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.batteryStart') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.batteryEnd') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="logs.data.length === 0">
                            <td colspan="9" class="px-4 py-10 text-center text-ink-secondary">{{ t('forklift.emptyHistory') }}</td>
                        </tr>
                        <tr v-for="log in logs.data" :key="log.id" class="hover:bg-background/60">
                            <td class="whitespace-nowrap px-4 py-3 font-mono font-semibold text-ink-primary">{{ log.usage_no }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs text-ink-secondary">
                                <div class="font-medium text-ink-primary">{{ log.work_date }}</div>
                                <div>{{ t('forklift.shiftLabel', { shift: log.shift }) }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-ink-primary">{{ log.forklift?.code ?? '-' }}</div>
                                <div class="text-xs text-ink-secondary">{{ log.forklift?.name ?? '' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-ink-primary">{{ log.operator?.user?.name ?? '-' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs">
                                <div class="font-semibold tabular-nums text-ink-primary">{{ formatUsageDuration(log) }}</div>
                                <div class="text-ink-secondary tabular-nums">{{ formatClock(log.checked_in_at) }} → {{ formatClock(log.checked_out_at) }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs">
                                <div class="flex items-center gap-2">
                                    <span class="font-semibold tabular-nums text-ink-primary">{{ formatBattery(log.battery_pct_start) }}</span>
                                    <button
                                        v-if="log.start_photo_path"
                                        type="button"
                                        class="overflow-hidden rounded border border-borderline transition hover:border-primary"
                                        :title="t('forklift.startPhoto')"
                                        @click="detailLog = log"
                                    >
                                        <img
                                            :src="route('forklift-media.show', { type: 'usage-start', id: log.id })"
                                            :alt="t('forklift.startPhoto')"
                                            class="h-8 w-8 object-cover"
                                        />
                                    </button>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs">
                                <div class="flex items-center gap-2">
                                    <span class="font-semibold tabular-nums text-ink-primary">{{ formatBattery(log.battery_pct_end) }}</span>
                                    <button
                                        v-if="log.end_photo_path"
                                        type="button"
                                        class="overflow-hidden rounded border border-borderline transition hover:border-primary"
                                        :title="t('forklift.endPhoto')"
                                        @click="detailLog = log"
                                    >
                                        <img
                                            :src="route('forklift-media.show', { type: 'usage-end', id: log.id })"
                                            :alt="t('forklift.endPhoto')"
                                            class="h-8 w-8 object-cover"
                                        />
                                    </button>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="log.status">{{ t('forklift.usage_' + log.status) }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <ActionButton variant="view" :label="t('forklift.detail')" @click="detailLog = log" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="logs.links" />

        <Modal :show="detailLog !== null" max-width="2xl" @close="detailLog = null">
            <div v-if="detailLog" class="p-6">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ t('forklift.historyDetailTitle', { usage: detailLog.usage_no }) }}
                </h2>

                <div class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div>
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.checkedInAt') }}</div>
                        <div class="font-medium text-ink-primary">{{ formatDateTime(detailLog.checked_in_at) }}</div>
                    </div>
                    <div>
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.checkedOutAt') }}</div>
                        <div class="font-medium text-ink-primary">{{ formatDateTime(detailLog.checked_out_at) }}</div>
                    </div>
                    <div>
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.usageDuration') }}</div>
                        <div class="font-semibold text-ink-primary tabular-nums">{{ formatUsageDuration(detailLog) }}</div>
                    </div>
                    <div>
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.batteryStart') }} | {{ t('forklift.batteryEnd') }}</div>
                        <div class="font-semibold text-ink-primary tabular-nums">{{ formatBattery(detailLog.battery_pct_start) }} | {{ formatBattery(detailLog.battery_pct_end) }}</div>
                    </div>
                    <div v-if="detailLog.start_notes">
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.notes') }} (Start)</div>
                        <div class="text-ink-primary">{{ detailLog.start_notes }}</div>
                    </div>
                    <div v-if="detailLog.end_notes">
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.notes') }} (End)</div>
                        <div class="text-ink-primary">{{ detailLog.end_notes }}</div>
                    </div>
                    <div v-if="detailLog.close_reason" class="sm:col-span-2 rounded-lg border border-warning/40 bg-warning/10 p-3">
                        <div class="text-xs font-semibold uppercase text-ink-secondary">
                            {{ t('forklift.closeReason') }}
                            <span v-if="detailLog.closed_by"> — {{ detailLog.closed_by.name }}</span>
                        </div>
                        <div class="mt-1 text-ink-primary">{{ detailLog.close_reason }}</div>
                    </div>

                    <div>
                        <div class="mb-2 text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.startPhoto') }}</div>
                        <img
                            v-if="detailLog.start_photo_path"
                            :src="route('forklift-media.show', { type: 'usage-start', id: detailLog.id })"
                            :alt="t('forklift.startPhoto')"
                            class="max-h-56 rounded-lg border border-borderline object-cover"
                        />
                        <p v-else class="text-xs text-ink-secondary">{{ t('forklift.noPhotoUploaded') }}</p>
                    </div>
                    <div>
                        <div class="mb-2 text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.endPhoto') }}</div>
                        <img
                            v-if="detailLog.end_photo_path"
                            :src="route('forklift-media.show', { type: 'usage-end', id: detailLog.id })"
                            :alt="t('forklift.endPhoto')"
                            class="max-h-56 rounded-lg border border-borderline object-cover"
                        />
                        <p v-else class="text-xs text-ink-secondary">{{ t('forklift.noPhotoUploaded') }}</p>
                    </div>
                </div>

                <div class="mt-6 flex justify-end">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="detailLog = null">
                        {{ t('forklift.close') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
