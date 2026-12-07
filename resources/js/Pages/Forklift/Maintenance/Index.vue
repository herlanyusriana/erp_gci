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
import type { ForkliftMaintenanceLog, Paginated } from '@/types';
import { hasAnyPermission } from '@/utils/permissions';

interface MaintenanceUnitItem {
    id: number;
    code: string;
    name: string;
    power_type: string;
    capacity_ton: number;
    current_hour_meter: number;
    status: string;
    open_critical_count: number;
    open_minor_count: number;
}

const { t } = useI18n();

const props = defineProps<{
    tickets: Paginated<ForkliftMaintenanceLog>;
    maintenanceUnits: MaintenanceUnitItem[];
    forklifts: Array<{ id: number; code: string; name: string; status: string; current_hour_meter: number }>;
    filters: {
        search: string;
        forklift_id: string;
        status: string;
        severity: string;
        source: string;
    };
    statuses: string[];
    severities: string[];
    sources: string[];
}>();

const canMaintain = computed(() => hasAnyPermission('forklift.maintain'));

const filterState = reactive({
    search: props.filters.search ?? '',
    forklift_id: props.filters.forklift_id ?? '',
    status: props.filters.status ?? '',
    severity: props.filters.severity ?? '',
    source: props.filters.source ?? '',
});

function applyFilters() {
    router.get(route('forklift-maintenance.index'), filterState, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    filterState.search = '';
    filterState.forklift_id = '';
    filterState.status = '';
    filterState.severity = '';
    filterState.source = '';
    applyFilters();
}

const createOpen = ref(false);
const createForm = useForm({
    forklift_id: '' as string | number,
    severity: 'critical' as 'critical' | 'minor',
    description: '',
    hour_meter_at_report: '',
    photos: [] as File[],
});

function onCreatePhotosChange(event: Event) {
    const input = event.target as HTMLInputElement;
    createForm.photos = input.files ? Array.from(input.files) : [];
}

function submitCreate() {
    createForm.post(route('forklift-maintenance.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            createOpen.value = false;
            createForm.reset();
        },
    });
}

function startRepair(ticket: ForkliftMaintenanceLog) {
    router.post(route('forklift-maintenance.start-repair', ticket.id), {}, { preserveScroll: true });
}

const resolveTarget = ref<ForkliftMaintenanceLog | null>(null);
const resolveForm = useForm({
    resolution_notes: '',
    resolution_photo: null as File | null,
    release_forklift: true,
});

function openResolveModal(ticket: ForkliftMaintenanceLog) {
    resolveTarget.value = ticket;
    resolveForm.reset();
    resolveForm.clearErrors();
    resolveForm.release_forklift = true;
}

function onResolvePhotoChange(event: Event) {
    const input = event.target as HTMLInputElement;
    resolveForm.resolution_photo = input.files?.[0] ?? null;
}

function submitResolve() {
    if (!resolveTarget.value) return;
    resolveForm.post(route('forklift-maintenance.resolve', resolveTarget.value.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            resolveTarget.value = null;
        },
    });
}

function releaseUnit(unitId: number) {
    router.post(route('forklifts.release-maintenance', unitId), {}, { preserveScroll: true });
}

const detailTicket = ref<ForkliftMaintenanceLog | null>(null);

function formatDateTime(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString([], {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    });
}
</script>

<template>
    <Head :title="t('forklift.maintenanceTitle')" />
    <AppLayout>
        <div class="mb-4">
            <BackButton :href="route('forklift-data')" />
        </div>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-2xl font-bold tracking-tight text-ink-primary">{{ t('forklift.maintenanceTitle') }}</h1>
                <p class="mt-1 text-sm text-ink-secondary">{{ t('forklift.maintenanceSubtitle') }}</p>
            </div>
            <button
                v-if="canMaintain"
                type="button"
                class="inline-flex min-h-[44px] items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary-hover"
                @click="createOpen = true"
            >
                {{ t('forklift.newTicket') }}
            </button>
        </div>

        <div v-if="maintenanceUnits.length > 0" class="mb-6 rounded-xl border border-danger/30 bg-danger/10 p-4">
            <h2 class="text-sm font-bold text-ink-primary">{{ t('forklift.unitsLockedMaintenance') }}</h2>
            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="unit in maintenanceUnits" :key="unit.id" class="flex flex-col justify-between gap-3 rounded-lg border border-borderline bg-surface p-3 shadow-sm">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-ink-primary">{{ unit.code }} · {{ unit.name }}</span>
                            <StatusBadge tone="danger">{{ t('forklift.status_maintenance') }}</StatusBadge>
                        </div>
                        <p class="mt-1 text-xs text-ink-secondary">
                            {{ t('forklift.criticalNgCount') }}: {{ unit.open_critical_count }} · {{ t('forklift.minorNgCount') }}: {{ unit.open_minor_count }}
                        </p>
                    </div>
                    <div v-if="canMaintain">
                        <p v-if="unit.open_critical_count > 0" class="mb-2 text-xs font-medium text-danger">
                            {{ t('forklift.releaseBlockedHint', { count: unit.open_critical_count }) }}
                        </p>
                        <button
                            type="button"
                            :disabled="unit.open_critical_count > 0"
                            class="min-h-[40px] w-full rounded-lg bg-success px-3 py-1.5 text-xs font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
                            @click="releaseUnit(unit.id)"
                        >
                            {{ t('forklift.releaseUnit') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <form class="mb-5 grid gap-3 rounded-xl border border-borderline bg-surface p-4 shadow-sm sm:grid-cols-2 lg:grid-cols-6" @submit.prevent="applyFilters">
            <input v-model="filterState.search" type="text" :placeholder="t('forklift.search')" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none" />
            <select v-model="filterState.forklift_id" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allUnits') }}</option>
                <option v-for="fl in forklifts" :key="fl.id" :value="String(fl.id)">{{ fl.code }} — {{ fl.name }}</option>
            </select>
            <select v-model="filterState.status" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.allStatuses') }}</option>
                <option v-for="st in statuses" :key="st" :value="st">{{ t('forklift.ticket_' + st) }}</option>
            </select>
            <select v-model="filterState.severity" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.all') }}</option>
                <option v-for="sv in severities" :key="sv" :value="sv">{{ t('forklift.severity_' + sv) }}</option>
            </select>
            <select v-model="filterState.source" class="min-h-[44px] rounded-lg border border-borderline bg-surface px-3 text-sm text-ink-primary focus:border-primary focus:outline-none">
                <option value="">{{ t('forklift.all') }}</option>
                <option v-for="sr in sources" :key="sr" :value="sr">{{ t('forklift.source_' + sr) }}</option>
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
                            <th class="px-4 py-3">{{ t('forklift.ticketNo') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.code') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.source') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.severity') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.description') }}</th>
                            <th class="px-4 py-3">{{ t('forklift.status') }}</th>
                            <th class="px-4 py-3 text-right">{{ t('forklift.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-borderline">
                        <tr v-if="tickets.data.length === 0">
                            <td colspan="7" class="px-4 py-10 text-center text-ink-secondary">{{ t('forklift.emptyMaintenance') }}</td>
                        </tr>
                        <tr v-for="ticket in tickets.data" :key="ticket.id" class="hover:bg-background/60">
                            <td class="whitespace-nowrap px-4 py-3">
                                <div class="font-mono font-semibold text-ink-primary">{{ ticket.ticket_no }}</div>
                                <div class="text-xs text-ink-secondary">{{ formatDateTime(ticket.reported_at) }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-semibold text-ink-primary">{{ ticket.forklift?.code ?? '-' }}</div>
                                <div class="text-xs text-ink-secondary">{{ ticket.reported_by_user?.name ?? '-' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-xs text-ink-secondary">{{ t('forklift.source_' + ticket.source) }}</td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="ticket.severity">{{ t('forklift.severity_' + ticket.severity) }}</StatusBadge>
                            </td>
                            <td class="px-4 py-3 text-ink-primary">
                                <div class="line-clamp-2 max-w-md whitespace-pre-line text-xs">{{ ticket.description }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <StatusBadge :status="ticket.status">{{ t('forklift.ticket_' + ticket.status) }}</StatusBadge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1.5">
                                    <ActionButton variant="view" :label="t('forklift.detail')" @click="detailTicket = ticket" />
                                    <button
                                        v-if="canMaintain && ticket.status === 'open'"
                                        type="button"
                                        class="min-h-[36px] rounded-lg border border-warning/40 bg-warning/10 px-2.5 py-1 text-xs font-semibold text-warning hover:bg-warning/20"
                                        @click="startRepair(ticket)"
                                    >
                                        {{ t('forklift.startRepair') }}
                                    </button>
                                    <button
                                        v-if="canMaintain && ticket.status !== 'resolved'"
                                        type="button"
                                        class="min-h-[36px] rounded-lg bg-primary px-2.5 py-1 text-xs font-semibold text-white hover:bg-primary-hover"
                                        @click="openResolveModal(ticket)"
                                    >
                                        {{ t('forklift.resolveTicket') }}
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Pagination :links="tickets.links" />

        <Modal :show="createOpen" max-width="xl" @close="createOpen = false">
            <form class="p-6" @submit.prevent="submitCreate">
                <h2 class="text-lg font-bold text-ink-primary">{{ t('forklift.newTicketTitle') }}</h2>
                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.code') }}</label>
                        <select v-model="createForm.forklift_id" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                            <option value="">{{ t('forklift.forkliftSelectPlaceholder') }}</option>
                            <option v-for="fl in forklifts" :key="fl.id" :value="fl.id">{{ fl.code }} — {{ fl.name }}</option>
                        </select>
                        <InputError :message="createForm.errors.forklift_id" class="mt-1" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.severity') }}</label>
                            <select v-model="createForm.severity" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none">
                                <option v-for="sv in severities" :key="sv" :value="sv">{{ t('forklift.severity_' + sv) }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.hourMeter') }}</label>
                            <input v-model="createForm.hour_meter_at_report" type="number" step="0.1" min="0" class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.description') }}</label>
                        <textarea v-model="createForm.description" rows="3" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="createForm.errors.description" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.evidencePhotos') }}</label>
                        <input type="file" accept="image/*" multiple class="text-sm text-ink-secondary" @change="onCreatePhotosChange" />
                    </div>
                </div>

                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="createOpen = false">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="submit" :disabled="createForm.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                        {{ createForm.processing ? t('forklift.saving') : t('forklift.save') }}
                    </button>
                </div>
            </form>
        </Modal>

        <Modal :show="resolveTarget !== null" max-width="lg" @close="resolveTarget = null">
            <form class="p-6" @submit.prevent="submitResolve">
                <h2 class="text-lg font-bold text-ink-primary">
                    {{ resolveTarget ? t('forklift.resolveTicketTitle', { ticket: resolveTarget.ticket_no }) : '' }}
                </h2>
                <div class="mt-4 space-y-4">
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.resolutionNotes') }}</label>
                        <textarea v-model="resolveForm.resolution_notes" rows="3" required class="w-full rounded-lg border border-borderline bg-surface px-3 py-2 text-sm text-ink-primary focus:border-primary focus:outline-none" />
                        <InputError :message="resolveForm.errors.resolution_notes" class="mt-1" />
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.resolutionPhoto') }}</label>
                        <input type="file" accept="image/*" class="text-sm text-ink-secondary" @change="onResolvePhotoChange" />
                        <InputError :message="resolveForm.errors.resolution_photo" class="mt-1" />
                    </div>
                    <label class="inline-flex items-start gap-2 text-sm text-ink-primary">
                        <input v-model="resolveForm.release_forklift" type="checkbox" class="mt-0.5 rounded border-borderline text-primary focus:ring-primary" />
                        <span>{{ t('forklift.releaseAfterResolve') }}</span>
                    </label>
                </div>
                <div class="mt-6 flex justify-end gap-2">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="resolveTarget = null">
                        {{ t('forklift.cancel') }}
                    </button>
                    <button type="submit" :disabled="resolveForm.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60">
                        {{ resolveForm.processing ? t('forklift.saving') : t('forklift.resolveTicket') }}
                    </button>
                </div>
            </form>
        </Modal>

        <Modal :show="detailTicket !== null" max-width="2xl" @close="detailTicket = null">
            <div v-if="detailTicket" class="p-6">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-bold text-ink-primary">{{ detailTicket.ticket_no }} · {{ detailTicket.forklift?.code ?? '-' }}</h2>
                    <div class="flex gap-2">
                        <StatusBadge :status="detailTicket.severity">{{ t('forklift.severity_' + detailTicket.severity) }}</StatusBadge>
                        <StatusBadge :status="detailTicket.status">{{ t('forklift.ticket_' + detailTicket.status) }}</StatusBadge>
                    </div>
                </div>
                <p class="mt-1 text-xs text-ink-secondary">
                    {{ detailTicket.reported_by_user?.name ?? '-' }} · {{ formatDateTime(detailTicket.reported_at) }}
                </p>

                <div class="mt-4 rounded-lg border border-borderline bg-background p-3 text-sm whitespace-pre-line text-ink-primary">
                    {{ detailTicket.description }}
                </div>

                <div v-if="detailTicket.photo_paths && detailTicket.photo_paths.length > 0" class="mt-4">
                    <div class="mb-2 text-xs font-semibold uppercase text-ink-secondary">{{ t('forklift.evidencePhotos') }}</div>
                    <div class="flex flex-wrap gap-3">
                        <a
                            v-for="(p, idx) in detailTicket.photo_paths"
                            :key="p"
                            :href="route('forklift-media.show', { type: 'maintenance', id: detailTicket.id, index: idx })"
                            target="_blank"
                            rel="noopener"
                        >
                            <img
                                :src="route('forklift-media.show', { type: 'maintenance', id: detailTicket.id, index: idx })"
                                :alt="t('forklift.evidencePhoto')"
                                class="h-24 w-24 rounded-lg border border-borderline object-cover"
                            />
                        </a>
                    </div>
                </div>

                <div v-if="detailTicket.status === 'resolved'" class="mt-4 rounded-lg border border-success/40 bg-success/10 p-3 text-sm">
                    <div class="text-xs font-semibold uppercase text-ink-secondary">
                        {{ t('forklift.resolutionInfo') }}
                        <span v-if="detailTicket.resolved_by"> — {{ detailTicket.resolved_by.name }} ({{ formatDateTime(detailTicket.resolved_at) }})</span>
                    </div>
                    <p class="mt-1 text-ink-primary">{{ detailTicket.resolution_notes }}</p>
                    <img
                        v-if="detailTicket.resolution_photo_path"
                        :src="route('forklift-media.show', { type: 'maintenance-resolution', id: detailTicket.id })"
                        :alt="t('forklift.resolutionPhoto')"
                        class="mt-3 max-h-48 rounded-lg border border-borderline object-cover"
                    />
                </div>

                <div class="mt-6 flex justify-end">
                    <button type="button" class="rounded-lg border border-borderline px-4 py-2 text-sm font-medium text-ink-secondary hover:bg-background" @click="detailTicket = null">
                        {{ t('forklift.close') }}
                    </button>
                </div>
            </div>
        </Modal>
    </AppLayout>
</template>
