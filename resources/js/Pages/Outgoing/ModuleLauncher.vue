<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BackButton from '@/Components/BackButton.vue';
import LauncherTile from '@/Components/LauncherTile.vue';
import { computed } from 'vue';
import { hasAnyPermission } from '@/utils/permissions';

const { t } = useI18n();

const items = computed(() =>
    [
        {
            href: route('material-issues.index'),
            title: 'outgoing.monitoringIssueOut',
            subtitle: 'outgoing.monitoringIssueOutTile',
            permission: ['stock.issue', 'stock.issue_approve'],
            icon: 'M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3',
        },
        {
            href: route('picking-lists.index'),
            title: 'picking.title',
            subtitle: 'picking.subtitle',
            permission: ['delivery.view', 'stock.issue'],
            icon: 'M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3',
        },
        {
            href: route('deliveries.index'),
            title: 'outgoing.deliveryTitle',
            subtitle: 'outgoing.deliveryTile',
            // Samakan dengan DeliveryPolicy: `delivery.view` ATAU `stock.issue`.
            // Tanpa cadangan ini, tile hilang diam-diam bila permission
            // `delivery.view` belum ter-seed di server hasil deploy.
            permission: ['delivery.view', 'stock.issue'],
            icon: 'M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3',
        },
        {
            href: route('production-labels.index'),
            title: 'production.labelQueue',
            subtitle: 'production.labelQueueDescription',
            permission: ['production.view', 'work_order.view'],
            icon: 'M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5zm-3 0h.008v.008H15V10.5z',
        },
    ].filter((it) => hasAnyPermission(it.permission)),
);
</script>

<template>
    <Head :title="t('outgoing.title')" />
    <AppLayout>
        <BackButton :href="route('launcher')" class="mb-4" />

        <h1 class="mb-2 text-2xl font-bold tracking-tight text-ink-primary">{{ t('outgoing.title') }}</h1>
        <p class="mb-6 text-sm text-ink-secondary">{{ t('outgoing.chooseEntity') }}</p>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <LauncherTile v-for="it in items" :key="it.title" :href="it.href" :title="t(it.title)" :subtitle="t(it.subtitle)">
                <template #icon>
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" :d="it.icon" />
                    </svg>
                </template>
            </LauncherTile>
        </div>
    </AppLayout>
</template>
