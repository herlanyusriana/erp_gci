# Task 05: Backend Pest v4 Feature Test Suite

**Source:** `TRD.md` §8, `AGENTS.md`, `testing-best-practices`

**What to build:** Menulis feature tests Pest v4 yang menguji seluruh perilaku kritis modul Forklift & regresi modul existing:
1. `tests/Feature/ForkliftMasterAndPolicyTest.php`: CRUD Master Forklift, Operator (tanpa NIK), Checklist P2H, cetak Stiker QR, revoke token saat user/operator dinonaktifkan, dan matriks otorisasi semua role (`forklift-operator`, `warehouse`, `production`, `engineering`, `it-admin`, `management`, `super-admin`).
2. `tests/Feature/Api/ForkliftOperationApiTest.php`: validasi QR JSON vs plain code, blokir SIO expired / tidak aktif / kapasitas tonase melebihi kelas SIO, eksklusivitas unit & operator, `P2H Critical NG` wajib foto + auto maintenance + blokir check-in, `P2H Minor NG` tetap lolos dengan tiket minor, `Check-in` Electric vs Diesel/LPG, idempotency key duplikat, `Check-out`, `Breakdown` critical vs minor, `Force Check-out` + `hm_unverified`, media access authorization (`403` lintas operator), serta maintenance release guard.
3. Update `tests/Feature/ResetTransactionalDataTest.php` bila perlu untuk memastikan tabel transaksi forklift ikut kosong & master tetap utuh + unit non-inactive kembali `available`.

## Acceptance criteria

- [x] Seluruh skenario pada TRD §8 tercover tanpa skipped/relaxed assertions.
- [x] Seluruh Pest suite (`vendor/bin/pest`) hijau tanpa merusak test existing.

## Verification

- [x] `vendor/bin/pest tests/Feature/ForkliftMasterAndPolicyTest.php tests/Feature/Api/ForkliftOperationApiTest.php` hijau.
- [x] Full regression `vendor/bin/pest` hijau (khususnya `RolePermissionTest`, `LauncherTest`, `RouteAndNavigationAuditTest`, `ResetTransactionalDataTest`, `SeederCredentialTest`, `AuthenticationTest`).

## Blocked by

Task 04.

## Files likely touched

- `tests/Feature/ForkliftMasterAndPolicyTest.php`
- `tests/Feature/Api/ForkliftOperationApiTest.php`
- `tests/Feature/ResetTransactionalDataTest.php`

## Rollback

Hapus test files baru & kembalikan `ResetTransactionalDataTest.php`.
