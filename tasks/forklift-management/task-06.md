# Task 06: Web ERP Vue 3 / Inertia Pages, i18n (`id/en/ko`) & Build

**Source:** `PRD.md` §3–5, `AFD.md` §6.2, `DESIGN.md`

**What to build:** Membangun seluruh antarmuka Web ERP untuk modul Forklift dengan Inertia 2 + Vue 3 + TypeScript + Tailwind theme tokens (`primary`, `surface`, `background`, `borderline`, `ink-*`, `success*`, `warning*`, `danger`, `info`) serta kamus 3 bahasa (`id`, `en`, `ko`):
1. Navigasi: Tile `Forklift` di `Launcher.vue` -> `Forklift/ModuleLauncher.vue`; 3 Tile Master di `Master/ModuleLauncher.vue`.
2. `Master/Forklift/Index.vue`: CRUD modal, filter tipe tenaga/status, badge status K3, tombol Cetak QR Label, koreksi HM (izin `update`/`maintain`).
3. `Master/ForkliftOperator/Index.vue`: daftar operator tanpa NIK, banner/badge peringatan SIO `<= 30 hari`, `<= 7 hari`, & `Expired`, form buat user baru (`it-admin`/`super-admin`) atau tautkan user existing (`apk_only = true`).
4. `Master/ForkliftChecklist/Index.vue`: kelola butir P2H 3 bahasa (`id`, `en`, `ko`), urutan tampil, `power_type`, dan `severity`.
5. `Forklift/Operations/Index.vue`: Dashboard Live Armada (kartu ringkas + filter cepat + tabel live status unit + badge **Lewat Shift** + modal **Force Check-out** alasan wajib & HM opsional).
6. `Forklift/History/Index.vue`: Riwayat pemakaian lengkap filter tanggal/unit/operator/shift/aktivitas/status + tombol **Export Excel** (`.xlsx`).
7. `Forklift/Inspections/Index.vue`: Riwayat P2H harian + modal detail hasil per item & pratinjau foto NG privat.
8. `Forklift/Maintenance/Index.vue`: Daftar tiket rusak, form tiket manual, aksi `Mulai Perbaikan` -> `Selesaikan Perbaikan` (catatan & foto), dan aksi `Aktifkan Unit Kembali` (terblokir bila masih ada tiket `critical` terbuka).

## Acceptance criteria

- [x] Nol hardcode teks UI: seluruh string memakai `useI18n()` di katalog `resources/js/i18n/catalogs/forklift.ts` (+ kunci tile di `account.ts` / `master.ts`) dengan paritas penuh `id`/`en`/`ko` dan bebas jebakan `@` unescaped.
- [x] Nol warna mentah Tailwind di template Vue — seluruh status memakai token di `tailwind.config.js` & `tone.ts`.
- [x] Seluruh View × State Matrix (loading, empty, error, permission, long content, responsive desktop/mobile table container) terpenuhi per `DESIGN.md`.
- [x] `npm run build` (`check-i18n.mjs && vue-tsc && vite build`) sukses 0 error.

## Verification

- [x] `npm run build` hijau.
- [x] Verifikasi Inertia props & renders melalui Pest `ForkliftMasterAndPolicyTest` / `RouteAndNavigationAuditTest`.

## Blocked by

Task 04.

## Files likely touched

- `resources/js/types/index.d.ts`
- `resources/js/utils/tone.ts`
- `resources/js/i18n/catalogs/forklift.ts`
- `resources/js/i18n/catalogs/account.ts`
- `resources/js/i18n/catalogs/master.ts`
- `resources/js/Pages/Launcher.vue`
- `resources/js/Pages/Master/ModuleLauncher.vue`
- `resources/js/Pages/Forklift/ModuleLauncher.vue`
- `resources/js/Pages/Master/Forklift/Index.vue`
- `resources/js/Pages/Master/ForkliftOperator/Index.vue`
- `resources/js/Pages/Master/ForkliftChecklist/Index.vue`
- `resources/js/Pages/Forklift/Operations/Index.vue`
- `resources/js/Pages/Forklift/History/Index.vue`
- `resources/js/Pages/Forklift/Inspections/Index.vue`
- `resources/js/Pages/Forklift/Maintenance/Index.vue`

## Rollback

Hapus file Vue/TS baru dan revert perubahan launcher/catalogs/tone/types.
