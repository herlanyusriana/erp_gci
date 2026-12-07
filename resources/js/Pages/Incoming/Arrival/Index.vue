<script setup lang="ts">
import StatusBadge from '@/Components/StatusBadge.vue';
import { useI18n } from 'vue-i18n';
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import ActionButton from '@/Components/ActionButton.vue';
import Pagination from '@/Components/Pagination.vue';
import { Link } from '@inertiajs/vue3';
import { formatDate } from '@/utils/date';
import { arrivalSenderName, arrivalTypeBadgeClass, arrivalTypeLabel, resolveArrivalType } from '@/utils/arrivalType';
import { hasAnyPermission } from '@/utils/permissions';
import type { IncomingArrival, Paginated } from '@/types';

const { t } = useI18n();

const props = defineProps<{
    arrivals: Paginated<IncomingArrival>;
    filters: { search?: string; status?: string; arrival_type?: string | null };
}>();

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');
const arrivalType = ref(props.filters.arrival_type ?? '');
let timer: ReturnType<typeof setTimeout> | undefined;
function doSearch() {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(
        route('incoming-arrivals.index'),
        {
            search: search.value || undefined,
            status: status.value || undefined,
            arrival_type: arrivalType.value || undefined,
        },
        { preserveState: true, replace: true },
    ), 300);
}

function remove(a: IncomingArrival) {
    if (confirm(t('incoming.deleteArrival', { number: a.arrival_no }))) router.delete(route('incoming-arrivals.destroy', a.id));
}

function pipelineStage(a: IncomingArrival): { label: string; class: string } {
    if (a.status === 'cancelled') {
        return { label: t('incoming.status_cancelled') || 'Dibatalkan', class: 'bg-surface text-ink-secondary border border-borderline' };
    }

    const hasReceives = a.items?.some((it) => it.receives && it.receives.length > 0);
    if (a.status === 'completed' || hasReceives) {
        return { label: 'Received', class: 'bg-success/15 text-success-ink border border-success/30' };
    }

    if (a.iqc_status === 'passed') {
        return { label: 'IQC Pass', class: 'bg-info/15 text-info border border-info/30' };
    }
    if (a.iqc_status === 'rejected') {
        return { label: 'IQC Reject', class: 'bg-danger/15 text-danger border border-danger/30' };
    }

    return { label: 'Arrival', class: 'bg-warning/15 text-warning-ink border border-warning/30' };
}
</script>

<template>
    <Head :title="t('incoming.incomingArrival')" />
    <AppLayout>
        <BackButton :href="route('incoming-data')" class="mb-4" />

        <div class="mb-6 flex items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('incoming.incomingArrival') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('incoming.arrivalDescription') }}</p>
            </div>
            <div class="flex items-center gap-2">
                <Link
                    v-if="hasAnyPermission(['incoming.create'])"
                    :href="route('incoming-migrations.index')"
                    class="inline-flex items-center gap-1.5 rounded-md border border-borderline bg-surface px-4 py-2 text-sm font-semibold text-ink-primary transition hover:bg-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface"
                >
                    {{ t('incoming.migrationExcel') }}
                </Link>
                <Link
                    :href="route('incoming-arrivals.create')"
                    class="inline-flex items-center gap-1.5 rounded-md bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface"
                >
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg>
                    {{ t('incoming.add') }}
                </Link>
            </div>
        </div>

        <div class="mb-4 flex flex-col gap-3 sm:flex-row">
            <input v-model="search" @input="doSearch" type="search" :placeholder="t('incoming.searchArrival')" :aria-label="t('incoming.searchArrival')" class="w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary sm:w-80" />
            <select :aria-label="t('incoming.arrivalType')" v-model="arrivalType" @change="doSearch" class="w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary sm:w-44">
                <option value="">{{ t('incoming.allArrivalTypes') }}</option>
                <option value="import">{{ t('incoming.arrivalType_import') }}</option>
                <option value="local">{{ t('incoming.arrivalType_local') }}</option>
                <option value="osp_gci">{{ t('incoming.arrivalType_osp_gci') }}</option>
                <option value="osp_customer">{{ t('incoming.arrivalType_osp_customer') }}</option>
            </select>
            <select :aria-label="t('incoming.allStatuses')" v-model="status" @change="doSearch" class="w-full rounded-lg border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:ring-primary sm:w-40">
                <option value="">{{ t('incoming.allStatuses') }}</option>
                <option value="pending">{{ t('incoming.status_pending') }}</option>
                <option value="completed">{{ t('incoming.status_completed') }}</option>
                <option value="cancelled">{{ t('incoming.status_cancelled') }}</option>
            </select>
        </div>

        <div class="overflow-hidden rounded-xl border border-borderline bg-surface">
                        <div class="overflow-x-auto">
    <table class="min-w-full divide-y divide-borderline text-sm">
                    <thead class="bg-background">
                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                            <th scope="col" class="px-4 py-3">{{ t('incoming.arrivalNo') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.arrivalType') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.invoice') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.sender') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.items') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.eta') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.status') }}</th>
                            <th scope="col" class="px-4 py-3 text-right">{{ t('incoming.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-for="a in arrivals.data" :key="a.id" class="hover:bg-primary-light/40">
                            <td class="px-4 py-3">
                                <Link :href="route('incoming-arrivals.show', a.id)" class="font-medium text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface">{{ a.arrival_no }}</Link>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span :class="['inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold', arrivalTypeBadgeClass(resolveArrivalType(a))]">
                                    {{ arrivalTypeLabel(a, t) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-ink-primary">
                                <div>{{ a.invoice_no ?? a.delivery_note_no ?? '—' }}</div>
                                <div v-if="a.contract_no" class="text-xs text-ink-secondary font-mono">{{ a.contract_no }}</div>
                            </td>
                            <td class="px-4 py-3 text-ink-primary">{{ arrivalSenderName(a) }}</td>
                            <td class="px-4 py-3 tabular-nums text-ink-primary">{{ a.items_count ?? 0 }}</td>
                            <td class="px-4 py-3 text-ink-primary whitespace-nowrap">{{ formatDate(a.eta_gci ?? a.eta ?? a.invoice_date) }}</td>
                            <td class="px-4 py-3">
                                <span :class="['inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold', pipelineStage(a).class]">
                                    {{ pipelineStage(a).label }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end gap-1.5">
                                    <ActionButton :href="route('incoming-arrivals.show', a.id)" :label="t('incoming.view')" variant="view" />
                                    <ActionButton :href="route('incoming-arrivals.edit', a.id)" :label="t('incoming.edit')" variant="edit" />
                                    <ActionButton :label="t('incoming.delete')" variant="delete" @click="remove(a)" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="arrivals.data.length === 0">
                            <td colspan="8" class="px-4 py-12 text-center text-sm text-ink-secondary">{{ t('incoming.noArrivals') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="arrivals.links" />
    </AppLayout>
</template>