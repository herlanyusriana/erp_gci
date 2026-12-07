# Task 08: APK `forklift_tracker` Screens, Tests, Flutter Build & RYUX Delivery Gate

**Source:** `PRD.md` §5, `TRD.md` §6 & §8, `AFD.md` §2 & §6.1, `DESIGN.md`

**What to build:** Mengimplementasikan seluruh layar APK `Forklift Tracker`, pengujian unit & widget test, verifikasi build Android APK + analisis statis, serta audit Delivery Gate RYUX (`report.md`):
1. `LoginScreen`: login email/nama singkat + kata sandi (`apk_only` friendly), toggle bahasa `id/en/ko`, tanpa NIK.
2. `HomeScreen`: status SIO operator (`Valid` / `H-30` / `H-7` / `Expired`), kartu Sesi Aktif (bila ada), tombol aksi utama Scan QR unit, pintasan Riwayat Pribadi.
3. `ForkliftScanScreen`: scanner QR unit (JSON & fallback kode manual) + dialog blokir K3/status dengan konteks spesifik (`SIO_EXPIRED`, `SIO_CAPACITY_EXCEEDED`, `FORKLIFT_IN_USE` + operator saat ini, `FORKLIFT_MAINTENANCE`, `OPERATOR_HAS_ACTIVE_SESSION`).
4. `P2hChecklistScreen`: butir cek sesuai `power_type`, tombol `OK` / `NG`, kewajiban catatan + foto kamera terkompresi saat `NG`, blokir & lapor otomatis saat ada `Critical = NG`.
5. `CheckinFormScreen`: HM awal (`>= HM unit`), input energi dinamis (`battery_pct` Electric vs `E|1/4|1/2|3/4|F` Diesel/LPG), pilihan 5 aktivitas, foto HM opsional, `idempotency_key` & pertahankan input saat gagal jaringan.
6. `ActiveSessionScreen`: timer sesi real-time, detail unit, status P2H warning (bila ada), aksi primary `Check-out`, aksi sekunder `Lapor Kerusakan`.
7. `CheckoutFormScreen`: HM akhir (`>= HM awal`), energi akhir, catatan akhir, foto opsional, ringkasan durasi & delta HM setelah sukses.
8. `BreakdownReportScreen`: tingkat kerusakan `Critical` / `Minor`, deskripsi wajib, foto bukti min 1, HM saat kejadian.
9. `MyHistoryScreen`: daftar riwayat pemakaian operator paginasi + pull-to-refresh.
10. Unit & widget tests + `flutter analyze` + `flutter test` + RYUX `report.md`.

## Acceptance criteria

- [x] Seluruh View × State Matrix untuk APK di `DESIGN.md` terpenuhi (loading, empty, error/retry, offline/stale, blocked dialog, one-way door navigation `RX-IX-14`).
- [x] Seluruh tombol sentuh memenuhi `>= 48dp` & teks body `>= 14sp`, caption `>= 12sp` (`RX-A11Y-02`).
- [x] `/home/herlan/flutter/bin/flutter analyze` dan `/home/herlan/flutter/bin/flutter test` lulus 0 error.
- [x] `flutter build apk --debug` (dan/atau `--release` jika signing siap) sukses, serta RYUX `report.md` Delivery Gate terisi jujur berdasarkan bukti terukur.

## Verification

- [x] `flutter analyze` — 0 issues.
- [x] `flutter test` — all unit & widget tests passing.
- [x] End-to-end Laravel + Vue + Flutter verification complete.

## Blocked by

Task 06, Task 07.

## Files likely touched

- `erp_gci_mobile/forklift_tracker/lib/widgets/...`
- `erp_gci_mobile/forklift_tracker/lib/features/auth/login_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/home/home_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/scanner/forklift_scan_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/checkin/p2h_checklist_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/checkin/checkin_form_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/session/active_session_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/checkout/checkout_form_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/breakdown/breakdown_report_screen.dart`
- `erp_gci_mobile/forklift_tracker/lib/features/history/my_history_screen.dart`
- `erp_gci_mobile/forklift_tracker/test/...`
- `erp_gci_mobile/forklift_tracker/docs/report.md`

## Rollback

Revert widget/feature/test files di `erp_gci_mobile/forklift_tracker/`.
