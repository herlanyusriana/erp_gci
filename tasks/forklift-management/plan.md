# Implementation Plan: Sistem Pengelolaan Forklift, Operator (SIO) & APK Forklift Tracker

## Overview

Breakdown implementasi lengkap dari [PRD.md](../../../erp_gci_mobile/forklift_tracker/docs/PRD.md), [TRD.md](../../../erp_gci_mobile/forklift_tracker/docs/TRD.md), [AFD.md](../../../erp_gci_mobile/forklift_tracker/docs/AFD.md), dan [DESIGN.md](../../../erp_gci_mobile/forklift_tracker/docs/DESIGN.md) menjadi 8 task vertikal terstruktur di dua repositori:

1. **Web ERP & Backend (`erp_gci`)** — Tugas 01 s.d. 06: Skema PostgreSQL + partial unique indexes, role & permission matrix, domain services transaksional/idempoten, Web & REST API endpoints + Excel + QR Sticker, test suite Pest v4, serta UI Vue 3 + Inertia + Tailwind token (`id/en/ko`).
2. **APK Android Mandiri (`erp_gci_mobile/forklift_tracker`)** — Tugas 07 s.d. 08: Scaffold project Flutter mandiri (`com.geumcheon.forklift_tracker`), core network/l10n/photo-compressor/shift-reminder, seluruh layar operasional APK, serta unit & widget tests + build check + RYUX Delivery Gate.

## Architecture Decisions

- **Single Source of Truth (`erp_gci`):** Seluruh validasi SIO, eksklusivitas sesi (partial unique index + `lockForUpdate()`), perhitungan shift & overdue (`ProductionPeriods`), penomoran dokumen (`FU-YYMM-0001`, `FM-YYMM-0001`), serta penyimpanan foto privat (`storage/app/private/forklift/...`) terpusat di Laravel.
- **Role & Isolasi Akses:** Role baru `forklift-operator` (`apk_only = true`, **tanpa NIK**) hanya memegang `forklift.operate` (diblokir dari login Web oleh `LoginRequest`). Pengaturan akun `User` tetap dijaga `it-admin`/`super-admin`, sedangkan pengelolaan SIO di `forklift_operators` memakai permission `forklift.operator_manage`.
- **Resilience Jaringan Lapangan:** Semua mutasi tulis APK membawa `idempotency_key` UUID v4 (`check-in`, `check-out`, `breakdown`) dan tetap mempertahankan input lokal saat gagal jaringan (`RX-EC-06`).
- **Master vs Transaksi di `erp:reset-data`:** `forklifts`, `forklift_operators`, dan `forklift_checklist_items` masuk daftar `MASTER` (dipertahankan saat reset trial), sedangkan `forklift_inspections`, `forklift_inspection_results`, `forklift_usage_logs`, `forklift_maintenance_logs` masuk daftar `TRANSACTIONAL` dan unit yang sedang `in_use`/`maintenance` dipulihkan ke `available` saat reset.
- **APK Mandiri Terpisah (`erp_gci_mobile/forklift_tracker`):** Terpisah total dari `material_tracker` (`com.geumcheon.material_tracker`) sehingga aman dipasang di HP pribadi operator, namun berbagi sistem tema `#24106C` dan aset logo resmi PT Geum Cheon Indo.

## Phases

### Phase 1: Foundation, Database, Security & Domain Logic (`erp_gci`)
- [x] Task 01: Database Schema, Seeder Checklist P2H, Role & Permission, Reset Guard
- [x] Task 02: Eloquent Models, Numbering Generator & Policies
- [x] Task 03: Domain Services (Session, Maintenance, Analytics) & Private Photo Storage

### Phase 2: Backend Endpoints & Comprehensive Pest Tests (`erp_gci`)
- [x] Task 04: Web Controllers, REST API `/api/forklift/*`, QR Label & Excel Export
- [x] Task 05: Pest v4 Feature Test Suite (K3, SIO, P2H, Concurrency, Policy, Reset)

### Phase 3: Web ERP Frontend (`erp_gci`)
- [x] Task 06: Halaman Inertia Vue 3 (Launchers, Masters, Dashboard Live, History, P2H, Maintenance) + `id/en/ko` + Build

### Phase 4: Standalone Flutter APK (`erp_gci_mobile/forklift_tracker`) & RYUX Delivery Gate
- [x] Task 07: Project Setup `forklift_tracker`, Theme, L10n, Network, Models, Repository, Router & Providers
- [x] Task 08: Layar APK End-to-End, Kompresi Foto, Shift Reminder, Widget/Unit Tests, Build & RYUX Gate Report

**Final checkpoint:** Seluruh KPI PRD/TRD terverifikasi oleh Pest tests + `npm run build` + `vendor/bin/pint` di `erp_gci` serta `flutter analyze` + `flutter test` di `forklift_tracker`, ditutup dengan `report.md` RYUX Delivery Gate.

## Parallelization

| Task | Category | Notes |
| --- | --- | --- |
| 01 | Must be sequential | Fondasi 6 tabel PostgreSQL + permission + seeder |
| 02 | Needs coordination | Model & Policy bergantung pada tabel & permission Task 01 |
| 03 | Needs coordination | Services bergantung pada Model Task 02 |
| 04 | Needs coordination | Web & API Controllers bergantung pada Services & Policies Task 02–03 |
| 05 | Needs coordination | Pest test suite memverifikasi Task 01–04 |
| 06 | Safe to parallelize after 04 | Frontend Vue halaman Web ERP (bergantung pada route/props kontrak Task 04) |
| 07 | Safe to parallelize after 04 | Core APK Flutter (bergantung pada kontrak JSON API Task 04) |
| 08 | Must be sequential | Layar APK + widget test + verifikasi akhir & Delivery Gate |

## Risks and Mitigations

| Risk | Impact | Mitigation |
| --- | --- | --- |
| Double Check-in bersamaan sinyal kedip | High | Kunci DB (`lockForUpdate()` + `uq_forklift_active_session` & `uq_operator_active_session`) + `idempotency_key` UUID v4 |
| Benturan nomor dokumen `FU-*` / `FM-*` paralel | Med | Generator memakai `withTrashed()` + `DocumentNumber::retry(..., constraint, 3)` |
| Reset data trial menghapus master operator atau meninggalkan unit terkunci `in_use` | High | `ResetTransactionalData` tidak punya FK dari `MASTER` ke `TRANSACTIONAL`; unit non-inactive dipulihkan ke `available` |
| Paket pub Flutter (`image_picker`, `flutter_image_compress`, `flutter_local_notifications`) belum ada di cache lokal | Med | Verifikasi ketersediaan via `flutter pub get` (sandbox bypass sekali disetujui user) dan fallback graceful di widget tests via interface abstrak |
| Kontras badge status / target sentuh terlalu kecil di HP pabrik | Med | Audit semua badge dengan pasangan warna token `-ink`, ukuran sentuh >= 48dp di APK & >= 44px kontrol penting Web |

## Task Index

| # | Task | Size | Blocked by | Category | File |
| --- | --- | --- | --- | --- | --- |
| 01 | Database Schema, Seeder, Permissions & Reset Guard | M | — | Sequential | `task-01.md` |
| 02 | Eloquent Models, Numbering & Policies | M | 01 | Sequential | `task-02.md` |
| 03 | Domain Services & Private Media Storage | L | 02 | Sequential | `task-03.md` |
| 04 | Web Controllers, API Controller, QR Label & Excel Export | L | 03 | Sequential | `task-04.md` |
| 05 | Backend Pest v4 Feature Test Suite | M | 04 | Sequential | `task-05.md` |
| 06 | Web ERP Vue 3 Pages, i18n & Vite Build | XL | 04 | Parallelizable after 04 | `task-06.md` |
| 07 | APK `forklift_tracker` Scaffold, Core, Models & Providers | L | 04 | Parallelizable after 04 | `task-07.md` |
| 08 | APK Screens, Tests, Flutter Build & RYUX Delivery Gate | XL | 06, 07 | Sequential | `task-08.md` |
