<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ActionButton from '@/Components/ActionButton.vue';
import BackButton from '@/Components/BackButton.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import Pagination from '@/Components/Pagination.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import type { ForkliftOperator, ForkliftSioStatus, Paginated } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

interface AvailableUserOption {
    id: number;
    name: string;
    email: string;
    apk_only?: boolean;
}

const { t } = useI18n();

const props = defineProps<{
    operators: Paginated<ForkliftOperator>;
    availableUsers: AvailableUserOption[];
    canCreateUser: boolean;
    filters: {
        search: string;
        sio_status: string;
        is_active: string;
    };
}>();

const canManage = computed(() => hasAnyPermission('forklift.operator_manage'));

const filterState = reactive({
    search: props.filters.search ?? '',
    sio_status: props.filters.sio_status ?? '',
    is_active: props.filters.is_active ?? '',
});

const alertCounts = computed(() => {
    let expired = 0;
    let h7 = 0;
    let h30 = 0;
    for (const op of props.operators.data) {
        if (!op.is_active) continue;
        if (op.sio_status === 'expired') expired++;
        else if (op.sio_status === 'expiring_h7') h7++;
        else if (op.sio_status === 'expiring_h30') h30++;
    }
    return { expired, h7, h30, hasAny: expired + h7 + h30 > 0 };
});

function applyFilters() {
    router.get(route('forklift-operators.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.sio_status = '';
    filterState.is_active = '';
    applyFilters();
}

const formOpen = ref(false);
const editing = ref<ForkliftOperator | null>(null);

const form = useForm({
    account_mode: 'existing' as 'existing' | 'new',
    user_id: null as number | null,
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    sio_number: '',
    sio_class: 'Kelas II (<= 15 Ton)',
    max_capacity_ton: '10.0',
    sio_issued_date: '',
    sio_expired_date: '',
    phone: '',
    is_active: true,
    notes: '',
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.account_mode = props.canCreateUser && props.availableUsers.length === 0 ? 'new' : 'existing';
    form.sio_class = 'Kelas II (<= 15 Ton)';
    form.max_capacity_ton = '10.0';
    form.is_active = true;
    formOpen.value = true;
}

function openEdit(item: ForkliftOperator) {
    editing.value = item;
    form.clearErrors();
    form.sio_number = item.sio_number;
    form.sio_class = item.sio_class;
    form.max_capacity_ton = String(item.max_capacity_ton);
    form.sio_issued_date = item.sio_issued_date ?? '';
    form.sio_expired_date = item.sio_expired_date;
    form.phone = item.phone ?? '';
    form.is_active = item.is_active;
    form.notes = item.notes ?? '';
    formOpen.value = true;
}

function closeForm() {
    formOpen.value = false;
    editing.value = null;
}

function submitForm() {
    if (editing.value) {
        form.put(route('forklift-operators.update', editing.value.id), {
            preserveScroll: true,
            onSuccess: () => closeForm(),
        });
        return;
    }

    form.post(route('forklift-operators.store'), {
        preserveScroll: true,
        onSuccess: () => closeForm(),
    });
}

const deleting = ref<ForkliftOperator | null>(null);
const deleteForm = useForm({});

function submitDelete() {
    if (!deleting.value) return;
    deleteForm.delete(route('forklift-operators.destroy', deleting.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            deleting.value = null;
        },
    });
}

function sioBadgeText(item: ForkliftOperator): string {
    const status: ForkliftSioStatus = item.sio_status ?? 'valid';
    const days = item.days_to_expiry;
    if (typeof days === 'number') {
        if (days < 0) {
            return `${t('forklift.sio_expired')} (${t('forklift.expiredDaysAgo', { days: Math.abs(days) })})`;
        }
        return `${t('forklift.sio_' + status)} (${t('forklift.daysRemaining', { days })})`;
    }
    return t('forklift.sio_' + status);
}
</script>

<template>
    <Head :title="t('forklift.operatorsTitle')" />
    <AppLayout>
        <div class="mb-4">
            <BackButton :href="route('forklift-data')" />
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.operatorsTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.operatorsSubtitle') }}</p>
            </div>
            <button
                v-if="canManage"
                type="button"
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
                @click="openCreate"
            >
                {{ t('forklift.addOperator') }}
            </button>
        </div>

        <div
            v-if="alertCounts.hasAny"
            class="mb-4 rounded-xl border border-warning/40 bg-warning/10 px-4 py-3 text-sm font-medium text-ink-primary"
        >
            {{ t('forklift.sioAlertSummary', { expired: alertCounts.expired, h7: alertCounts.h7, h30: alertCounts.h30 }) }}
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="applyFilters">
            <input
                v-model="filterState.search"
                type="text"
                :placeholder="t('forklift.searchOperators')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none lg:col-span-2"
            />
            <select
                v-model="filterState.sio_status"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            >
                <option value="">{{ t('forklift.allStatuses') }}</option>
                <option value="expired">{{ t('forklift.sio_expired') }}</option>
                <option value="expiring_h7">{{ t('forklift.sio_expiring_h7') }}</option>
                <option value="expiring_h30">{{ t('forklift.sio_expiring_h30') }}</option>
                <option value="valid">{{ t('forklift.sio_valid') }}</option>
            </select>
            <select
                v-model="filterState.is_active"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none"
            >
                <option value="">{{ t('forklift.all') }}</option>
                <option value="1">{{ t('forklift.active') }}</option>
                <option value="0">{{ t('forklift.inactive') }}</option>
            </select>
            <div class="flex gap-2">
                <button type="submit" class="min-h-[44px] flex-1 rounded-lg bg-primary px-3 text-sm font-semibold text-white hover:bg-primary-hover">
                    {{ t('forklift.applyFilter') }}
                </button>
                <button type="button" class="min-h-[44px] rounded-lg border border-borderline px-3 text-sm font-medium text-ink-secondary hover:bg-background" @click="resetFilters">
                    {{ t('forklift.resetFilter') }}
                </button>
            </div>
        </form>

        <div class="overflow-hidden rounded-xl border border-borderline bg-surface shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-borderline text-sm">
                    <thead class="bg-background text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                        <tr>
                            <th class="px-4 py-3">{{ t('forklift.operatorName') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.sioNumber') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.sioClass') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.maxCapacityTon') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.sioExpiredDate') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th v-if="canManage" class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="operators.data.length === 0">
                            <td :colspan="canManage ? 7 : 6" class="px-4 py-10 text-center text-ink-secondary">
                                {{ t('forklift.emptyOperators') }}
                            </td>
                        </tr>
                        <tr v-for="item in operators.data" :key="item.id" class="hover:bg-background/60">
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-2 font-semibold text-ink-primary">
                                    <span>{{ item.user?.name ?? '-' }}</span>
                                    <StatusBadge v-if="item.user?.apk_only" tone="primary">{{ t('forklift.apkOnlyBadge') }}</StatusBadge>
                                </div>
                                <div class="text-xs text-ink-secondary">{{ item.user?.email ?? '-' }}</div>
                                <div v-if="item.phone" class="text-xs text-ink-secondary">{{ item.phone }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 font-mono font-medium text-ink-primary">{{ item.sio_number }}</td>
                            <td class="px-4 py-3 text-ink-secondary">{{ item.sio_class }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-medium text-ink-primary">
                                {{ Number(item.max_capacity_ton).toFixed(2) }} T
                            </td>
                            <td class="px-4 py-3">
                                <div class="text-xs text-ink-secondary">{{ item.sio_expired_date }}</div>
                                <StatusBadge :status="item.sio_status ?? 'valid'" class="mt-1">
                                    {{ sioBadgeText(item) }}
                                </StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :tone="item.is_active ? 'success' : 'neutral'">
                                    {{ item.is_active ? t('forklift.active') : t('forklift.inactive') }}
                                </StatusBadge>
                                <div v-if="item.active_usage_log?.forklift" class="mt-1 text-xs text-info">
                                    {{ item.active_usage_log.forklift.code }}
                                </div>
                            </td>
                            <td v-if="canManage" class="whitespace-nowrap px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1">
                                    <ActionButton variant="edit" :label="t('forklift.edit')" @click="openEdit(item)" />
                                    <ActionButton
                                        v-if="!item.active_usage_log"
                                        variant="delete"
                                        :label="t('forklift.delete')"
                                        @click="deleting = item"
                                    />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="operators.links" />

        <Modal :show="formOpen" max-width="2xl" @close="closeForm">
            <form class="p-6" @submit.prevent="submitForm">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ editing ? t('forklift.editOperator') : t('forklift.addOperator') }}
                </h2>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <template v-if="!editing">
                        <div v-if="canCreateUser" class="sm:col-span-2">
                            <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.accountMode') }}</label>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    :class="[
                                        'min-h-[42px] rounded-lg border px-3 text-sm font-medium transition',
                                        form.account_mode === 'existing' ? 'border-primary bg-primary-light text-primary' : 'border-borderline text-ink-secondary',
                                    ]"
                                    @click="form.account_mode = 'existing'"
                                >
                                    {{ t('forklift.accountExisting') }}
                                </button>
                                <button
                                    type="button"
                                    :class="[
                                        'min-h-[42px] rounded-lg border px-3 text-sm font-medium transition',
                                        form.account_mode === 'new' ? 'border-primary bg-primary-light text-primary' : 'border-borderline text-ink-secondary',
                                    ]"
                                    @click="form.account_mode = 'new'"
                                >
                                    {{ t('forklift.accountNew') }}
                                </button>
                            </div>
                        </div>

                        <div v-if="form.account_mode === 'existing'" class="sm:col-span-2">
                            <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.operatorName') }}</label>
                            <SearchableSelect
                                v-model="form.user_id"
                                :options="availableUsers"
                                value-key="id"
                                label-key="name"
                                sublabel-key="email"
                                :placeholder="t('forklift.selectUser')"
                                :error="form.errors.user_id"
                                size="md"
                            />
                            <p v-if="availableUsers.length === 0" class="mt-1 text-xs text-ink-secondary">{{ t('forklift.noAvailableUsers') }}</p>
                            <InputError :message="form.errors.user_id" class="mt-1" />
                        </div>

                        <template v-else>
                            <div>
                                <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.operatorName') }}</label>
                                <input v-model="form.name" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                <InputError :message="form.errors.name" class="mt-1" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.email') }}</label>
                                <input v-model="form.email" type="email" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                <InputError :message="form.errors.email" class="mt-1" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.password') }}</label>
                                <input v-model="form.password" type="password" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                <InputError :message="form.errors.password" class="mt-1" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.passwordConfirmation') }}</label>
                                <input v-model="form.password_confirmation" type="password" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                            </div>
                        </template>
                    </template>

                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.sioNumber') }}</label>
                        <input v-model="form.sio_number" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.sio_number" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.sioClass') }}</label>
                        <input v-model="form.sio_class" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.sio_class" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.maxCapacityTon') }}</label>
                        <input v-model="form.max_capacity_ton" type="number" step="0.01" min="0.1" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.max_capacity_ton" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.phone') }}</label>
                        <input v-model="form.phone" type="text" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.phone" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.sioIssuedDate') }}</label>
                        <input v-model="form.sio_issued_date" type="date" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.sio_issued_date" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.sioExpiredDate') }}</label>
                        <input v-model="form.sio_expired_date" type="date" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.sio_expired_date" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-ink-primary">
                            <input v-model="form.is_active" type="checkbox" class="rounded border-borderline text-primary focus:ring-primary" />
                            <span>{{ t('forklift.active') }}</span>
                        </label>
                        <p v-if="!form.is_active" class="mt-1 text-xs text-warning">{{ t('forklift.deactivateTokenWarning') }}</p>
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.notes') }}</label>
                        <textarea v-model="form.notes" rows="2" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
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
                    {{ deleting ? t('forklift.deleteOperatorConfirm', { name: deleting.user?.name ?? '-', sio: deleting.sio_number }) : '' }}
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
