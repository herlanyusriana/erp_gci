<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';

interface MigrationSummary {
    po_count: number;
    po_items_count: number;
    arrival_count: number;
    arrival_items_count: number;
    containers_count: number;
    receive_count: number;
}

const props = defineProps<{
    lastSummary?: MigrationSummary | null;
}>();

const { t } = useI18n();
const page = usePage();
const fileInput = ref<HTMLInputElement | null>(null);

const form = useForm<{ file: File | null }>({
    file: null,
});

const rowErrors = computed(() => {
    const errors = (page.props.errors ?? {}) as Record<string, string>;

    return Object.entries(errors)
        .filter(([key]) => key.startsWith('rows.'))
        .map(([, message]) => message);
});

const handleFileChange = (event: Event) => {
    const target = event.target as HTMLInputElement;
    form.file = target.files?.[0] ?? null;
    form.clearErrors();
};

const submitImport = () => {
    if (!form.file) {
        return;
    }

    form.post(route('incoming-migrations.import'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset('file');
            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
    });
};

const sheetsOverview = computed(() => [
    { name: '1_PO', badge: t('incoming.migrationBadgeRequired'), badgeClass: 'bg-primary text-white', desc: t('incoming.migrationSheetPoDesc') },
    { name: '2_Arrival', badge: t('incoming.migrationBadgeOptional'), badgeClass: 'bg-background text-ink-secondary border border-borderline', desc: t('incoming.migrationSheetArrivalDesc') },
    { name: '3_Receive', badge: t('incoming.migrationBadgeOptional'), badgeClass: 'bg-background text-ink-secondary border border-borderline', desc: t('incoming.migrationSheetReceiveDesc') },
    { name: '4_Referensi_Master', badge: t('incoming.migrationBadgeReference'), badgeClass: 'bg-info/10 text-info border border-info/30', desc: t('incoming.migrationSheetMasterDesc') },
]);
</script>

<template>
    <Head :title="t('incoming.migrationTitle')" />
    <AppLayout>
        <div class="mx-auto max-w-6xl space-y-6">
            <div>
                <BackButton :href="route('incoming-data')" />
            </div>

            <div class="flex flex-col gap-4 rounded-xl border border-borderline bg-surface p-6 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                <div class="space-y-1">
                    <h1 class="text-2xl font-bold text-ink-primary">{{ t('incoming.migrationTitle') }}</h1>
                    <p class="text-sm text-ink-secondary">{{ t('incoming.migrationSubtitle') }}</p>
                </div>
                <a
                    :href="route('incoming-migrations.template')"
                    class="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-borderline bg-surface px-4 py-2.5 text-sm font-semibold text-ink-primary transition hover:bg-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface"
                >
                    <svg class="h-4 w-4 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3" />
                    </svg>
                    {{ t('incoming.downloadTemplate') }}
                </a>
            </div>

            <div v-if="props.lastSummary" class="rounded-xl border border-success/30 bg-success/10 p-5">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <h2 class="text-base font-semibold text-ink-primary">{{ t('incoming.migrationSuccessTitle') }}</h2>
                    <div class="flex flex-wrap gap-2">
                        <Link
                            :href="route('purchase-orders.index')"
                            class="rounded-md border border-borderline bg-surface px-3 py-1.5 text-xs font-semibold text-ink-primary hover:bg-background"
                        >
                            {{ t('incoming.purchaseOrder') }}
                        </Link>
                        <Link
                            :href="route('incoming-arrivals.index')"
                            class="rounded-md border border-borderline bg-surface px-3 py-1.5 text-xs font-semibold text-ink-primary hover:bg-background"
                        >
                            {{ t('incoming.arrival') }}
                        </Link>
                        <Link
                            :href="route('stocks.index')"
                            class="rounded-md border border-borderline bg-surface px-3 py-1.5 text-xs font-semibold text-ink-primary hover:bg-background"
                        >
                            {{ t('incoming.stock') }}
                        </Link>
                    </div>
                </div>
                <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
                    <div class="rounded-lg border border-borderline bg-surface p-3">
                        <div class="text-xs text-ink-secondary">{{ t('incoming.migrationStatPos') }}</div>
                        <div class="mt-1 text-xl font-bold text-ink-primary">{{ props.lastSummary.po_count }}</div>
                    </div>
                    <div class="rounded-lg border border-borderline bg-surface p-3">
                        <div class="text-xs text-ink-secondary">{{ t('incoming.migrationStatPoItems') }}</div>
                        <div class="mt-1 text-xl font-bold text-ink-primary">{{ props.lastSummary.po_items_count }}</div>
                    </div>
                    <div class="rounded-lg border border-borderline bg-surface p-3">
                        <div class="text-xs text-ink-secondary">{{ t('incoming.migrationStatArrivals') }}</div>
                        <div class="mt-1 text-xl font-bold text-ink-primary">{{ props.lastSummary.arrival_count }}</div>
                    </div>
                    <div class="rounded-lg border border-borderline bg-surface p-3">
                        <div class="text-xs text-ink-secondary">{{ t('incoming.migrationStatContainers') }}</div>
                        <div class="mt-1 text-xl font-bold text-ink-primary">{{ props.lastSummary.containers_count }}</div>
                    </div>
                    <div class="rounded-lg border border-borderline bg-surface p-3">
                        <div class="text-xs text-ink-secondary">{{ t('incoming.migrationStatReceives') }}</div>
                        <div class="mt-1 text-xl font-bold text-ink-primary">{{ props.lastSummary.receive_count }}</div>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
                <div class="space-y-6 lg:col-span-7">
                    <div class="rounded-xl border border-borderline bg-surface p-6 shadow-sm">
                        <h2 class="text-base font-semibold text-ink-primary">{{ t('incoming.migrationStep1Title') }}</h2>
                        <p class="mt-1.5 text-sm text-ink-secondary">{{ t('incoming.migrationStep1Desc') }}</p>
                        <div class="mt-4">
                            <a
                                :href="route('incoming-migrations.template')"
                                class="inline-flex items-center gap-2 rounded-lg bg-primary-light px-4 py-2 text-sm font-semibold text-primary transition hover:bg-primary hover:text-white"
                            >
                                {{ t('incoming.downloadTemplate') }}
                            </a>
                        </div>
                    </div>

                    <form class="rounded-xl border border-borderline bg-surface p-6 shadow-sm" @submit.prevent="submitImport">
                        <h2 class="text-base font-semibold text-ink-primary">{{ t('incoming.migrationStep2Title') }}</h2>
                        <p class="mt-1.5 text-sm text-ink-secondary">{{ t('incoming.migrationStep2Desc') }}</p>

                        <div class="mt-4">
                            <label
                                for="migration-file-input"
                                class="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-borderline bg-background/60 px-4 py-8 text-center transition hover:border-primary"
                            >
                                <svg class="h-8 w-8 text-ink-secondary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0l-4 4m4-4l4 4M4 20h16" />
                                </svg>
                                <span class="mt-2 text-sm font-semibold text-primary">{{ t('incoming.migrationChooseFile') }}</span>
                                <span v-if="form.file" class="mt-1 text-xs font-medium text-ink-primary">
                                    {{ t('incoming.migrationSelectedFile') }}: {{ form.file.name }}
                                </span>
                                <input
                                    id="migration-file-input"
                                    ref="fileInput"
                                    type="file"
                                    accept=".xlsx,.xls"
                                    class="sr-only"
                                    @change="handleFileChange"
                                />
                            </label>
                            <InputError class="mt-2" :message="form.errors.file" />
                        </div>

                        <div v-if="form.progress" class="mt-4">
                            <div class="h-2 w-full overflow-hidden rounded-full bg-background">
                                <div class="h-full bg-primary transition-all" :style="{ width: `${form.progress.percentage}%` }" />
                            </div>
                        </div>

                        <div class="mt-5 flex justify-end">
                            <button
                                type="submit"
                                :disabled="!form.file || form.processing"
                                class="inline-flex items-center gap-2 rounded-lg bg-primary px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                {{ form.processing ? t('incoming.migrationImporting') : t('incoming.migrationImportButton') }}
                            </button>
                        </div>
                    </form>

                    <div v-if="rowErrors.length > 0" class="rounded-xl border border-danger/30 bg-danger/10 p-5">
                        <h3 class="text-sm font-semibold text-danger">
                            {{ t('incoming.migrationErrorsTitle', { count: rowErrors.length }) }}
                        </h3>
                        <p class="mt-1 text-xs text-ink-secondary">{{ t('incoming.migrationErrorsHint') }}</p>
                        <ul class="mt-3 max-h-80 space-y-1.5 overflow-y-auto pr-1 text-xs text-ink-primary">
                            <li
                                v-for="(err, idx) in rowErrors"
                                :key="idx"
                                class="rounded-md border border-danger/20 bg-surface px-3 py-2 font-mono"
                            >
                                {{ err }}
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="space-y-6 lg:col-span-5">
                    <div class="rounded-xl border border-borderline bg-surface p-6 shadow-sm">
                        <h2 class="text-base font-semibold text-ink-primary">{{ t('incoming.migrationSheetsSummaryTitle') }}</h2>
                        <div class="mt-4 space-y-3">
                            <div
                                v-for="sheet in sheetsOverview"
                                :key="sheet.name"
                                class="rounded-lg border border-borderline bg-background/50 p-3.5"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-mono text-sm font-semibold text-ink-primary">{{ sheet.name }}</span>
                                    <span :class="sheet.badgeClass" class="rounded-full px-2 py-0.5 text-[11px] font-semibold">
                                        {{ sheet.badge }}
                                    </span>
                                </div>
                                <p class="mt-1.5 text-xs text-ink-secondary">{{ sheet.desc }}</p>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border border-borderline bg-surface p-6 shadow-sm">
                        <h2 class="text-base font-semibold text-ink-primary">{{ t('incoming.migrationRulesTitle') }}</h2>
                        <ul class="mt-3 list-disc space-y-2 pl-5 text-xs leading-relaxed text-ink-secondary">
                            <li>{{ t('incoming.migrationRuleAtomic') }}</li>
                            <li>{{ t('incoming.migrationRuleUniquePo') }}</li>
                            <li>{{ t('incoming.migrationRuleSubstitute') }}</li>
                            <li>{{ t('incoming.migrationRuleProgressive') }}</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
