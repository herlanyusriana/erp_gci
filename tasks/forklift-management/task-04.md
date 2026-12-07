# Task 04: Web Controllers, API Controller, QR Sticker & Excel Export

**Source:** `TRD.md` §3, §4, §5.2, `routes/web.php`, `routes/api.php`

**What to build:** Mengimplementasikan route web & API, Form Requests (bila perlu), Web Controllers (`ForkliftController`, `ForkliftOperatorController`, `ForkliftChecklistItemController`, `ForkliftOperationController`, `ForkliftMaintenanceController`), API Controller (`Api/ForkliftApiController`), Cetak Stiker QR (`resources/views/forklifts/label.blade.php`), Export Excel (`app/Exports/ForkliftUsageHistoryExport.php`), dan media streaming terotorisasi.

## Acceptance criteria

- [x] Seluruh action Controller Web & API memanggil `Gate::authorize(...)` / middleware `permission:*`.
- [x] Halaman cetak stiker QR `/forklifts/{forklift}/label` menghasilkan HTML cetak rapi berisi QR JSON (`type: "forklift"`, `forklift_id`, `code`, `power_type`, `capacity_ton`), kode unit, tipe tenaga, dan tonase.
- [x] `/forklift-history/export` mengunduh `.xlsx` dengan filter yang identik dengan tampilan Web.
- [x] Endpoint API `/api/forklift/*` mengembalikan JSON terstruktur + `error_code` eksplisit (`SIO_EXPIRED`, `SIO_CAPACITY_EXCEEDED`, `OPERATOR_HAS_ACTIVE_SESSION`, `FORKLIFT_IN_USE`, `FORKLIFT_MAINTENANCE`, `FORKLIFT_INACTIVE`) dan media stream privat aman dari path traversal.
- [x] Tidak ada dead resource routes (`RouteAndNavigationAuditTest` tetap lolos 100%).

## Verification

- [x] `php artisan route:list --path=forklift` rapi dan tanpa konflik.
- [x] `vendor/bin/pint --test` lolos.

## Blocked by

Task 03.

## Files likely touched

- `app/Http/Controllers/ForkliftController.php`
- `app/Http/Controllers/ForkliftOperatorController.php`
- `app/Http/Controllers/ForkliftChecklistItemController.php`
- `app/Http/Controllers/ForkliftOperationController.php`
- `app/Http/Controllers/ForkliftMaintenanceController.php`
- `app/Http/Controllers/ForkliftMediaController.php`
- `app/Http/Controllers/Api/ForkliftApiController.php`
- `app/Exports/ForkliftUsageHistoryExport.php`
- `resources/views/forklifts/label.blade.php`
- `routes/web.php`
- `routes/api.php`

## Rollback

Revert route additions dan hapus controller/export/view baru.
