<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ActionButton from '@/Components/ActionButton.vue';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { ForkliftBatteryCharging } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

interface PaginatedChargings {
    data: ForkliftBatteryCharging[];
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

const { t } = useI18n();

const props = defineProps<{
    records: PaginatedChargings;
    activeChargings: ForkliftBatteryCharging[];
    filters: {
        search: string;
        month: string;
        forklift_id: string | number;
        charging_area: string;
        shift: string;
        status: string;
        only_warnings: boolean;
    };
    electricUnits: Array<{ id: number; code: string; name: string; status: string }>;
    chargingAreas: string[];
    shifts: string[];
    statuses: string[];
    finalStatuses: string[];
    sheWarningCountMonth: number;
}>();

const canForceFinish = computed(() => hasAnyPermission(['forklift.force_checkout', 'forklift.maintain']));

const filterState = reactive({
    search: props.filters.search ?? '',
    month: props.filters.month ?? '',
    forklift_id: String(props.filters.forklift_id ?? ''),
    charging_area: props.filters.charging_area ?? '',
    shift: props.filters.shift ?? '',
    status: props.filters.status ?? '',
    only_warnings: Boolean(props.filters.only_warnings),
});

function queryParams() {
    return {
        search: filterState.search,
        month: filterState.month,
        forklift_id: filterState.forklift_id,
        charging_area: filterState.charging_area,
        shift: filterState.shift,
        status: filterState.status,
        only_warnings: filterState.only_warnings ? '1' : '',
    };
}

function applyFilters() {
    router.get(route('forklift-charging.index'), queryParams(), {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.month = '';
    filterState.forklift_id = '';
    filterState.charging_area = '';
    filterState.shift = '';
    filterState.status = '';
    filterState.only_warnings = false;
    applyFilters();
}

const printUrl = computed(() => route('forklift-charging.print', queryParams()));
const exportUrl = computed(() => route('forklift-charging.export', queryParams()));

const forceTarget = ref<ForkliftBatteryCharging | null>(null);
const forceForm = useForm({
    final_status: 'full',
    final_battery_pct: '',
    close_reason: '',
});

function openForceModal(record: ForkliftBatteryCharging) {
    forceTarget.value = record;
    forceForm.reset();
    forceForm.final_status = 'full';
    forceForm.clearErrors();
}

function submitForceFinish() {
    if (!forceTarget.value) return;
    forceForm.post(route('forklift-charging.force-finish', forceTarget.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            forceTarget.value = null;
        },
    });
}

const detailRecord = ref<ForkliftBatteryCharging | null>(null);

function formatTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

function picStart(record: ForkliftBatteryCharging): string {
    return record.started_by_user?.name ?? record.started_by_operator?.user?.name ?? '—';
}

function picEnd(record: ForkliftBatteryCharging): string | null {
    return record.finished_by_user?.name ?? record.finished_by_operator?.user?.name ?? null;
}
</script>

<template>
    <Head :title="t('forklift.chargingTitle')" />
    <AppLayout>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <BackButton :href="route('forklift-data')" />
            <div class="flex flex-wrap gap-2">
                <Link :href="route('forklift-operations.index')" class="rounded-lg border border-borderline px-3 py-2 text-xs font-semibold text-ink-primary hover:bg-surface">
                    {{ t('forklift.tileOperations') }}
                </Link>
                <Link :href="route('forklift-maintenance.index')" class="rounded-lg border border-borderline px-3 py-2 text-xs font-semibold text-ink-primary hover:bg-surface">
                    {{ t('forklift.tileMaintenance') }}
                </Link>
            </div>
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <div class="mb-1 inline-flex items-center gap-2 rounded-full bg-primary-light px-3 py-1 text-xs font-bold text-primary">
                    <span>{{ t('forklift.chargingDocNo') }}</span>
                    <span v-if="sheWarningCountMonth > 0" class="rounded-full bg-warning/20 px-2 py-0.5 text-warning-ink">
                        {{ t('forklift.sheWarningBadge') }}: {{ sheWarningCountMonth }}
                    </span>
                </div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.chargingTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.chargingSubtitle') }}</p>
            </div>

            <div class="flex flex-wrap gap-2">
                <a
                    :href="printUrl"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-hover"
                >
                    {{ t('forklift.chargingPrintSheet') }}
                </a>
                <a
                    :href="exportUrl"
                    class="inline-flex min-h-[44px] items-center justify-center rounded-lg border border-borderline bg-surface px-4 py-2 text-sm font-semibold text-ink-primary shadow-sm transition hover:bg-background"
                >
                    {{ t('forklift.chargingExport') }}
                </a>
            </div>
        </div>

        <div v-if="activeChargings.length > 0" class="mb-6 rounded-xl border border-info/40 bg-info/10 p-4">
            <h2 class="mb-3 text-sm font-bold text-ink-primary">
                {{ t('forklift.chargingActiveTitle') }} ({{ activeChargings.length }})
            </h2>
            <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                <div
                    v-for="item in activeChargings"
                    :key="item.id"
                    class="flex flex-col justify-between gap-3 rounded-lg border border-borderline bg-surface p-3 shadow-sm"
                >
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-ink-primary">{{ item.forklift?.code }} · {{ item.forklift?.name }}</span>
                            <StatusBadge status="charging">{{ t('forklift.status_charging') }}</StatusBadge>
                        </div>
                        <div class="mt-1 text-xs text-ink-secondary">
                            {{ item.charging_area }} · {{ t('forklift.shiftLabel', { shift: item.shift }) }} · {{ formatTime(item.started_at) }}
                        </div>
                        <div class="mt-1 text-xs text-ink-secondary">
                            {{ t('forklift.chargingInitialPct') }}: <strong class="text-ink-primary">{{ item.initial_battery_pct }}%</strong> · {{ picStart(item) }}
                        </div>
                        <div v-if="item.has_she_warning" class="mt-2">
                            <StatusBadge tone="warning">{{ t('forklift.sheWarningBadge') }}</StatusBadge>
                        </div>
                    </div>
                    <button
                        v-if="canForceFinish"
                        type="button"
                        class="min-h-[38px] w-full rounded-lg border border-primary/40 bg-primary-light px-3 py-1.5 text-xs font-semibold text-primary transition hover:bg-primary hover:text-white"
                        @click="openForceModal(item)"
                    >
                        {{ t('forklift.chargingForceFinish') }}
                    </button>
                </div>
            </div>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="applyFilters">
            <input
                v-model="filterState.month"
                type="month"
                :aria-label="t('forklift.chargingMonth')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            />
            <input
                v-model="filterState.search"
                type="text"
                :placeholder="t('forklift.searchForklifts')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            />
            <select v-model="filterState.forklift_id" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allUnits') }}</option>
                <option v-for="u in electricUnits" :key="u.id" :value="String(u.id)">{{ u.code }} — {{ u.name }}</option>
            </select>
            <select v-model="filterState.charging_area" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allChargingAreas') }}</option>
                <option v-for="area in chargingAreas" :key="area" :value="area">{{ area }}</option>
            </select>
            <select v-model="filterState.shift" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allShifts') }}</option>
                <option v-for="s in shifts" :key="s" :value="s">{{ t('forklift.shiftLabel', { shift: s }) }}</option>
            </select>
            <select v-model="filterState.status" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allStatuses') }}</option>
                <option v-for="st in statuses" :key="st" :value="st">{{ t('forklift.chargingStatus_' + st) }}</option>
            </select>
            <label class="inline-flex min-h-[44px] items-center gap-2 rounded-lg border border-borderline px-3 text-sm text-ink-primary">
                <input v-model="filterState.only_warnings" type="checkbox" class="rounded border-borderline text-primary focus:ring-primary" />
                <span>{{ t('forklift.onlySheWarnings') }}</span>
            </label>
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
                            <th class="px-4 py-3">{{ t('forklift.workDate') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.code') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.chargingStartedAt') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.chargingInitialPct') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.chargingSocketStatus') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.chargingWaterStatus') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.chargingPic') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="records.data.length === 0">
                            <td colspan="9" class="px-4 py-10 text-center text-ink-secondary">{{ t('forklift.chargingEmpty') }}</td>
                        </tr>
                        <tr v-for="row in records.data" :key="row.id" class="hover:bg-background/60">
                            <td class="whitespace-nowrap px-4 py-3 text-xs">
                                <div class="font-mono font-semibold text-ink-primary">{{ row.charging_no }}</div>
                                <div class="text-ink-secondary">{{ row.work_date }} · {{ t('forklift.shiftLabel', { shift: row.shift }) }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-ink-primary">{{ row.forklift?.code ?? '-' }} · {{ row.forklift?.name ?? '' }}</div>
                                <div class="text-xs text-ink-secondary">{{ row.charging_area }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs text-ink-primary">
                                <div>{{ formatTime(row.started_at) }} → {{ formatTime(row.ended_at) }}</div>
                                <div v-if="row.duration_minutes !== null" class="text-ink-secondary">
                                    {{ t('forklift.minutesUnit', { min: row.duration_minutes }) }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs">
                                <div class="font-medium text-ink-primary">
                                    {{ row.initial_battery_pct }}% → {{ row.final_battery_pct !== null ? row.final_battery_pct + '%' : '—' }}
                                </div>
                                <StatusBadge v-if="row.final_status" :status="row.final_status" class="mt-1">
                                    {{ t('forklift.chargingFinal_' + row.final_status) }}
                                </StatusBadge>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <StatusBadge :status="row.socket_cable_status">
                                    {{ t('forklift.chargingCheck_' + row.socket_cable_status) }}
                                </StatusBadge>
                                <div v-if="row.maintenance_log" class="mt-1">
                                    <StatusBadge tone="danger">{{ row.maintenance_log.ticket_no }}</StatusBadge>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <div class="flex flex-wrap gap-1">
                                    <StatusBadge :status="row.battery_water_status">
                                        {{ t('forklift.chargingWater_' + row.battery_water_status) }}
                                    </StatusBadge>
                                    <StatusBadge :status="row.area_cleanliness_status">
                                        Bay: {{ t('forklift.chargingCheck_' + row.area_cleanliness_status) }}
                                    </StatusBadge>
                                </div>
                            </td>
                            <td class="px-4 py-3 text-xs text-ink-primary">
                                <div>{{ picStart(row) }}</div>
                                <div v-if="picEnd(row)" class="text-ink-secondary">→ {{ picEnd(row) }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="row.status">{{ t('forklift.chargingStatus_' + row.status) }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-2">
                                    <button
                                        v-if="canForceFinish && row.status === 'charging'"
                                        type="button"
                                        class="min-h-[34px] rounded-lg border border-primary/40 bg-primary-light px-2.5 py-1 text-xs font-semibold text-primary hover:bg-primary hover:text-white"
                                        @click="openForceModal(row)"
                                    >
                                        {{ t('forklift.chargingForceFinish') }}
                                    </button>
                                    <ActionButton variant="view" :label="t('forklift.detail')" @click="detailRecord = row" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="records.links" />

        <Modal :show="forceTarget !== null" max-width="lg" @close="forceTarget = null">
            <form class="p-6" @submit.prevent="submitForceFinish">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ forceTarget?.forklift ? t('forklift.chargingForceFinishTitle', { code: forceTarget.forklift.code }) : t('forklift.chargingForceFinish') }}
                </h2>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.chargingForceFinishHelp') }}</p>

                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingFinalStatus') }}</label>
                        <select v-model="forceForm.final_status" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option v-for="fs in finalStatuses" :key="fs" :value="fs">{{ t('forklift.chargingFinal_' + fs) }}</option>
                        </select>
                        <InputError :message="forceForm.errors.final_status" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingFinalPct') }}</label>
                        <input
                            v-model="forceForm.final_battery_pct"
                            type="number"
                            min="0"
                            max="100"
                            class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
                        />
                        <InputError :message="forceForm.errors.final_battery_pct" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.closeReason') }}</label>
                        <textarea
                            v-model="forceForm.close_reason"
                            rows="3"
                            required
                            class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
                        />
                        <InputError :message="forceForm.errors.close_reason" class="mt-1" />
                    </div>
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="forceTarget = null">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="submit" :disabled="forceForm.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                        {{ forceForm.processing ? t('forklift.saving') : t('forklift.chargingForceFinish') }}
                    </button>
                </div>
            </form>
        </Modal>

        <Modal :show="detailRecord !== null" max-width="2xl" @close="detailRecord = null">
            <div v-if="detailRecord" class="p-6">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ detailRecord.charging_no }} — {{ detailRecord.forklift?.code }}
                </h2>
                <div class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                    <div>
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingArea') }}</div>
                        <div class="font-medium text-ink-primary">{{ detailRecord.charging_area }}</div>
                    </div>
                    <div>
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingPic') }}</div>
                        <div class="font-medium text-ink-primary">
                            {{ picStart(detailRecord) }} <span v-if="picEnd(detailRecord)">→ {{ picEnd(detailRecord) }}</span>
                        </div>
                    </div>
                    <div v-if="detailRecord.notes" class="sm:col-span-2">
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.notes') }}</div>
                        <div class="text-ink-primary">{{ detailRecord.notes }}</div>
                    </div>
                    <div v-if="detailRecord.end_notes" class="sm:col-span-2">
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.notes') }} ({{ t('forklift.chargingEndedAt') }})</div>
                        <div class="text-ink-primary">{{ detailRecord.end_notes }}</div>
                    </div>
                    <div v-if="detailRecord.close_reason" class="sm:col-span-2 rounded-lg border border-warning/40 bg-warning/10 p-3">
                        <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.closeReason') }}</div>
                        <div class="mt-1 text-ink-primary">{{ detailRecord.close_reason }}</div>
                    </div>
                    <div v-if="detailRecord.socket_photo_path" class="sm:col-span-2">
                        <div class="mb-2 text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingSocketPhoto') }}</div>
                        <img
                            :src="route('forklift-media.show', { type: 'charging-socket', id: detailRecord.id })"
                            :alt="t('forklift.chargingSocketPhoto')"
                            class="max-h-72 rounded-lg border border-borderline object-contain"
                        />
                    </div>
                </div>
                <div class="mt-6 flex justify-end">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="detailRecord = null">
                        {{ t('forklift.close') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
