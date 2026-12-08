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
import type { ForkliftOperator, Paginated } from '@/types';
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
        is_active: string;
    };
}>();

const canManage = computed(() => hasAnyPermission('forklift.operator_manage'));

const filterState = reactive({
    search: props.filters.search ?? '',
    is_active: props.filters.is_active ?? '',
});

function applyFilters() {
    router.get(route('forklift-operators.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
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
    phone: '',
    is_active: true,
    notes: '',
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.account_mode = props.canCreateUser && props.availableUsers.length === 0 ? 'new' : 'existing';
    form.is_active = true;
    formOpen.value = true;
}

function openEdit(item: ForkliftOperator) {
    editing.value = item;
    form.clearErrors();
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
    } else {
        form.post(route('forklift-operators.store'), {
            preserveScroll: true,
            onSuccess: () => closeForm(),
        });
    }
}

const deleting = ref<ForkliftOperator | null>(null);
const deleteForm = useForm({});

function confirmDelete() {
    if (!deleting.value) return;
    deleteForm.delete(route('forklift-operators.destroy', deleting.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            deleting.value = null;
        },
    });
}

const userSelectOptions = computed(() =>
    props.availableUsers.map((u) => ({
        value: u.id,
        label: `${u.name} (${u.email})`,
    })),
);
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
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-hover"
                @click="openCreate"
            >
                + {{ t('forklift.addOperator') }}
            </button>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="applyFilters">
            <input
                v-model="filterState.search"
                type="text"
                :placeholder="t('forklift.searchOperators')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none lg:col-span-2"
            />
            <select v-model="filterState.is_active" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allStatuses') }}</option>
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

        <div class="overflow-x-auto rounded-xl border border-borderline bg-surface shadow-sm">
            <table class="min-w-full divide-y divide-borderline text-sm">
                <thead class="bg-background text-left text-xs font-semibold uppercase tracking-wide text-ink-secondary">
                    <tr>
                        <th class="px-4 py-3">{{ t('forklift.operatorName') }}</th>
                        <th class="px-4 py-3">{{ t('forklift.phone') }}</th>
                        <th class="px-4 py-3">{{ t('forklift.activeOperator') }}</th>
                        <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-borderline">
                    <tr v-if="operators.data.length === 0">
                        <td colspan="5" class="px-4 py-10 text-center text-ink-secondary">{{ t('forklift.emptyOperators') }}</td>
                    </tr>
                    <tr v-for="op in operators.data" :key="op.id" class="hover:bg-background/60">
                        <td class="px-4 py-3">
                            <div class="font-semibold text-ink-primary">{{ op.user?.name ?? '—' }}</div>
                            <div class="text-xs text-ink-secondary">{{ op.user?.email ?? '' }}</div>
                        </td>
                        <td class="px-4 py-3 text-ink-secondary">{{ op.phone || '—' }}</td>
                        <td class="px-4 py-3">
                            <span v-if="op.active_usage_log?.forklift" class="font-medium text-primary">
                                {{ op.active_usage_log.forklift.code }} · {{ op.active_usage_log.forklift.name }}
                            </span>
                            <span v-else class="text-ink-secondary">—</span>
                        </td>
                        <td class="px-4 py-3">
                            <StatusBadge :tone="op.is_active ? 'success' : 'neutral'">
                                {{ op.is_active ? t('forklift.active') : t('forklift.inactive') }}
                            </StatusBadge>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <div v-if="canManage" class="inline-flex items-center gap-1.5">
                                <ActionButton variant="edit" :label="t('forklift.edit')" @click="openEdit(op)" />
                                <ActionButton variant="delete" :label="t('forklift.delete')" @click="deleting = op" />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="operators.links" class="mt-4" />

        <!-- Modal Tambah / Edit Operator (Simpel tanpa SIO) -->
        <Modal :show="formOpen" max-width="lg" @close="closeForm">
            <form class="p-6" @submit.prevent="submitForm">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ editing ? t('forklift.editOperator') : t('forklift.addOperator') }}
                </h2>

                <div class="mt-4 space-y-4">
                    <template v-if="!editing">
                        <div v-if="canCreateUser" class="flex rounded-lg border border-borderline bg-background p-1 text-xs font-semibold">
                            <button
                                type="button"
                                :class="form.account_mode === 'existing' ? 'bg-surface text-primary shadow-sm' : 'text-ink-secondary'"
                                class="flex-1 rounded-md py-2 transition"
                                @click="form.account_mode = 'existing'"
                            >
                                {{ t('forklift.accountExisting') }}
                            </button>
                            <button
                                type="button"
                                :class="form.account_mode === 'new' ? 'bg-surface text-primary shadow-sm' : 'text-ink-secondary'"
                                class="flex-1 rounded-md py-2 transition"
                                @click="form.account_mode = 'new'"
                            >
                                {{ t('forklift.accountNew') }}
                            </button>
                        </div>

                        <div v-if="form.account_mode === 'existing'">
                            <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.accountMode') }} *</label>
                            <SearchableSelect
                                v-model="form.user_id"
                                :options="userSelectOptions"
                                :placeholder="t('forklift.selectUser')"
                            />
                            <InputError :message="form.errors.user_id" class="mt-1" />
                        </div>

                        <template v-else>
                            <div>
                                <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.operatorName') }} *</label>
                                <input v-model="form.name" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                <InputError :message="form.errors.name" class="mt-1" />
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.email') }} *</label>
                                <input v-model="form.email" type="email" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                <InputError :message="form.errors.email" class="mt-1" />
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.password') }} *</label>
                                    <input v-model="form.password" type="password" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                    <InputError :message="form.errors.password" class="mt-1" />
                                </div>
                                <div>
                                    <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.passwordConfirmation') }} *</label>
                                    <input v-model="form.password_confirmation" type="password" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                                </div>
                            </div>
                        </template>
                    </template>

                    <div>
                        <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.phone') }}</label>
                        <input v-model="form.phone" type="text" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.phone" class="mt-1" />
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-semibold text-ink-primary">{{ t('forklift.notes') }}</label>
                        <textarea v-model="form.notes" rows="2" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.notes" class="mt-1" />
                    </div>

                    <label class="inline-flex items-center gap-2 text-sm font-medium text-ink-primary">
                        <input v-model="form.is_active" type="checkbox" class="rounded border-borderline text-primary focus:ring-primary" />
                        <span>{{ t('forklift.active') }}</span>
                    </label>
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

        <Modal :show="Boolean(deleting)" max-width="md" @close="deleting = null">
            <div class="p-6">
                <h2 class="text-lg font-bold text-ink-primary">{{ t('forklift.delete') }}</h2>
                <p class="mt-2 text-sm text-ink-secondary">
                    {{ deleting ? t('forklift.deleteOperatorConfirm', { name: deleting.user?.name ?? '-', sio: deleting.user?.email ?? '' }) : '' }}
                </p>
                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="deleting = null">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="button" :disabled="deleteForm.processing" class="rounded-lg bg-danger px-4 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60" @click="confirmDelete">
                        {{ t('forklift.delete') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
