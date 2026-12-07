<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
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
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import Modal from '@/Components/Modal.vue';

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

interface OverviewPoint {
    period: number;
    short_label: string;
    label: string;
    period_target: number;
    period_actual: number;
    period_reject: number;
    target_cumulative: number;
    actual_cumulative: number | null;
    is_current: boolean;
}

interface MachineStatusRow {
    id: number;
    machine_code: string;
    machine_name: string;
    status: 'running' | 'idle' | 'stopped';
    actual: number;
    reject: number;
    target: number;
    downtime_minutes: number;
}

interface RejectSparkPoint {
    label: string;
    period_label: string;
    qty_reject: number;
    rate: number;
}

interface RejectDetailRow {
    machine_name: string;
    part_number: string;
    part_name: string;
    model: string;
    qty_good: number;
    qty_reject: number;
}

interface DowntimeDetailRow {
    id: number;
    machine_name: string;
    shift: string;
    category: string;
    reason: string;
    start_time: string | null;
    end_time: string | null;
    duration_minutes: number;
    operator_name: string;
    notes: string | null;
}

interface TopLineRow {
    rank: number;
    code: string;
    label: string;
    machine_name: string;
    actual: number;
    target: number;
    pct: number;
}

interface DashboardPayload {
    meta: {
        date: string;
        shift: '1' | '2' | '3' | 'all';
        current_shift: string;
        current_session_date: string;
        timezone: string;
        generated_at: string;
        display_time: string;
        is_live_shift: boolean;
    };
    kpis: {
        production_output: { actual: number; target: number; pct: number };
        production_efficiency: { value: number; target: number };
        machine_utilization: { value: number; target: number; available_minutes: number };
        quality_rate: { value: number; target: number; has_data: boolean; total_good: number; total_produced: number };
    };
    production_overview: {
        shift_label: string;
        points: OverviewPoint[];
    };
    machine_status: {
        total: number;
        running: number;
        idle: number;
        stopped: number;
        machines: MachineStatusRow[];
    };
    reject_rate: {
        value: number;
        target_max: number;
        total_reject: number;
        total_produced: number;
        sparkline: RejectSparkPoint[];
        details: RejectDetailRow[];
    };
    downtime_rate: {
        value: number;
        target_max: number;
        total_minutes: number;
        qdc_minutes: number;
        available_minutes: number;
        incident_count: number;
        details: DowntimeDetailRow[];
    };
    top_lines: TopLineRow[];
}

const props = defineProps<{
    dashboard: DashboardPayload;
}>();

const { t } = useI18n();

const selectedDate = ref(props.dashboard.meta.date);
const selectedShift = ref<'1' | '2' | '3' | 'all'>(props.dashboard.meta.shift);
const autoRefresh = ref(true);
const refreshing = ref(false);
const isTvMode = ref(typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('tv') === '1');
const liveClock = ref(props.dashboard.meta.display_time);

const activeModal = ref<'machines' | 'reject' | 'downtime' | null>(null);
const machineStatusFilter = ref<'all' | 'running' | 'idle' | 'stopped'>('all');

watch(
    () => props.dashboard.meta,
    (meta) => {
        selectedDate.value = meta.date;
        selectedShift.value = meta.shift;
        liveClock.value = meta.display_time;
    },
);

const toggleTvMode = async () => {
    isTvMode.value = !isTvMode.value;
    if (typeof document === 'undefined') {
        return;
    }
    try {
        if (isTvMode.value && !document.fullscreenElement) {
            await document.documentElement.requestFullscreen();
        } else if (!isTvMode.value && document.fullscreenElement) {
            await document.exitFullscreen();
        }
    } catch {
        // Fallback tanpa native fullscreen bila diblokir browser
    }
};

const handleFullscreenChange = () => {
    if (typeof document !== 'undefined' && !document.fullscreenElement && isTvMode.value) {
        const hasTvParam = new URLSearchParams(window.location.search).get('tv') === '1';
        if (!hasTvParam) {
            isTvMode.value = false;
        }
    }
};

const updateLiveClock = () => {
    try {
        const now = new Date();
        liveClock.value = new Intl.DateTimeFormat('en-US', {
            timeZone: props.dashboard.meta.timezone || 'Asia/Jakarta',
            month: 'short',
            day: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false,
        }).format(now);
    } catch {
        liveClock.value = props.dashboard.meta.display_time;
    }
};

const applyFilter = (date = selectedDate.value, shift = selectedShift.value) => {
    refreshing.value = true;
    const params: Record<string, string> = { date, shift };
    if (isTvMode.value) {
        params.tv = '1';
    }
    router.get(
        route('manufacturing-dashboard.index'),
        params,
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => {
                refreshing.value = false;
            },
        },
    );
};

const manualRefresh = () => {
    if (refreshing.value) {
        return;
    }
    refreshing.value = true;
    router.reload({
        only: ['dashboard'],
        onFinish: () => {
            refreshing.value = false;
        },
    });
};

let refreshTimer: ReturnType<typeof setInterval> | null = null;
let clockTimer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    updateLiveClock();
    clockTimer = setInterval(updateLiveClock, 1000);
    document.addEventListener('fullscreenchange', handleFullscreenChange);

    refreshTimer = setInterval(() => {
        if (autoRefresh.value && activeModal.value === null && !document.hidden) {
            manualRefresh();
        }
    }, 30000);
});

onUnmounted(() => {
    if (refreshTimer !== null) {
        clearInterval(refreshTimer);
    }
    if (clockTimer !== null) {
        clearInterval(clockTimer);
    }
    document.removeEventListener('fullscreenchange', handleFullscreenChange);
});

const fmtNumber = (val: number) =>
    new Intl.NumberFormat('en-US', { maximumFractionDigits: val % 1 === 0 ? 0 : 1 }).format(val);

const fmtCompact = (val: number) => {
    if (val >= 1000) {
        const k = val / 1000;
        return `${k % 1 === 0 ? k.toFixed(0) : k.toFixed(1)}K`;
    }
    return String(Math.round(val));
};

const clampPct = (val: number) => Math.max(0, Math.min(100, val));

// === 1. Chart.js Line Chart: Production Overview ===
const overviewChartData = computed<ChartData<'line'>>(() => {
    const pts = props.dashboard.production_overview.points;

    return {
        labels: pts.map((p) => p.short_label),
        datasets: [
            {
                label: t('production.mfgDashboard.actual'),
                data: pts.map((p) => p.actual_cumulative),
                borderColor: '#24106C',
                backgroundColor: 'rgba(36, 16, 108, 0.12)',
                fill: true,
                tension: 0.3,
                borderWidth: 3,
                pointRadius: pts.map((p) => (p.is_current ? 5.5 : 3.5)),
                pointHoverRadius: 6,
                pointBackgroundColor: '#24106C',
                pointBorderColor: '#FFFFFF',
                pointBorderWidth: 2,
                spanGaps: false,
            },
            {
                label: t('production.mfgDashboard.target'),
                data: pts.map((p) => p.target_cumulative),
                borderColor: '#64748B',
                backgroundColor: 'transparent',
                borderDash: [6, 5],
                borderWidth: 2,
                fill: false,
                tension: 0.2,
                pointRadius: 2.5,
                pointHoverRadius: 5,
                pointBackgroundColor: '#FFFFFF',
                pointBorderColor: '#64748B',
                pointBorderWidth: 1.5,
            },
        ],
    };
});

const overviewChartOptions = computed<ChartOptions<'line'>>(() => ({
    responsive: true,
    maintainAspectRatio: false,
    animation: {
        duration: 750,
        easing: 'easeOutQuart',
    },
    interaction: {
        mode: 'index',
        intersect: false,
    },
    plugins: {
        legend: {
            display: false,
        },
        tooltip: {
            backgroundColor: '#17202A',
            titleColor: '#FFFFFF',
            bodyColor: '#F7F9FC',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
                title: (items) => {
                    const idx = items[0]?.dataIndex ?? 0;
                    return props.dashboard.production_overview.points[idx]?.label ?? '';
                },
                afterBody: (items) => {
                    const idx = items[0]?.dataIndex ?? 0;
                    const pt = props.dashboard.production_overview.points[idx];
                    if (!pt) {
                        return '';
                    }
                    return `${t('production.mfgDashboard.periodOutput')}: ${fmtNumber(pt.period_actual)}`;
                },
            },
        },
    },
    scales: {
        x: {
            grid: {
                display: false,
            },
            ticks: {
                color: '#64748B',
                font: { size: 11, weight: 500 },
            },
        },
        y: {
            beginAtZero: true,
            grid: {
                color: '#D9E2EC',
            },
            border: {
                display: false,
            },
            ticks: {
                color: '#64748B',
                font: { size: 11 },
                callback: (value) => fmtCompact(Number(value)),
            },
        },
    },
}));

// === 2. Chart.js Doughnut Chart: Machine Status ===
const statusLegendItems = computed(() => {
    const ms = props.dashboard.machine_status;
    const total = ms.total;
    return [
        {
            key: 'running' as const,
            count: ms.running,
            pct: total > 0 ? Math.round((ms.running / total) * 100) : 0,
            color: '#15803D',
            label: t('production.mfgDashboard.statusRunning'),
        },
        {
            key: 'idle' as const,
            count: ms.idle,
            pct: total > 0 ? Math.round((ms.idle / total) * 100) : 0,
            color: '#B45309',
            label: t('production.mfgDashboard.statusIdle'),
        },
        {
            key: 'stopped' as const,
            count: ms.stopped,
            pct: total > 0 ? Math.round((ms.stopped / total) * 100) : 0,
            color: '#B91C1C',
            label: t('production.mfgDashboard.statusStopped'),
        },
    ];
});

const donutChartData = computed<ChartData<'doughnut'>>(() => ({
    labels: statusLegendItems.value.map((s) => s.label),
    datasets: [
        {
            data: statusLegendItems.value.map((s) => s.count),
            backgroundColor: statusLegendItems.value.map((s) => s.color),
            borderColor: '#FFFFFF',
            borderWidth: 3,
            hoverOffset: 6,
        },
    ],
}));

const donutChartOptions = computed<ChartOptions<'doughnut'>>(() => ({
    responsive: true,
    maintainAspectRatio: false,
    cutout: '70%',
    animation: {
        animateRotate: true,
        animateScale: true,
        duration: 750,
        easing: 'easeOutQuart',
    },
    plugins: {
        legend: {
            display: false,
        },
        tooltip: {
            backgroundColor: '#17202A',
            padding: 8,
            cornerRadius: 8,
            callbacks: {
                label: (ctx) => {
                    const item = statusLegendItems.value[ctx.dataIndex];
                    return item ? ` ${item.label}: ${item.count} (${item.pct}%)` : '';
                },
            },
        },
    },
    onClick: (_event, elements) => {
        if (elements.length > 0) {
            const clicked = statusLegendItems.value[elements[0].index];
            if (clicked) {
                openMachineModal(clicked.key);
            }
        }
    },
}));

// === 3. Chart.js Mini Bar Sparkline: Reject Rate ===
const rejectSparkData = computed<ChartData<'bar'>>(() => {
    const pts = props.dashboard.reject_rate.sparkline;
    return {
        labels: pts.map((p) => p.label),
        datasets: [
            {
                label: t('production.mfgDashboard.reject'),
                data: pts.map((p) => p.qty_reject),
                backgroundColor: pts.map((p) => (p.qty_reject > 0 ? '#B91C1C' : '#D9E2EC')),
                borderRadius: 4,
                minBarLength: 4,
            },
        ],
    };
});

const rejectSparkOptions = computed<ChartOptions<'bar'>>(() => ({
    responsive: true,
    maintainAspectRatio: false,
    animation: {
        duration: 650,
        easing: 'easeOutQuart',
    },
    plugins: {
        legend: { display: false },
        tooltip: {
            backgroundColor: '#17202A',
            padding: 8,
            cornerRadius: 8,
            callbacks: {
                title: (items) => {
                    const idx = items[0]?.dataIndex ?? 0;
                    return props.dashboard.reject_rate.sparkline[idx]?.period_label ?? '';
                },
                label: (ctx) => {
                    const pt = props.dashboard.reject_rate.sparkline[ctx.dataIndex];
                    return pt ? ` ${fmtNumber(pt.qty_reject)} ${t('production.mfgDashboard.rejectUnits')} (${pt.rate}%)` : '';
                },
            },
        },
    },
    scales: {
        x: {
            grid: { display: false },
            border: { display: false },
            ticks: { color: '#64748B', font: { size: 10 } },
        },
        y: {
            display: false,
            beginAtZero: true,
        },
    },
}));

// === 4. Chart.js Horizontal Bar: Top 5 Production Lines (Fixed Order 1-5) ===
const topLinesChartData = computed<ChartData<'bar'>>(() => ({
    labels: props.dashboard.top_lines.map((l) => `${l.rank}. ${l.label}`),
    datasets: [
        {
            label: t('production.mfgDashboard.actual'),
            data: props.dashboard.top_lines.map((l) => l.actual),
            backgroundColor: '#24106C',
            hoverBackgroundColor: '#1B0C52',
            borderRadius: 6,
            barThickness: 16,
            minBarLength: 2,
        },
    ],
}));

const topLinesChartOptions = computed<ChartOptions<'bar'>>(() => ({
    indexAxis: 'y',
    responsive: true,
    maintainAspectRatio: false,
    animation: {
        duration: 750,
        easing: 'easeOutQuart',
    },
    plugins: {
        legend: { display: false },
        tooltip: {
            backgroundColor: '#17202A',
            padding: 10,
            cornerRadius: 8,
            callbacks: {
                label: (ctx) => {
                    const line = props.dashboard.top_lines[ctx.dataIndex];
                    if (!line) {
                        return '';
                    }
                    const base = ` ${t('production.mfgDashboard.actual')}: ${fmtNumber(line.actual)}`;
                    return line.target > 0
                        ? `${base} / ${t('production.mfgDashboard.target')}: ${fmtNumber(line.target)} (${line.pct}%)`
                        : base;
                },
            },
        },
    },
    scales: {
        x: {
            beginAtZero: true,
            grid: { color: '#D9E2EC' },
            border: { display: false },
            ticks: {
                color: '#64748B',
                font: { size: 10 },
                callback: (val) => fmtCompact(Number(val)),
            },
        },
        y: {
            grid: { display: false },
            border: { display: false },
            ticks: {
                color: '#17202A',
                font: { size: 11, weight: 600 },
            },
        },
    },
}));

const openMachineModal = (filter: 'all' | 'running' | 'idle' | 'stopped' = 'all') => {
    machineStatusFilter.value = filter;
    activeModal.value = 'machines';
};

const filteredMachines = computed(() => {
    const rows = props.dashboard.machine_status.machines;
    if (machineStatusFilter.value === 'all') {
        return rows;
    }
    return rows.filter((m) => m.status === machineStatusFilter.value);
});

const statusBadgeClass = (status: 'running' | 'idle' | 'stopped') => {
    if (status === 'running') {
        return 'bg-success/10 text-success-ink border-success/30';
    }
    if (status === 'stopped') {
        return 'bg-danger/10 text-danger border-danger/30';
    }
    return 'bg-warning/10 text-warning-ink border-warning/30';
};
</script>

<template>
    <Head :title="t('production.mfgDashboard.title')" />
    <component :is="isTvMode ? 'div' : AppLayout" :class="isTvMode ? 'flex h-screen w-screen flex-col overflow-hidden bg-background p-4' : ''">
        <div :class="isTvMode ? 'flex min-h-0 flex-1 flex-col gap-4' : 'w-full space-y-5'">
            <!-- Header Bar (tanpa sidebar) -->
            <div
                :class="isTvMode ? 'px-5 py-3' : 'px-5 py-4'"
                class="flex flex-none flex-col gap-3 rounded-xl border border-borderline bg-surface shadow-sm lg:flex-row lg:items-center lg:justify-between"
            >
                <div class="flex flex-wrap items-center gap-3">
                    <BackButton v-if="!isTvMode" :href="route('launcher')" />
                    <img v-else src="/images/logo-mark.png" alt="Geum Cheon" class="h-8 w-8 rounded-md object-contain" />
                    <h1 :class="isTvMode ? 'text-2xl xl:text-3xl' : 'text-xl sm:text-2xl'" class="font-bold tracking-tight text-ink-primary">
                        {{ t('production.mfgDashboard.title') }}
                    </h1>
                    <span
                        v-if="props.dashboard.meta.is_live_shift"
                        class="inline-flex items-center gap-1.5 rounded-full border border-success/30 bg-success/10 px-2.5 py-0.5 text-xs font-semibold text-success-ink"
                    >
                        <span class="h-1.5 w-1.5 rounded-full bg-success" />
                        {{ t('production.mfgDashboard.liveShift', { shift: props.dashboard.meta.current_shift }) }}
                    </span>
                </div>

                <div class="flex flex-wrap items-center gap-2.5">
                    <!-- Date selector -->
                    <label class="inline-flex items-center gap-2 rounded-lg border border-borderline bg-background px-3 py-1.5 text-xs font-medium text-ink-primary">
                        <svg class="h-4 w-4 text-ink-secondary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5" />
                        </svg>
                        <input
                            v-model="selectedDate"
                            type="date"
                            class="border-0 bg-transparent p-0 text-xs font-semibold text-ink-primary focus:ring-0"
                            @change="applyFilter(selectedDate, selectedShift)"
                        />
                    </label>

                    <!-- Shift pills -->
                    <div class="inline-flex rounded-lg border border-borderline bg-background p-0.5">
                        <button
                            v-for="s in (['1', '2', '3', 'all'] as const)"
                            :key="s"
                            type="button"
                            :class="
                                selectedShift === s
                                    ? 'bg-primary text-white shadow-sm'
                                    : 'text-ink-secondary hover:text-ink-primary'
                            "
                            class="rounded-md px-2.5 py-1 text-xs font-semibold transition"
                            @click="applyFilter(selectedDate, s)"
                        >
                            {{ s === 'all' ? t('production.mfgDashboard.allShifts') : `S${s}` }}
                        </button>
                    </div>

                    <!-- Auto-refresh toggle -->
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
                        {{ autoRefresh ? t('production.mfgDashboard.autoRefreshOn') : t('production.mfgDashboard.autoRefreshOff') }}
                    </button>

                    <!-- Manual Refresh & Live Clock -->
                    <button
                        type="button"
                        :disabled="refreshing"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-borderline bg-surface px-2.5 py-1.5 text-xs font-semibold tabular-nums text-ink-primary transition hover:bg-background disabled:opacity-50"
                        @click="manualRefresh"
                    >
                        <svg :class="refreshing ? 'animate-spin' : ''" class="h-3.5 w-3.5 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" />
                        </svg>
                        <span class="hidden sm:inline">{{ liveClock }}</span>
                    </button>

                    <!-- TV Fullscreen Toggle -->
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
                        <svg v-if="!isTvMode" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15" />
                        </svg>
                        <svg v-else class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 9V4.5M9 9H4.5M9 9L3.75 3.75M9 15v4.5M9 15H4.5M9 15l-5.25 5.25M15 9h4.5M15 9V4.5M15 9l5.25-5.25M15 15h4.5M15 15v4.5m0-4.5l5.25 5.25" />
                        </svg>
                        {{ isTvMode ? t('production.mfgDashboard.exitTvMode') : t('production.mfgDashboard.tvMode') }}
                    </button>
                </div>
            </div>

            <!-- Row 1: 4 KPI Cards -->
            <div :class="isTvMode ? 'flex-none gap-4' : 'gap-5'" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
                <!-- KPI 1: Production Output -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-primary bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                        {{ t('production.mfgDashboard.productionOutput') }}
                    </p>
                    <div class="mt-2 flex items-baseline gap-1.5">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">
                            {{ fmtNumber(props.dashboard.kpis.production_output.actual) }}
                        </span>
                        <span class="text-xs font-medium text-ink-secondary">
                            {{ t('production.mfgDashboard.units') }}
                        </span>
                    </div>
                    <div class="mt-3 flex items-center justify-between text-xs">
                        <span class="text-ink-secondary">
                            {{ t('production.mfgDashboard.target') }}:
                            <strong class="tabular-nums text-ink-primary">{{ fmtNumber(props.dashboard.kpis.production_output.target) }}</strong>
                        </span>
                        <span class="font-bold tabular-nums text-primary">{{ props.dashboard.kpis.production_output.pct }}%</span>
                    </div>
                    <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div
                            class="h-full rounded-full bg-primary transition-all duration-700"
                            :style="{ width: `${clampPct(props.dashboard.kpis.production_output.pct)}%` }"
                        />
                    </div>
                </div>

                <!-- KPI 2: Production Efficiency -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-success bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                        {{ t('production.mfgDashboard.productionEfficiency') }}
                    </p>
                    <div class="mt-2 flex items-baseline gap-1">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">
                            {{ props.dashboard.kpis.production_efficiency.value.toFixed(1) }}%
                        </span>
                    </div>
                    <div class="mt-3 flex items-center justify-between text-xs">
                        <span class="text-ink-secondary">
                            {{ t('production.mfgDashboard.target') }}:
                            <strong class="tabular-nums text-ink-primary">{{ props.dashboard.kpis.production_efficiency.target }}%</strong>
                        </span>
                        <span
                            :class="
                                props.dashboard.kpis.production_efficiency.value >= props.dashboard.kpis.production_efficiency.target
                                    ? 'text-success-ink'
                                    : 'text-warning-ink'
                            "
                            class="font-semibold"
                        >
                            {{
                                props.dashboard.kpis.production_efficiency.value >= props.dashboard.kpis.production_efficiency.target
                                    ? t('production.mfgDashboard.onTarget')
                                    : t('production.mfgDashboard.belowTarget')
                            }}
                        </span>
                    </div>
                    <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div
                            class="h-full rounded-full bg-success transition-all duration-700"
                            :style="{ width: `${clampPct(props.dashboard.kpis.production_efficiency.value)}%` }"
                        />
                    </div>
                </div>

                <!-- KPI 3: Machine Utilization -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-warning bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                        {{ t('production.mfgDashboard.machineUtilization') }}
                    </p>
                    <div class="mt-2 flex items-baseline gap-1">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">
                            {{ props.dashboard.kpis.machine_utilization.value.toFixed(1) }}%
                        </span>
                    </div>
                    <div class="mt-3 flex items-center justify-between text-xs">
                        <span class="text-ink-secondary">
                            {{ t('production.mfgDashboard.target') }}:
                            <strong class="tabular-nums text-ink-primary">{{ props.dashboard.kpis.machine_utilization.target }}%</strong>
                        </span>
                        <span class="tabular-nums text-ink-secondary">
                            {{ fmtNumber(props.dashboard.kpis.machine_utilization.available_minutes) }} {{ t('production.mfgDashboard.min') }}
                        </span>
                    </div>
                    <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div
                            class="h-full rounded-full bg-warning transition-all duration-700"
                            :style="{ width: `${clampPct(props.dashboard.kpis.machine_utilization.value)}%` }"
                        />
                    </div>
                </div>

                <!-- KPI 4: Quality Rate -->
                <div class="rounded-xl border border-borderline border-t-4 border-t-info bg-surface p-5 shadow-sm">
                    <p class="text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                        {{ t('production.mfgDashboard.qualityRate') }}
                    </p>
                    <div class="mt-2 flex items-baseline gap-1">
                        <span class="text-3xl font-bold tabular-nums text-ink-primary">
                            {{
                                props.dashboard.kpis.quality_rate.has_data
                                    ? `${props.dashboard.kpis.quality_rate.value.toFixed(1)}%`
                                    : '—'
                            }}
                        </span>
                    </div>
                    <div class="mt-3 flex items-center justify-between text-xs">
                        <span class="text-ink-secondary">
                            {{ t('production.mfgDashboard.target') }}:
                            <strong class="tabular-nums text-ink-primary">{{ props.dashboard.kpis.quality_rate.target }}%</strong>
                        </span>
                        <span class="tabular-nums text-ink-secondary">
                            {{ fmtNumber(props.dashboard.kpis.quality_rate.total_good) }} / {{ fmtNumber(props.dashboard.kpis.quality_rate.total_produced) }}
                        </span>
                    </div>
                    <div class="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-background">
                        <div
                            class="h-full rounded-full bg-info transition-all duration-700"
                            :style="{ width: `${props.dashboard.kpis.quality_rate.has_data ? clampPct(props.dashboard.kpis.quality_rate.value) : 0}%` }"
                        />
                    </div>
                </div>
            </div>

            <!-- Row 2: Production Overview (Chart.js Line) + Machine Status (Chart.js Doughnut) -->
            <div :class="isTvMode ? 'min-h-0 flex-1 gap-4' : 'gap-5'" class="grid grid-cols-1 lg:grid-cols-12">
                <!-- Production Overview -->
                <div class="flex min-h-0 flex-col rounded-xl border border-borderline bg-surface p-5 shadow-sm lg:col-span-7">
                    <div class="flex flex-none flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">
                                {{ t('production.mfgDashboard.productionOverview') }}
                            </h2>
                            <p class="mt-0.5 text-xs text-ink-secondary">
                                {{
                                    props.dashboard.production_overview.shift_label === 'all'
                                        ? t('production.mfgDashboard.overviewSubtitleAll')
                                        : t('production.mfgDashboard.overviewSubtitleShift', { shift: props.dashboard.production_overview.shift_label })
                                }}
                            </p>
                        </div>
                        <div class="flex items-center gap-4 text-xs font-medium text-ink-secondary">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-0.5 w-5 rounded bg-primary" />
                                {{ t('production.mfgDashboard.actual') }}
                            </span>
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-0.5 w-5 border-t-2 border-dashed border-ink-secondary" />
                                {{ t('production.mfgDashboard.target') }}
                            </span>
                        </div>
                    </div>

                    <div :class="isTvMode ? 'mt-3 min-h-0 flex-1' : 'mt-4 h-64'" class="relative w-full">
                        <Line :data="overviewChartData" :options="overviewChartOptions" />
                    </div>
                </div>

                <!-- Machine Status (Chart.js Doughnut) -->
                <div class="flex min-h-0 flex-col justify-between rounded-xl border border-borderline bg-surface p-5 shadow-sm lg:col-span-5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">
                            {{ t('production.mfgDashboard.machineStatus') }}
                        </h2>
                        <button
                            type="button"
                            class="text-xs font-semibold text-primary hover:text-primary-hover"
                            @click="openMachineModal('all')"
                        >
                            {{ t('production.mfgDashboard.viewDetails') }}
                        </button>
                    </div>

                    <div class="my-4 flex flex-col items-center justify-around gap-6 sm:flex-row">
                        <div class="relative h-44 w-44">
                            <Doughnut :data="donutChartData" :options="donutChartOptions" />
                            <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                                <span class="text-3xl font-bold tabular-nums text-ink-primary">
                                    {{ props.dashboard.machine_status.total }}
                                </span>
                                <span class="text-xs font-medium text-ink-secondary">
                                    {{ t('production.mfgDashboard.total') }}
                                </span>
                            </div>
                        </div>

                        <div class="w-full space-y-2.5 sm:w-48">
                            <button
                                v-for="seg in statusLegendItems"
                                :key="seg.key"
                                type="button"
                                class="flex w-full items-center justify-between rounded-lg border border-transparent px-2.5 py-1.5 text-left text-sm transition hover:border-borderline hover:bg-background"
                                @click="openMachineModal(seg.key)"
                            >
                                <span class="inline-flex items-center gap-2 font-medium text-ink-primary">
                                    <span class="h-2.5 w-2.5 rounded-full" :style="{ backgroundColor: seg.color }" />
                                    {{ seg.label }}
                                </span>
                                <span class="font-semibold tabular-nums text-ink-primary">
                                    {{ seg.count }}
                                    <span class="text-xs font-normal text-ink-secondary">({{ seg.pct }}%)</span>
                                </span>
                            </button>
                        </div>
                    </div>

                    <p class="text-[11px] text-ink-secondary">
                        {{ t('production.mfgDashboard.machineStatusHint') }}
                    </p>
                </div>
            </div>

            <!-- Row 3: Reject Rate + Downtime Rate + Top 5 Production Lines -->
            <div :class="isTvMode ? 'min-h-0 flex-1 gap-4' : 'gap-5'" class="grid grid-cols-1 md:grid-cols-3">
                <!-- Reject Rate (replaces Energy Consumption) -->
                <div class="flex min-h-0 flex-col justify-between rounded-xl border border-borderline bg-surface p-5 shadow-sm">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">
                            {{ t('production.mfgDashboard.rejectRate') }}
                        </h2>
                        <span class="rounded-full border border-borderline bg-background px-2 py-0.5 text-[11px] font-semibold tabular-nums text-ink-secondary">
                            {{ t('production.mfgDashboard.maxTarget', { val: `${props.dashboard.reject_rate.target_max}%` }) }}
                        </span>
                    </div>

                    <div class="mt-4 flex items-center gap-3">
                        <div
                            :class="
                                props.dashboard.reject_rate.value > props.dashboard.reject_rate.target_max
                                    ? 'bg-danger/10 text-danger'
                                    : 'bg-success/10 text-success'
                            "
                            class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl"
                        >
                            <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z" />
                            </svg>
                        </div>
                        <div>
                            <div class="text-3xl font-bold tabular-nums text-ink-primary">
                                {{ props.dashboard.reject_rate.value.toFixed(2) }}%
                            </div>
                            <div class="text-xs text-ink-secondary">
                                <strong class="tabular-nums text-ink-primary">{{ fmtNumber(props.dashboard.reject_rate.total_reject) }}</strong>
                                {{ t('production.mfgDashboard.rejectUnits') }}
                            </div>
                        </div>
                    </div>

                    <!-- Chart.js Mini Bar Sparkline per Period -->
                    <div :class="isTvMode ? 'mt-3 flex min-h-0 flex-1 flex-col' : 'mt-4'">
                        <div :class="isTvMode ? 'min-h-0 flex-1' : 'h-24'" class="relative w-full">
                            <Bar :data="rejectSparkData" :options="rejectSparkOptions" />
                        </div>
                        <div class="mt-1.5 flex items-center justify-between text-[11px] text-ink-secondary">
                            <span>{{ t('production.mfgDashboard.rejectByPeriod') }}</span>
                            <button
                                type="button"
                                class="font-semibold text-primary hover:text-primary-hover"
                                @click="activeModal = 'reject'"
                            >
                                {{ t('production.mfgDashboard.viewRejectDetails') }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Downtime Rate (replaces Alarm Summary) -->
                <div class="flex flex-col justify-between rounded-xl border border-borderline bg-surface p-5 shadow-sm">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">
                            {{ t('production.mfgDashboard.downtimeRate') }}
                        </h2>
                        <span class="rounded-full border border-borderline bg-background px-2 py-0.5 text-[11px] font-semibold tabular-nums text-ink-secondary">
                            {{ t('production.mfgDashboard.maxTarget', { val: `${props.dashboard.downtime_rate.target_max}%` }) }}
                        </span>
                    </div>

                    <div class="my-5 flex items-center justify-center gap-4">
                        <div
                            :class="
                                props.dashboard.downtime_rate.value > props.dashboard.downtime_rate.target_max
                                    ? 'bg-danger/10 text-danger'
                                    : 'bg-warning/10 text-warning'
                            "
                            class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl"
                        >
                            <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div>
                            <div class="text-3xl font-bold tabular-nums text-ink-primary">
                                {{ props.dashboard.downtime_rate.value.toFixed(2) }}%
                            </div>
                            <div class="mt-0.5 text-xs text-ink-secondary">
                                <strong class="tabular-nums text-ink-primary">{{ fmtNumber(props.dashboard.downtime_rate.total_minutes) }}</strong>
                                {{ t('production.mfgDashboard.min') }} ·
                                <strong class="tabular-nums text-ink-primary">{{ props.dashboard.downtime_rate.incident_count }}</strong>
                                {{ t('production.mfgDashboard.incidents') }}
                            </div>
                            <div v-if="props.dashboard.downtime_rate.qdc_minutes > 0" class="mt-0.5 text-[11px] text-ink-secondary">
                                QDC: <strong class="tabular-nums">{{ fmtNumber(props.dashboard.downtime_rate.qdc_minutes) }}</strong> {{ t('production.mfgDashboard.min') }}
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between border-t border-borderline pt-3 text-xs">
                        <span class="text-ink-secondary">
                            {{ t('production.mfgDashboard.availableTime') }}:
                            <strong class="tabular-nums text-ink-primary">{{ fmtNumber(props.dashboard.downtime_rate.available_minutes) }}</strong> {{ t('production.mfgDashboard.min') }}
                        </span>
                        <button
                            type="button"
                            class="font-semibold text-primary hover:text-primary-hover"
                            @click="activeModal = 'downtime'"
                        >
                            {{ t('production.mfgDashboard.viewDowntimeDetails') }}
                        </button>
                    </div>
                </div>

                <!-- Top 5 Production Lines (Chart.js Horizontal Bar, Fixed Order 1-5) -->
                <div class="flex min-h-0 flex-col justify-between rounded-xl border border-borderline bg-surface p-5 shadow-sm">
                    <div class="flex flex-none items-center justify-between gap-2">
                        <h2 class="text-sm font-bold uppercase tracking-wider text-ink-primary">
                            {{ t('production.mfgDashboard.topProductionLines') }}
                        </h2>
                        <span class="text-[11px] text-ink-secondary">{{ t('production.mfgDashboard.units') }}</span>
                    </div>

                    <div :class="isTvMode ? 'mt-2 min-h-0 flex-1' : 'mt-3 h-48'" class="relative w-full">
                        <Bar :data="topLinesChartData" :options="topLinesChartOptions" />
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal: Machine Status Detail -->
        <Modal :show="activeModal === 'machines'" max-width="4xl" @close="activeModal = null">
            <div class="p-6">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-borderline pb-3">
                    <h3 class="text-lg font-bold text-ink-primary">{{ t('production.mfgDashboard.machineStatusDetail') }}</h3>
                    <div class="flex items-center gap-1.5">
                        <button
                            v-for="st in (['all', 'running', 'idle', 'stopped'] as const)"
                            :key="st"
                            type="button"
                            :class="
                                machineStatusFilter === st
                                    ? 'bg-primary text-white'
                                    : 'border border-borderline bg-background text-ink-secondary hover:text-ink-primary'
                            "
                            class="rounded-md px-2.5 py-1 text-xs font-semibold transition"
                            @click="machineStatusFilter = st"
                        >
                            {{
                                st === 'all'
                                    ? t('production.mfgDashboard.all')
                                    : st === 'running'
                                      ? t('production.mfgDashboard.statusRunning')
                                      : st === 'idle'
                                        ? t('production.mfgDashboard.statusIdle')
                                        : t('production.mfgDashboard.statusStopped')
                            }}
                        </button>
                    </div>
                </div>

                <div class="mt-4 max-h-96 overflow-y-auto">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background text-left text-xs font-semibold uppercase text-ink-secondary">
                            <tr>
                                <th class="px-3 py-2">{{ t('production.machine') }}</th>
                                <th class="px-3 py-2">{{ t('production.status') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('production.mfgDashboard.actual') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('production.mfgDashboard.target') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('production.mfgDashboard.downtimeMin') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline bg-surface">
                            <tr v-for="m in filteredMachines" :key="m.id">
                                <td class="px-3 py-2 font-medium text-ink-primary">{{ m.machine_name }}</td>
                                <td class="px-3 py-2">
                                    <span :class="statusBadgeClass(m.status)" class="inline-flex rounded-full border px-2 py-0.5 text-xs font-semibold">
                                        {{
                                            m.status === 'running'
                                                ? t('production.mfgDashboard.statusRunning')
                                                : m.status === 'stopped'
                                                  ? t('production.mfgDashboard.statusStopped')
                                                  : t('production.mfgDashboard.statusIdle')
                                        }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-right tabular-nums text-ink-primary">{{ fmtNumber(m.actual) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums text-ink-secondary">{{ fmtNumber(m.target) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums" :class="m.downtime_minutes > 0 ? 'font-semibold text-danger' : 'text-ink-secondary'">
                                    {{ m.downtime_minutes }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex justify-end">
                    <button
                        type="button"
                        class="rounded-lg border border-borderline bg-surface px-4 py-2 text-xs font-semibold text-ink-primary hover:bg-background"
                        @click="activeModal = null"
                    >
                        {{ t('common.close') }}
                    </button>
                </div>
            </div>
        </Modal>

        <!-- Modal: Reject Details -->
        <Modal :show="activeModal === 'reject'" max-width="4xl" @close="activeModal = null">
            <div class="p-6">
                <div class="border-b border-borderline pb-3">
                    <h3 class="text-lg font-bold text-ink-primary">{{ t('production.mfgDashboard.rejectDetailTitle') }}</h3>
                </div>

                <div v-if="props.dashboard.reject_rate.details.length === 0" class="py-10 text-center text-sm text-ink-secondary">
                    {{ t('production.mfgDashboard.noRejectData') }}
                </div>
                <div v-else class="mt-4 max-h-96 overflow-y-auto">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background text-left text-xs font-semibold uppercase text-ink-secondary">
                            <tr>
                                <th class="px-3 py-2">{{ t('production.machine') }}</th>
                                <th class="px-3 py-2">{{ t('master.partNumber') }}</th>
                                <th class="px-3 py-2">{{ t('master.partName') }}</th>
                                <th class="px-3 py-2">{{ t('master.model') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('production.mfgDashboard.good') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('production.mfgDashboard.reject') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline bg-surface">
                            <tr v-for="(row, idx) in props.dashboard.reject_rate.details" :key="idx">
                                <td class="px-3 py-2 font-medium text-ink-primary">{{ row.machine_name }}</td>
                                <td class="px-3 py-2 font-mono text-xs text-ink-primary">{{ row.part_number }}</td>
                                <td class="px-3 py-2 text-ink-primary">{{ row.part_name }}</td>
                                <td class="px-3 py-2 text-ink-secondary">{{ row.model }}</td>
                                <td class="px-3 py-2 text-right tabular-nums text-ink-primary">{{ fmtNumber(row.qty_good) }}</td>
                                <td class="px-3 py-2 text-right font-bold tabular-nums text-danger">{{ fmtNumber(row.qty_reject) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex justify-end">
                    <button
                        type="button"
                        class="rounded-lg border border-borderline bg-surface px-4 py-2 text-xs font-semibold text-ink-primary hover:bg-background"
                        @click="activeModal = null"
                    >
                        {{ t('common.close') }}
                    </button>
                </div>
            </div>
        </Modal>

        <!-- Modal: Downtime Details -->
        <Modal :show="activeModal === 'downtime'" max-width="4xl" @close="activeModal = null">
            <div class="p-6">
                <div class="border-b border-borderline pb-3">
                    <h3 class="text-lg font-bold text-ink-primary">{{ t('production.mfgDashboard.downtimeDetailTitle') }}</h3>
                </div>

                <div v-if="props.dashboard.downtime_rate.details.length === 0" class="py-10 text-center text-sm text-ink-secondary">
                    {{ t('production.mfgDashboard.noDowntimeData') }}
                </div>
                <div v-else class="mt-4 max-h-96 overflow-y-auto">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background text-left text-xs font-semibold uppercase text-ink-secondary">
                            <tr>
                                <th class="px-3 py-2">{{ t('production.machine') }}</th>
                                <th class="px-3 py-2">{{ t('production.mfgDashboard.category') }}</th>
                                <th class="px-3 py-2">{{ t('production.mfgDashboard.reason') }}</th>
                                <th class="px-3 py-2">{{ t('production.mfgDashboard.timeRange') }}</th>
                                <th class="px-3 py-2 text-right">{{ t('production.mfgDashboard.downtimeMin') }}</th>
                                <th class="px-3 py-2">{{ t('production.mfgDashboard.operator') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline bg-surface">
                            <tr v-for="dt in props.dashboard.downtime_rate.details" :key="dt.id">
                                <td class="px-3 py-2 font-medium text-ink-primary">{{ dt.machine_name }}</td>
                                <td class="px-3 py-2 uppercase text-xs font-semibold text-ink-secondary">{{ dt.category }}</td>
                                <td class="px-3 py-2 text-ink-primary">{{ dt.reason }}</td>
                                <td class="px-3 py-2 font-mono text-xs text-ink-secondary">
                                    {{ dt.start_time || '—' }} - {{ dt.end_time || '...' }}
                                </td>
                                <td class="px-3 py-2 text-right font-bold tabular-nums text-danger">{{ dt.duration_minutes }}</td>
                                <td class="px-3 py-2 text-ink-secondary">{{ dt.operator_name }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex justify-end">
                    <button
                        type="button"
                        class="rounded-lg border border-borderline bg-surface px-4 py-2 text-xs font-semibold text-ink-primary hover:bg-background"
                        @click="activeModal = null"
                    >
                        {{ t('common.close') }}
                    </button>
                </div>
            </div>
        </Modal>
    </component>
</template>
