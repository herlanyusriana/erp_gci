<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import LauncherTile from '@/Components/LauncherTile.vue';
import { hasAnyPermission, isSystemAdmin } from '@/utils/permissions';

const { t } = useI18n();

type ModuleItem = {
    id: string;
    href: string;
    title: string;
    subtitle: string;
    disabled?: boolean;
    /** Tampil bila user memegang salah satu permission ini. */
    permission?: string[];
    /** Tampil hanya untuk admin sistem (role admin / izin mutasi admin). */
    adminOnly?: boolean;
};

const allModules = computed<ModuleItem[]>(() => [
    {
        id: 'mfg-dashboard',
        href: '/manufacturing-dashboard',
        title: t('production.mfgDashboard.title'),
        subtitle: t('production.mfgDashboard.tileSubtitle'),
        permission: ['production.view', 'production_plan.view', 'work_order.view'],
    },
    {
        id: 'master',
        href: '/master-data',
        title: t('account.masterData'),
        subtitle: t('account.masterSubtitle'),
    },
    {
        id: 'incoming',
        href: '/incoming-data',
        title: t('account.incoming'),
        subtitle: t('account.incomingSubtitle'),
        permission: ['incoming.view', 'receive.view', 'purchase_order.view'],
    },
    // Invariant LauncherTest: literal href/title satu baris untuk tile Inventory.
    { id: 'stock', href: '/stocks', title: t('account.inventory'), subtitle: t('account.inventorySubtitle'), permission: ['stock.view', 'incoming.view', 'receive.view'] },
    {
        id: 'production',
        href: '/production-data',
        title: t('account.production'),
        subtitle: t('account.productionSubtitle'),
        permission: ['production.view', 'production_plan.view', 'work_order.view'],
    },
    {
        id: 'production-labels',
        href: '/production-labels',
        title: t('account.printLabel'),
        subtitle: t('account.printLabelSubtitle'),
        permission: ['production.view', 'work_order.view'],
    },
    {
        id: 'quality',
        href: '/incoming-quality',
        title: t('account.quality'),
        subtitle: t('quality.incomingQuality'),
        permission: ['incoming.view', 'receive.view'],
    },
    {
        id: 'outgoing',
        href: '/outgoing',
        title: t('account.outgoing'),
        subtitle: t('account.outgoingSubtitle'),
        // Samakan dengan DeliveryPolicy/PickingListPolicy: `delivery.view` atau
        // `stock.issue`. PPIC memegang `delivery.*` tanpa `stock.issue`, jadi
        // tanpa cadangan ini tile hilang dan Picking List/Delivery terkunci.
        permission: ['stock.issue', 'delivery.view', 'delivery.create'],
    },
    {
        id: 'forklift',
        href: '/forklift-data',
        title: t('account.forklift'),
        subtitle: t('account.forkliftSubtitle'),
        permission: ['forklift.view'],
    },
    {
        id: 'purchasing',
        href: '#',
        title: t('account.purchasing'),
        subtitle: t('account.notAvailable'),
        disabled: true,
    },
    {
        id: 'planning',
        href: '#',
        title: t('account.planning'),
        subtitle: t('account.notAvailable'),
        disabled: true,
    },
    {
        id: 'administration',
        href: '/administration',
        title: t('account.administration'),
        subtitle: t('account.administrationSubtitle'),
        adminOnly: true,
    },
    {
        id: 'settings',
        href: '#',
        title: t('account.settings'),
        subtitle: t('account.notAvailable'),
        disabled: true,
    },
]);

const modules = computed(() =>
    allModules.value.filter((m) => {
        if (m.adminOnly && !isSystemAdmin()) {
            return false;
        }

        return !m.permission || hasAnyPermission(m.permission);
    }),
);
</script>

<template>
    <AppLayout>
        <div class="mb-8">
            <h1 class="text-2xl font-bold tracking-tight text-ink-primary">
                {{ $page.props.appSettings.applicationName ?? 'Geum Cheon ERP' }}
            </h1>
            <p class="mt-1 text-sm text-ink-secondary">
                {{ $page.props.appSettings.companyName ?? 'PT Geum Cheon Indo' }} · {{ t('account.selectModule') }}
            </p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <LauncherTile
                v-for="m in modules"
                :key="m.id"
                :href="m.href"
                :title="m.title"
                :subtitle="m.subtitle"
                :disabled="m.disabled"
            >
                <template #icon>
                    <svg v-if="m.id === 'mfg-dashboard'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" />
                    </svg>
                    <svg v-else-if="m.id === 'master'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 5.625c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125" />
                    </svg>
                    <svg v-else-if="m.id === 'administration'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                    <svg v-else-if="m.id === 'incoming'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0zm3 0h.008v.008H18V10.5zm-12 0h.008v.008H6V10.5z" />
                    </svg>
                    <svg v-else-if="m.id === 'production'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M11.42 15.17L17.25 21A2.652 2.652 0 0021 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 11-3.586-3.586l6.837-5.63m5.108-.233c.55-.164 1.163-.188 1.743-.14a4.5 4.5 0 004.486-6.336l-3.276 3.277a3.004 3.004 0 01-2.25-2.25l3.276-3.276a4.5 4.5 0 00-6.336 4.486c.091 1.076-.071 2.264-.904 2.95l-.102.085m-1.745 1.437L5.909 7.5H4.5L2.25 3.75l1.5-1.5L7.5 4.5v1.409l4.26 4.26m-1.745 1.437l1.745-1.437m6.615 8.206L15.75 15.75M4.867 19.125h.008v.008h-.008v-.008z" />
                    </svg>
                    <svg v-else-if="m.id === 'production-labels'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5zm-3 0h.008v.008H15V10.5z" />
                    </svg>
                    <svg v-else-if="m.id === 'forklift'" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12" />
                    </svg>
                    <svg v-else class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" />
                    </svg>
                </template>
            </LauncherTile>
        </div>
    </AppLayout>
</template>