<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ActionButton from '@/Components/ActionButton.vue';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { Forklift, ForkliftOwnership, ForkliftPowerType, ForkliftStatus, Paginated } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

const { t } = useI18n();

const props = defineProps<{
    forklifts: Paginated<Forklift>;
    filters: {
        search: string;
        power_type: string;
        status: string;
        ownership: string;
    };
    powerTypes: ForkliftPowerType[];
    statuses: ForkliftStatus[];
    ownerships: ForkliftOwnership[];
}>();

const canCreate = computed(() => hasAnyPermission('forklift.create'));
const canUpdate = computed(() => hasAnyPermission('forklift.update'));
const canDelete = computed(() => hasAnyPermission('forklift.delete'));

const filterState = reactive({
    search: props.filters.search ?? '',
    power_type: props.filters.power_type ?? '',
    status: props.filters.status ?? '',
    ownership: props.filters.ownership ?? '',
});

function applyFilters() {
    router.get(route('forklifts.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.power_type = '';
    filterState.status = '';
    filterState.ownership = '';
    applyFilters();
}

const formOpen = ref(false);
const editing = ref<Forklift | null>(null);

const form = useForm({
    code: '',
    name: '',
    serial_number: '',
    power_type: 'electric' as ForkliftPowerType,
    capacity_ton: '2.5',
    ownership: 'owned' as ForkliftOwnership,
    vendor_name: '',
    rental_end_date: '',
    current_hour_meter: '0.0',
    status: 'available' as ForkliftStatus,
    notes: '',
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.power_type = 'electric';
    form.ownership = 'owned';
    form.status = 'available';
    form.capacity_ton = '2.5';
    form.current_hour_meter = '0.0';
    formOpen.value = true;
}

function openEdit(item: Forklift) {
    editing.value = item;
    form.clearErrors();
    form.code = item.code;
    form.name = item.name;
    form.serial_number = item.serial_number ?? '';
    form.power_type = item.power_type;
    form.capacity_ton = String(item.capacity_ton);
    form.ownership = item.ownership;
    form.vendor_name = item.vendor_name ?? '';
    form.rental_end_date = item.rental_end_date ?? '';
    form.current_hour_meter = String(item.current_hour_meter);
    form.status = item.status;
    form.notes = item.notes ?? '';
    formOpen.value = true;
}

function closeForm() {
    formOpen.value = false;
    editing.value = null;
}

function submitForm() {
    if (editing.value) {
        form.put(route('forklifts.update', editing.value.id), {
            preserveScroll: true,
            onSuccess: () => closeForm(),
        });
        return;
    }

    form.post(route('forklifts.store'), {
        preserveScroll: true,
        onSuccess: () => closeForm(),
    });
}

const deleting = ref<Forklift | null>(null);
const deleteForm = useForm({});

function confirmDelete(item: Forklift) {
    deleting.value = item;
}

function submitDelete() {
    if (!deleting.value) {
        return;
    }
    deleteForm.delete(route('forklifts.destroy', deleting.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            deleting.value = null;
        },
    });
}
</script>

<template>
    <Head :title="t('forklift.forkliftsTitle')" />
    <AppLayout>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <BackButton :href="route('forklift-data')" />
            <a :href="route('forklift-operations.index')" class="text-sm font-medium text-primary hover:underline">
                {{ t('forklift.tileOperations') }}
            </a>
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.forkliftsTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.forkliftsSubtitle') }}</p>
            </div>
            <button
                v-if="canCreate"
                type="button"
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
                @click="openCreate"
            >
                {{ t('forklift.addForklift') }}
            </button>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="applyFilters">
            <input
                v-model="filterState.search"
                type="text"
                :placeholder="t('forklift.searchForklifts')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 lg:col-span-2"
            />
            <select
                v-model="filterState.power_type"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            >
                <option value="">{{ t('forklift.power_all') }}</option>
                <option v-for="pt in powerTypes" :key="pt" :value="pt">{{ t('forklift.power_' + pt) }}</option>
            </select>
            <select
                v-model="filterState.status"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            >
                <option value="">{{ t('forklift.allStatuses') }}</option>
                <option v-for="st in statuses" :key="st" :value="st">{{ t('forklift.status_' + st) }}</option>
            </select>
            <div class="flex gap-2">
                <button
                    type="submit"
                    class="min-h-[44px] flex-1 rounded-lg bg-primary px-3 text-sm font-semibold text-white transition hover:bg-primary-hover"
                >
                    {{ t('forklift.applyFilter') }}
                </button>
                <button
                    type="button"
                    class="min-h-[44px] rounded-lg border border-borderline px-3 text-sm font-medium text-ink-secondary transition hover:bg-background"
                    @click="resetFilters"
                >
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
                            <th class="px-4 py-3">{{ t('forklift.unitName') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.powerType') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.capacityTon') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.ownership') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.currentHm') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="forklifts.data.length === 0">
                            <td colspan="8" class="px-4 py-10 text-center text-ink-secondary">
                                {{ t('forklift.emptyForklifts') }}
                            </td>
                        </tr>
                        <tr v-for="item in forklifts.data" :key="item.id" class="hover:bg-background/60">
                            <td class="whitespace-nowrap px-4 py-3 font-semibold text-ink-primary">
                                {{ item.code }}
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-ink-primary">{{ item.name }}</div>
                                <div v-if="item.serial_number" class="text-xs text-ink-secondary">S/N: {{ item.serial_number }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="item.power_type" uppercase>{{ item.power_type }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-medium text-ink-primary">
                                {{ Number(item.capacity_ton).toFixed(2) }} T
                            </td>
                            <td class="px-4 py-3 text-ink-secondary">
                                <div>{{ t('forklift.ownership_' + item.ownership) }}</div>
                                <div v-if="item.ownership === 'rented' && item.vendor_name" class="text-xs text-ink-secondary">
                                    {{ item.vendor_name }}
                                    <span v-if="item.rental_end_date">({{ item.rental_end_date }})</span>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-mono text-ink-primary">
                                {{ Number(item.current_hour_meter).toFixed(1) }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="item.status">{{ t('forklift.status_' + item.status) }}</StatusBadge>
                                <div v-if="item.active_usage_log?.operator?.user?.name" class="mt-1 text-xs text-ink-secondary">
                                    {{ item.active_usage_log.operator.user.name }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1">
                                    <ActionButton
                                        variant="print"
                                        :href="route('forklifts.label', item.id)"
                                        new-tab
                                        :label="t('forklift.printQr')"
                                    />
                                    <ActionButton
                                        v-if="canUpdate"
                                        variant="edit"
                                        :label="t('forklift.edit')"
                                        @click="openEdit(item)"
                                    />
                                    <ActionButton
                                        v-if="canDelete && item.status !== 'in_use'"
                                        variant="delete"
                                        :label="t('forklift.delete')"
                                        @click="confirmDelete(item)"
                                    />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="forklifts.links" />

        <Modal :show="formOpen" max-width="2xl" @close="closeForm">
            <form class="p-6" @submit.prevent="submitForm">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ editing ? t('forklift.editForklift') : t('forklift.addForklift') }}
                </h2>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.code') }}</label>
                        <input v-model="form.code" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.code" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.unitName') }}</label>
                        <input v-model="form.name" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.name" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.serialNumber') }}</label>
                        <input v-model="form.serial_number" type="text" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.serial_number" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.powerType') }}</label>
                        <select v-model="form.power_type" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option v-for="pt in powerTypes" :key="pt" :value="pt">{{ t('forklift.power_' + pt) }}</option>
                        </select>
                        <InputError :message="form.errors.power_type" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.capacityTon') }}</label>
                        <input v-model="form.capacity_ton" type="number" step="0.01" min="0.1" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.capacity_ton" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.currentHm') }}</label>
                        <input v-model="form.current_hour_meter" type="number" step="0.1" min="0" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <p v-if="editing" class="mt-1 text-xs text-ink-secondary">{{ t('forklift.hmAdjustHint') }}</p>
                        <InputError :message="form.errors.current_hour_meter" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.ownership') }}</label>
                        <select v-model="form.ownership" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option v-for="ow in ownerships" :key="ow" :value="ow">{{ t('forklift.ownership_' + ow) }}</option>
                        </select>
                        <InputError :message="form.errors.ownership" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.status') }}</label>
                        <select v-model="form.status" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option v-for="st in statuses" :key="st" :value="st" :disabled="st === 'in_use' && editing?.status !== 'in_use'">
                                {{ t('forklift.status_' + st) }}
                            </option>
                        </select>
                        <InputError :message="form.errors.status" class="mt-1" />
                    </div>
                    <template v-if="form.ownership === 'rented'">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.vendorName') }}</label>
                            <input v-model="form.vendor_name" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                            <InputError :message="form.errors.vendor_name" class="mt-1" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.rentalEndDate') }}</label>
                            <input v-model="form.rental_end_date" type="date" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                            <InputError :message="form.errors.rental_end_date" class="mt-1" />
                        </div>
                    </template>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.notes') }}</label>
                        <textarea v-model="form.notes" rows="2" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.notes" class="mt-1" />
                    </div>
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="closeForm">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="submit" :disabled="form.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                        {{ form.processing ? t('forklift.saving') : t('forklift.save') }}
                    </button>
                </div>
            </form>
        </Modal>

        <Modal :show="deleting !== null" max-width="md" @close="deleting = null">
            <div class="p-6">
                <h2 class="text-lg font-bold text-ink-primary">{{ t('forklift.delete') }}</h2>
                <p class="mt-2 text-sm text-ink-secondary">
                    {{ deleting ? t('forklift.deleteForkliftConfirm', { code: deleting.code, name: deleting.name }) : '' }}
                </p>
                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="deleting = null">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="button" :disabled="deleteForm.processing" class="rounded-lg bg-danger px-4 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60" @click="submitDelete">
                        {{ t('forklift.delete') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
