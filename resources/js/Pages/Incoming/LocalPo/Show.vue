<script setup lang="ts">
import StatusBadge from '@/Components/StatusBadge.vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import { Head, Link } from '@inertiajs/vue3';
import { formatDate } from '@/utils/date';
import type { PurchaseOrder } from '@/types';

const { t } = useI18n();

const props = defineProps<{
    purchaseOrder: PurchaseOrder;
    arrivals?: Array<{
        id: number;
        arrival_no: string;
        arrival_type: string;
        is_local: boolean;
        invoice_date: string | null;
        invoice_no: string | null;
        delivery_note_no: string | null;
        status: string;
        iqc_status?: string | null;
        items_count: number;
    }>;
}>();

function formatQty(val: number | null | undefined): string {
    if (val == null) return '—';
    return Number(val).toLocaleString('en-US', { maximumFractionDigits: 4 });
}

function formatPrice(price: number | null): string {
    if (price == null) return '—';

    const amount = Number(price).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

    return props.purchaseOrder.currency ? `${props.purchaseOrder.currency} ${amount}` : amount;
}
</script>

<template>
    <Head :title="t('incoming.poTitle', { number: purchaseOrder.po_no })" />
    <AppLayout>
        <BackButton :href="route('local-pos.index')" class="mb-4" />

        <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ purchaseOrder.po_no }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">
                    {{ purchaseOrder.supplier?.supplier_name ?? '—' }}
                    · <StatusBadge uppercase :status="purchaseOrder.status">{{ purchaseOrder.status ? t('incoming.status_' + purchaseOrder.status) : '—' }}</StatusBadge>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a :href="route('local-pos.export-detail', purchaseOrder.id)" class="rounded-md border border-borderline px-4 py-2 text-sm font-medium text-ink-primary transition hover:bg-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface">{{ t('incoming.exportExcel') }}</a>
                <a :href="route('purchase-orders.print', purchaseOrder.id)" target="_blank" rel="noopener" class="rounded-md border border-borderline bg-surface px-4 py-2 text-sm font-semibold text-ink-primary transition hover:bg-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface">{{ t('incoming.printPo') }}</a>
                <Link :href="route('incoming-arrivals.create')" class="rounded-md border border-primary bg-surface px-4 py-2 text-sm font-semibold text-primary transition hover:bg-primary-light focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface">{{ t('incoming.arrival') }}</Link>
                <Link :href="route('local-pos.edit', purchaseOrder.id)" class="rounded-md bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface">{{ t('incoming.edit') }}</Link>
            </div>
        </div>

        <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border border-borderline bg-surface p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('incoming.poDate') }}</div>
                <div class="mt-1 font-semibold text-ink-primary">{{ formatDate(purchaseOrder.po_date) }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('incoming.supplier') }}</div>
                <div class="mt-1 font-semibold text-ink-primary">{{ purchaseOrder.supplier?.supplier_name ?? '—' }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('incoming.currency') }}</div>
                <div class="mt-1 font-semibold text-ink-primary">{{ purchaseOrder.currency ?? 'IDR' }}</div>
            </div>
            <div class="rounded-xl border border-borderline bg-surface p-4">
                <div class="text-xs font-semibold uppercase tracking-wide text-ink-secondary">{{ t('incoming.notes') }}</div>
                <div class="mt-1 text-ink-primary">{{ purchaseOrder.notes ?? '—' }}</div>
            </div>
        </div>

        <h2 class="mb-3 text-base font-semibold text-ink-primary">{{ t('incoming.items') }}</h2>
        <div class="overflow-hidden rounded-xl border border-borderline bg-surface">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-borderline text-sm">
                    <thead class="bg-background">
                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                            <th scope="col" class="px-4 py-3">{{ t('incoming.part') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('master.model') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.size') }}</th>
                            <th scope="col" class="px-4 py-3 text-right">{{ t('incoming.qty') }}</th>
                            <th scope="col" class="px-4 py-3 text-right">{{ t('incoming.arrivedQty') }}</th>
                            <th scope="col" class="px-4 py-3 text-right">{{ t('incoming.remaining') }}</th>
                            <th scope="col" class="px-4 py-3">{{ t('incoming.unit') }}</th>
                            <th scope="col" class="px-4 py-3 text-right">{{ t('incoming.price') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-for="item in purchaseOrder.items" :key="item.id" class="hover:bg-primary-light/40">
                            <td class="px-4 py-3 font-medium text-ink-primary">
                                {{ item.part?.part_number ?? '—' }}
                                <div v-if="item.part?.part_name" class="text-xs text-ink-secondary">{{ item.part.part_name }}</div>
                            </td>
                            <td class="px-4 py-3 text-ink-primary">{{ item.part?.model || '—' }}</td>
                            <td class="px-4 py-3 text-ink-primary">{{ item.size ?? '—' }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-ink-primary">{{ formatQty(item.qty) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-ink-secondary">{{ formatQty(item.arrived_qty ?? 0) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums font-semibold" :class="Number(item.remaining_qty ?? item.qty) <= 0 ? 'text-success' : 'text-warning'">
                                {{ formatQty(item.remaining_qty ?? item.qty) }}
                            </td>
                            <td class="px-4 py-3 text-ink-primary">{{ item.unit ?? '—' }}</td>
                            <td class="px-4 py-3 text-right tabular-nums text-ink-primary">{{ formatPrice(item.price) }}</td>
                        </tr>
                        <tr v-if="!purchaseOrder.items?.length">
                            <td colspan="8" class="px-4 py-12 text-center text-sm text-ink-secondary">{{ t('incoming.noItems') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-6">
            <h2 class="mb-3 min-w-0 break-words text-base font-semibold text-ink-primary">{{ t('incoming.arrivalHistory') }}</h2>
            <div class="overflow-hidden rounded-xl border border-borderline bg-surface">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-borderline text-sm">
                        <thead class="bg-background">
                            <tr class="text-left text-xs font-semibold text-ink-secondary">
                                <th scope="col" class="px-4 py-3">{{ t('incoming.arrivalNo') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('incoming.date') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('incoming.deliveryNoteNo') }} / {{ t('incoming.invoiceNo') }}</th>
                                <th scope="col" class="px-4 py-3 text-right">{{ t('incoming.items') }}</th>
                                <th scope="col" class="px-4 py-3">{{ t('incoming.status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-borderline">
                            <tr v-for="arv in arrivals ?? []" :key="arv.id" class="hover:bg-primary-light/40">
                                <td class="px-4 py-3 font-mono font-semibold text-primary">
                                    <Link :href="route('incoming-arrivals.show', arv.id)" class="hover:underline">
                                        {{ arv.arrival_no }}
                                    </Link>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink-primary">{{ formatDate(arv.invoice_date) }}</td>
                                <td class="px-4 py-3 text-ink-primary">{{ arv.delivery_note_no || arv.invoice_no || '—' }}</td>
                                <td class="px-4 py-3 text-right tabular-nums text-ink-primary">{{ arv.items_count }}</td>
                                <td class="px-4 py-3">
                                    <StatusBadge uppercase :status="arv.status">{{ t('incoming.status_' + arv.status) }}</StatusBadge>
                                </td>
                            </tr>
                            <tr v-if="!arrivals?.length">
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-ink-secondary">{{ t('incoming.noArrivals') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
