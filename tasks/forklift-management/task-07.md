# Task 07: Standalone Flutter APK `forklift_tracker` — Scaffold, Core, Models, Repository & Router

**Source:** `TRD.md` §1 & §4 & §6, `DESIGN.md`

**What to build:** Membuat proyek Flutter Android mandiri `erp_gci_mobile/forklift_tracker/` dengan `applicationId = "com.geumcheon.forklift_tracker"`, menyalin aset logo GCI & mengkonfigurasi `AppTheme`, lokalisasi `id/en/ko`, API client + interceptor Bearer token + multipart upload, kompresor foto (`<= 1280px`, JPEG 75, target `< 400 KB`), layanan pengingat akhir shift lokal, model data immutabel, `ForkliftRepository`, Riverpod providers, dan `GoRouter` dengan auth guard.

## Acceptance criteria

- [x] `pubspec.yaml` mengkonfigurasi SDK `^3.13.4`, `flutter_riverpod`, `go_router`, `dio`, `flutter_secure_storage`, `mobile_scanner`, `uuid`, `intl`, `connectivity_plus`, `image_picker`, `flutter_image_compress`, `flutter_local_notifications`, `flutter_localizations`.
- [x] Android `applicationId` = `com.geumcheon.forklift_tracker`, izin kamera & notifikasi terpasang di `AndroidManifest.xml`, label app `"Forklift Tracker"`.
- [x] `PhotoCompressor` menyediakan abstraksi yang dapat di-mock di pengujian (`widget`/`unit` test) dan memproduksi JPEG terkompresi di device nyata.
- [x] `ShiftReminderService` menjadwalkan notifikasi pada `shift_end_at` saat Check-in sukses dan membatalkannya saat Check-out / Breakdown Critical, tanpa melempar unhandled exception pada lingkungan headless/test.
- [x] `ForkliftLocalizations` mendukung 3 bahasa (`id`, `en`, `ko`) lengkap dan simetris tanpa missing key.

## Verification

- [x] `/home/herlan/flutter/bin/flutter pub get` sukses di `erp_gci_mobile/forklift_tracker`.
- [x] `/home/herlan/flutter/bin/flutter analyze` bersih untuk layer core/models/repositories/providers/router.

## Blocked by

Task 04 (kontrak API final).

## Files likely touched

- `erp_gci_mobile/forklift_tracker/pubspec.yaml`
- `erp_gci_mobile/forklift_tracker/android/...`
- `erp_gci_mobile/forklift_tracker/assets/images/*`
- `erp_gci_mobile/forklift_tracker/lib/main.dart`
- `erp_gci_mobile/forklift_tracker/lib/app.dart`
- `erp_gci_mobile/forklift_tracker/lib/core/...`
- `erp_gci_mobile/forklift_tracker/lib/models/...`
- `erp_gci_mobile/forklift_tracker/lib/repositories/...`
- `erp_gci_mobile/forklift_tracker/lib/providers/...`
- `erp_gci_mobile/forklift_tracker/lib/router/app_router.dart`

## Rollback

Hapus direktori kode yang baru dibuat di `erp_gci_mobile/forklift_tracker/` (tidak menyentuh `erp_gci_mobile/lib` maupun `erp_gci_mobile/pubspec.yaml`).
