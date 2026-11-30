import { ref } from 'vue';
import { router } from '@inertiajs/vue3';

const STORAGE_PREFIX = 'erp:nav-url:';

let installed = false;

/** Monotonic counter so reactive back links recompute if storage updates. */
export const navMemoryTick = ref(0);

function storageKey(pathname: string): string {
    return `${STORAGE_PREFIX}${pathname}`;
}

export function recordNavigationUrl(rawUrl?: string): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        const target = new URL(rawUrl || window.location.href, window.location.origin);
        if (target.origin !== window.location.origin) {
            return;
        }
        const value = `${target.pathname}${target.search}`;
        window.sessionStorage.setItem(storageKey(target.pathname), value);
        navMemoryTick.value += 1;
    } catch {
        // Abaikan bila URL tidak valid atau sessionStorage diblokir browser.
    }
}

export function resolveRememberedHref(href: string, fallbackHref?: string): string {
    if (typeof window === 'undefined') {
        return fallbackHref ?? href;
    }

    try {
        const target = new URL(href, window.location.origin);
        if (target.origin !== window.location.origin || target.search !== '') {
            return fallbackHref ?? href;
        }

        const remembered = window.sessionStorage.getItem(storageKey(target.pathname));
        if (remembered && (remembered === target.pathname || remembered.startsWith(`${target.pathname}?`))) {
            return remembered;
        }
    } catch {
        // Fallback ke href awal bila sessionStorage tidak tersedia.
    }

    return fallbackHref ?? href;
}

export function installNavigationMemory(): void {
    if (installed || typeof window === 'undefined') {
        return;
    }
    installed = true;

    recordNavigationUrl(window.location.href);

    router.on('before', () => {
        recordNavigationUrl(window.location.href);
    });

    router.on('success', (event) => {
        recordNavigationUrl(event.detail.page.url);
    });

    router.on('navigate', (event) => {
        recordNavigationUrl(event.detail.page.url);
    });
}
