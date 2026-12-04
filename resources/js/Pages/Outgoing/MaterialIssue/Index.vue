<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { useConnectionStatus, useEcho } from '@laravel/echo-vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import type { MaterialIssueFifoOverride, MaterialIssuePostedEvent } from '@/types';

const { t, locale } = useI18n();

interface WoRow {
    work_order_id: number;
    wo_no: string;
    wo_status: string;
    fg_part_number: string | null;
    fg_part_name: string | null;
    fg_model?: string | null;
    slip_count: number;
    first_issued_date: string | null;
    last_issued_date: string | null;
    materials: Array<{ part_id: number; part_number: string | null; part_name: string | null; model?: string | null; qty: number; uom: string | null }>;
    status_by_uom: Array<{ uom: string; issued_qty: number; required_qty: number }>;
}

interface DetailLine {
    issue_id?: number;
    slip_no: string;
    issue_date: string | null;
    issued_by?: string | null;
    received_by?: string | null;
    part_number: string | null;
    part_name: string | null;
    model?: string | null;
    tag: string | null;
    qty: number;
    uom: string | null;
    invoice: string | null;
    supplier: string | null;
}

const props = withDefaults(
    defineProps<{
        rows: WoRow[];
        filters: { search?: string; date_from?: string; date_to?: string };
        summary: { work_order_count: number; slip_count: number; tag_count: number };
        overrides?: MaterialIssueFifoOverride[];
        pendingOverrideCount?: number;
        canApproveOverrides?: boolean;
    }>(),
    {
        overrides: () => [],
        pendingOverrideCount: 0,
        canApproveOverrides: false,
    },
);

const initialTab = typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('tab') === 'approvals'
    ? 'approvals'
    : 'monitoring';
const activeTab = ref<'monitoring' | 'approvals'>(initialTab);

const localRows = ref<WoRow[]>([...props.rows]);
watch(
    () => props.rows,
    (v) => {
        localRows.value = [...v];
    },
);

const search = ref(props.filters.search ?? '');
const dateFrom = ref(props.filters.date_from ?? '');
const dateTo = ref(props.filters.date_to ?? '');
let timer: ReturnType<typeof setTimeout> | undefined;

function applyFilters() {
    clearTimeout(timer);
    timer = setTimeout(
        () => router.get(route('material-issues.index'), {
            search: search.value || undefined,
            date_from: dateFrom.value || undefined,
            date_to: dateTo.value || undefined,
        }, { preserveState: true, replace: true }),
        300,
    );
}
watch([search, dateFrom, dateTo], applyFilters);

const fmt = (n: number | null | undefined) =>
    n == null ? '—' : Number(n).toLocaleString(locale.value, { maximumFractionDigits: 4 });

/** "400 / 700 KGM · 5 / 20 PCS" — rasio issued terhadap required. */
const statusLabel = (row: WoRow): string =>
    row.status_by_uom.length === 0
        ? '—'
        : row.status_by_uom.map((s) => `${fmt(s.issued_qty)} / ${fmt(s.required_qty)} ${s.uom ?? ''}`).join(' · ');

const itemLabel = (row: WoRow): string =>
    row.materials.length === 0
        ? '—'
        : row.materials.map((m) => m.part_number ?? '—').join(', ');

// ── Realtime: penyegaran per WO ──
//
// Event issue memuat work_order_id, bukan agregat per WO. Menghitung ulang
// rasio issued/required di klien akan menyimpang dari definisi backend, jadi
// event hanya menandai WO sebagai "kotor" lalu barisnya diambil ulang dari
// server. Beberapa event dalam 2 detik digabung menjadi satu permintaan.
const staleWorkOrders = new Set<number>();
const highlightedWorkOrders = ref<Set<number>>(new Set());
let flushTimer: ReturnType<typeof setTimeout> | undefined;
let highlightTimer: ReturnType<typeof setTimeout> | undefined;

const connectionStatus = useConnectionStatus();
const connectionLabel = computed(() => t(`outgoing.connection${connectionStatus.value.charAt(0).toUpperCase()}${connectionStatus.value.slice(1)}`));

function flushStaleRows() {
    const ids = [...staleWorkOrders];
    staleWorkOrders.clear();
    if (ids.length === 0) return;

    const params = new URLSearchParams();
    if (dateFrom.value) params.set('date_from', dateFrom.value);
    if (dateTo.value) params.set('date_to', dateTo.value);
    const query = params.toString() ? `?${params}` : '';

    Promise.all(ids.map(async (id) => {
        try {
            const res = await fetch(`${route('material-issues.row', id)}${query}`, { headers: { Accept: 'application/json' } });
            if (!res.ok) return null;
            const body = await res.json();
            return body.data as WoRow | null;
        } catch {
            return null;
        }
    })).then((results) => {
        const changed: number[] = [];
        const next = [...localRows.value];
        for (const fresh of results) {
            if (fresh === null) continue;
            const index = next.findIndex((row) => row.work_order_id === fresh.work_order_id);
            if (index >= 0) {
                next[index] = fresh;
            } else {
                next.unshift(fresh);
            }
            changed.push(fresh.work_order_id);
        }
        if (changed.length === 0) return;
        localRows.value = next;

        highlightedWorkOrders.value = new Set(changed);
        clearTimeout(highlightTimer);
        highlightTimer = setTimeout(() => { highlightedWorkOrders.value = new Set(); }, 5000);
    });
}

function handleIssuePosted(payload: { issue: MaterialIssuePostedEvent }) {
    const woId = payload.issue.work_order_id;
    if (!woId) return;

    staleWorkOrders.add(woId);
    clearTimeout(flushTimer);
    flushTimer = setTimeout(flushStaleRows, 2000);
}

useEcho<{ issue: MaterialIssuePostedEvent }>('issue-out-monitoring', '.material-issue.posted', handleIssuePosted);
useEcho('issue-out-monitoring', '.fifo-override.updated', () => {
    router.reload({ only: ['overrides', 'pendingOverrideCount'] });
});

// ── Modal approval bypass FIFO ──
const decisionOpen = ref(false);
const decisionMode = ref<'approve' | 'reject'>('approve');
const decisionTarget = ref<MaterialIssueFifoOverride | null>(null);
const decisionForm = useForm({ decision_notes: '' });

function openDecisionModal(item: MaterialIssueFifoOverride, mode: 'approve' | 'reject') {
    decisionTarget.value = item;
    decisionMode.value = mode;
    decisionForm.reset();
    decisionForm.clearErrors();
    decisionOpen.value = true;
}

function closeDecisionModal() {
    decisionOpen.value = false;
    decisionTarget.value = null;
    decisionForm.reset();
}

function submitDecision() {
    if (!decisionTarget.value) return;
    const routeName = decisionMode.value === 'approve'
        ? 'material-issues.fifo-overrides.approve'
        : 'material-issues.fifo-overrides.reject';
    decisionForm.post(route(routeName, decisionTarget.value.id), {
        preserveScroll: true,
        onSuccess: () => closeDecisionModal(),
    });
}

function overrideTone(status: string): 'warning' | 'success' | 'danger' | 'neutral' {
    if (status === 'approved') return 'success';
    if (status === 'rejected') return 'danger';
    if (status === 'pending') return 'warning';
    return 'neutral';
}

function formatDateTime(value: string | null): string {
    if (!value) return '—';
    const d = new Date(value);
    if (Number.isNaN(d.getTime())) return value;
    return d.toLocaleString(locale.value, {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}

// ── Modal detail ──
const detailOpen = ref(false);
const detailRow = ref<WoRow | null>(null);
const detailLines = ref<DetailLine[]>([]);
const detailLoading = ref(false);
const detailError = ref('');

async function openDetail(row: WoRow) {
    detailRow.value = row;
    detailOpen.value = true;
    detailLines.value = [];
    detailError.value = '';
    detailLoading.value = true;

    const params = new URLSearchParams();
    if (dateFrom.value) params.set('date_from', dateFrom.value);
    if (dateTo.value) params.set('date_to', dateTo.value);

    try {
        const res = await fetch(route('material-issues.detail', row.work_order_id) + (params.toString() ? `?${params}` : ''), {
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) throw new Error(String(res.status));
        const body = await res.json();
        detailLines.value = body.data ?? [];
    } catch {
        detailError.value = t('outgoing.detailFailed');
    } finally {
        detailLoading.value = false;
    }
}

function closeDetail() {
    detailOpen.value = false;
    detailRow.value = null;
    detailLines.value = [];
}
</script>

<template>
    <Head :title="t('outgoing.monitoringIssueOut')" />
    <AppLayout>
        <BackButton :href="route('outgoing-data')" class="mb-4" />

        <div class="mb-6">
            <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('outgoing.monitoringIssueOut') }}</h1>
            <p class="mt-1 text-sm text-ink-secondary">{{ t('outgoing.monitoringDescription') }}</p>
        </div>

        <div
            v-if="pendingOverrideCount > 0 && activeTab !== 'approvals'"
            role="status"
            class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-warning/30 bg-warning/10 px-4 py-3 text-sm text-warning-ink"
        >
            <span class="font-medium">{{ t('outgoing.pendingApprovalBanner', { n: pendingOverrideCount }) }}</span>
            <button
                type="button"
                class="rounded-md bg-warning px-3 py-1.5 text-xs font-semibold text-white transition hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-warning focus-visible:ring-offset-1 focus-visible:ring-offset-surface"
                @click="activeTab = 'approvals'"
            >
                {{ t('outgoing.openApprovalsTab') }}
            </button>
        </div>

        <div class="mb-5 flex items-center gap-2 border-b border-borderline">
            <button
                type="button"
                :class="[
                    'border-b-2 px-4 py-2.5 text-sm font-semibold transition focus-visible:outline-none',
                    activeTab === 'monitoring'
                        ? 'border-primary text-primary'
                        : 'border-transparent text-ink-secondary hover:text-ink-primary',
                ]"
                @click="activeTab = 'monitoring'"
            >
                {{ t('outgoing.tabMonitoring') }}
            </button>
            <button
                type="button"
                :class="[
                    'inline-flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-semibold transition focus-visible:outline-none',
                    activeTab === 'approvals'
                        ? 'border-primary text-primary'
                        : 'border-transparent text-ink-secondary hover:text-ink-primary',
                ]"
                @click="activeTab = 'approvals'"
            >
                <span>{{ t('outgoing.tabFifoApprovals') }}</span>
                <span
                    v-if="pendingOverrideCount > 0"
                    class="rounded-full bg-danger px-2 py-0.5 text-xs font-bold tabular-nums text-white"
                >
                    {{ pendingOverrideCount }}
                </span>
            </button>
        </div>

        <div v-if="activeTab === 'monitoring'">
            <div class="mb-4 grid gap-3 sm:grid-cols-3">
                <label class="text-sm text-ink-secondary">
                    <span class="mb-1 block font-medium">{{ t('outgoing.search') }}</span>
                    <input v-model="search" type="search" :placeholder="t('outgoing.searchWo')" :aria-label="t('outgoing.search')" class="w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary" />
                </label>
                <label class="text-sm text-ink-secondary">
                    <span class="mb-1 block font-medium">{{ t('outgoing.dateFrom') }}</span>
                    <input v-model="dateFrom" type="date" :aria-label="t('outgoing.dateFrom')" class="w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary" />
                </label>
                <label class="text-sm text-ink-secondary">
                    <span class="mb-1 block font-medium">{{ t('outgoing.dateTo') }}</span>
                    <input v-model="dateTo" type="date" :aria-label="t('outgoing.dateTo')" class="w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary" />
                </label>
            </div>

            <div class="mb-6 grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl border border-borderline bg-surface p-4">
                    <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('outgoing.summaryWorkOrders') }}</div>
                    <div class="mt-1 text-2xl font-bold tabular-nums text-ink-primary">{{ summary.work_order_count }}</div>
                </div>
                <div class="rounded-xl border border-borderline bg-surface p-4">
                    <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('outgoing.summarySlips') }}</div>
                    <div class="mt-1 text-2xl font-bold tabular-nums text-ink-primary">{{ summary.slip_count }}</div>
                </div>
                <div class="rounded-xl border border-borderline bg-surface p-4">
                    <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('outgoing.summaryTags') }}</div>
                    <div class="mt-1 text-2xl font-bold tabular-nums text-ink-primary">{{ summary.tag_count }}</div>
                </div>
            </div>

            <div class="mb-3 flex items-center gap-2 text-sm text-ink-secondary" role="status" aria-live="polite">
                <span class="h-2 w-2 rounded-full" :class="connectionStatus === 'connected' ? 'bg-success' : 'bg-warning'"></span>
                <span>{{ connectionLabel }}</span>
            </div>

            <div class="overflow-hidden rounded-xl border border-borderline bg-surface">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background">
                            <tr class="text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                                <th scope="col" class="px-4 py-3">{{ t('outgoing.workOrder') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('master.model') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('outgoing.issueDate') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('outgoing.item') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('outgoing.status') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('outgoing.lastIssued') }}</th>
                                <th scope="col" class="px-4 py-3 text-right">{{ t('outgoing.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline">
                            <tr
                                v-for="row in localRows"
                                :key="row.work_order_id"
                                :class="['hover:bg-primary-light/40', highlightedWorkOrders.has(row.work_order_id) ? 'bg-success/10' : '']"
                            >
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-ink-primary">{{ row.wo_no }}</div>
                                    <div class="text-xs text-ink-secondary">{{ row.fg_part_number ?? '' }} {{ row.fg_part_name ?? '' }}</div>
                                </td>
                                <td class="px-4 py-3 text-ink-secondary">{{ row.fg_model || '—' }}</td>
                                <td class="px-4 py-3 tabular-nums text-ink-primary">{{ row.first_issued_date ?? '—' }}</td>
                                <td class="px-4 py-3">
                                    <div class="text-ink-primary">{{ itemLabel(row) }}</div>
                                    <div class="text-xs text-ink-secondary">{{ t('outgoing.slipCount', { n: row.slip_count }) }}</div>
                                </td>
                                <td class="px-4 py-3 tabular-nums text-ink-primary">{{ statusLabel(row) }}</td>
                                <td class="px-4 py-3 tabular-nums text-ink-primary">{{ row.last_issued_date ?? '—' }}</td>
                                <td class="px-4 py-3 text-right">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-md border border-primary px-3 py-1.5 text-xs font-semibold text-primary transition hover:bg-primary-light focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface"
                                        @click="openDetail(row)"
                                    >
                                        <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z" /><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
                                        {{ t('outgoing.viewDetail') }}
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="localRows.length === 0">
                                <td colspan="7" class="px-4 py-12 text-center text-sm text-ink-secondary">{{ t('outgoing.empty') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div v-else class="overflow-hidden rounded-xl border border-borderline bg-surface">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-borderline text-sm">
                    <thead class="bg-background">
                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.status') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.workOrder') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.materialPartNo') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('master.model') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.requestedInvoice') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.suggestedInvoice') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.requester') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('outgoing.decidedBy') }}</th>
                            <th scope="col" class="px-4 py-3 text-right">{{ t('outgoing.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-for="o in overrides" :key="o.id" class="align-top hover:bg-primary-light/40">
                            <td class="px-4 py-3">
                                <StatusBadge :tone="overrideTone(o.status)">{{ t(`outgoing.fifoStatus_${o.status}`) }}</StatusBadge>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-ink-primary">{{ o.wo_no ?? '—' }}</div>
                                <div class="text-xs text-ink-secondary">{{ o.fg_part_number ?? '' }} {{ o.fg_part_name ?? '' }}</div>
                                <div v-if="o.fg_model" class="text-xs text-ink-secondary">{{ o.fg_model }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-ink-primary">{{ o.part_number ?? '—' }}</div>
                                <div class="text-xs text-ink-secondary">{{ o.part_name ?? '' }}</div>
                                <div class="mt-0.5 font-mono text-xs text-ink-secondary">{{ o.requested_tag }}</div>
                            </td>
                            <td class="px-4 py-3 text-ink-secondary">{{ o.model || '—' }}</td>
                            <td class="px-4 py-3 font-medium text-ink-primary">{{ o.requested_invoice || t('outgoing.noInvoice') }}</td>
                            <td class="px-4 py-3 text-ink-secondary">{{ o.suggested_invoice || t('outgoing.noInvoice') }}</td>
                            <td class="px-4 py-3">
                                <div class="text-ink-primary">{{ o.requested_operator_name || o.requester_name || '—' }}</div>
                                <div class="text-xs text-ink-secondary">{{ formatDateTime(o.requested_at) }}</div>
                                <div v-if="o.reason" class="mt-1 text-xs text-ink-primary">{{ o.reason }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="text-ink-primary">{{ o.decider_name || '—' }}</div>
                                <div class="text-xs text-ink-secondary">{{ formatDateTime(o.decided_at) }}</div>
                                <div v-if="o.decision_notes" class="mt-1 text-xs text-ink-secondary">{{ o.decision_notes }}</div>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div v-if="canApproveOverrides && o.status === 'pending'" class="flex justify-end gap-1.5">
                                    <button
                                        type="button"
                                        class="rounded-md bg-success px-3 py-1.5 text-xs font-semibold text-white transition hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-success"
                                        @click="openDecisionModal(o, 'approve')"
                                    >
                                        {{ t('outgoing.approve') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded-md bg-danger px-3 py-1.5 text-xs font-semibold text-white transition hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-danger"
                                        @click="openDecisionModal(o, 'reject')"
                                    >
                                        {{ t('outgoing.reject') }}
                                    </button>
                                </div>
                                <span v-else class="text-xs text-ink-secondary">—</span>
                            </td>
                        </tr>
                        <tr v-if="overrides.length === 0">
                            <td colspan="9" class="px-4 py-12 text-center text-sm text-ink-secondary">{{ t('outgoing.fifoApprovalEmpty') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal detail per WO -->
        <Modal :show="detailOpen" max-width="2xl" @close="closeDetail">
            <div class="p-6">
                <div class="mb-4 flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-bold text-ink-primary">{{ detailRow?.wo_no }}</h2>
                        <p class="text-sm text-ink-secondary">
                            {{ detailRow?.fg_part_number }} · {{ detailRow?.fg_part_name }}
                            <span v-if="detailRow?.fg_model"> · {{ detailRow.fg_model }}</span>
                        </p>
                    </div>
                    <button type="button" class="rounded-md p-1.5 text-ink-secondary transition hover:bg-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" :aria-label="t('common.close')" @click="closeDetail">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <p v-if="detailLoading" class="py-8 text-center text-sm text-ink-secondary">{{ t('common.loading') }}</p>
                <p v-else-if="detailError" class="py-8 text-center text-sm text-danger">{{ detailError }}</p>

                <div v-else class="overflow-x-auto rounded-lg border border-borderline">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background">
                            <tr class="text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                                <th scope="col" class="px-3 py-2">{{ t('outgoing.slipNo') }}</th>
                                <th scope="col" class="px-3 py-2">{{ t('outgoing.materialPartNo') }}</th>
                                <th scope="col" class="px-3 py-2">{{ t('master.model') }}</th>
                                <th scope="col" class="px-3 py-2">{{ t('outgoing.invoiceSupplier') }}</th>
                                <th scope="col" class="px-3 py-2">{{ t('outgoing.tagNo') }}</th>
                                <th scope="col" class="px-3 py-2 text-right">{{ t('outgoing.qty') }}</th>
                                <th scope="col" class="px-3 py-2">{{ t('outgoing.uom') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline">
                            <tr v-for="(line, idx) in detailLines" :key="`${line.slip_no}-${line.tag}-${idx}`">
                                <td class="px-3 py-2">
                                    <div class="font-medium text-ink-primary">{{ line.slip_no }}</div>
                                    <div class="text-xs text-ink-secondary">{{ line.issue_date ?? '' }}</div>
                                    <div v-if="line.issued_by || line.received_by" class="mt-0.5 text-xs text-ink-secondary">
                                        <span v-if="line.issued_by">{{ t('outgoing.issuedBy') }}: <strong class="font-medium text-ink-primary">{{ line.issued_by }}</strong></span>
                                        <span v-if="line.issued_by && line.received_by"> · </span>
                                        <span v-if="line.received_by">{{ t('outgoing.receivedBy') }}: <strong class="font-medium text-ink-primary">{{ line.received_by }}</strong></span>
                                    </div>
                                </td>
                                <td class="px-3 py-2">
                                    <div class="text-ink-primary">{{ line.part_number ?? '—' }}</div>
                                    <div class="text-xs text-ink-secondary">{{ line.part_name ?? '' }}</div>
                                </td>
                                <td class="px-3 py-2 text-ink-secondary">{{ line.model || '—' }}</td>
                                <td class="px-3 py-2">
                                    <div class="text-ink-primary">{{ line.invoice ?? '—' }}</div>
                                    <div class="text-xs text-ink-secondary">{{ line.supplier ?? '—' }}</div>
                                </td>
                                <td class="px-3 py-2 font-mono text-ink-primary">{{ line.tag ?? '—' }}</td>
                                <td class="px-3 py-2 text-right tabular-nums text-ink-primary">{{ fmt(line.qty) }}</td>
                                <td class="px-3 py-2 text-ink-secondary">{{ line.uom ?? '—' }}</td>
                            </tr>
                            <tr v-if="detailLines.length === 0">
                                <td colspan="7" class="px-3 py-8 text-center text-sm text-ink-secondary">{{ t('outgoing.empty') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </Modal>

        <!-- Modal konfirmasi keputusan approval FIFO -->
        <Modal :show="decisionOpen" max-width="md" @close="closeDecisionModal">
            <form @submit.prevent="submitDecision" class="p-6">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ decisionMode === 'approve' ? t('outgoing.approveTitle') : t('outgoing.rejectTitle') }}
                </h2>
                <div v-if="decisionTarget" class="mt-3 space-y-1 rounded-lg border border-borderline bg-background p-3 text-xs text-ink-secondary">
                    <div class="font-semibold text-ink-primary">{{ decisionTarget.wo_no }} · {{ decisionTarget.part_number }}</div>
                    <div>{{ decisionTarget.part_name }}<span v-if="decisionTarget.model"> · {{ decisionTarget.model }}</span></div>
                    <div>{{ t('outgoing.tagNo') }}: <span class="font-mono text-ink-primary">{{ decisionTarget.requested_tag }}</span></div>
                    <div>
                        {{ t('outgoing.requestedInvoice') }}: <strong class="text-ink-primary">{{ decisionTarget.requested_invoice || t('outgoing.noInvoice') }}</strong>
                        · {{ t('outgoing.suggestedInvoice') }}: {{ decisionTarget.suggested_invoice || t('outgoing.noInvoice') }}
                    </div>
                </div>

                <div class="mt-4">
                    <label for="decision-notes" class="text-xs font-semibold text-ink-secondary">{{ t('outgoing.decisionNotes') }}</label>
                    <input
                        id="decision-notes"
                        v-model="decisionForm.decision_notes"
                        type="text"
                        :placeholder="t('outgoing.decisionNotesHint')"
                        class="mt-1 w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary"
                    />
                    <InputError :message="decisionForm.errors.decision_notes" class="mt-1" />
                </div>

                <div class="mt-5 flex justify-end gap-2">
                    <button
                        type="button"
                        class="rounded-md border border-borderline bg-surface px-4 py-2 text-sm font-medium text-ink-primary transition hover:bg-background"
                        @click="closeDecisionModal"
                    >
                        {{ t('outgoing.cancel') }}
                    </button>
                    <button
                        type="submit"
                        :disabled="decisionForm.processing"
                        :class="[
                            'rounded-md px-4 py-2 text-sm font-semibold text-white transition disabled:opacity-60',
                            decisionMode === 'approve' ? 'bg-success hover:opacity-90' : 'bg-danger hover:opacity-90',
                        ]"
                    >
                        {{ decisionMode === 'approve' ? t('outgoing.approve') : t('outgoing.reject') }}
                    </button>
                </div>
            </form>
        </Modal>
    </AppLayout>
</template>
