<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import Pagination from '@/Components/Pagination.vue';
import type { Paginated } from '@/types';

interface NgStockRow {
    id: number;
    tag: string;
    qty: number;
    qty_unit: string;
    location_code: string | null;
    part?: { id: number; part_number: string; part_name: string; model: string | null } | null;
    material_return?: {
        id: number;
        return_no: string;
        ng_reason: string | null;
        work_order?: { id: number; wo_no: string } | null;
    } | null;
}

interface NgUsageRow {
    id: number;
    usage_no: string;
    tag: string;
    usage_type: string;
    qty: number;
    uom: string;
    reason: string;
    executed_at: string | null;
    part?: { id: number; part_number: string; part_name: string; model: string | null } | null;
    work_order?: { id: number; wo_no: string } | null;
    authorizer?: { id: number; name: string } | null;
    executor?: { id: number; name: string } | null;
}

const props = defineProps<{
    tab: 'stocks' | 'usages';
    stocks: Paginated<NgStockRow>;
    usages: Paginated<NgUsageRow>;
    filters: { search: string };
    ngReasons: Record<string, string>;
}>();

const { t } = useI18n();
const search = ref(props.filters.search);
const activeTab = ref<'stocks' | 'usages'>(props.tab);

let timer: ReturnType<typeof setTimeout> | null = null;
watch([search, activeTab], () => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => {
        router.get(
            route('stock-ng.index'),
            {
                tab: activeTab.value,
                search: search.value || undefined,
            },
            { preserveState: true, replace: true },
        );
    }, 250);
});

function usageTypeLabel(type: string): string {
    switch (type) {
        case 'special_using':
            return t('materialReturn.usageSpecialUsing');
        case 'scrap':
            return t('materialReturn.usageScrap');
        case 'return_supplier':
            return t('materialReturn.usageReturnSupplier');
        default:
            return type;
    }
}
</script>

<template>
    <AppLayout>
        <Head :title="t('materialReturn.stockNgTitle')" />
        <BackButton :href="route('production-data')" class="mb-4" />

        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('materialReturn.stockNgTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('materialReturn.stockNgSubtitle') }}</p>
            </div>
            <Link
                :href="route('material-returns.index')"
                class="inline-flex items-center rounded-lg border border-borderline bg-surface px-3.5 py-2 text-sm font-medium text-ink-primary hover:bg-background"
            >
                {{ t('materialReturn.backToReturns') }}
            </Link>
        </div>

        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div class="inline-flex rounded-lg border border-borderline bg-surface p-1">
                <button
                    type="button"
                    class="rounded-md px-3.5 py-1.5 text-sm font-medium transition"
                    :class="activeTab === 'stocks' ? 'bg-primary text-white' : 'text-ink-secondary hover:text-ink-primary'"
                    @click="activeTab = 'stocks'"
                >
                    {{ t('materialReturn.tabActiveNg') }}
                </button>
                <button
                    type="button"
                    class="rounded-md px-3.5 py-1.5 text-sm font-medium transition"
                    :class="activeTab === 'usages' ? 'bg-primary text-white' : 'text-ink-secondary hover:text-ink-primary'"
                    @click="activeTab = 'usages'"
                >
                    {{ t('materialReturn.tabUsageHistory') }}
                </button>
            </div>
            <input
                v-model="search"
                type="text"
                :placeholder="t('materialReturn.searchPlaceholder')"
                class="min-w-[240px] rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none"
            />
        </div>

        <div v-if="activeTab === 'stocks'" class="overflow-x-auto rounded-xl border border-borderline bg-surface shadow-sm">
            <table class="min-w-full divide-y divide-borderline text-sm">
                <thead class="bg-background/70 text-left text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                    <tr>
                        <th class="px-4 py-3">Tag NG</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colPartNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colPartName') }}</th>
                        <th class="px-4 py-3">{{ t('master.model') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colLocation') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('materialReturn.colQty') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colReturnNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.ngReason') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colActions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-borderline bg-surface">
                    <tr v-if="stocks.data.length === 0">
                        <td colspan="9" class="px-4 py-8 text-center text-ink-secondary">{{ t('materialReturn.emptyNgStocks') }}</td>
                    </tr>
                    <tr v-for="row in stocks.data" :key="row.id" class="hover:bg-background/50">
                        <td class="whitespace-nowrap px-4 py-3 font-semibold text-danger">{{ row.tag }}</td>
                        <td class="whitespace-nowrap px-4 py-3 font-medium text-ink-primary">{{ row.part?.part_number ?? '—' }}</td>
                        <td class="px-4 py-3 text-ink-primary">{{ row.part?.part_name ?? '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-ink-secondary">{{ row.part?.model || '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-ink-primary">{{ row.location_code || '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-ink-primary">
                            {{ row.qty }} {{ row.qty_unit }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-xs">
                            <div class="font-medium text-ink-primary">{{ row.material_return?.return_no ?? '—' }}</div>
                            <div class="text-ink-secondary">{{ row.material_return?.work_order?.wo_no ?? '' }}</div>
                        </td>
                        <td class="px-4 py-3 text-xs text-danger">
                            {{ row.material_return?.ng_reason ? (ngReasons[row.material_return.ng_reason] ?? row.material_return.ng_reason) : '—' }}
                        </td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <a :href="route('stock-ng.label', row.id)" target="_blank" class="text-xs font-medium text-info hover:underline">
                                {{ t('materialReturn.printLabel') }}
                            </a>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-else class="overflow-x-auto rounded-xl border border-borderline bg-surface shadow-sm">
            <table class="min-w-full divide-y divide-borderline text-sm">
                <thead class="bg-background/70 text-left text-xs font-semibold uppercase tracking-wider text-ink-secondary">
                    <tr>
                        <th class="px-4 py-3">{{ t('materialReturn.colUsageNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colUsageType') }}</th>
                        <th class="px-4 py-3">Tag NG</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colPartNo') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colPartName') }}</th>
                        <th class="px-4 py-3">{{ t('master.model') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('materialReturn.colQty') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colReason') }}</th>
                        <th class="px-4 py-3">{{ t('materialReturn.colActor') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-borderline bg-surface">
                    <tr v-if="usages.data.length === 0">
                        <td colspan="9" class="px-4 py-8 text-center text-ink-secondary">{{ t('materialReturn.emptyNgUsages') }}</td>
                    </tr>
                    <tr v-for="row in usages.data" :key="row.id" class="hover:bg-background/50">
                        <td class="whitespace-nowrap px-4 py-3 font-semibold text-ink-primary">{{ row.usage_no }}</td>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span
                                class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold"
                                :class="row.usage_type === 'special_using' ? 'bg-warning/15 text-warning' : 'bg-danger/15 text-danger'"
                            >
                                {{ usageTypeLabel(row.usage_type) }}
                            </span>
                            <div v-if="row.work_order" class="mt-0.5 text-xs text-ink-secondary">{{ row.work_order.wo_no }}</div>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 font-medium text-ink-primary">{{ row.tag }}</td>
                        <td class="whitespace-nowrap px-4 py-3 font-medium text-ink-primary">{{ row.part?.part_number ?? '—' }}</td>
                        <td class="px-4 py-3 text-ink-primary">{{ row.part?.part_name ?? '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-ink-secondary">{{ row.part?.model || '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-ink-primary">
                            {{ row.qty }} {{ row.uom }}
                        </td>
                        <td class="max-w-xs px-4 py-3 text-xs text-ink-primary">{{ row.reason }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-xs text-ink-secondary">
                            {{ row.executor?.name ?? '—' }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="activeTab === 'stocks' ? stocks.links : usages.links" class="mt-4" />
    </AppLayout>
</template>
