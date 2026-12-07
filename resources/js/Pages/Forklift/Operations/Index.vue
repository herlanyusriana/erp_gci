<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { ForkliftLiveSummary, ForkliftLiveUnit, ForkliftPowerType, ForkliftStatus } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

const { t } = useI18n();

const props = defineProps<{
    summary: ForkliftLiveSummary;
    units: ForkliftLiveUnit[];
    filters: {
        search: string;
        status: string;
        power_type: string;
        only_overdue: boolean;
    };
    statuses: ForkliftStatus[];
    powerTypes: ForkliftPowerType[];
}>();

const canForceCheckout = computed(() => hasAnyPermission('forklift.force_checkout'));
const canForceFinishCharging = computed(() => hasAnyPermission(['forklift.force_checkout', 'forklift.maintain']));
const canOperateActions = computed(() => canForceCheckout.value || canForceFinishCharging.value);

const filterState = reactive({
    search: props.filters.search ?? '',
    status: props.filters.status ?? '',
    power_type: props.filters.power_type ?? '',
    only_overdue: Boolean(props.filters.only_overdue),
});

function applyFilters() {
    router.get(route('forklift-operations.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.status = '';
    filterState.power_type = '';
    filterState.only_overdue = false;
    applyFilters();
}

function quickStatusFilter(status: string, onlyOverdue = false) {
    filterState.status = status;
    filterState.only_overdue = onlyOverdue;
    applyFilters();
}

function refreshLive() {
    router.reload({ only: ['summary', 'units'] });
}

const forceTarget = ref<ForkliftLiveUnit | null>(null);
const forceForm = useForm({
    close_reason: '',
    hour_meter_end: '',
});

function openForceModal(unit: ForkliftLiveUnit) {
    forceTarget.value = unit;
    forceForm.reset();
    forceForm.clearErrors();
}

function submitForceCheckout() {
    if (!forceTarget.value?.active_session) return;
    forceForm.post(route('forklift-operations.force-checkout', forceTarget.value.active_session.id), {
        preserveScroll: true,
        onSuccess: () => {
            forceTarget.value = null;
        },
    });
}

const forceChargingTarget = ref<ForkliftLiveUnit | null>(null);
const forceChargingForm = useForm({
    final_status: 'full',
    final_battery_pct: '',
    close_reason: '',
});

function openForceChargingModal(unit: ForkliftLiveUnit) {
    forceChargingTarget.value = unit;
    forceChargingForm.reset();
    forceChargingForm.final_status = 'full';
    forceChargingForm.clearErrors();
}

function submitForceCharging() {
    if (!forceChargingTarget.value?.active_charging) return;
    forceChargingForm.post(route('forklift-charging.force-finish', forceChargingTarget.value.active_charging.id), {
        preserveScroll: true,
        onSuccess: () => {
            forceChargingTarget.value = null;
        },
    });
}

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
    });
}

const hasSioAlerts = computed(
    () =>
        props.summary.sio_alerts.expired +
            props.summary.sio_alerts.expiring_h7 +
            props.summary.sio_alerts.expiring_h30 >
        0,
);
</script>

<template>
    <Head :title="t('forklift.operationsTitle')" />
    <AppLayout>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <BackButton :href="route('forklift-data')" />
            <div class="flex flex-wrap gap-2">
                <Link :href="route('forklift-charging.index')" class="rounded-lg border border-borderline px-3 py-2 text-xs font-semibold text-ink-primary hover:bg-surface">
                    {{ t('forklift.tileCharging') }}
                </Link>
                <Link :href="route('forklift-history.index')" class="rounded-lg border border-borderline px-3 py-2 text-xs font-semibold text-ink-primary hover:bg-surface">
                    {{ t('forklift.tileHistory') }}
                </Link>
                <Link :href="route('forklift-maintenance.index')" class="rounded-lg border border-borderline px-3 py-2 text-xs font-semibold text-ink-primary hover:bg-surface">
                    {{ t('forklift.tileMaintenance') }}
                </Link>
            </div>
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.operationsTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.operationsSubtitle') }}</p>
            </div>
            <button
                type="button"
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg border border-borderline bg-surface px-4 py-2 text-sm font-semibold text-ink-primary shadow-sm transition hover:bg-background"
                @click="refreshLive"
            >
                {{ t('forklift.refreshLive') }}
            </button>
        </div>

        <div class="mb-6 grid gap-3 sm:grid-cols-4 lg:grid-cols-7">
            <button type="button" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-primary" @click="quickStatusFilter('')">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiTotal') }}</div>
                <div class="mt-1 text-2xl font-bold text-ink-primary">{{ summary.fleet.total }}</div>
            </button>
            <button type="button" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-success" @click="quickStatusFilter('available')">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiAvailable') }}</div>
                <div class="mt-1 text-2xl font-bold text-success">{{ summary.fleet.available }}</div>
            </button>
            <button type="button" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-info" @click="quickStatusFilter('in_use')">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiInUse') }}</div>
                <div class="mt-1 text-2xl font-bold text-info">{{ summary.fleet.in_use }}</div>
            </button>
            <button type="button" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-info" @click="quickStatusFilter('charging')">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiCharging') }}</div>
                <div class="mt-1 text-2xl font-bold text-info">{{ summary.fleet.charging }}</div>
            </button>
            <button type="button" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-danger" @click="quickStatusFilter('maintenance')">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiMaintenance') }}</div>
                <div class="mt-1 text-2xl font-bold text-danger">{{ summary.fleet.maintenance }}</div>
            </button>
            <button type="button" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-warning" @click="quickStatusFilter('', true)">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiOverdue') }}</div>
                <div class="mt-1 text-2xl font-bold text-warning">{{ summary.fleet.overdue_sessions }}</div>
            </button>
            <Link :href="route('forklift-maintenance.index')" class="rounded-xl border border-borderline bg-surface p-4 text-left shadow-sm transition hover:border-danger">
                <div class="text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.kpiOpenCritical') }}</div>
                <div class="mt-1 text-2xl font-bold text-danger">{{ summary.maintenance.open_critical }}</div>
            </Link>
        </div>

        <div v-if="hasSioAlerts || summary.rental_alerts.length > 0" class="mb-6 grid gap-4 lg:grid-cols-2">
            <div v-if="hasSioAlerts" class="rounded-xl border border-warning/40 bg-warning/10 p-4">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-ink-primary">{{ t('forklift.sioAlertsTitle') }}</h2>
                    <Link :href="route('forklift-operators.index')" class="text-xs font-semibold text-primary hover:underline">
                        {{ t('forklift.tileOperators') }}
                    </Link>
                </div>
                <p class="mt-1 text-xs text-ink-secondary">
                    {{
                        t('forklift.sioAlertSummary', {
                            expired: summary.sio_alerts.expired,
                            h7: summary.sio_alerts.expiring_h7,
                            h30: summary.sio_alerts.expiring_h30,
                        })
                    }}
                </p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <StatusBadge
                        v-for="op in summary.sio_alerts.items.slice(0, 6)"
                        :key="op.id"
                        :status="op.sio_status"
                    >
                        {{ op.name }} ({{ op.sio_expired_date }})
                    </StatusBadge>
                </div>
            </div>

            <div v-if="summary.rental_alerts.length > 0" class="rounded-xl border border-info/40 bg-info/10 p-4">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-sm font-bold text-ink-primary">{{ t('forklift.rentalAlertsTitle') }}</h2>
                    <Link :href="route('forklifts.index')" class="text-xs font-semibold text-primary hover:underline">
                        {{ t('forklift.tileForklifts') }}
                    </Link>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    <StatusBadge v-for="unit in summary.rental_alerts" :key="unit.id" tone="warning">
                        {{ unit.code }} · {{ unit.vendor_name ?? '-' }} ({{ unit.rental_end_date }})
                    </StatusBadge>
                </div>
            </div>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="applyFilters">
            <input
                v-model="filterState.search"
                type="text"
                :placeholder="t('forklift.searchForklifts')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            />
            <select v-model="filterState.status" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allStatuses') }}</option>
                <option v-for="st in statuses" :key="st" :value="st">{{ t('forklift.status_' + st) }}</option>
            </select>
            <select v-model="filterState.power_type" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.power_all') }}</option>
                <option v-for="pt in powerTypes" :key="pt" :value="pt">{{ t('forklift.power_' + pt) }}</option>
            </select>
            <label class="inline-flex min-h-[44px] items-center gap-2 rounded-lg border border-borderline px-3 text-sm text-ink-primary">
                <input v-model="filterState.only_overdue" type="checkbox" class="rounded border-borderline text-primary focus:ring-primary" />
                <span>{{ t('forklift.filterOnlyOverdue') }}</span>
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
                            <th class="px-4 py-3">{{ t('forklift.code') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.activeOperator') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.shiftInfo') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.energyLevel') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.openTicketColumn') }}</th>
                            <th v-if="canOperateActions" class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="units.length === 0">
                            <td :colspan="canOperateActions ? 7 : 6" class="px-4 py-10 text-center text-ink-secondary">
                                {{ t('forklift.emptyOperations') }}
                            </td>
                        </tr>
                        <tr v-for="unit in units" :key="unit.id" class="hover:bg-background/60">
                            <td class="px-4 py-3">
                                <div class="font-semibold text-ink-primary">{{ unit.code }} · {{ unit.name }}</div>
                                <div class="mt-0.5 text-xs text-ink-secondary">
                                    {{ t('forklift.power_' + unit.power_type) }} · {{ Number(unit.capacity_ton).toFixed(2) }} T · HM {{ Number(unit.current_hour_meter).toFixed(1) }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="unit.status">{{ t('forklift.status_' + unit.status) }}</StatusBadge>
                                <StatusBadge v-if="unit.active_session?.is_overdue" tone="danger" class="ml-1">
                                    {{ t('forklift.overdueBadge') }}
                                </StatusBadge>
                                <StatusBadge v-if="unit.active_charging?.has_she_warning" tone="warning" class="ml-1">
                                    {{ t('forklift.sheWarningBadge') }}
                                </StatusBadge>
                            </td>
                            <td class="px-4 py-3">
                                <template v-if="unit.active_session">
                                    <div class="font-medium text-ink-primary">{{ unit.active_session.operator_name }}</div>
                                    <div class="text-xs text-ink-secondary">{{ unit.active_session.usage_no }} · {{ t('forklift.activity_' + unit.active_session.activity_type) }}</div>
                                </template>
                                <template v-else-if="unit.active_charging">
                                    <div class="font-medium text-ink-primary">{{ unit.active_charging.charging_area }}</div>
                                    <div class="text-xs text-ink-secondary">{{ unit.active_charging.charging_no }} · {{ unit.active_charging.started_by_name }}</div>
                                </template>
                                <span v-else class="text-ink-secondary">—</span>
                            </td>
                            <td class="px-4 py-3 text-xs text-ink-secondary">
                                <template v-if="unit.active_session">
                                    <div class="font-medium text-ink-primary">{{ t('forklift.shiftLabel', { shift: unit.active_session.shift }) }}</div>
                                    <div>{{ formatDateTime(unit.active_session.checked_in_at) }}</div>
                                </template>
                                <template v-else-if="unit.active_charging">
                                    <div class="font-medium text-ink-primary">{{ t('forklift.shiftLabel', { shift: unit.active_charging.shift }) }}</div>
                                    <div>{{ formatDateTime(unit.active_charging.started_at) }}</div>
                                </template>
                                <span v-else>—</span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs text-ink-primary">
                                <template v-if="unit.active_session">
                                    <div>HM: {{ Number(unit.active_session.hour_meter_start).toFixed(1) }}</div>
                                    <div v-if="unit.active_session.battery_pct_start !== null">{{ unit.active_session.battery_pct_start }}%</div>
                                    <div v-else-if="unit.active_session.fuel_level_start">{{ unit.active_session.fuel_level_start }}</div>
                                </template>
                                <template v-else-if="unit.active_charging">
                                    <div>{{ unit.active_charging.initial_battery_pct }}% (Start)</div>
                                </template>
                                <span v-else class="text-ink-secondary">—</span>
                            </td>
                            <td class="px-4 py-3">
                                <template v-if="unit.open_ticket">
                                    <StatusBadge :status="unit.open_ticket.severity">{{ unit.open_ticket.ticket_no }}</StatusBadge>
                                    <div class="mt-1 line-clamp-2 max-w-xs text-xs text-ink-secondary">{{ unit.open_ticket.description }}</div>
                                </template>
                                <span v-else class="text-ink-secondary">—</span>
                            </td>
                            <td v-if="canOperateActions" class="whitespace-nowrap px-4 py-3 text-right">
                                <button
                                    v-if="unit.active_session && canForceCheckout"
                                    type="button"
                                    class="min-h-[38px] rounded-lg border border-danger/40 bg-danger/10 px-3 py-1.5 text-xs font-semibold text-danger transition hover:bg-danger/20"
                                    @click="openForceModal(unit)"
                                >
                                    {{ t('forklift.forceCheckout') }}
                                </button>
                                <button
                                    v-else-if="unit.active_charging && canForceFinishCharging"
                                    type="button"
                                    class="min-h-[38px] rounded-lg border border-info/40 bg-info/10 px-3 py-1.5 text-xs font-semibold text-info transition hover:bg-info/20"
                                    @click="openForceChargingModal(unit)"
                                >
                                    {{ t('forklift.chargingForceFinish') }}
                                </button>
                                <span v-else class="text-ink-secondary">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Modal :show="forceTarget !== null" max-width="lg" @close="forceTarget = null">
            <form class="p-6" @submit.prevent="submitForceCheckout">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ forceTarget?.active_session ? t('forklift.forceCheckoutTitle', { usage: forceTarget.active_session.usage_no }) : t('forklift.forceCheckout') }}
                </h2>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.forceCheckoutHelp') }}</p>

                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.closeReason') }}</label>
                        <textarea
                            v-model="forceForm.close_reason"
                            rows="3"
                            required
                            :placeholder="t('forklift.closeReasonPlaceholder')"
                            class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
                        />
                        <InputError :message="forceForm.errors.close_reason" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.optionalHmEnd') }}</label>
                        <input
                            v-model="forceForm.hour_meter_end"
                            type="number"
                            step="0.1"
                            min="0"
                            class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
                        />
                        <p class="mt-1 text-xs text-ink-secondary">{{ t('forklift.hmUnverifiedHint') }}</p>
                        <InputError :message="forceForm.errors.hour_meter_end" class="mt-1" />
                    </div>
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="forceTarget = null">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="submit" :disabled="forceForm.processing" class="rounded-lg bg-danger px-4 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60">
                        {{ forceForm.processing ? t('forklift.saving') : t('forklift.forceCheckout') }}
                    </button>
                </div>
            </form>
        </Modal>

        <Modal :show="forceChargingTarget !== null" max-width="lg" @close="forceChargingTarget = null">
            <form class="p-6" @submit.prevent="submitForceCharging">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ forceChargingTarget ? t('forklift.chargingForceFinishTitle', { code: forceChargingTarget.code }) : t('forklift.chargingForceFinish') }}
                </h2>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.chargingForceFinishHelp') }}</p>

                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingFinalStatus') }}</label>
                        <select v-model="forceChargingForm.final_status" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option value="full">{{ t('forklift.chargingFinal_full') }}</option>
                            <option value="cukup">{{ t('forklift.chargingFinal_cukup') }}</option>
                        </select>
                        <InputError :message="forceChargingForm.errors.final_status" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.chargingFinalPct') }}</label>
                        <input
                            v-model="forceChargingForm.final_battery_pct"
                            type="number"
                            min="0"
                            max="100"
                            class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
                        />
                        <InputError :message="forceChargingForm.errors.final_battery_pct" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.closeReason') }}</label>
                        <textarea
                            v-model="forceChargingForm.close_reason"
                            rows="3"
                            required
                            class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
                        />
                        <InputError :message="forceChargingForm.errors.close_reason" class="mt-1" />
                    </div>
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="forceChargingTarget = null">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="submit" :disabled="forceChargingForm.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                        {{ forceChargingForm.processing ? t('forklift.saving') : t('forklift.chargingForceFinish') }}
                    </button>
                </div>
            </form>
        </Modal>
    </AppLayout>
</template>
