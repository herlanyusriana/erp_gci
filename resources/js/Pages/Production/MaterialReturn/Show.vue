<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';

const props = defineProps<{
    materialReturn: {
        id: number;
        return_no: string;
        source_tag: string;
        result_tag: string | null;
        return_type: string;
        condition: string;
        final_condition: string | null;
        qty: number;
        received_qty: number | null;
        uom: string;
        status: string;
        ng_reason: string | null;
        notes: string | null;
        iqc_notes: string | null;
        replacement_requested: boolean;
        replacement_fulfilled_qty: number;
        destination_location_code: string | null;
        requested_at: string | null;
        iqc_verified_at: string | null;
        received_at: string | null;
        work_order?: { id: number; wo_no: string; status: string } | null;
        material_issue?: { id: number; issue_no: string } | null;
        part?: { id: number; part_number: string; part_name: string; model: string | null } | null;
        requester?: { id: number; name: string } | null;
        iqc_verifier?: { id: number; name: string } | null;
        receiver?: { id: number; name: string } | null;
    };
    photoUrls: string[];
    ngReasons: Record<string, string>;
}>();

const { t } = useI18n();

function formatDateTime(iso: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
}
</script>

<template>
    <AppLayout>
        <Head :title="`${t('materialReturn.detailTitle')} — ${materialReturn.return_no}`" />
        <BackButton :href="route('material-returns.index')" class="mb-4" />

        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ materialReturn.return_no }}</h1>
                <p class="text-sm text-ink-secondary">
                    {{ materialReturn.work_order?.wo_no ?? '—' }} · {{ materialReturn.material_issue?.issue_no ?? '—' }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a
                    :href="route('material-returns.print', materialReturn.id)"
                    target="_blank"
                    class="rounded-lg border border-borderline bg-surface px-3.5 py-2 text-sm font-medium text-ink-primary hover:bg-background"
                >
                    {{ t('materialReturn.printSlip') }}
                </a>
                <a
                    v-if="materialReturn.status === 'received_ok' || materialReturn.status === 'received_ng'"
                    :href="route('material-returns.label', materialReturn.id)"
                    target="_blank"
                    class="rounded-lg bg-primary px-3.5 py-2 text-sm font-semibold text-white hover:bg-primary-hover"
                >
                    {{ t('materialReturn.printLabel') }}
                </a>
            </div>
        </div>

        <div class="grid gap-5 lg:grid-cols-2">
            <div class="rounded-xl border border-borderline bg-surface p-5 shadow-sm">
                <h2 class="mb-3 text-base font-semibold text-ink-primary">{{ t('materialReturn.infoPart') }}</h2>
                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt class="text-xs text-ink-secondary">{{ t('materialReturn.colPartNo') }}</dt>
                        <dd class="font-semibold text-ink-primary">{{ materialReturn.part?.part_number ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-ink-secondary">{{ t('master.model') }}</dt>
                        <dd class="font-medium text-ink-primary">{{ materialReturn.part?.model || '—' }}</dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-xs text-ink-secondary">{{ t('materialReturn.colPartName') }}</dt>
                        <dd class="font-medium text-ink-primary">{{ materialReturn.part?.part_name ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-ink-secondary">{{ t('materialReturn.colTag') }}</dt>
                        <dd class="font-semibold text-ink-primary">
                            {{ materialReturn.source_tag }}
                            <span v-if="materialReturn.result_tag && materialReturn.result_tag !== materialReturn.source_tag" class="text-primary">
                                → {{ materialReturn.result_tag }}
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-ink-secondary">{{ t('materialReturn.colQty') }}</dt>
                        <dd class="font-semibold tabular-nums text-ink-primary">
                            {{ materialReturn.received_qty ?? materialReturn.qty }} {{ materialReturn.uom }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-ink-secondary">{{ t('materialReturn.colLocation') }}</dt>
                        <dd class="font-medium text-ink-primary">{{ materialReturn.destination_location_code || '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-ink-secondary">{{ t('materialReturn.replacementInfo') }}</dt>
                        <dd class="font-medium text-ink-primary">
                            {{
                                materialReturn.replacement_requested
                                    ? `${t('materialReturn.replacementYes')} (${materialReturn.replacement_fulfilled_qty}/${materialReturn.qty})`
                                    : t('materialReturn.replacementNo')
                            }}
                        </dd>
                    </div>
                </dl>
            </div>

            <div class="rounded-xl border border-borderline bg-surface p-5 shadow-sm">
                <h2 class="mb-3 text-base font-semibold text-ink-primary">{{ t('materialReturn.infoTimeline') }}</h2>
                <ol class="space-y-3 text-sm">
                    <li class="rounded-lg border border-borderline bg-background/50 p-3">
                        <div class="font-semibold text-ink-primary">{{ t('materialReturn.stepProduction') }}</div>
                        <div class="text-xs text-ink-secondary">
                            {{ materialReturn.requester?.name ?? '—' }} · {{ formatDateTime(materialReturn.requested_at) }}
                        </div>
                        <div v-if="materialReturn.ng_reason" class="mt-1 text-xs text-danger">
                            {{ t('materialReturn.ngReason') }}: {{ ngReasons[materialReturn.ng_reason] ?? materialReturn.ng_reason }}
                        </div>
                        <div v-if="materialReturn.notes" class="mt-1 text-xs text-ink-primary">{{ materialReturn.notes }}</div>
                    </li>
                    <li v-if="materialReturn.condition === 'ng'" class="rounded-lg border border-borderline bg-background/50 p-3">
                        <div class="font-semibold text-ink-primary">{{ t('materialReturn.stepIqc') }}</div>
                        <div class="text-xs text-ink-secondary">
                            {{ materialReturn.iqc_verifier?.name ?? '—' }} · {{ formatDateTime(materialReturn.iqc_verified_at) }}
                        </div>
                        <div v-if="materialReturn.iqc_notes" class="mt-1 text-xs text-ink-primary">{{ materialReturn.iqc_notes }}</div>
                    </li>
                    <li class="rounded-lg border border-borderline bg-background/50 p-3">
                        <div class="font-semibold text-ink-primary">{{ t('materialReturn.stepWarehouse') }}</div>
                        <div class="text-xs text-ink-secondary">
                            {{ materialReturn.receiver?.name ?? '—' }} · {{ formatDateTime(materialReturn.received_at) }}
                        </div>
                    </li>
                </ol>
            </div>
        </div>

        <div v-if="photoUrls.length > 0" class="mt-5 rounded-xl border border-borderline bg-surface p-5 shadow-sm">
            <h2 class="mb-3 text-base font-semibold text-ink-primary">{{ t('materialReturn.ngPhotos') }}</h2>
            <div class="grid gap-3 sm:grid-cols-2 md:grid-cols-4">
                <a v-for="(url, idx) in photoUrls" :key="idx" :href="url" target="_blank" class="overflow-hidden rounded-lg border border-borderline">
                    <img :src="url" alt="NG evidence" class="h-44 w-full object-cover" />
                </a>
            </div>
        </div>
    </AppLayout>
</template>
