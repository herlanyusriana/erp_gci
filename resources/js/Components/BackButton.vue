<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { navMemoryTick, resolveRememberedHref } from '@/utils/navigationMemory';

const { t } = useI18n();

const props = defineProps<{
    href: string;
    fallbackHref?: string;
}>();

const resolvedHref = computed(() => {
    void navMemoryTick.value;
    return resolveRememberedHref(props.href, props.fallbackHref);
});
</script>

<template>
    <Link
        :href="resolvedHref"
        class="inline-flex items-center gap-1.5 -my-1.5 py-1.5 text-sm font-medium text-primary transition hover:text-primary-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-surface"
    >
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
        </svg>
        <slot>{{ t('common.back') }}</slot>
    </Link>
</template>