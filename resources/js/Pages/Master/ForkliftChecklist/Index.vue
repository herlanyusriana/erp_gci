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
import type { ForkliftChecklistItem, ForkliftPowerType, Paginated } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

const { t, locale } = useI18n();

const props = defineProps<{
    items: Paginated<ForkliftChecklistItem>;
    filters: {
        search: string;
        power_type: string;
        severity: string;
        is_active: string;
    };
    powerTypes: Array<'all' | ForkliftPowerType>;
    severities: Array<'critical' | 'minor'>;
}>();

const canCreate = computed(() => hasAnyPermission('forklift.create'));
const canUpdate = computed(() => hasAnyPermission('forklift.update'));
const canDelete = computed(() => hasAnyPermission('forklift.delete'));

const filterState = reactive({
    search: props.filters.search ?? '',
    power_type: props.filters.power_type ?? '',
    severity: props.filters.severity ?? '',
    is_active: props.filters.is_active ?? '',
});

function applyFilters() {
    router.get(route('forklift-checklists.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.power_type = '';
    filterState.severity = '';
    filterState.is_active = '';
    applyFilters();
}

const formOpen = ref(false);
const editing = ref<ForkliftChecklistItem | null>(null);

const form = useForm({
    code: '',
    label_id: '',
    label_en: '',
    label_ko: '',
    power_type: 'all' as 'all' | ForkliftPowerType,
    severity: 'critical' as 'critical' | 'minor',
    sort_order: 100,
    is_active: true,
});

function openCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.power_type = 'all';
    form.severity = 'critical';
    form.sort_order = 100;
    form.is_active = true;
    formOpen.value = true;
}

function openEdit(item: ForkliftChecklistItem) {
    editing.value = item;
    form.clearErrors();
    form.code = item.code;
    form.label_id = item.label_id;
    form.label_en = item.label_en;
    form.label_ko = item.label_ko;
    form.power_type = item.power_type;
    form.severity = item.severity;
    form.sort_order = item.sort_order;
    form.is_active = item.is_active;
    formOpen.value = true;
}

function closeForm() {
    formOpen.value = false;
    editing.value = null;
}

function submitForm() {
    if (editing.value) {
        form.put(route('forklift-checklists.update', editing.value.id), {
            preserveScroll: true,
            onSuccess: () => closeForm(),
        });
        return;
    }

    form.post(route('forklift-checklists.store'), {
        preserveScroll: true,
        onSuccess: () => closeForm(),
    });
}

const deleting = ref<ForkliftChecklistItem | null>(null);
const deleteForm = useForm({});

function submitDelete() {
    if (!deleting.value) return;
    deleteForm.delete(route('forklift-checklists.destroy', deleting.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            deleting.value = null;
        },
    });
}

function localizedLabel(item: ForkliftChecklistItem): string {
    if (locale.value === 'en') return item.label_en;
    if (locale.value === 'ko') return item.label_ko;
    return item.label_id;
}
</script>

<template>
    <Head :title="t('forklift.checklistsTitle')" />
    <AppLayout>
        <div class="mb-4">
            <BackButton :href="route('forklift-data')" />
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.checklistsTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.checklistsSubtitle') }}</p>
            </div>
            <button
                v-if="canCreate"
                type="button"
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
                @click="openCreate"
            >
                {{ t('forklift.addChecklist') }}
            </button>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="applyFilters">
            <input
                v-model="filterState.search"
                type="text"
                :placeholder="t('forklift.searchChecklists')"
                class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none lg:col-span-2"
            />
            <select v-model="filterState.power_type" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.all') }}</option>
                <option v-for="pt in powerTypes" :key="pt" :value="pt">{{ t('forklift.power_' + pt) }}</option>
            </select>
            <select v-model="filterState.severity" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.all') }}</option>
                <option v-for="sv in severities" :key="sv" :value="sv">{{ t('forklift.severity_' + sv) }}</option>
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
                            <th class="px-4 py-3">{{ t('forklift.sortOrder') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.checklistCode') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.checklistItem') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.powerType') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.severity') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th v-if="canUpdate || canDelete" class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="items.data.length === 0">
                            <td :colspan="canUpdate || canDelete ? 7 : 6" class="px-4 py-10 text-center text-ink-secondary">
                                {{ t('forklift.emptyChecklists') }}
                            </td>
                        </tr>
                        <tr v-for="item in items.data" :key="item.id" class="hover:bg-background/60">
                            <td class="whitespace-nowrap px-4 py-3 font-mono text-ink-secondary">{{ item.sort_order }}</td>
                            <td class="whitespace-nowrap px-4 py-3 font-semibold text-ink-primary">{{ item.code }}</td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-ink-primary">{{ localizedLabel(item) }}</div>
                                <div class="mt-0.5 text-xs text-ink-secondary">{{ item.label_en }} · {{ item.label_ko }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="item.power_type">{{ t('forklift.power_' + item.power_type) }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="item.severity">{{ t('forklift.severity_' + item.severity) }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :tone="item.is_active ? 'success' : 'neutral'">
                                    {{ item.is_active ? t('forklift.active') : t('forklift.inactive') }}
                                </StatusBadge>
                            </td>
                            <td v-if="canUpdate || canDelete" class="whitespace-nowrap px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1">
                                    <ActionButton v-if="canUpdate" variant="edit" :label="t('forklift.edit')" @click="openEdit(item)" />
                                    <ActionButton v-if="canDelete" variant="delete" :label="t('forklift.delete')" @click="deleting = item" />
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="items.links" />

        <Modal :show="formOpen" max-width="2xl" @close="closeForm">
            <form class="p-6" @submit.prevent="submitForm">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ editing ? t('forklift.editChecklist') : t('forklift.addChecklist') }}
                </h2>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.checklistCode') }}</label>
                        <input v-model="form.code" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.code" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.sortOrder') }}</label>
                        <input v-model.number="form.sort_order" type="number" min="0" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.sort_order" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.powerType') }}</label>
                        <select v-model="form.power_type" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option v-for="pt in powerTypes" :key="pt" :value="pt">{{ t('forklift.power_' + pt) }}</option>
                        </select>
                        <InputError :message="form.errors.power_type" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.severity') }}</label>
                        <select v-model="form.severity" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option v-for="sv in severities" :key="sv" :value="sv">{{ t('forklift.severity_' + sv) }}</option>
                        </select>
                        <InputError :message="form.errors.severity" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.labelId') }}</label>
                        <input v-model="form.label_id" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.label_id" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.labelEn') }}</label>
                        <input v-model="form.label_en" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.label_en" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.labelKo') }}</label>
                        <input v-model="form.label_ko" type="text" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="form.errors.label_ko" class="mt-1" />
                    </div>
                    <div class="sm:col-span-2">
                        <label class="inline-flex items-center gap-2 text-sm font-medium text-ink-primary">
                            <input v-model="form.is_active" type="checkbox" class="rounded border-borderline text-primary focus:ring-primary" />
                            <span>{{ t('forklift.active') }}</span>
                        </label>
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
                    {{ deleting ? t('forklift.deleteChecklistConfirm', { code: deleting.code }) : '' }}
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
