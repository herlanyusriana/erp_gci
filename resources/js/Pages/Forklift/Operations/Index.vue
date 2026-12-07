<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    ArcElement,
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Filler,
    Legend,
    LinearScale,
    LineElement,
    PointElement,
    Tooltip,
    type ChartData,
    type ChartOptions,
} from 'chart.js';
import { Bar, Doughnut, Line } from 'vue-chartjs';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { ForkliftLiveSummary, ForkliftLiveUnit, ForkliftPowerType, ForkliftStatus } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

ChartJS.register(
    CategoryScale,
    LinearScale,
    PointElement,
    LineElement,
    BarElement,
    ArcElement,
    Filler,
    Tooltip,
    Legend,
);

interface ForkliftDashboardCharts {
    generated_at: string;
    timezone: string;
    display_time: string;
    today: {
        sessions: number;
        operating_hours: number;
        charging_sessions: number;
    };
    p2h_7d: {
        total: number;
        passed: number;
        warning: number;
        failed: number;
        pass_rate: number;
    };
    trend_7d: Array<{
        date: string;
        label: string;
        operating_hours: number;
        sessions: number;
        charging_sessions: number;
        p2h_passed: number;
        p2h_warning: number;
        p2h_failed: number;
    }>;
    top_units_7d: Array<{
        code: string;
        name: string;
        power_type: string;
        hours: number;
        sessions: number;
    }>;
}

const { t } = useI18n();

const props = defineProps<{
    summary: ForkliftLiveSummary;
    charts: ForkliftDashboardCharts;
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

const autoRefresh = ref(true);
const refreshing = ref(false);
const isTvMode = ref(typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('tv') === '1');
const liveClock = ref(props.charts.display_time);

function refreshLive() {
    if (refreshing.value) return;
    refreshing.value = true;
    router.reload({
        only: ['summary', 'charts', 'units'],
        onFinish: () => {
            refreshing.value = false;
        },
    });
}

async function toggleTvMode() {
    isTvMode.value = !isTvMode.value;
    if (typeof document === 'undefined') return;
    try {
        if (isTvMode.value && !document.fullscreenElement) {
            await document.documentElement.requestFullscreen();
        } else if (!isTvMode.value && document.fullscreenElement) {
            await document.exitFullscreen();
        }
    } catch {
        // Fallback tanpa native fullscreen
    }
}

function handleFullscreenChange() {
    if (typeof document !== 'undefined' && !document.fullscreenElement && isTvMode.value) {
        if (new URLSearchParams(window.location.search).get('tv') !== '1') {
            isTvMode.value = false;
        }
    }
}

function updateLiveClock() {
    try {
        liveClock.value = new Intl.DateTimeFormat('en-US', {
            timeZone: props.charts.timezone || 'Asia/Jakarta',
            month: 'short',
            day: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false,
        }).format(new Date());
    } catch {
        liveClock.value = props.charts.display_time;
    }
}

let refreshTimer: ReturnType<typeof setInterval> | null = null;
let clockTimer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    updateLiveClock();
    clockTimer = setInterval(updateLiveClock, 1000);
    document.addEventListener('fullscreenchange', handleFullscreenChange);
    refreshTimer = setInterval(() => {
        if (autoRefresh.value && forceTarget.value === null && forceChargingTarget.value === null && !document.hidden) {
            refreshLive();
        }
    }, 30000);
});

onUnmounted(() => {
    if (refreshTimer !== null) clearInterval(refreshTimer);
    if (clockTimer !== null) clearInterval(clockTimer);
    document.removeEventListener('fullscreenchange', handleFullscreenChange);
});

const activeFleetTotal = computed(() => Math.max(0, props.summary.fleet.total - props.summary.fleet.inactive));
const readyUnitsCount = computed(() => props.summary.fleet.available + props.summary.fleet.in_use + props.summary.fleet.charging);
const availabilityPct = computed(() =>
    activeFleetTotal.value > 0 ? Math.round((readyUnitsCount.value / activeFleetTotal.value) * 1000) / 10 : 0,
);
const utilizationPct = computed(() =>
    activeFleetTotal.value > 0 ? Math.round((props.summary.fleet.in_use / activeFleetTotal.value) * 1000) / 10 : 0,
);

const fleetStatusSegments = computed(() => {
    const f = props.summary.fleet;
    const total = f.total;
    const items = [
        { key: 'available', count: f.available, color: '#15803D', label: t('forklift.kpiAvailable') },
        { key: 'in_use', count: f.in_use, color: '#24106C', label: t('forklift.kpiInUse') },
        { key: 'charging', count: f.charging, color: '#0369A1', label: t('forklift.kpiCharging') },
        { key: 'maintenance', count: f.maintenance, color: '#B91C1C', label: t('forklift.kpiMaintenance') },
        { key: 'inactive', count: f.inactive, color: '#64748B', label: t('forklift.status_inactive') },
    ];
    return items.map((it) => ({
        ...it,
        pct: total > 0 ? Math.round((it.count / total) * 100) : 0,
    }));
});

const fleetDonutData = computed<ChartData<'doughnut'>>(() => ({
    labels: fleetStatusSegments.value.map((s) => s.label),
    datasets: [
        {
            data: fleetStatusSegments.value.map((s) => s.count),
            backgroundColor: fleetStatusSegments.value.map((s) => s.color),
            borderColor: '#FFFFFF',
            borderWidth: 3,
            hoverOffset: 6,
        },
    ],
}));

const fleetDonutOptions = computed<ChartOptions<'doughnut'>>(() => ({
    responsive: true,
    maintainAspectRatio: false,
    cutout: '68%',
    animation: { animateRotate: true, animateScale: true, duration: 750, easing: 'easeOutQuart' },
    plugins: {
        legend: { display: false },
        tooltip: {
            backgroundColor: '#17202A',
            padding: 8,
            cornerRadius: 8,
            callbacks: {
                label: (ctx) => {
                    const seg = fleetStatusSegments.value[ctx.dataIndex];
                    return seg ? ` ${seg.label}: ${seg.count} (${seg.pct}%)` : '';
                },
            },
        },
    },
    onClick: (_event, elements) => {
        if (elements.length > 0 && !isTvMode.value) {
            const seg = fleetStatusSegments.value[elements[0].index];
            if (seg) {
                quickStatusFilter(seg.key);
            }
        }
    },
}));

const usageTrendData = computed<ChartData<'line'>>(() => ({
    labels: props.charts.trend_7d.map((d) => d.label),
    datasets: [
        {
            label: t('forklift.chartOperatingHours'),
            data: props.charts.trend_7d.map((d) => d.operating_hours),
            borderColor: '#24106C',
            backgroundColor: 'rgba(36, 16, 108, 0.12)',
            fill: true,
            tension: 0.35,
            borderWidth: 3,
            pointRadius: 4,
            pointHoverRadius: 6,
            pointBackgroundColor: '#24106C',
            pointBorderColor: '#FFFFFF',
            pointBorderWidth: 2,
        },
        {
            label: t('forklift.chartChargingSessions'),
            data: props.charts.trend_7d.map((d) => d.charging_sessions),
            borderColor: '#0369A1',
            backgroundColor: 'transparent',
            borderDash: [5, 4],
            borderWidth: 2,
            fill: false,
            tension: 0.3,
            pointRadius: 3,
            pointHoverRadius: 5,
            pointBackgroundColor: '#FFFFFF',
            pointBorderColor: '#0369A1',
            pointBorderWidth: 2,
        },
    ],
}));

const usageTrendOptions = computed<ChartOptions<'line'>>(() => ({
    responsive: true,
    maintainAspectRatio: false,
    animation: { duration: 750, easing: 'easeOutQuart' },
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { display: false },
        tooltip: {
            backgroundColor: '#17202A',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
                afterBody: (items) => {
                    const idx = items[0]?.dataIndex ?? 0;
                    const row = props.charts.trend_7d[idx];
                    return row ? `${t('forklift.sessionsUnit')}: ${row.sessions}` : '';
                },
            },
        },
    },
    scales: {
        x: {
            grid: { display: false },
            ticks: { color: '#64748B', font: { size: 11 } },
        },
        y: {
            beginAtZero: true,
            grid: { color: '#D9E2EC' },
            border: { display: false },
            ticks: { color: '#64748B', font: { size: 11 } },
        },
    },
}));

const topUnitsData = computed<ChartData<'bar'>>(() => ({
    labels: props.charts.top_units_7d.map((u) => u.code),
    datasets: [
        {
            label: t('forklift.chartOperatingHours'),
            data: props.charts.top_units_7d.map((u) => u.hours),
            backgroundColor: '#24106C',
            hoverBackgroundColor: '#1B0C52',
            borderRadius: 6,
            barThickness: 16,
            minBarLength: 4,
        },
    ],
}));

const topUnitsOptions = computed<ChartOptions<'bar'>>(() => ({
    indexAxis: 'y',
    responsive: true,
    maintainAspectRatio: false,
    animation: { duration: 750, easing: 'easeOutQuart' },
    plugins: {
        legend: { display: false },
        tooltip: {
            backgroundColor: '#17202A',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
                label: (ctx) => {
                    const u = props.charts.top_units_7d[ctx.dataIndex];
                    return u ? ` ${u.name}: ${u.hours} ${t('forklift.operatingHoursUnit')} (${u.sessions} ${t('forklift.sessionsUnit')})` : '';
                },
            },
        },
    },
    scales: {
        x: {
            beginAtZero: true,
            grid: { color: '#D9E2EC' },
            border: { display: false },
            ticks: { color: '#64748B', font: { size: 10 } },
        },
        y: {
            grid: { display: false },
            border: { display: false },
            ticks: { color: '#17202A', font: { size: 11, weight: 600 } },
        },
    },
}));

const p2hChartData = computed<ChartData<'bar'>>(() => ({
    labels: props.charts.trend_7d.map((d) => d.label),
    datasets: [
        {
            label: t('forklift.p2hPassed'),
            data: props.charts.trend_7d.map((d) => d.p2h_passed),
            backgroundColor: '#15803D',
            borderRadius: 4,
            stack: 'p2h',
        },
        {
            label: t('forklift.p2hWarning'),
            data: props.charts.trend_7d.map((d) => d.p2h_warning),
            backgroundColor: '#B45309',
            borderRadius: 4,
            stack: 'p2h',
        },
        {
            label: t('forklift.p2hFailed'),
            data: props.charts.trend_7d.map((d) => d.p2h_failed),
            backgroundColor: '#B91C1C',
            borderRadius: 4,
            stack: 'p2h',
        },
    ],
}));

const p2hChartOptions = computed<ChartOptions<'bar'>>(() => ({
    responsive: true,
    maintainAspectRatio: false,
    animation: { duration: 750, easing: 'easeOutQuart' },
    plugins: {
        legend: { display: false },
        tooltip: { backgroundColor: '#17202A', padding: 8, cornerRadius: 8 },
    },
    scales: {
        x: {
            stacked: true,
            grid: { display: false },
            ticks: { color: '#64748B', font: { size: 10 } },
        },
        y: {
            stacked: true,
            beginAtZero: true,
            grid: { color: '#D9E2EC' },
            border: { display: false },
            ticks: { precision: 0, color: '#64748B', font: { size: 10 } },
        },
    },
}));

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
    <component :is="isTvMode ? 'div' : AppLayout" :class="isTvMode ? 'flex h-screen w-screen flex-col overflow-hidden bg-background p-4' : ''">
        <div :class="isTvMode ? 'flex min-h-0 flex-1 flex-col gap-4' : 'w-full space-y-5'">
            <!-- Header Bar -->
            <div class="flex flex-none flex-col gap-3 rounded-xl border border-borderline bg-surface px-5 py-4 shadow-sm lg:flex-row lg:items-center lg:justify-between">
                <div class="flex flex-wrap items-center gap-3">
                    <BackButton v-if="!isTvMode" :href="route('forklift-data')" />
                    <img v-else src="/images/logo-mark.png" alt="Geum Cheon" class="h-8 w-8 rounded-md object-contain" />
                    <div>
                        <h1 :class="isTvMode ? 'text-2xl xl:text-3xl' : 'text-xl sm:text-2xl'" class="font-bold tracking-tight text-ink-primary">
                            {{ t('forklift.operationsTitle') }}
                        </h1>
                        <p v-if="!isTvMode" class="text-xs text-ink-secondary">{{ t('forklift.operationsSubtitle') }}</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <template v-if="!isTvMode">
                        <Link :href="route('forklift-charging.index')" class="rounded-lg border border-borderline px-2.5 py-1.5 text-xs font-semibold text-ink-primary hover:bg-background">
                            {{ t('forklift.tileCharging') }}
                        </Link>
                        <Link :href="route('forklift-history.index')" class="rounded-lg border border-borderline px-2.5 py-1.5 text-xs font-semibold text-ink-primary hover:bg-background">
                            {{ t('forklift.tileHistory') }}
                        </Link>
                        <Link :href="route('forklift-maintenance.index')" class="rounded-lg border border-borderline px-2.5 py-1.5 text-xs font-semibold text-ink-primary hover:bg-background">
                            {{ t('forklift.tileMaintenance') }}
                        </Link>
                    </template>

                    <button
                        type="button"
                        :class="
                            autoRefresh
                                ? 'border-success/30 bg-success/10 text-success-ink'
                                : 'border-borderline bg-background text-ink-secondary'
                        "
                        class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs font-semibold transition"
                        @click="autoRefresh = !autoRefresh"
                    >
                        <span :class="autoRefresh ? 'bg-success' : 'bg-ink-secondary'" class="h-1.5 w-1.5 rounded-full" />
                        {{ autoRefresh ? t('forklift.autoRefreshOn') : t('forklift.autoRefreshOff') }}
                    </button>

                    <button
                        type="button"
                        :disabled="refreshing"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-borderline bg-surface px-2.5 py-1.5 text-xs font-semibold tabular-nums text-ink-primary transition hover:bg-background disabled:opacity-50"
                        @click="refreshLive"
                    >
                        <svg :class="refreshing ? 'animate-spin' : ''" class="h-3.5 w-3.5 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                        </svg>
                        <span class="hidden sm:inline">{{ liveClock }}</span>
                    </button>

                    <button
                        type="button"
                        :class="
                            isTvMode
                                ? 'bg-primary text-white hover:bg-primary-hover'
                                : 'border border-borderline bg-surface text-ink-primary hover:bg-background'
                        "
                        class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-semibold transition"
                        @click="toggleTvMode"
                    >
                        {{ isTvMode ? t('forklift.exitTvMode') : t('forklift.tvMode') }}
                    </button>
                </div>
            </div>

            <!-- Row 1: 4 Executive KPI Cards -->
            <div :class="isTvMode ? 'flex-none gap-4' : 'gap-4'" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
                <!-- KPI 1: Fleet Availability -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-success bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">{{ t('forklift.kpiAvailability') }}</p>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">{{ availabilityPct.toFixed(1) }}%</span>
                        <span class="text-xs text-ink-secondary">{{ readyUnitsCount }} / {{ activeFleetTotal }} {{ t('forklift.readyUnits') }}</span>
                    </div>
                    <div class="mt-3 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div class="h-full rounded-full bg-success transition-all duration-700" :style="{ width: `${Math.min(100, availabilityPct)}%` }" />
                    </div>
                </div>

                <!-- KPI 2: Fleet Utilization -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-primary bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">{{ t('forklift.kpiUtilization') }}</p>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">{{ utilizationPct.toFixed(1) }}%</span>
                        <span class="text-xs text-ink-secondary">{{ summary.fleet.in_use }} {{ t('forklift.activeSessionsCount') }}</span>
                    </div>
                    <div class="mt-3 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div class="h-full rounded-full bg-primary transition-all duration-700" :style="{ width: `${Math.min(100, utilizationPct)}%` }" />
                    </div>
                </div>

                <!-- KPI 3: P2H Pass Rate (7d) -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-info bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">{{ t('forklift.kpiP2hPassRate') }}</p>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">
                            {{ charts.p2h_7d.total > 0 ? `${charts.p2h_7d.pass_rate.toFixed(1)}%` : '—' }}
                        </span>
                        <span class="text-xs text-ink-secondary">{{ charts.p2h_7d.total }} {{ t('forklift.p2hInspectionsCount') }}</span>
                    </div>
                    <div class="mt-3 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div
                            class="h-full rounded-full bg-info transition-all duration-700"
                            :style="{ width: `${charts.p2h_7d.total > 0 ? Math.min(100, charts.p2h_7d.pass_rate) : 0}%` }"
                        />
                    </div>
                </div>

                <!-- KPI 4: Operations & Charging Today -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-warning bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">{{ t('forklift.kpiTodayActivity') }}</p>
                    <div class="mt-2 flex items-baseline gap-2">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">{{ charts.today.operating_hours.toFixed(1) }}</span>
                        <span class="text-xs font-medium text-ink-secondary">{{ t('forklift.operatingHoursUnit') }}</span>
                    </div>
                    <div class="mt-3 flex items-center justify-between text-xs text-ink-secondary">
                        <span><strong class="tabular-nums text-ink-primary">{{ charts.today.sessions }}</strong> {{ t('forklift.sessionsUnit') }}</span>
                        <span><strong class="tabular-nums text-info">{{ charts.today.charging_sessions }}</strong> {{ t('forklift.chargingSessionsUnit') }}</span>
                    </div>
                </div>
            </div>

            <!-- Row 2: 7-Day Trend (Line) + Live Fleet Status (Doughnut) -->
            <div :class="isTvMode ? 'min-h-0 flex-1 gap-4' : 'gap-4'" class="grid grid-cols-1 lg:grid-cols-12">
                <div class="flex min-h-0 flex-col rounded-xl border border-borderline bg-surface p-5 shadow-sm lg:col-span-7">
                    <div class="flex flex-none flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">{{ t('forklift.chartUsageTrendTitle') }}</h2>
                        <div class="flex items-center gap-4 text-xs text-ink-secondary">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-0.5 w-4 rounded bg-primary" />
                                {{ t('forklift.chartOperatingHours') }}
                            </span>
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-0.5 w-4 border-t-2 border-dashed border-info" />
                                {{ t('forklift.chartChargingSessions') }}
                            </span>
                        </div>
                    </div>
                    <div :class="isTvMode ? 'mt-3 min-h-0 flex-1' : 'mt-4 h-56'" class="relative w-full">
                        <Line :data="usageTrendData" :options="usageTrendOptions" />
                    </div>
                </div>

                <div class="flex min-h-0 flex-col justify-between rounded-xl border border-borderline bg-surface p-5 shadow-sm lg:col-span-5">
                    <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">{{ t('forklift.chartFleetStatusTitle') }}</h2>
                    <div class="my-3 flex flex-col items-center justify-around gap-4 sm:flex-row">
                        <div class="relative h-40 w-40">
                            <Doughnut :data="fleetDonutData" :options="fleetDonutOptions" />
                            <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                                <span class="text-3xl font-bold tabular-nums text-ink-primary">{{ summary.fleet.total }}</span>
                                <span class="text-xs text-ink-secondary">{{ t('forklift.kpiTotal') }}</span>
                            </div>
                        </div>
                        <div class="w-full space-y-1.5 sm:w-48">
                            <button
                                v-for="seg in fleetStatusSegments"
                                :key="seg.key"
                                type="button"
                                class="flex w-full items-center justify-between rounded-lg px-2 py-1 text-left text-xs transition hover:bg-background"
                                @click="!isTvMode && quickStatusFilter(seg.key)"
                            >
                                <span class="inline-flex items-center gap-2 font-medium text-ink-primary">
                                    <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: seg.color }" />
                                    {{ seg.label }}
                                </span>
                                <span class="font-semibold tabular-nums text-ink-primary">
                                    {{ seg.count }} <span class="font-normal text-ink-secondary">({{ seg.pct }}%)</span>
                                </span>
                            </button>
                        </div>
                    </div>
                    <p v-if="!isTvMode" class="text-[11px] text-ink-secondary">{{ t('forklift.chartFleetStatusHint') }}</p>
                </div>
            </div>

            <!-- Row 3: Top 5 Active Forklifts (7d) + P2H Safety Compliance (7d) -->
            <div :class="isTvMode ? 'min-h-0 flex-1 gap-4' : 'gap-4'" class="grid grid-cols-1 lg:grid-cols-12">
                <div class="flex min-h-0 flex-col rounded-xl border border-borderline bg-surface p-5 shadow-sm lg:col-span-6">
                    <h2 class="flex-none text-sm font-bold uppercase tracking-wider text-ink-primary">{{ t('forklift.chartTopUnitsTitle') }}</h2>
                    <div v-if="charts.top_units_7d.length === 0" class="flex flex-1 items-center justify-center py-8 text-xs text-ink-secondary">
                        {{ t('forklift.noUsageData7d') }}
                    </div>
                    <div v-else :class="isTvMode ? 'mt-3 min-h-0 flex-1' : 'mt-4 h-48'" class="relative w-full">
                        <Bar :data="topUnitsData" :options="topUnitsOptions" />
                    </div>
                </div>

                <div class="flex min-h-0 flex-col rounded-xl border border-borderline bg-surface p-5 shadow-sm lg:col-span-6">
                    <div class="flex flex-none flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">{{ t('forklift.chartP2hTitle') }}</h2>
                        <div class="flex items-center gap-3 text-xs text-ink-secondary">
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-sm bg-success" /> {{ t('forklift.p2hPassed') }}</span>
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-sm bg-warning" /> {{ t('forklift.p2hWarning') }}</span>
                            <span class="inline-flex items-center gap-1"><span class="h-2.5 w-2.5 rounded-sm bg-danger" /> {{ t('forklift.p2hFailed') }}</span>
                        </div>
                    </div>
                    <div :class="isTvMode ? 'mt-3 min-h-0 flex-1' : 'mt-4 h-48'" class="relative w-full">
                        <Bar :data="p2hChartData" :options="p2hChartOptions" />
                    </div>
                </div>
            </div>

            <template v-if="!isTvMode">
            <div class="grid gap-3 sm:grid-cols-4 lg:grid-cols-7">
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
            </template>
        </div>
    </component>
</template>
