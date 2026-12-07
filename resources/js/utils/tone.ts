export type Tone = 'info' | 'warning' | 'success' | 'danger' | 'neutral' | 'primary';

/** Kelas badge: latar lembut + teks tegas, seluruhnya dari token tema. */
export const toneClasses: Record<Tone, string> = {
    info: 'bg-info/10 text-info',
    // `*-ink` = varian lebih gelap agar teks kecil di atas tint 10% tetap >= 4.5:1 (WCAG AA).
    warning: 'bg-warning/10 text-warning-ink',
    success: 'bg-success/10 text-success-ink',
    danger: 'bg-danger/10 text-danger',
    neutral: 'bg-ink-secondary/10 text-ink-primary',
    primary: 'bg-primary-light text-primary',
};

/**
 * Peta tunggal status/sumber → tone. Sebelumnya logika ini disalin di
 * ~9 halaman (statusTone/statusBadge/sourceBadge); sekarang satu sumber.
 */
const tones: Record<string, Tone> = {
    // status transaksi
    active: 'success',
    inactive: 'neutral',
    draft: 'neutral',
    pending: 'warning',
    planned: 'info',
    confirmed: 'info',
    received: 'success',
    completed: 'success',
    in_progress: 'warning',
    cancelled: 'danger',
    canceled: 'danger',
    // sumber / kode khusus
    prod: 'primary',
    vendor: 'warning',
    subcon: 'info',
    free_issue: 'success',
    // pengelolaan forklift & P2H & SIO
    available: 'success',
    valid: 'success',
    passed: 'success',
    resolved: 'success',
    ok: 'success',
    in_use: 'info',
    charging: 'info',
    full: 'success',
    cukup: 'warning',
    tambah: 'warning',
    force_finished: 'warning',
    blocked_socket_ng: 'danger',
    electric: 'info',
    lpg: 'info',
    diesel: 'primary',
    open: 'warning',
    passed_with_warning: 'warning',
    expiring_h30: 'warning',
    minor: 'warning',
    force_closed: 'warning',
    maintenance: 'danger',
    critical: 'danger',
    failed: 'danger',
    expired: 'danger',
    expiring_h7: 'danger',
    aborted_breakdown: 'danger',
    ng: 'danger',
};

/** Petakan status/kunci ke tone tema; kunci tak dikenal → netral. */
export function toneFor(key?: string | null): Tone {
    if (!key) {
        return 'neutral';
    }

    return tones[String(key).toLowerCase()] ?? 'neutral';
}
